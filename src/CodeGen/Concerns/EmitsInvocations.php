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
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\LiteralExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\PredefinedTypeExpr;
use SharpPhp\Syntax\ThisExpr;
use SharpPhp\Syntax\TypeRef;

/**
 * Invocation: calls of methods (static, instance, of the class itself and of System.Object), of delegates held in
 * variables and of what PHP answers through __call, with their checks and what the editor records about them.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsInvocations
{
    /** System.Object methods: without a receiver they mean this.X(), never a PHP function (gettype()). */
    private const OBJECT_METHODS = ['GetType', 'ToString', 'Equals', 'GetHashCode'];

    private const DYNAMIC_METHODS = [
        'ToString', 'Equals', 'CompareTo', 'GetHashCode', 'ToUpper', 'ToLower', 'Trim', 'TrimStart', 'TrimEnd',
        'Contains', 'StartsWith', 'EndsWith', 'IndexOf', 'LastIndexOf', 'Substring', 'Replace', 'Split',
        'PadLeft', 'PadRight', 'Insert', 'Remove', 'ToCharArray', 'Where', 'Select', 'Any', 'All', 'First',
        'FirstOrDefault', 'Last', 'LastOrDefault', 'Sum', 'Min', 'Max', 'Average', 'OrderBy',
        'OrderByDescending', 'ToList', 'ToArray', 'Reverse', 'Take', 'Skip', 'Distinct', 'Count', 'Aggregate',
        'ForEach',
    ];

    /** The methods of ICollection<T> and IList<T> (the others are LINQ's). */
    private const COLLECTION_METHODS = [
        'ICollection' => ['Add', 'Remove', 'Clear', 'Contains', 'CopyTo'],
        'IList' => ['Add', 'Remove', 'Clear', 'Contains', 'CopyTo', 'IndexOf', 'Insert', 'RemoveAt'],
    ];

    /** The methods of System.Collections' non-generic ICollection and IList (IList.Add gives an index). */
    private const NON_GENERIC_METHODS = [
        'ICollection' => ['CopyTo'],
        'IList' => ['Add', 'Remove', 'Clear', 'Contains', 'CopyTo', 'IndexOf', 'Insert', 'RemoveAt'],
        'IDictionary' => ['Add', 'Remove', 'Clear', 'Contains', 'CopyTo'],
    ];

    /** What LINQ has for a non-generic IEnumerable: the methods that make it an IEnumerable<T>. */
    private const NON_GENERIC_LINQ = ['Cast', 'OfType'];

    /**
     * A call, by what is called: a simple name (a method of the class, System.Object's static and instance methods
     * without a receiver, a PHP function, a delegate in a variable), Type.Method(...) and base.Method(...)
     * (callOnType()), value.Method(...) (callInstance()), and any other delegate value.
     */
    private function invocation(InvocationExpr $e): Emitted
    {
        $callee = $e->callee;

        // ReferenceEquals(a, b) and Equals(a, b): System.Object's static methods, which every class (also the
        // one of top-level statements) inherits, so C# finds them without "object.".
        if ($callee instanceof NameExpr && $callee->typeArgs === [] && $this->scope->lookup($callee->name) === null
            && ($callee->name === 'ReferenceEquals' || ($callee->name === 'Equals' && count($e->args) === 2))
            && ($this->class === null || $this->symbols->findMember($this->class, $callee->name) === null)) {
            $object = (new PredefinedTypeExpr('object'))->at($callee);
            $receiver = (new MemberAccessExpr($object, $callee->name, false, []))->at($callee);

            return $this->invocation((new InvocationExpr($receiver, $e->args))->at($e));
        }
        // MemberwiseClone(), this.MemberwiseClone(), base.MemberwiseClone(): System.Object's protected copy.
        $self = $callee instanceof NameExpr || ($callee instanceof MemberAccessExpr && ($callee->target instanceof ThisExpr || $callee->target instanceof \SharpPhp\Syntax\BaseExpr));
        if ($self && $callee->name === 'MemberwiseClone' && $e->args === [] && $this->class !== null
            && ($callee instanceof MemberAccessExpr || $this->scope->lookup($callee->name) === null) && $this->symbols->findMember($this->class, 'MemberwiseClone') === null) {
            if ($this->fn === null || $this->fn->isStatic) {
                throw $this->error('SP0120', "An object reference is required for the non-static field, method, or property 'object.MemberwiseClone()'", $callee);
            }

            return Emitted::value($this->runtime('Op') . '::memberwiseClone($this)', Type::mixed());
        }
        if ($callee instanceof NameExpr && in_array($callee->name, self::OBJECT_METHODS, true) && $this->class !== null
            && $this->scope->lookup($callee->name) === null && $this->symbols->findMember($this->class, $callee->name) === null) {
            $receiver = (new MemberAccessExpr((new ThisExpr())->at($callee), $callee->name, false, $callee->typeArgs))->at($callee);

            return $this->invocation((new InvocationExpr($receiver, $e->args))->at($e));
        }
        if ($callee instanceof NameExpr) {
            $result = $this->name($callee, 'invoke');

            return match ($result->kind) {
                'method' => $this->callMember($result->code, $result->member ?? throw new \LogicException('A method group has a member'), $e, null, $callee->typeArgs, null, $callee),
                'function' => Emitted::value($result->code . '(' . $this->arguments($e->args, $this->symbols->functionParams($callee->name), runtime: true, phpCode: true)[0] . ')', $result->type),
                'value' => $this->callClosure($result, $e->args, $callee),
                default => throw $this->error('SP1955', "Non-invocable member '{$callee->name}' cannot be used like a method", $callee),
            };
        }
        if ($callee instanceof MemberAccessExpr) {
            return $this->memberInvocation($this->asRuntimeOverload($e, $callee));
        }

        return $this->callClosure($this->expr($callee), $e->args, $callee);
    }

    /**
     * A call that the runtime library declares another way than .NET: Math.Round(price, 2) and Math.Abs(d) of a
     * decimal are decimal's own, and Enum.TryParse<E>(text, ignoreCase, out e) takes the result second.
     */
    private function asRuntimeOverload(InvocationExpr $e, MemberAccessExpr $callee): InvocationExpr
    {
        // Math.Round(price, 2), Math.Max(1, d) of a decimal: the overload of decimals, which is decimal's own.
        if ($e->args !== [] && in_array($callee->name, ['Abs', 'Round', 'Floor', 'Ceiling', 'Truncate', 'Max', 'Min', 'Sign', 'Clamp'], true)
            && $callee->target instanceof NameExpr && $callee->target->name === 'Math' && $this->scope->lookup('Math') === null
            && $this->mathOverload($callee->name, $e)?->params[0]->type->isDecimal() === true) {
            $decimal = (new PredefinedTypeExpr('decimal'))->at($callee->target);
            $callee = (new MemberAccessExpr($decimal, $callee->name, false, []))->at($callee);
            $e = (new InvocationExpr($callee, $e->args))->at($e);
        }
        // Enum.TryParse<E>(text, ignoreCase, out e): the PHP method takes the result second.
        if ($callee->name === 'TryParse' && count($e->args) === 3 && $e->args[2]->modifier === 'out' && $e->args[1]->modifier === null
            && $this->trial(fn(): Emitted => $this->target($callee->target))->symbol?->fqn === Names::RUNTIME_NAMESPACE . '\\System\\Enum_') {
            $e = (new InvocationExpr($callee, [$e->args[0], $e->args[2], $e->args[1]]))->at($e);
        }

        return $e;
    }

    /** The overload of System.Math's method that a call means, null when none fits. */
    private function mathOverload(string $name, InvocationExpr $e): ?MemberSymbol
    {
        $math = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\Math');
        $member = $math?->members[$name] ?? null;
        if ($math === null || $member === null) {
            return null;
        }
        try {
            return $this->trial(fn(): MemberSymbol => $this->overload($member, $e->args, $math, [], [], $e));
        } catch (CompileError) {
            return null;
        }
    }

    /**
     * target.Method(...): with a culture (callWithCulture()), a static abstract member of a type parameter, a method
     * of a type or of base (callOnType()), or of a value (callInstance()), whose struct receiver is a copy when it is
     * not a variable, and whose array of structs that ToArray() and FindAll() make holds copies.
     */
    private function memberInvocation(InvocationExpr $e): Emitted
    {
        $callee = $e->callee;
        if (!$callee instanceof MemberAccessExpr) {
            throw new \LogicException('A member invocation calls a member');
        }
        $localized = $this->callWithCulture($e, $callee);
        if ($localized !== null) {
            return $localized;
        }
        $static = $this->typeParamStatic($callee);
        if ($static !== null && $static->kind === 'method') {
            return $this->callMember($static->code, $static->member ?? throw new \LogicException('A method group has a member'), $e, null, $callee->typeArgs, null, $callee);
        }
        $target = $this->colorColorType($callee->target, $callee->name) ?? $this->target($callee->target);
        $this->recordReceiver($callee, $target);

        if ($target->kind === 'namespace') {
            throw $this->namespaceError($target->namespace . '.' . $callee->name, $callee);
        }
        if ($target->kind === 'type' || $target->kind === 'base') {
            return $this->callOnType($target, $callee, $e);
        }
        if ($target->kind !== 'value') {
            $target = $this->valueOf($target, $callee->target);
        }

        // points[0].Move() of a list: a method called on what an indexer, property or method returns changes a copy.
        if (!$callee->nullConditional && $this->isMutableStruct($target->type) && !$target->type->nullable && !$this->isStructVariable($callee->target, $target)) {
            $target = $this->copied($target);
        }

        $result = $this->callInstance($target, $callee, $e);
        // list.ToArray(): the elements of the new array are copies of the structs in the list.
        if (in_array($callee->name, ['ToArray', 'FindAll'], true) && $result->type->kind === 'array' && $this->isMutableStruct($result->type->element())) {
            return $this->newArray($this->runtime('Op') . '::copyElements(' . $this->itemsOf($result) . ')', $result->type->element());
        }

        return $result;
    }

    /**
     * Type.Method(...): a static method (SP0120 for an instance one, SP0117 when there is none, SP1955 for another
     * member), a static extension member (C# 14), or for a PHP class with __callStatic any name (Laravel's facades
     * and models: Route::get, User::where); base.Method(...): the base class's method, through parent::.
     */
    private function callOnType(Emitted $target, MemberAccessExpr $callee, InvocationExpr $e): Emitted
    {
        if ($target->kind === 'base') {
            $member = $target->symbol !== null ? $this->findMethod($target->symbol, $callee->name) : null;
            if ($member === null) {
                throw $this->error('SP0117', "'{$target->type->display()}' does not contain a definition for '{$callee->name}'", $callee);
            }
            $this->requireAccessible($member, $callee);

            return $this->callMember('parent::', $member, $e, null, $callee->typeArgs, null, $callee);
        }
        $symbol = $target->symbol ?? throw new \LogicException('A type result has a symbol');
        $member = $this->findMethod($symbol, $callee->name);
        // PHP classes with __callStatic (Laravel's facades and models: Route::get, User::where)
        // answer static calls to any name, and so do SharpPHP classes derived from them
        // (a model written in SharpPHP: Post.create(...), Post.where(...)).
        $magic = $this->answersAnyName($symbol, '__callStatic');
        if ($member === null && $magic) {
            $code = $this->untypedPhpArguments($e->args);

            return Emitted::value("{$target->code}::{$callee->name}($code)", Type::mixed());
        }
        $extension = $member === null ? $this->staticExtension($target->type, $callee->name, false, $callee) : null;
        if ($extension !== null) {
            return $this->callMember($this->classRef($extension->owner->fqn) . '::', $extension, $e, null, $callee->typeArgs, null, $callee);
        }
        if ($member === null) {
            $other = $this->symbols->findMember($symbol, $callee->name);
            throw $other !== null
                ? $this->error('SP1955', "Non-invocable member '{$symbol->displayName()}.{$callee->name}' cannot be used like a method", $callee)
                : $this->error('SP0117', "'{$symbol->displayName()}' does not contain a definition for '{$callee->name}'", $callee);
        }
        $member = $this->anyOverload($member, static: true);
        if (!$member->isStatic && !$magic) {
            throw $this->error('SP0120', "An object reference is required for the non-static field, method, or property '{$symbol->displayName()}.{$callee->name}'", $callee);
        }
        $this->requireAccessible($member, $callee);

        return $this->callMember($target->code . '::', $member, $e, $target->type, $callee->typeArgs, null, $callee);
    }

    /**
     * The call of a method, the overload chosen among those of $member: $prefix is what comes before its name
     * ("$this->", "self::", "parent::", "Type::", "$x->"). The arguments are converted to the parameters, type
     * arguments inferred and checked against the constraints, the runtime library gets the type arguments that
     * it needs, and the result is typed as .NET types it (callResult()).
     *
     * @param InvocationExpr $call the call: its arguments, and its position (the "(")
     * @param list<TypeRef> $typeArgs
     */
    private function callMember(string $prefix, MemberSymbol $member, InvocationExpr $call, ?Type $receiver, array $typeArgs, ?Type $elementHint, Node $at): Emitted
    {
        $args = $call->args;
        $in = $receiver !== null ? $this->symbolForType($receiver) : $this->class;
        if ($prefix === 'parent::' && $in?->baseClass !== null) {
            $in = $this->symbols->find($in->baseClass);
        }
        [$member, $prefix] = $this->chosenOverload($prefix, $member, $call, $receiver, $in, $typeArgs, $at);
        $subst = $receiver !== null ? $this->symbols->typeArguments($member->owner, $receiver) : [];
        $this->model?->reference($this->file, $at, $member->name, 'method', $member->type, $member);
        $runtime = $member->owner->external;
        $this->recordCall($call->line, $call->column, $args, $member->owner->shortName() . '.' . $member->name, $member->params, $member->type, $subst, $member, $this->overloadsOf($member, $in));
        // The note about missing .NET overloads is for the SharpPHP runtime library, not for other PHP code.
        $this->checkArguments($args, $member->params, $member->name, $member->displayName(), $at, runtime: self::isRuntimeLibrary($member->owner));
        foreach ($member->typeParams as $i => $param) {
            if (isset($typeArgs[$i])) {
                $subst[$param] = $this->resolveType($typeArgs[$i]);
            }
        }

        $this->callerLine = $call->line;
        [$code, $values] = $this->inferring($member, $at, fn(): array => $this->arguments($args, $member->params, $subst, $elementHint, $runtime, phpCode: self::isPhpCode($member->owner), infer: array_values(array_diff($member->typeParams, array_keys($subst)))));
        $code = $this->argumentsByType($member, $code, $values, count($args));

        foreach ($member->params as $i => $param) {
            if (isset($values[$i])) {
                $this->inferTypeArguments($param->type, $values[$i]->type, $member->typeParams, $subst);
            }
        }
        $this->requireConstraints($member->constraints, $subst, $member->name . '<' . implode(', ', $member->typeParams) . '>(' . ParameterSymbol::describeTypes($member->params) . ')', $at);
        $code .= $this->typeDefault($member, $subst, $code) . $this->typeSpecs($member, $subst, $code);
        $code = $this->withReifiedArguments($code, $member, $subst, $runtime);
        // Enum.Parse<Color>("7"), Enum.ToObject(typeof(Color), 7): a number that no member of the enum has.
        if ($runtime && $member->owner->fqn === Names::RUNTIME_NAMESPACE . '\\System\\Enum_' && in_array($member->name, ['Parse', 'TryParse', 'ToObject'], true)) {
            $first = $args[0]->value ?? null;
            foreach ([...array_values($subst), ...($first instanceof \SharpPhp\Syntax\TypeOfExpr ? [$this->resolveType($first->type)] : [])] as $enum) {
                $symbol = $enum->isClass() ? $this->symbolForType($enum->withNullable(false)) : null;
                if ($symbol !== null && $this->canHoldNumbers($symbol)) {
                    $symbol->holdsNumbers = true;
                }
            }
        }
        // JsonSerializer.Deserialize<Order>(json): a number in the JSON of an enum that no member of it has.
        if ($runtime && $member->owner->fqn === Names::RUNTIME_NAMESPACE . '\\System\\Text\\Json\\JsonSerializer' && $member->name === 'Deserialize') {
            foreach ($subst as $type) {
                $this->holdNumbersIn($type);
            }
        }

        $special = $this->typedRuntimeCall($member, $code, $values);
        if ($special !== null) {
            return $special;
        }

        return $this->callResult($prefix . $member->emittedName() . '(' . $code . ')', $member, $subst, $values, $elementHint);
    }

    /**
     * The overload of $member that the call's arguments choose, which must be accessible and, called through an
     * instance or a type, static or not as that (CS0176, CS0120); a static one changes "$this->" to "self::" and an
     * instance one "self::" to "$this->". When no overload fits, the editor still gets the signatures before the
     * error.
     *
     * @param list<TypeRef> $typeArgs
     * @return array{0: MemberSymbol, 1: string} the overload and the prefix of its call
     */
    private function chosenOverload(string $prefix, MemberSymbol $member, InvocationExpr $call, ?Type $receiver, ?TypeSymbol $in, array $typeArgs, Node $at): array
    {
        $args = $call->args;
        $subst = $receiver !== null ? $this->symbols->typeArguments($member->owner, $receiver) : [];
        try {
            $chosen = $this->overload($member, $args, $in, $typeArgs, $subst, $at);
        } catch (CompileError $error) {
            // Arguments being typed: the editor still shows the signatures.
            $overloads = $this->overloadsOf($member, $in);
            $likely = array_values(array_filter($overloads, static fn(MemberSymbol $m): bool => count($m->params) >= count($args)))[0] ?? $member;
            $this->recordCall($call->line, $call->column, $args, $member->owner->shortName() . '.' . $member->name, $likely->params, $likely->type, $subst, $likely, $overloads);
            throw $error;
        }
        if ($chosen === $member) {
            return [$member, $prefix];
        }
        $this->requireAccessible($chosen, $at);
        if ($chosen->isStatic !== $member->isStatic && !in_array($prefix, ['self::', '$this->', 'parent::'], true)) {
            throw $chosen->isStatic
                ? $this->startError('SP0176', "Member '{$chosen->displayName()}' cannot be accessed with an instance reference; qualify it with a type name instead", $at)
                : $this->error('SP0120', "An object reference is required for the non-static field, method, or property '{$chosen->displayName()}'", $at);
        }
        if ($prefix === 'self::' && !$chosen->isStatic) {
            $this->requireInstance($chosen, $at);
            $prefix = '$this->';
        } elseif ($prefix === '$this->' && $chosen->isStatic) {
            $prefix = 'self::';
        }

        return [$chosen, $prefix];
    }

    /**
     * The arguments of runtime methods whose .NET overload depends on their types: Array.Resize(ref numbers, 10)
     * fills an int[] with 0 (C#'s default(int)); Console.Write(chars) writes the chars, another array its type's
     * name, and a double or a float as its type writes it (see asString()).
     *
     * @param array<int, Emitted> $values
     */
    private function argumentsByType(MemberSymbol $member, string $code, array $values, int $count): string
    {
        // Array.Resize(ref numbers, 10): the new elements of an int[] are 0, as C#'s default(int).
        if ($member->name === 'Resize' && strcasecmp($member->owner->fqn, Names::RUNTIME_NAMESPACE . '\\System\\Array_') === 0
            && isset($values[0]) && $values[0]->type->kind === 'array' && $count === 2) {
            $element = $values[0]->type->element();
            if (!$element->nullable && $this->isValueType($element)) {
                $code .= ', fill: ' . $this->defaultValue($element)->code;
            }
        }
        // Console.Write and a TextWriter's Write: the same overloads.
        $writes = in_array($member->name, ['Write', 'WriteLine'], true) && (strcasecmp($member->owner->fqn, Names::RUNTIME_NAMESPACE . '\\System\\Console') === 0
            || is_a($member->owner->fqn, \SharpPhp\Runtime\System\IO\TextWriter::class, true));
        // Console.Write(chars) writes the chars (C#'s char[] overload); another array, its type's name.
        if (count($values) === 1 && $writes && isset($values[0]) && $values[0]->type->isArray()) {
            $code = $values[0]->type->element()->isChar()
                ? "\\implode('', " . $this->itemsOf($values[0]) . ' ?? [])'
                : $this->runtime('Op') . "::arrayName({$values[0]->code}, " . PhpLiteral::string($this->netTypeName($values[0]->type)) . ')';
        }
        // Console.Write(chars, index, count): those chars (C#'s char[] overload), not a format.
        if (count($values) === 3 && $writes && isset($values[0], $values[1], $values[2])
            && $values[0]->type->isArray() && $values[0]->type->element()->isChar()) {
            $code = $this->runtime('System\\Console') . "::charRange({$values[0]->code}, {$values[1]->code}, {$values[2]->code})";
        }
        // Console.WriteLine(x) of a double or a float: written as its type writes it (see asString()).
        if (count($values) === 1 && in_array($member->name, ['Write', 'WriteLine'], true) && isset($values[0])
            && strcasecmp($member->owner->fqn, Names::RUNTIME_NAMESPACE . '\\System\\Console') === 0
            && $values[0]->type->kind === 'float' && $values[0]->type->floatingName() !== 'decimal') {
            $code = $this->asString($values[0])->code;
        }

        return $code;
    }

    /**
     * The arguments of a call with the type arguments of the method's reified type parameters, as generic arguments
     * are erased in PHP: what a type parameter of a project method stands for, the JSON spec of JsonSerializer's
     * Deserialize<T>, and the class of a runtime method's type argument.
     *
     * @param array<string, Type> $subst
     */
    private function withReifiedArguments(string $code, MemberSymbol $member, array $subst, bool $runtime): string
    {
        // Generic arguments are erased in PHP; a runtime method that needs one gets its class.
        foreach ($member->reified as $typeParam => $paramName) {
            $argument = $subst[$typeParam] ?? null;
            if ($argument === null && !$runtime && $member->owner === $this->class && in_array($typeParam, $member->owner->typeParams, true) && !in_array($typeParam, $member->typeParams, true)) {
                $argument = Type::typeParam($typeParam); // Make() in C<T>: the same T
            }
            if (!$runtime) {
                $spec = $argument !== null ? $this->typeArgument($argument) : null;
                if ($spec !== null) {
                    $code .= ($code !== '' ? ', ' : '') . "$paramName: $spec";
                }
                continue;
            }
            if ($argument !== null && $member->name === 'Deserialize') {
                $code .= ($code !== '' ? ', ' : '') . "$paramName: " . $this->jsonSpecCode($argument);
                continue;
            }
            $spec = $argument !== null && ($argument->kind === 'class' || $argument->kind === 'typeparam') ? $this->typeArgument($argument) : null;
            if ($spec !== null) {
                $code .= ($code !== '' ? ', ' : '') . "$paramName: $spec";
            }
        }

        return $code;
    }

    /**
     * The result of a call as .NET gives it: a C# array of a runtime method's PHP array, out variables set to their
     * defaults, LINQ's aggregates as .NET computes them, default(T) of a value type T where the runtime library
     * returns null (list.Find(...)), and a PHP array that a method Laravel calls returns as the Dictionary it declares.
     *
     * @param string $call the code of the call
     * @param array<string, Type> $subst
     * @param array<int, Emitted> $values
     */
    private function callResult(string $call, MemberSymbol $member, array $subst, array $values, ?Type $elementHint): Emitted
    {
        // (The out variables of this call, not of calls that typing its result emits.)
        $outDefaults = $this->lastOutDefaults;
        $this->lastCalled = $member;
        $result = $this->arrayResult($member, Emitted::value($call, $this->resultType($member, $subst, $values, $elementHint)));
        $this->lastOutDefaults = $outDefaults;
        $result = $this->linqAggregate($member, $this->withOutDefaults($result), $elementHint, $values);
        // list.Find(...) and dict.GetValueOrDefault(key) return T (declared T|null for PHP): for a value
        // type T its default, not null.
        if (self::isDefaultable($member) && !in_array($member->name, ['MinBy', 'MaxBy'], true) && isset($subst[(string) $member->type->param])) {
            $element = $subst[(string) $member->type->param];
            if (!$element->nullable && $this->isValueType($element)) {
                $result = Emitted::value($this->wrap($result, Prec::COALESCE + 1) . ' ?? ' . $this->defaultValue($element)->code, $element, Prec::COALESCE);
            }
        }
        $result = $this->erasedDefault($member, $result);
        if ($member->phpArrayOf !== null) {
            // rules() returns a PHP array, for Laravel; SharpPHP code gets the Dictionary it declares.
            $result = $this->convertedAtPhpBoundary(Emitted::value($result->code, Type::phpArray()), $result->type);
        }

        if ($member->returnsRef) {
            return new Emitted($result->code, $result->type, $result->prec, member: $member);
        }

        return $this->notNullResult($this->valueTypeDefault($member->name, $result, $elementHint), $member, self::isRuntimeLibrary($member->owner));
    }

    /**
     * target.Method(...): $call is the whole call, $callee its "target.Method" part. By the receiver's type: GetType()
     * of any value, the methods of strings, arrays and sequences (callOnSequence()), of numbers, bools and chars
     * (callOnPrimitive()), of delegates (callOnDelegate()), of the project's and the runtime's classes (callOnClass()),
     * and on a value of unknown type an extension method, Dyn::call() for common names, or PHP's call.
     */
    private function callInstance(Emitted $target, MemberAccessExpr $callee, InvocationExpr $call): Emitted
    {
        $args = $call->args;
        $name = $callee->name;
        $nc = $callee->nullConditional;
        $t = $target->type;

        if (!$nc && ($orDefault = $this->nullableGetValueOrDefault($target, $callee, $args)) !== null) {
            return $orDefault;
        }
        // object.GetType(), for every value (numbers and strings too).
        if ($name === 'GetType' && $args === [] && $t->kind !== 'closure') {
            return $this->callGetType($target, $nc);
        }

        // text.Split(',', ';'): C#'s params char[] overload (a char second argument is neither a count nor options).
        if ($t->isString() && $name === 'Split' && count($args) > 1 && $args[1]->name === null && $args[1]->modifier === null && $this->expr($args[1]->value)->type->isChar()) {
            $separators = (new \SharpPhp\Syntax\ArrayCreationExpr((new TypeRef('char', [], false))->at($callee), [], array_map(static fn(Argument $a): Expr => $a->value, $args)))->at($callee);
            $args = [(new Argument(null, null, $separators))->at($callee)];
            $call = (new InvocationExpr($callee, $args))->at($call);
        }
        $sequence = $this->callOnSequence($target, $callee, $call);
        if ($sequence !== null) {
            return $sequence;
        }
        if ($t->isNumeric() || $t->isBool() || $t->isChar()) {
            return $this->callOnPrimitive($target, $callee, $call);
        }
        if ($t->kind === 'closure') {
            return $this->callOnDelegate($target, $callee, $call);
        }
        if ($this->isUnconstrainedParam($t) && in_array($name, ['ToString', 'Equals', 'GetHashCode', 'ReferenceEquals'], true)) {
            $this->requireObjectMethod($target, $callee, $args);
        }
        if ($t->kind === 'typeparam' && in_array($name, self::DYNAMIC_METHODS, true) && (!$this->isUnconstrainedParam($t) || in_array($name, self::OBJECT_METHODS, true))) {
            return $this->callDynamically($target, $callee, $args);
        }

        // LINQ of async sequences: ReadAsync().Where(...).ToListAsync().
        $async = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\Linq\\AsyncEnumerable');
        if ($async !== null && $t->isClass() && $this->symbols->isSubtypeOf((string) $t->class, Type::ASYNC_SEQUENCE_CLASS) && $this->findMethod($async, $name) !== null
            && ($this->symbolForType($t) === null || $this->findMethod($this->symbolForType($t), $name) === null)) {
            return $this->callHelper('System\\Linq\\AsyncEnumerable', $target, $callee, $call, $t->display());
        }
        $symbol = $this->symbolForType($t);
        if ($symbol !== null) {
            return $this->callOnClass($target, $callee, $call, $symbol);
        }

        $extension = $this->callExtension($target, $callee, $call);
        if ($extension !== null) {
            return $extension;
        }
        // object's methods are ToString(), Equals(x), GetHashCode() and GetType() (above); dynamic binds any name.
        if ($this->hasObjectMembersOnly($t)) {
            $this->requireObjectMethod($target, $callee, $args);
        }
        if (in_array($name, self::DYNAMIC_METHODS, true)) {
            return $this->callDynamically($target, $callee, $args);
        }
        // A method of a value of unknown type (dynamic, object): PHP code, as far as the compiler knows.
        $code = $this->untypedPhpArguments($args);

        return Emitted::value($this->wrap($target, Prec::ATOM) . ($nc ? '?->' : '->') . "$name($code)", Type::mixed());
    }

    /**
     * A call on an object (or a T without constraints): ToString(), Equals(x) and GetHashCode() (GetType() is any
     * value's), else SP1061 (SP1929 for an extension method of another type), SP0176 for the static Equals(a, b) and
     * ReferenceEquals(a, b), SP1501 for other numbers of arguments.
     *
     * @param list<Argument> $args
     */
    private function requireObjectMethod(Emitted $target, MemberAccessExpr $callee, array $args): void
    {
        $name = $callee->name;
        $what = $target->type->withNullable(false)->display();
        if (($name === 'Equals' && count($args) === 2) || $name === 'ReferenceEquals') {
            throw $this->startError('SP0176', "Member 'object.$name(object?, object?)' cannot be accessed with an instance reference; qualify it with a type name instead", $callee);
        }
        $arity = ['ToString' => 0, 'Equals' => 1, 'GetHashCode' => 0][$name] ?? null;
        if ($arity === null) {
            throw $this->rejectingExtension($target, $callee, $what)
                ?? $this->noDefinition($what, $name, $callee);
        }
        if (count($args) !== $arity) {
            throw $this->error('SP1501', "No overload for method '$name' takes " . count($args) . ' arguments', $callee);
        }
    }

    /** value.GetType() of any value: of a value type known here (5L is an Int64), else what the value is at run time. */
    private function callGetType(Emitted $target, bool $nullConditional): Emitted
    {
        $t = $target->type;
        $typeClass = $this->runtime('System\\Type');
        // A value type is sealed, so its static type is its type at run time (5L is an Int64), and an
        // array's element type is known only here.
        $static = !$t->nullable && (($t->isInt() && $t->integralName() !== Type::UNSIZED) || $t->isChar() || $t->isBool() || $t->kind === 'float' || ($t->kind === 'array' && !$t->isPhpArray()));
        if ($static) {
            return Emitted::value("$typeClass::named(" . PhpLiteral::string($this->netTypeName($t)) . ')', Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Type'));
        }

        return $this->nullSafe($target, $nullConditional, static fn(string $c): string => "$typeClass::fromValue($c)", Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Type'));
    }

    /**
     * A method of a string, an array or a sequence: LINQ's (also with an index from the end), a string's own
     * (String_), the methods of ICollection<T> and IList<T>, System.Array's, and an enumerator. Null for a receiver of
     * another type.
     */
    private function callOnSequence(Emitted $target, MemberAccessExpr $callee, InvocationExpr $call): ?Emitted
    {
        $args = $call->args;
        $name = $callee->name;
        $nc = $callee->nullConditional;
        $t = $target->type;

        $indexed = $this->indexedLinq($target, $callee, $args);
        if ($indexed !== null) {
            return $indexed;
        }
        if ($name === 'GetEnumerator' && $args === [] && ($t->isString() || $t->kind === 'array' || $t->kind === 'iterable')) {
            // An array's (System.Array's) and a non-generic IEnumerable's enumerator is the non-generic IEnumerator.
            $enumerator = $t->kind === 'array' || $t->isNonGeneric() ? Type::class(Type::NONGENERIC_ENUMERATOR_CLASS) : Type::class(Type::ENUMERATOR_CLASS, [$this->elementTypeOf($t)]);

            // An IDictionary's is an IDictionaryEnumerator of DictionaryEntry values.
            if ($t->isNonGeneric() && $t->collectionInterface() === 'IDictionary') {
                $helper = $this->runtime('System\\Collections\\DictionaryMethods');

                return $this->nullSafe($target, $nc, static fn(string $c): string => "$helper::getEnumerator($c)", Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Collections\\IDictionaryEnumerator'));
            }

            return $this->nullSafe($target, $nc, fn(string $c): string => $this->runtime('Enumerator') . "::of($c)", $enumerator);
        }
        if ($t->isString()) {
            $linq = $this->stringAsSequence($target, $callee, $call);
            if ($linq !== null) {
                return $linq;
            }

            return $this->callHelper('System\\String_', $target, $callee, $call, 'string');
        }
        // System.Object's members, which a sequence interface has too.
        if ($t->kind === 'iterable' && in_array($name, self::OBJECT_METHODS, true)) {
            $method = $this->objectMethod(Emitted::value($target->code, Type::mixed()), $name, $args);
            if ($method !== null) {
                return $method;
            }
        }
        if ($t->isNonGeneric() && in_array($name, self::NON_GENERIC_METHODS[$t->collectionInterface()] ?? [], true)) {
            return $this->callHelper($t->collectionInterface() === 'IDictionary' ? 'System\\Collections\\DictionaryMethods' : 'System\\Collections\\ListMethods', $target, $callee, $call, $t->display());
        }
        if ($t->isNonGeneric() && !in_array($name, self::NON_GENERIC_LINQ, true)) {
            return $this->callExtension($target, $callee, $call) ?? throw $this->noSuchMethod($target, $callee, $t->display());
        }
        if ($t->kind === 'iterable' && in_array($name, self::COLLECTION_METHODS[$t->collectionInterface()] ?? [], true)) {
            return $this->callHelper('System\\Collections\\Generic\\CollectionMethods', $target, $callee, $call, $t->display());
        }
        // Members of System.Array: numbers.CopyTo(other, 0), numbers.GetLength(0).
        $arrayMethod = $t->isArray() ? $this->arrayMethod($name) : null;
        if ($arrayMethod !== null) {
            return $this->nullSafe(
                $target,
                $nc,
                fn(string $c): string => $this->callMember(($c === $target->code ? $this->wrap($target, Prec::ATOM) : $c) . '->', $arrayMethod, $call, Type::class(Type::ARRAY_CLASS, [$t->element()]), [], null, $callee)->code,
                $arrayMethod->type->substitute(['T' => $t->element()]),
            );
        }
        if ($t->isArray() && in_array($name, self::OBJECT_METHODS, true)) {
            $method = $this->objectMethod(Emitted::value($target->code, Type::mixed()), $name, $args);
            if ($method !== null) {
                return $method;
            }
        }
        if ($t->isPhpArray() && $name === 'Clone' && $args === []) {
            return new Emitted($target->code, Type::mixed(), $target->prec);
        }
        if ($t->isPhpArray() && in_array($name, ['GetLength', 'GetLowerBound', 'GetUpperBound'], true) && count($args) === 1) {
            $this->convert($args[0]->value, Type::int());
            $length = "\\count({$target->code})";

            return match ($name) {
                'GetLength' => Emitted::value($length, Type::int()),
                'GetLowerBound' => Emitted::value('0', Type::int()),
                default => Emitted::value("$length - 1", Type::int(), Prec::ADD),
            };
        }
        if ($t->kind === 'array' || $t->kind === 'iterable') {
            // C# 14: an array's Contains, and its SequenceEqual of another array, are MemoryExtensions' methods over
            // spans, for which a null array is empty (Enumerable's throw ArgumentNullException).
            $span = $t->kind === 'array' && !$t->isPhpArray() ? $this->spanMethod($callee->name, $call) : null;
            $enumerable = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\Linq\\Enumerable');
            $member = $span !== null && $enumerable !== null ? $this->symbols->findHelper($enumerable, $span) : null;
            if ($member !== null) {
                return $this->callWithReceiver($this->runtime('System\\Linq\\Enumerable'), $member, $target, $callee, $call, $t->display(), runtime: true);
            }

            return $this->callHelper('System\\Linq\\Enumerable', $target, $callee, $call, $t->display());
        }

        return null;
    }

    /**
     * A method of a number, a bool or a char: ToString() as its type writes it (with a format, Op::format()), the
     * instance methods that its type's runtime class declares, an extension method, or System.Object's Equals,
     * CompareTo and GetHashCode through Dyn::call().
     */
    private function callOnPrimitive(Emitted $target, MemberAccessExpr $callee, InvocationExpr $call): Emitted
    {
        $args = $call->args;
        $name = $callee->name;
        $t = $target->type;
        $op = $this->runtime('Op');
        if ($name === 'ToString') {
            return $this->primitiveToString($target, $args, $op);
        }
        // value.GetTypeCode(), value.TryFormat(...): C#'s instance methods of a number, a bool or a char are
        // internal static methods of its type's runtime class (Int32) tagged "@sharp-receiver", which take the
        // value first.
        $own = ($t->nullable && !$callee->nullConditional) || $name === lcfirst($name) ? null : $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\' . str_replace('.', '\\', $this->netTypeName($t->withNullable(false))));
        $method = $own !== null ? $this->findMethod($own, lcfirst($name)) ?? $this->symbols->findHelper($own, lcfirst($name)) : null;
        if ($own !== null && $method !== null && $method->isStatic && str_contains((string) $method->doc, '@sharp-receiver')) {
            return $this->callWithReceiver($this->classRef($own->fqn), $method, $target, $callee, $call, $t->withNullable(false)->display(), runtime: true);
        }
        $extension = $this->callExtension($target, $callee, $call);
        if ($extension !== null) {
            return $extension;
        }
        // Nullable<T>'s Equals and GetHashCode: of no value, whether the other is null, and 0. It has no CompareTo.
        if ($t->nullable && !$callee->nullConditional) {
            if ($name === 'CompareTo') {
                throw $this->noSuchMethod($target, $callee, $t->display());
            }
            $method = $this->objectMethod(Emitted::value($target->code, Type::mixed()), $name, $args);
            if ($method !== null) {
                return $method;
            }
        }
        // Dyn::call() answers System.Object's methods of a number, a bool or a char; C# knows no other.
        if (!in_array($name, ['Equals', 'CompareTo', 'GetHashCode'], true)) {
            throw $this->noSuchMethod($target, $callee, $this->receiverType($target, $callee)->display());
        }
        [$code] = $this->arguments($args, []);
        $dyn = $this->runtime('Dyn');

        return Emitted::value("$dyn::call({$target->code}, '$name'" . ($code !== '' ? ", $code" : '') . ')', Type::mixed());
    }

    /**
     * number.ToString() and ToString(format) of a number, a bool or a char: as its type writes it (a float in single
     * precision, a decimal exactly), and X and B formats of the bits of its type.
     *
     * @param list<Argument> $args
     * @param string $op the runtime's Op class, as imported
     */
    private function primitiveToString(Emitted $target, array $args, string $op): Emitted
    {
        $t = $target->type;
        [$code] = $this->arguments($args, []);

        if ($code !== '') {
            $helper = $t->kind !== 'float' ? 'format' : match ($t->floatingName()) {
                'decimal' => 'formatDecimal',
                'float' => 'formatSingle',
                default => 'format',
            };
            // X and B write the bits of an sbyte, a short, a long or a ulong ((sbyte)-1 is FF).
            if ($t->isInt() && in_array($t->integralName(), ['sbyte', 'short', 'long', 'ulong'], true)) {
                return Emitted::value("$op::formatInteger({$target->code}, '{$t->integralName()}', $code)", Type::string());
            }

            return Emitted::value("$op::$helper({$target->code}, $code)", Type::string());
        }
        $text = $this->asString(new Emitted($target->code, $t->withNullable(false), $target->prec));

        return $text->type->isString() ? $text : Emitted::value("$op::str({$target->code})", Type::string());
    }

    /**
     * A method of a delegate: Invoke(), GetInvocationList(), DynamicInvoke() with the arguments as an object[],
     * Clone(), or an extension method.
     */
    private function callOnDelegate(Emitted $target, MemberAccessExpr $callee, InvocationExpr $call): Emitted
    {
        $args = $call->args;
        $name = $callee->name;
        if ($name === 'Invoke') {
            return $this->callClosure($target, $args, $callee);
        }
        if ($name === 'GetInvocationList' && $args === []) {
            $delegate = $this->runtime('System\\Delegate');

            return $this->newArray("$delegate::getInvocationList({$target->code})", $target->type->withNullable(false));
        }
        // handler.DynamicInvoke(1, "a"): the arguments as an object[], checked at run time; handler.Clone().
        if ($name === 'DynamicInvoke') {
            $delegate = $this->runtime('System\\Delegate');
            $values = array_map(fn(Argument $a): Emitted => $this->expr($a->value), $args);
            // params object[]: one object[] argument is the array itself, as in C#.
            $list = count($values) === 1 && $values[0]->type->kind === 'array'
                ? $values[0]->code
                : '[' . implode(', ', array_map(static fn(Emitted $v): string => $v->code, $values)) . ']';

            return Emitted::value("$delegate::dynamicInvoke({$target->code}, $list)", Type::mixed());
        }
        if ($name === 'Clone' && $args === []) {
            return Emitted::value($target->code, Type::mixed());
        }

        return $this->callExtension($target, $callee, $call)
            ?? throw $this->noSuchMethod($target, $callee, 'delegate');
    }

    /**
     * Dyn::call(): a method that the runtime answers by the value it is called on (a type parameter's, or a common
     * name on a value of unknown type).
     *
     * @param list<Argument> $args
     */
    private function callDynamically(Emitted $target, MemberAccessExpr $callee, array $args): Emitted
    {
        $name = $callee->name;
        [$code] = $this->arguments($args, []);
        $dyn = $this->runtime('Dyn');

        return $this->nullSafe($target, $callee->nullConditional, static fn(string $c): string => "$dyn::call($c, '$name'" . ($code !== '' ? ", $code" : '') . ')', Type::mixed());
    }

    /**
     * A method of a value of a class, a struct or an enum of the project, the runtime library or PHP code: an enum's
     * own methods (callOnEnum()), the class's method with C#'s checks (CS1061, CS0176, accessibility), a delegate in a
     * field or property, System.Object's methods, an extension method, the enumerator and LINQ of a collection, and
     * what a PHP class answers through __call. SP1061 for a method that the runtime library does not have.
     */
    private function callOnClass(Emitted $target, MemberAccessExpr $callee, InvocationExpr $call, TypeSymbol $symbol): Emitted
    {
        $args = $call->args;
        $name = $callee->name;
        $nc = $callee->nullConditional;
        $t = $target->type;
        $recv = $this->wrap($target, Prec::ATOM);
        $arrow = $nc ? '?->' : '->';

        // IComparable's CompareTo and IEquatable<T>'s Equals: of the value, which may be a number or a string (the PHP
        // interface is a marker, without the method).
        if (in_array($symbol->fqn, Type::SCALAR_INTERFACES, true) && ($name === 'CompareTo' ? $symbol->fqn === Type::SCALAR_INTERFACES[0] : $name === 'Equals' && $t->args !== []) && count($args) === 1) {
            [$code] = $this->arguments($args, [new \SharpPhp\Semantics\ParameterSymbol($name === 'CompareTo' ? 'obj' : 'other', $t->args[0] ?? Type::mixed()->withNullable())]);
            $dyn = $this->runtime('Dyn');

            return $this->nullSafe($target, $nc, static fn(string $c): string => "$dyn::call($c, '$name', $code)", $name === 'CompareTo' ? Type::int() : Type::bool());
        }
        // IFormattable's ToString(format, formatProvider): of the value, which may be a number or an enum.
        if ($symbol->fqn === Names::RUNTIME_NAMESPACE . '\\System\\IFormattable' && $name === 'ToString' && count($args) === 2) {
            $method = $this->findMethod($symbol, 'toString');
            [$code] = $this->arguments($args, $method->params ?? []);
            $op = $this->runtime('Op');

            return $this->nullSafe($target, $nc, static fn(string $c): string => "$op::formatted($c, $code)", Type::string());
        }
        if ($symbol->fqn === Names::RUNTIME_NAMESPACE . '\\System\\ICloneable' && $name === 'Clone' && $args === []) {
            $op = $this->runtime('Op');

            return $this->nullSafe($target, $nc, static fn(string $c): string => "$op::cloneOf($c)", Type::mixed());
        }
        if ($symbol->isEnum() || $symbol->fqn === Type::ENUM_CLASS) {
            $enumMethod = $this->callOnEnum($target, $callee, $call, $symbol);
            if ($enumMethod !== null) {
                return $enumMethod;
            }
        }
        $this->requireNotNullableStruct($t, $symbol, $name, $callee->nullConditional, $callee);
        // Nullable<T>'s Equals, GetHashCode and ToString of a struct (DateTime?): of no value, whether the other is null,
        // 0 and "".
        if ($t->nullable && !$nc && (in_array($name, ['Equals', 'GetHashCode'], true) || ($name === 'ToString' && $args === [])) && $this->isValueType($t->withNullable(false))) {
            $method = $this->objectMethod(Emitted::value($target->code, Type::mixed()), $name, $args);
            if ($method !== null) {
                return $method;
            }
        }
        $member = $this->findMethod($symbol, $name);
        if ($member !== null && $member->isStatic && $member->instanceVariant !== null) {
            $member = $member->instanceVariant;
        }
        $applicable = $member !== null && !$member->isLinq && (!self::isRuntimeLibrary($member->owner) || $this->accepts($member, $callee, $args));
        if ($member !== null && ($applicable || (!$member->isLinq && !$this->extends($target, $callee, $symbol)))) {
            $member = $this->anyOverload($member, static: false);
            if ($this->onlyInInterface($member, $symbol, $t)) {
                throw $this->noDefinition($t->withNullable(false)->display(), $name, $callee);
            }
            if ($member->isStatic) {
                throw $this->startError('SP0176', "Member '{$symbol->displayName()}.$name' cannot be accessed with an instance reference; qualify it with a type name instead", $callee);
            }
            $this->requireAccessible($member, $callee);
            $this->requireQualifier($member, $target, $symbol, $callee);

            return $this->callMember($recv . $arrow, $member, $call, $t, $callee->typeArgs, $this->elementTypeOf($t), $callee);
        }
        $property = $this->symbols->findMember($symbol, $name);
        if ($property !== null && $property->isValue() && $property->type->kind === 'closure') {
            $this->requireEventAccess($property, $callee, $t);

            return $this->callClosure(Emitted::value("$recv$arrow$name", $property->type), $args, $callee);
        }
        $fallback = $this->objectMethod($target, $name, $args) ?? $this->callExtension($target, $callee, $call);
        if ($fallback !== null) {
            return $fallback;
        }
        // A collection of the program or the library: its enumerator, and LINQ.
        $element = $this->symbols->elementType($t);
        // An ArrayList, a Hashtable, a BitArray: the non-generic IEnumerator, and of LINQ only Cast() and OfType().
        $nonGeneric = $this->symbols->isNonGenericOnly($symbol);
        if ($name === 'GetEnumerator' && $args === [] && $element !== null) {
            return $this->nullSafe($target, $nc, fn(string $c): string => $this->runtime('Enumerator') . "::of($c)", $nonGeneric ? Type::class(Type::NONGENERIC_ENUMERATOR_CLASS) : Type::class(Type::ENUMERATOR_CLASS, [$element]));
        }
        $linq = $element !== null && (!$symbol->external || self::isRuntimeLibrary($symbol)) && (!$nonGeneric || in_array($name, self::NON_GENERIC_LINQ, true)) ? $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\Linq\\Enumerable') : null;
        if ($linq !== null && $this->findMethod($linq, $name) !== null) {
            return $this->callHelper('System\\Linq\\Enumerable', $target, $callee, $call, $t->display());
        }
        // SharpPHP's own library is known in full: list.Foo() is an error, as in C#, not a PHP call.
        if ((!$symbol->external || self::isRuntimeLibrary($symbol)) && !$this->answersAnyName($symbol, '__call')) {
            throw $this->noSuchMethod($target, $callee, $t->withNullable(false)->display());
        }
        // A PHP class answers any name through __call (a SharpPHP class too when it inherits __call).
        $code = $this->untypedPhpArguments($args);

        return Emitted::value("$recv$arrow$name($code)", Type::mixed());
    }

    /**
     * The methods of an enum value: ToString() as its member's name (or with a format), CompareTo, Equals and
     * GetHashCode by its value, and HasFlag. Null for the others.
     */
    private function callOnEnum(Emitted $target, MemberAccessExpr $callee, InvocationExpr $call, TypeSymbol $symbol): ?Emitted
    {
        $args = $call->args;
        $name = $callee->name;
        $nc = $callee->nullConditional;
        $t = $target->type;
        $recv = $this->wrap($target, Prec::ATOM);
        $arrow = $nc ? '?->' : '->';

        if ($name === 'ToString' && $args === []) {
            // (Of a System.Enum: as its enum writes itself, a [Flags] enum of the runtime library too.)
            return $symbol->fqn === Type::ENUM_CLASS
                ? $this->nullSafe($target, $nc, fn(string $c): string => $this->runtime('Op') . "::str($c)", Type::string())
                : Emitted::value("$recv{$arrow}name", Type::string());
        }
        if ($name === 'ToString') {
            return $this->nullSafe($target, $nc, fn(string $c): string => $this->runtime('Op') . "::enumText($c, " . $this->convert($args[0]->value, Type::string())->code . ')', Type::string());
        }
        if (in_array($name, ['CompareTo', 'Equals', 'GetHashCode'], true)) {
            if ($name === 'CompareTo' && count($args) === 1) {
                $other = $this->convert($args[0]->value, $t->withNullable(false));

                return $this->nullSafe($target, $nc, fn(string $c): string => "({$c}->value <=> " . $this->wrap($other, Prec::ATOM) . '->value)', Type::int());
            }
            $method = $this->objectMethod(Emitted::value($target->code, Type::mixed()), $name, $args);
            if ($method !== null && !$nc) {
                return $method;
            }
        }
        if ($name === 'HasFlag' && count($args) === 1) {
            $flag = $this->convert($args[0]->value, $t->withNullable(false));

            return Emitted::value($symbol->isFlags ? "$recv{$arrow}hasFlag({$flag->code})" : "($recv{$arrow}value & " . $this->wrap($flag, Prec::ATOM) . '->value) === ' . $this->wrap($flag, Prec::ATOM) . '->value', Type::bool(), $symbol->isFlags ? Prec::ATOM : Prec::EQ);
        }

        return null;
    }

    /**
     * System.Object methods every class has in C#.
     *
     * @param list<Argument> $args
     */
    private function objectMethod(Emitted $target, string $name, array $args): ?Emitted
    {
        $op = $this->runtime('Op');

        return match (true) {
            $name === 'ToString' && $args === [] => Emitted::value("$op::str({$target->code})", Type::string()),
            $name === 'Equals' && count($args) === 1 => Emitted::value("$op::equals({$target->code}, " . $this->arguments($args, [])[0] . ')', Type::bool()),
            $name === 'GetHashCode' && $args === [] => Emitted::value("$op::hashCode({$target->code})", Type::int()),
            default => null,
        };
    }

    /**
     * The receiver's type as C# binds receiver.Name to it: under "?." not null, x?.Twice() of an int? x passing
     * an int. (A ?. further down the chain, as in s?.Length.Twice(), is split off before: see conditionalAccess().)
     */
    private function receiverType(Emitted $target, MemberAccessExpr $access): Type
    {
        return $access->nullConditional ? $target->type->withNullable(false) : $target->type;
    }

    /**
     * The type arguments written in receiver.Method<bool>(...); null when there are none.
     *
     * @return list<Type>|null
     */
    private function explicitTypeArgs(MemberAccessExpr $callee): ?array
    {
        return $callee->typeArgs === [] ? null : array_map(fn(TypeRef $t): Type => $this->resolveType($t), $callee->typeArgs);
    }

    /**
     * C#'s error for receiver.Method(...) that neither the receiver's type nor an extension method
     * answers; $what names the receiver's type. See rejectingExtension().
     */
    private function noSuchMethod(Emitted $target, MemberAccessExpr $callee, string $what): CompileError
    {
        // (Only without extension methods of the name, which C# would have looked for: CS1061 then.)
        $value = $this->nonInvocable($target->type, $callee->name);
        $enumerable = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\Linq\\Enumerable');
        if ($value !== null && !$this->extensions->anyNamed($this->ctx, $callee->name) && ($enumerable === null || $this->findMethod($enumerable, $callee->name) === null)) {
            return $this->error('SP1955', "Non-invocable member '$value' cannot be used like a method.", $callee);
        }

        return $this->rejectingExtension($target, $callee, $what)
            ?? $this->noDefinition($what, $callee->name, $callee);
    }

    /**
     * The field or property (not of a delegate) $name of $type, as C# names it ("string.Length", "C.Count"), which
     * cannot be called (CS1955); null when $type has none.
     */
    private function nonInvocable(Type $type, string $name): ?string
    {
        $type = $type->withNullable(false);
        if ($type->isString()) {
            return $name === 'Length' ? 'string.Length' : null;
        }
        if ($type->kind === 'array') {
            return in_array($name, ['Length', 'LongLength', 'Rank'], true) ? "Array.$name" : null;
        }
        if ($type->kind === 'iterable') {
            return $name === 'Count' && ($type->isCollection('ICollection') || $type->isCollection('IReadOnlyCollection')) ? "{$type->display()}.Count" : null;
        }
        $symbol = $this->symbolForType($type);
        $member = $symbol !== null ? $this->symbols->findMember($symbol, $name) : null;
        if ($member === null || !$member->isValue() || $member->type->kind === 'closure' || $member->type->isUnknown()) {
            return null;
        }
        $owner = $member->owner === $symbol && $symbol->typeParams !== [] ? $type->display() : $member->owner->displayName();

        return "$owner.$name";
    }

    /**
     * Rejects calls that C# would not compile: too many arguments, a missing required argument,
     * or an unknown parameter name. (PHP would silently drop extra arguments.)
     *
     * @param list<Argument> $args
     * @param list<ParameterSymbol> $params
     */
    private function checkArguments(array $args, array $params, string $name, string $signature, Node $at, bool $constructor = false, bool $runtime = false): void
    {
        $violation = $this->argumentMatcher->violation($args, $params, $name, $signature, $constructor, $runtime);
        if ($violation !== null) {
            throw $this->violation($violation, $at);
        }
    }

    /**
     * Records a call for parameter info in editors (only when analyzing for the language server).
     * It is recorded before its arguments are checked or emitted, so that a call being typed, whose
     * arguments are still wrong or missing, is known too.
     *
     * @param int $line line of the "(" that starts the arguments
     * @param int $column column of that "("
     * @param list<Argument> $args the arguments written so far
     * @param string $name the callee as C# shows it ("Console.WriteLine", or "Random" for a constructor)
     * @param list<ParameterSymbol> $params
     * @param ?Type $returns the result type; null for a constructor
     * @param array<string, Type> $subst type arguments known at the call (T is int for a List<int>)
     * @param list<MemberSymbol> $overloads
     */
    private function recordCall(int $line, int $column, array $args, string $name, array $params, ?Type $returns, array $subst = [], ?MemberSymbol $member = null, array $overloads = []): void
    {
        if ($this->model === null) {
            return;
        }
        $known = static fn(array $params): array => array_map(
            static fn(mixed $p): ParameterSymbol => !$p instanceof ParameterSymbol ? throw new \LogicException('A parameter is expected') : new ParameterSymbol($p->name, $p->type->substitute($subst), $p->modifier, $p->optional, $p->numeric, $p->callerInfo, $p->typedNumbers),
            array_values($params),
        );
        $arguments = array_map(static fn(Argument $a): array => ['line' => $a->line, 'column' => $a->column, 'name' => $a->name], $args);
        $active = $member !== null ? array_search($member, $overloads, true) : false;
        $this->model->call(
            $this->file,
            $line,
            $column,
            $name,
            $known($params),
            $returns?->substitute($subst),
            $arguments,
            $member?->doc,
            array_map(static fn(MemberSymbol $m): array => ['params' => $known($m->params), 'returns' => $returns === null ? null : $m->type->substitute($subst), 'doc' => $m->doc], count($overloads) > 1 ? $overloads : []),
            $active === false ? 0 : (int) $active,
        );
    }

    /** @param list<ParameterSymbol> $params "Program.Sq(int)" */
    private function signature(string $name, array $params): string
    {
        return $name . '(' . ParameterSymbol::describeTypes($params) . ')';
    }

    /**
     * The runtime method for array.Contains(value) and array.SequenceEqual(otherArray), which C# 14 binds to
     * MemoryExtensions' span methods: Enumerable::spanContains(), Enumerable::spanSequenceEqual(). Null for others
     * (SequenceEqual of a list is Enumerable's).
     */
    private function spanMethod(string $name, InvocationExpr $call): ?string
    {
        $args = $call->args;
        if (!in_array(count($args), [1, 2], true) || array_filter($args, static fn(Argument $a): bool => $a->name !== null || $a->modifier !== null) !== []) {
            return null;
        }
        if ($name === 'Contains') {
            return 'spanContains';
        }
        if ($name !== 'SequenceEqual') {
            return null;
        }
        $first = $args[0]->value;
        if ($first instanceof LiteralExpr) {
            return $first->kind === 'null' ? 'spanSequenceEqual' : null;
        }
        $other = $this->trial(fn(): Emitted => $this->expr($first))->type;

        return $other->kind === 'array' && !$other->isPhpArray() ? 'spanSequenceEqual' : null;
    }
}
