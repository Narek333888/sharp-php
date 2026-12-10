<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Compiler\CompileError;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\BaseExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\LiteralExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\NewExpr;
use SharpPhp\Syntax\RangeExpr;
use SharpPhp\Syntax\ThisExpr;
use SharpPhp\Syntax\TypeOfExpr;
use SharpPhp\Syntax\UnaryExpr;

/**
 * Calls of the runtime library that need more than their arguments: what C# types the arguments have (Math.Abs
 * of an int, LINQ's Sum), cultures, a string as a sequence of chars, methods of strings, arrays and sequences that
 * take the receiver as their first parameter, and type arguments that only the compiler knows.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsRuntimeCalls
{
    private const string GLOBALIZATION = Names::RUNTIME_NAMESPACE . '\\System\\Globalization\\';

    /** The classes of the number types. */
    private const array NUMBER_CLASSES = ['Byte', 'SByte', 'Int16', 'UInt16', 'Int32', 'UInt32', 'Int64', 'UInt64', 'Double', 'Single', 'Decimal'];

    /**
     * Whether an argument is a culture or a format provider: a name, member, call or new of CultureInfo, IFormatProvider,
     * ..., or of a class of the program that implements IFormatProvider.
     */
    private function isFormatProvider(Expr $e, Type $type): bool
    {
        if (!$e instanceof NameExpr && !$e instanceof MemberAccessExpr && !$e instanceof InvocationExpr && !$e instanceof NewExpr) {
            return false;
        }

        return $type->isClass() && (in_array($type->class, [self::GLOBALIZATION . 'CultureInfo', self::GLOBALIZATION . 'NumberFormatInfo', self::GLOBALIZATION . 'DateTimeFormatInfo'], true)
            || $type->class === Names::RUNTIME_NAMESPACE . '\\System\\IFormatProvider'
            || $this->symbols->isSubtypeOf((string) $type->class, Names::RUNTIME_NAMESPACE . '\\System\\IFormatProvider'));
    }

    /**
     * A call of the runtime library with a culture, x.ToString("F2", CultureInfo.InvariantCulture), and with a
     * NumberStyles, int.Parse(text, NumberStyles.HexNumber): the call without it, with that culture as the current one.
     */
    private function callWithCulture(InvocationExpr $e, MemberAccessExpr $callee): ?Emitted
    {
        if ($e->args === [] || preg_match('/Culture|FormatInfo|FormatProvider|NumberStyles/', $this->file->text) !== 1) {
            return null;
        }
        if (array_filter($e->args, static fn(Argument $a): bool => $a->name !== null) !== []) {
            return null;
        }
        // A receiver without calls (price, Math, this.Items) is cheap to look at, and most are no runtime type that
        // takes a culture: then the arguments are not looked at. One with calls (a chain a.B(1).C(2)...) is looked at
        // only when an argument is a culture or styles: looking at it always emitted a chain twice per call, 2^n.
        $receiver = null;
        if (self::withoutCalls($callee->target)) {
            $receiver = $this->cultureReceiver($callee);
            if ($receiver === null) {
                return null;
            }
        }
        // Each argument's type is found once in its function: a call in an argument is looked at again by every call
        // that holds it (Math.Max(1, Math.Max(2, ...)) took 2^n).
        $typeOf = function (int $i) use ($e): Type {
            $value = $e->args[$i]->value;
            if ($this->fn === null) {
                return $this->trial(fn(): Emitted => $this->expr($value))->type;
            }

            return $this->fn->argumentTypes[spl_object_id($value)] ??= $this->trial(fn(): Emitted => $this->expr($value))->type;
        };
        try {
            $candidates = array_filter(array_keys($e->args), fn(int $i): bool => $e->args[$i]->modifier === null && ($e->args[$i]->value instanceof LiteralExpr
                ? $i > 0 && $e->args[$i]->value->kind === 'null'
                : $this->isFormatProvider($e->args[$i]->value, $typeOf($i)) || ($i > 0 && $typeOf($i)->class === self::GLOBALIZATION . 'NumberStyles')));
        } catch (CompileError) {
            return null; // the call itself reports it, in C#'s order
        }
        if ($candidates === []) {
            return null;
        }
        $receiver ??= $this->cultureReceiver($callee);
        if ($receiver === null) {
            return null;
        }
        $type = $receiver->type;
        $class = $receiver->kind === 'type' ? (string) $receiver->symbol?->fqn : (string) $type->class;
        $prefix = Names::RUNTIME_NAMESPACE . '\\System\\';
        // What writes its argument takes a culture as a value: Console.WriteLine(culture) writes "de-DE", as does
        // sb.Append(culture) (sb.Append(culture, $"{price}") writes the text in it).
        $writer = in_array($class, [$prefix . 'Console', $prefix . 'Text\\StringBuilder'], true) || is_a($class, \SharpPhp\Runtime\System\IO\TextWriter::class, true);
        if ($writer && (in_array($callee->name, ['Write', 'WriteLine', 'Insert'], true) || count($e->args) < 2)) {
            return null;
        }
        // A method that takes the culture itself (StringComparer.Create(culture, ignoreCase)) is called as it is.
        $owner = $receiver->kind === 'type' ? $receiver->symbol : $this->symbolForType($type);
        $method = $owner !== null ? $this->findMethod($owner, $callee->name) : null;
        foreach ($method->params ?? [] as $param) {
            if ($param->type->isClass() && (str_starts_with((string) $param->type->class, self::GLOBALIZATION) || $param->type->class === Names::RUNTIME_NAMESPACE . '\\System\\IFormatProvider')) {
                return null;
            }
        }
        $short = substr($class, strlen($prefix));
        $isNumber = ($receiver->kind === 'type' && in_array($short, self::NUMBER_CLASSES, true)) || ($receiver->kind !== 'type' && $type->isNumeric());
        $parses = $isNumber && in_array($callee->name, ['Parse', 'TryParse'], true);
        $args = [];
        $provider = $style = null;
        foreach ($e->args as $i => $argument) {
            $isLiteral = $argument->value instanceof LiteralExpr;
            $isNull = $argument->value instanceof LiteralExpr && $argument->value->kind === 'null';
            if ($provider === null && $argument->modifier === null && (($isNull && $i > 0 && $isNumber) || (!$isLiteral && $this->isFormatProvider($argument->value, $typeOf($i))))) {
                $provider = $argument->value;
            } elseif ($i > 0 && $argument->modifier === null && !$isLiteral && $typeOf($i)->class === self::GLOBALIZATION . 'DateTimeStyles') {
                continue; // DateTimeStyles: dates are read one way
            } elseif ($parses && $style === null && $i > 0 && $argument->modifier === null && !$isLiteral
                && $typeOf($i)->class === self::GLOBALIZATION . 'NumberStyles') {
                $style = $argument;
            } else {
                $args[] = $argument;
            }
        }
        if ($provider === null && $style === null) {
            return null;
        }
        $name = $callee->name;
        if ($receiver->kind === 'type' && $short === 'String_' && $name === 'Create' && count($args) === 1 && $provider !== null) {
            return $this->inCulture($provider, fn(): Emitted => $this->converted($this->expr($args[0]->value), Type::string(), $args[0]), false);
        }
        $isInvariant = $provider === null || $provider instanceof LiteralExpr
            || ($provider instanceof MemberAccessExpr && in_array($provider->name, ['InvariantCulture', 'InvariantInfo'], true));
        if ($isNumber && $name === 'ToString' && $args === [] && !$isInvariant && $type->isFloat()) {
            $args = [(new Argument(null, null, (new LiteralExpr('string', $type->floatingName() === 'decimal' ? 'G' : 'R'))->at($e)))->at($e)];
        }
        if ($parses && ($style !== null || !$isInvariant)) {
            // int.TryParse(text, styles, culture, out n): the styles come last in PHP.
            $args = $style !== null ? [...$args, $style] : $args;
            $name .= 'Style';
            $class = $this->classRef($class);
            $member = $receiver->symbol !== null ? $this->symbols->findMember($receiver->symbol, lcfirst($name)) ?? $this->symbols->findHelper($receiver->symbol, lcfirst($name)) : null;
            $call = fn(): Emitted => $member === null
                ? throw new \LogicException('Number types parse with styles')
                : $this->callMember("$class::", $member, (new InvocationExpr($callee, $args))->at($e), null, [], null, $callee);
        } else {
            $call = fn(): Emitted => $this->invocation((new InvocationExpr($callee, $args))->at($e));
        }
        // (CultureInfo.InvariantCulture too: the current culture may be another one. TryParse and TryFormat assign
        // their out arguments, so they are not called in a closure.)
        return $provider === null || $provider instanceof LiteralExpr ? $call() : $this->inCulture($provider, $call, str_starts_with($name, 'Try'));
    }

    /**
     * The receiver of a call that callWithCulture() may call with a culture: a number, string, char or bool, or a
     * type of the runtime library's System (not of System.Globalization); null for another one.
     */
    private function cultureReceiver(MemberAccessExpr $callee): ?Emitted
    {
        $receiver = $this->trial(fn(): Emitted => $this->colorColorType($callee->target, $callee->name) ?? $this->target($callee->target));
        $type = $receiver->type;
        $class = $receiver->kind === 'type' ? (string) $receiver->symbol?->fqn : (string) $type->class;
        $simple = $type->isNumeric() || $type->isString() || $type->isChar() || $type->isBool();
        if ($receiver->kind === 'namespace' || (!$simple && !(str_starts_with($class, Names::RUNTIME_NAMESPACE . '\\System\\') && !str_starts_with($class, self::GLOBALIZATION)))) {
            return null;
        }

        return $receiver;
    }

    /** Whether an expression is a name, this, base or a literal, or members of one: no calls to emit. */
    private static function withoutCalls(Expr $e): bool
    {
        while ($e instanceof MemberAccessExpr) {
            $e = $e->target;
        }

        return $e instanceof NameExpr || $e instanceof ThisExpr || $e instanceof BaseExpr || $e instanceof LiteralExpr;
    }

    /** @param \Closure(): Emitted $call */
    private function inCulture(Expr $provider, \Closure $call, bool $assigns): Emitted
    {
        $culture = $this->classRef(self::GLOBALIZATION . 'CultureInfo');
        $value = $this->expr($provider);
        $result = $call();

        return Emitted::value($assigns ? "$culture::scoped($culture::enter({$value->code}), {$result->code})" : "$culture::using({$value->code}, fn () => {$result->code})", $result->type);
    }

    /**
     * Calls whose .NET result depends on the C# types of the arguments, which PHP values do not know: Math.Abs of an
     * int, object.ReferenceEquals and object.Equals of value types, Convert of a char.
     *
     * @param array<int, Emitted> $values
     */
    private function typedRuntimeCall(MemberSymbol $member, string $code, array $values): ?Emitted
    {
        $first = $values[0]->type ?? null;
        if ($first === null || !self::isRuntimeLibrary($member->owner)) {
            return null;
        }
        $class = strtolower(substr($member->owner->fqn, strlen(Names::RUNTIME_NAMESPACE . '\\System\\')));
        if ($class === 'math' && $member->name === 'Abs' && $first->isInt() && !$first->nullable) {
            [$min] = Type::INTEGRAL_RANGES[$first->integralName()] ?? [PHP_INT_MIN];
            if ($min < 0 && $min > PHP_INT_MIN) {
                return Emitted::value($this->classRef($member->owner->fqn) . "::absOf($code, $min)", $first);
            }
        }
        // Math.Round(2.345m, 2): a decimal rounds its decimal digits, not the double's.
        if ($class === 'math' && $member->name === 'Round' && $first->kind === 'float' && $first->floatingName() === 'decimal') {
            return Emitted::value($this->classRef($member->owner->fqn) . "::round($code, decimal: true)", $member->type);
        }
        if ($class === 'object_' && count($values) === 2 && isset($values[1]) && in_array($member->name, ['ReferenceEquals', 'Equals'], true)) {
            $second = $values[1]->type;
            $simple = static fn(Type $t): bool => ($t->isNumeric() || $t->isBool() || $t->isChar()) && !$t->nullable;
            // Boxed separately, or boxes of different types: never the same object, nor equal.
            $different = $member->name === 'ReferenceEquals'
                ? $simple($first) || $simple($second)
                : $simple($first) && $simple($second) && $first->describe() !== $second->describe();
            if ($different) {
                return Emitted::value("\\count([$code]) < 0", Type::bool(), Prec::REL); // the arguments are still evaluated
            }
        }
        if ($class === 'convert' && $first->isChar() && in_array($member->name, ['ToDouble', 'ToSingle', 'ToDecimal', 'ToBoolean', 'ToDateTime'], true)) {
            return Emitted::value($this->classRef($member->owner->fqn) . "::invalidCast('Char', '" . substr($member->name, 2) . "')", $member->type);
        }

        return null;
    }

    /** The type that JsonSerializer.Deserialize reads, with the type arguments of the method or class around the call put in. */
    private function jsonSpecCode(Type $type): string
    {
        $parts = [];
        foreach (preg_split('/!(\w+)/', $type->jsonSpec(), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $part) {
            if ($i % 2 === 1) {
                $reified = $this->reifiedParam($part);
                $parts[] = $reified !== null ? "($reified ?? 'mixed')" : "'mixed'";
            } elseif ($part !== '') {
                $parts[] = PhpLiteral::string($part);
            }
        }

        return implode(' . ', $parts);
    }

    /**
     * LINQ's methods that take an index from the end or a range: numbers.ElementAt(^1), numbers.Take(1..^1).
     *
     * @param list<Argument> $args
     */
    private function indexedLinq(Emitted $target, MemberAccessExpr $callee, array $args): ?Emitted
    {
        $value = count($args) === 1 ? $args[0]->value : null;
        $fromEnd = static fn(?Expr $e): bool => $e instanceof UnaryExpr && $e->operator === '^';
        $take = $callee->name === 'Take' && $value instanceof RangeExpr;
        if (!$take && !(in_array($callee->name, ['ElementAt', 'ElementAtOrDefault'], true) && $fromEnd($value))) {
            return null;
        }
        $element = $this->elementTypeOf($target->type);
        $enumerable = $this->runtime('System\\Linq\\Enumerable');
        $source = $target->type->isString() ? $this->runtime('System\\String_') . '::chars(' . $target->code . ')' : $target->code;
        $index = fn(?Expr $e): string => $e === null ? '0' : $this->convert($e instanceof UnaryExpr && $fromEnd($e) ? $e->operand : $e, Type::int())->code;
        if ($value instanceof RangeExpr) {
            $bounds = [$index($value->start), $fromEnd($value->start) ? 'true' : 'false', $index($value->end), $value->end === null || $fromEnd($value->end) ? 'true' : 'false'];

            return Emitted::value("$enumerable::takeRange($source, " . implode(', ', $bounds) . ')', Type::iterable($element));
        }
        $method = lcfirst($callee->name);

        return $this->valueTypeDefault($callee->name, Emitted::value("$enumerable::$method($source, " . $index($value) . ', fromEnd: true)', $element), $element);
    }

    /**
     * A string is an IEnumerable<char>: "text".Reverse(), .Count(char.IsDigit), .Distinct(), .Select(...)
     * are LINQ's, over the string's chars. As in C#, string's own methods (Contains, IndexOf, ...) and
     * extension methods for string win; null when one of those is meant.
     */
    private function stringAsSequence(Emitted $target, MemberAccessExpr $callee, InvocationExpr $call): ?Emitted
    {
        $string = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\String_');
        $own = $string !== null ? $this->findMethod($string, $callee->name) : null;
        if ($own !== null && $own->isStatic) {
            return null;
        }
        $enumerable = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\Linq\\Enumerable');
        $linq = $enumerable !== null ? $this->findMethod($enumerable, $callee->name) : null;
        if ($linq === null || !$linq->isStatic || $this->extensions->best($target->type, $this->ctx, $callee->name, $this->explicitTypeArgs($callee)) !== []) {
            return null;
        }
        $chars = Emitted::value($this->runtime('System\\String_') . '::chars(' . $target->code . ')', Type::iterable(Type::char())->withNullable($target->type->nullable));

        return $this->callWithReceiver($this->runtime('System\\Linq\\Enumerable'), $linq, $chars, $callee, $call, 'string', runtime: true);
    }

    /**
     * A method of a string, an array or a sequence, which the runtime library implements as a static
     * helper taking the receiver first: text.ToUpper() => String_::toUpper($text). Without such a
     * helper, an extension method in scope is called. $call is the whole call, $callee its
     * "text.ToUpper" part; $what names the receiver's type in messages ("string").
     */
    private function callHelper(string $class, Emitted $target, MemberAccessExpr $callee, InvocationExpr $call, string $what): Emitted
    {
        $symbol = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\' . $class);
        $member = $symbol !== null ? $this->findMethod($symbol, $callee->name) : null;
        if ($member === null || !$member->isStatic) {
            return $this->callExtension($target, $callee, $call)
                ?? throw $this->noSuchMethod($target, $callee, $what);
        }

        return $this->callWithReceiver($this->runtime($class), $member, $target, $callee, $call, $what, runtime: true);
    }

    /**
     * Calls a static method that takes the receiver as its first parameter, as runtime helpers and
     * extension methods do: Class::Method($receiver, ...$arguments). A null receiver of ?. gives null.
     *
     * Type parameters are bound by the receiver (Enumerable::Where<TSource>(iterable<TSource> $source, ...)), by
     * explicit type arguments and by the other arguments, as callMember() does. Of a runtime helper's overloads, the
     * one that fits the arguments is called.
     *
     * @param string $classRef the class as the generated code names it
     * @param string $what what C# shows before the method's name: the receiver's type for a helper
     *                     ("string"), the class for an extension method ("StringExtensions")
     * @param bool $runtime whether the method belongs to the SharpPHP runtime library
     */
    private function callWithReceiver(string $classRef, MemberSymbol $member, Emitted $target, MemberAccessExpr $callee, InvocationExpr $call, string $what, bool $runtime): Emitted
    {
        $args = $call->args;
        $name = $member->name;
        $overloads = $runtime && $member->overloads !== [] ? [$member, ...$member->overloads] : [];
        if ($overloads !== []) {
            $member = $this->bestOverload($overloads, $args, count($callee->typeArgs), [], $name, $callee, skip: 1, receiver: $target->type);
        }
        $phpName = $member->emittedName();
        $this->model?->reference($this->file, $callee, $callee->name, 'method', $member->type, $member);

        // The receiver is the first parameter, so C# code passes the others (a struct by value, unless "this ref").
        if (!$runtime && !in_array($member->params[0]->modifier ?? null, ['ref', 'in', 'out'], true)) {
            $target = $this->copied($target);
        }
        if ($target->type->isString() && ($member->params[0] ?? null)?->type->kind === 'iterable') {
            // "text".ToImmutableHashSet(), "text".Count() of an extension method taking an IEnumerable: of its chars.
            $target = Emitted::value($this->runtime('System\\String_') . '::chars(' . $target->code . ')', Type::iterable(Type::char())->withNullable($target->type->nullable));
        }
        $params = array_slice($member->params, 1);
        $subst = [];
        if ($member->typeParams !== [] && isset($member->params[0])) {
            $this->inferTypeArguments($member->params[0]->type, $target->type, $member->typeParams, $subst);
        }
        foreach ($member->typeParams as $i => $param) {
            if (isset($callee->typeArgs[$i])) {
                $subst[$param] = $this->resolveType($callee->typeArgs[$i]);
            }
        }
        $this->recordCall($call->line, $call->column, $args, "$what.$name", $params, $member->type, $subst, $member, $this->model !== null ? array_map(self::withoutReceiver(...), $overloads) : []);
        // (C# names an extension method as declared: 'CollectionExtensions.Remove<TKey, TValue>(IDictionary<TKey, TValue>, TKey, out TValue)'.)
        $this->checkArguments($args, $params, $name, $member->displayName(), $callee, runtime: $runtime);
        $elementType = $this->elementTypeOf($target->type);
        [$code, $values] = $this->inferring($member, $callee, fn(): array => $this->arguments($args, $params, $subst, $elementType, runtime: $runtime, infer: array_values(array_diff($member->typeParams, array_keys($subst)))));
        foreach ($params as $i => $param) {
            if (isset($values[$i])) {
                $this->inferTypeArguments($param->type, $values[$i]->type, $member->typeParams, $subst);
            }
        }
        foreach ($runtime ? [] : $member->reified as $typeParam => $paramName) {
            $spec = isset($subst[$typeParam]) ? $this->typeArgument($subst[$typeParam]) : null;
            if ($spec !== null) {
                $code .= ($code !== '' ? ', ' : '') . "$paramName: $spec";
            }
        }
        $type = $this->resultType($member, $subst, $values, $elementType);
        $code .= $this->typeDefault($member, $subst, $code) . $this->typeSpecs($member, $subst, $code);
        if ($runtime && in_array($name, ['Min', 'Max'], true) && ($values === [] || $values[0]->type->kind === 'closure')
            && ($values === [] ? $elementType : $values[0]->type->closureReturn())->isChar()) {
            $code .= ($code !== '' ? ', ' : '') . 'comparer: ' . $this->runtime('System\\StringComparer') . '::getOrdinal()'; // chars by their codes
        }
        // text.Split(',').Length, text.Split(',').First(): the PHP array itself is enough.
        $receiver = $runtime && $target->items !== null ? $target->items : $target->code;
        // A collection of the library has the common LINQ methods itself: $list->where(...).
        // Not where the receiver may be null (List<int>? list): Enumerable's method throws .NET's ArgumentNullException.
        $own = $runtime && $target->type->isClass() && !($target->type->nullable && !$target->notNull && !$callee->nullConditional)
            ? $this->symbolForType($target->type)?->members[ucfirst($phpName)] ?? null : null;
        $emit = $own?->isLinq === true && $own->emittedName() === $phpName
            ? fn(string $c): string => ($c === $target->code ? $this->wrap($target, Prec::ATOM) : $c) . "->$phpName($code)"
            : static fn(string $c): string => "$classRef::$phpName(" . ($c === $target->code ? $receiver : $c) . ($code !== '' ? ", $code" : '') . ')';
        if ($member->rawArray && $type->isArray() && !$callee->nullConditional) {
            return $this->notNullResult($this->arrayResult($member, Emitted::value($emit($target->code), $type)), $member, $runtime);
        }
        if (in_array($name, ['Min', 'Max', 'MinBy', 'MaxBy', 'Average', 'Sum'], true) && !$callee->nullConditional) {
            return $this->linqAggregate($member, Emitted::value($emit($target->code), $type), $elementType, $values);
        }
        if ($this->lastOutDefaults !== []) {
            return $this->withOutDefaults(Emitted::value($emit($target->code), $type));
        }
        $result = $this->valueTypeDefault($name, $this->nullSafe(
            $target,
            $callee->nullConditional,
            fn(string $c): string => $this->arrayResult($member, Emitted::value($emit($c), $type))->code,
            $type,
        ), $callee->nullConditional ? null : $elementType);

        return $callee->nullConditional ? $result : $this->notNullResult($result, $member, $runtime);
    }

    /**
     * The result of a call, marked as never null (Emitted::$notNull) when the method belongs to the runtime library and
     * its PHP return type does not take null: list.Select(...), text.Split(',').
     */
    private function notNullResult(Emitted $result, MemberSymbol $member, bool $runtime): Emitted
    {
        $result->notNull = $runtime && self::neverNull($member, $result);

        return $result;
    }

    /**
     * Whether a value of a runtime library's member (the result of its method, its property: dictionary.Keys) is never
     * null: the member's PHP type does not take null, and no ?. gives null instead.
     */
    private static function neverNull(MemberSymbol $member, Emitted $value): bool
    {
        return self::isRuntimeLibrary($member->owner) && !$member->type->nullable && !$member->type->isUnknown() && $member->type->kind !== 'typeparam'
            && !$value->type->nullable && !str_contains($value->code, '?->');
    }

    /** The overload as a call shows it: without the receiver. */
    private static function withoutReceiver(MemberSymbol $method): MemberSymbol
    {
        $shown = clone $method;
        $shown->params = array_slice($method->params, 1);

        return $shown;
    }

    /**
     * ", defaultValue: 0" for a runtime method that needs default(T) (DefaultIfEmpty()), which only the compiler knows,
     * when T is a value type and the call does not give another value. See "@sharp-default".
     *
     * @param array<string, Type> $subst
     */
    private function typeDefault(MemberSymbol $member, array $subst, string $code): string
    {
        if ($member->defaultOf === null) {
            return '';
        }
        [$typeParam, $name] = $member->defaultOf;
        $type = $subst[$typeParam] ?? null;
        $given = array_filter($member->params, static fn(ParameterSymbol $p): bool => ($p->phpName ?? $p->name) === $name) !== [];

        return $given || $type === null || $type->nullable || !$this->isValueType($type) ? '' : ($code !== '' ? ', ' : '') . "$name: " . $this->defaultValue($type)->code;
    }

    /**
     * What else a runtime method needs to know about its type arguments: ", type: 'int'" for Cast<int>()
     * (@sharp-type), and a comparer for chars, which are compared by their codes (@sharp-ordinal).
     *
     * @param array<string, Type> $subst
     */
    private function typeSpecs(MemberSymbol $member, array $subst, string $code): string
    {
        $specs = '';
        $type = $subst[$member->typeSpecOf[0] ?? ''] ?? null;
        if ($member->typeSpecOf !== null && $type !== null && $type->runtimeSpec() !== 'mixed') {
            $specs .= ", {$member->typeSpecOf[1]}: " . PhpLiteral::string($type->runtimeSpec());
        }
        $type = $subst[$member->ordinalOf[0] ?? ''] ?? null;
        $given = array_filter($member->params, static fn(ParameterSymbol $p): bool => ($p->phpName ?? $p->name) === ($member->ordinalOf[1] ?? '') && !$p->optional) !== [];
        if ($member->ordinalOf !== null && $type?->isChar() === true && !$given) {
            $specs .= ", {$member->ordinalOf[1]}: " . $this->runtime('System\\StringComparer') . '::getOrdinal()';
        }

        return $code === '' ? ltrim($specs, ', ') : $specs;
    }

    /**
     * A double, float or decimal argument of a parameter that writes it as text (see
     * ParameterSymbol::$typedNumbers): its text, or for composite format arguments ($formatArguments)
     * a TypedNumber; with $elements, a sequence of them as a list of their texts.
     */
    private function typedNumbers(Emitted $value, bool $elements, bool $formatArguments): Emitted
    {
        $type = static fn(Type $t): ?string => $t->kind !== 'float' ? null : match ($t->floatingName()) {
            'float' => 'float',
            'decimal' => 'decimal',
            default => 'double',
        };
        $class = $this->runtime('TypedNumber');
        $own = $type($value->type);
        // "{0:X}" of an sbyte, a short, a long or a ulong writes the bits of its type ((sbyte)-1 is FF).
        if ($formatArguments && !$elements && $value->type->isInt() && in_array($value->type->integralName(), ['sbyte', 'short', 'long', 'ulong'], true)) {
            return Emitted::value("new $class({$value->code}, '{$value->type->integralName()}')", Type::mixed());
        }
        if ($own !== null) {
            return $formatArguments && !$elements
                ? Emitted::value("new $class({$value->code}, '$own')", Type::mixed())
                : $this->asString($value);
        }
        if ($elements && $value->type->kind !== 'string' && ($value->type->kind === 'array' || $value->type->kind === 'iterable' || $this->conversions->collectionName($value->type) !== null)) {
            $of = $type($this->elementTypeOf($value->type));
            if ($of !== null) {
                return new Emitted("$class::texts(" . ($value->items ?? $value->code) . ", '$of')", Type::iterable(Type::string()));
            }
        }

        return $value;
    }

    /**
     * LINQ's Min, Max, MinBy, MaxBy, Average and Sum, as .NET computes them: of a non-nullable value type they throw
     * for no elements (the runtime gives null), and a Sum of ints or longs is checked for overflow.
     *
     * @param array<int, Emitted> $values
     */
    private function linqAggregate(MemberSymbol $member, Emitted $call, ?Type $element, array $values): Emitted
    {
        $byKey = in_array($member->name, ['MinBy', 'MaxBy'], true);
        if ((!$byKey && !in_array($member->name, ['Min', 'Max', 'Average', 'Sum'], true)) || $member->owner->fqn !== Names::RUNTIME_NAMESPACE . '\\System\\Linq\\Enumerable') {
            return $call;
        }
        $last = end($values);
        $aggregated = !$byKey && $last !== false && $last->type->kind === 'closure' ? $last->type->closureReturn() : $element;
        if ($aggregated === null || $aggregated->isUnknown()) {
            return $call;
        }
        $enumerable = $this->runtime('System\\Linq\\Enumerable');
        if ($aggregated->isDecimal() && in_array($member->name, ['Sum', 'Average'], true)) {
            // (An empty sum is the number 0 to the runtime library.)
            $decimal = $this->classRef(Type::DECIMAL_CLASS);

            return $member->name === 'Sum'
                ? Emitted::value("$decimal::from({$call->code})", Type::decimal())
                : ($aggregated->nullable ? Emitted::value($call->code, Type::decimal()->withNullable()) : Emitted::value("$enumerable::required({$call->code})", Type::decimal()));
        }
        if ($member->name === 'Sum') {
            $integral = $aggregated->isInt() && in_array($aggregated->integralName(), ['int', 'long'], true) ? $aggregated->integralName() : null;

            return $integral === null ? $call : Emitted::value("$enumerable::checkedSum({$call->code}, '$integral')", Type::integral($integral));
        }
        // The average of floats is a float, of decimals a decimal, of everything else a double.
        $type = $member->name === 'Average' && $aggregated->kind !== 'float' ? Type::float() : $aggregated;
        if ($aggregated->nullable || !$this->isValueType($aggregated)) {
            return Emitted::value($call->code, $type->withNullable());
        }

        return Emitted::value("$enumerable::required({$call->code})", $type->withNullable(false));
    }

    private function arrayMethod(string $name): ?MemberSymbol
    {
        $array = $this->symbols->find(Type::ARRAY_CLASS);
        $method = $array !== null ? $this->findMethod($array, $name) : null;

        return $method !== null && !$method->isStatic && in_array($name, ['Clone', 'CopyTo', 'GetLength', 'GetLongLength', 'GetLowerBound', 'GetUpperBound', 'GetValue', 'SetValue', 'AsSpan', 'AsMemory'], true) ? $method : null;
    }

    /** A C# array that a method of the runtime library returns as a PHP array. */
    private function arrayResult(MemberSymbol $member, Emitted $result): Emitted
    {
        if (!$member->rawArray || !$result->type->isArray()) {
            return $result;
        }
        if (!$result->type->nullable) {
            return $this->newArray($result->code, $result->type->element());
        }
        $spec = $this->arraySpec($result->type->element());

        return Emitted::value($this->classRef(Type::ARRAY_CLASS) . "::of({$result->code}" . ($spec !== null ? ", $spec" : '') . ')', $result->type);
    }

    private static function isRuntimeLibrary(TypeSymbol $symbol): bool
    {
        return $symbol->external && str_starts_with($symbol->fqn, Names::RUNTIME_NAMESPACE . '\\');
    }

    /** A PHP class (or Laravel's, a Composer package's), not SharpPHP code or its runtime library. */
    private static function isPhpCode(TypeSymbol $symbol): bool
    {
        return $symbol->external && !self::isRuntimeLibrary($symbol);
    }

    private function isSystemType(Type $type): bool
    {
        return $type->isClass() && strcasecmp((string) $type->class, Names::RUNTIME_NAMESPACE . '\\System\\Type') === 0;
    }

    /** The PHP class name of a System.Type: Comment::class for typeof(Comment). */
    private function phpClassName(Emitted $type, Expr $expr): Emitted
    {
        if ($expr instanceof TypeOfExpr) {
            $resolved = $this->resolveType($expr->type);
            if ($resolved->isClass()) {
                return Emitted::value($this->classRef((string) $resolved->class) . '::class', Type::string());
            }
        }

        return Emitted::value($this->wrap($type, Prec::ATOM) . '->phpName()', Type::string()->withNullable($type->type->nullable));
    }
}
