<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Compiler\CompileError;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\ArrayCreationExpr;
use SharpPhp\Syntax\CollectionExpr;
use SharpPhp\Syntax\DeclarationExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\InterpolatedStringExpr;
use SharpPhp\Syntax\LambdaExpr;
use SharpPhp\Syntax\LiteralExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\NameOfExpr;
use SharpPhp\Syntax\NewExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\TypeOfExpr;

/**
 * The arguments of a call: named, optional, params, ref and out arguments as PHP passes them, caller information,
 * the constraints of type parameters, and the arguments of what PHP answers through __call.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsArguments
{
    /**
     * The arguments of a call as PHP passes them, each converted to its parameter's type (with the type arguments
     * of $subst, and those that the arguments before it inferred for a lambda's parameters), then what C# passes for
     * the caller information parameters that the call leaves out. It also returns the arguments' values by position,
     * and leaves the value-type out variables of a runtime method in $lastOutDefaults (see withOutDefaults()).
     *
     * @param list<Argument> $args
     * @param list<ParameterSymbol> $params
     * @param array<string, Type> $subst
     * @param bool $phpCode the callee is PHP code (not SharpPHP's): a System.Type for an untyped parameter
     *                      goes as the PHP class name too (Laravel's hasMany(Comment::class), app(...))
     * @param list<string> $infer type parameters that each argument may tell, for the lambdas after it
     * @return array{0: string, 1: array<int, Emitted>}
     */
    private function arguments(array $args, array $params, array $subst = [], ?Type $elementHint = null, bool $runtime = false, bool $phpCode = false, array $infer = []): array
    {
        $args = $this->positionalForParams($args, $params);
        $codes = [];
        $values = [];
        $outDefaults = [];
        $inferred = $subst;
        $failed = [];

        foreach ($args as $i => $arg) {
            // C# reports each argument that does not convert (Math.Max("a", 1000): both): the ones after the first go on.
            if ($failed !== [] && $arg->value instanceof LambdaExpr) {
                continue; // its parameters may come from an argument that failed
            }
            try {
                $alone = $isParamsArray = $isNullArray = false;
                $param = $this->parameterOf($arg, $i, $params);
                if ($param !== null && !$phpCode) {
                    $this->requireDeclaredModifier($arg, $param, $i + 1);
                }
                $expected = $param === null ? null : $param->type->substitute($param->type->kind === 'closure' ? $inferred : $subst);
                $declared = $param === null ? null : ($param->modifier === 'params' ? $param->type->element() : $param->type);
                $collection = $expected;
                // A params parameter: $param, and so $expected, is known.
                if ($param?->modifier === 'params' && !$runtime && ($expected->kind === 'array' || $expected->kind === 'iterable' || $this->conversions->collectionName($expected) !== null || $this->paramsSpan($expected) !== null)) {
                    $expected = $this->elementTypeOf($expected);
                } elseif ($param?->modifier === 'params' && $expected->kind === 'array') {
                    $expected = $expected->element();
                }
                if ($arg->value instanceof LambdaExpr && $elementHint !== null && count($arg->value->params) === 1
                    && ($expected === null || $expected->kind !== 'closure' || $expected->args === [] || $expected->args[0]->isUnknown())) {
                    $expected = Type::closure([$elementHint, $expected?->closureReturn() ?? Type::mixed()]);
                }

                if ($arg->value instanceof DeclarationExpr || $arg->modifier === 'ref' || $arg->modifier === 'out') {
                    $value = $this->variableArgument($arg, $expected);
                } else {
                    if (!$runtime && !$phpCode && $expected !== null) {
                        $this->requireLambdaArity($arg->value, $expected);
                    }
                    $value = $this->argumentExpr($arg, $expected, $elementHint);
                    $value = $this->phpInteropArgument($value, $arg, $expected, $phpCode);
                    // string.Format("{0}", 0.1 + 0.2), sb.Append(price): a number the method writes as text keeps
                    // its C# type, which a PHP float does not know.
                    if ($runtime && $param?->typedNumbers !== null) {
                        $value = $this->typedNumbers($value, $param->typedNumbers === 'elements', $param->modifier === 'params' || $param->typedNumbers === 'format');
                    }
                    // Sum(numbers) for Sum(params int[] xs): an array passed alone is the params array itself (C#'s normal
                    // form), when it converts to the array type (an int[] is one element of params object[]), and so is null.
                    $alone = $param?->modifier === 'params' && $arg->name === null && count($args) === count($params) && $i === count($params) - 1;
                    // A runtime method's variadic parameter may stand for C# overloads (string.Compare(a, null)): null is
                    // its array only where it is C#'s params (an "@sharp-null-params" checked against .NET's method).
                    $isNullArray = $alone && !$phpCode && $value->type->isNull() && ($runtime ? $param->ifNullArray !== [] : in_array($collection->kind, ['array', 'iterable'], true));
                    // An array of a value type is no object[] (string.Format("{0}", new[] { 1, 2 }) writes System.Int32[]).
                    $boxedArray = !$value->type->isPhpArray() && $collection?->kind === 'array' && $collection->element()->kind === 'mixed'
                        && (!$runtime || $collection->element()->isObject()) && $this->isValueType($value->type->element());
                    $isParamsArray = $alone && $value->type->kind === 'array' && !$boxedArray
                        && ($runtime || $phpCode || $value->type->isPhpArray() || $this->conversions->isStandardImplicit($value->type, $collection));
                    // Total(list) of Total(params List<int> xs).
                    $isParamsCollection = !$isParamsArray && !$runtime && $param?->modifier === 'params' && $arg->name === null && !$collection->isArray()
                        && count($args) === count($params) && $i === count($params) - 1 && $this->conversions->isStandardImplicit($value->type, $collection) && !$value->type->isNull();
                    if ($isParamsCollection) {
                        $value = Emitted::value('...' . $this->wrap($value, Prec::UNARY), Type::phpArray($expected));
                    } elseif ($isNullArray) {
                        // text.Trim(null): no elements, no argument.
                        $value = Emitted::value('...' . ($this->paramsArrayElements(null, $param, $runtime) ?? '[]'), Type::phpArray($expected));
                    } elseif ($isParamsArray) {
                        // text.Trim(chars): the runtime library takes chars as one-character strings.
                        $element = $runtime && $expected->isString() && $value->type->element()->isChar() ? Type::char() : $expected;
                        $array = $this->converted($value, $value->type->isPhpArray() ? Type::phpArray($element) : Type::array($element), $arg->value, $i + 1, $runtime);
                        $value = Emitted::value('...' . ($phpCode ? $this->itemsOf($array) : $this->paramsArrayElements($array, $param, $runtime, $value->type)), Type::phpArray($element));
                    } elseif ($expected !== null) {
                        [$value, $expected] = $this->convertedArgument($value, $arg, $i + 1, $expected, $declared, $runtime, $subst, $infer);
                    }
                    if ($param?->numeric) {
                        $value = $this->charToInt($value);
                    }
                    if ($expected === null) {
                        $value = $this->copied($value);
                    }
                }
                if (!$phpCode && $expected !== null && in_array($arg->modifier, ['out', 'ref'], true) && !$this->mentions($expected, $infer) && !$this->samePlace($value->type, $expected)) {
                    throw $this->startError('SP1503', 'Argument ' . ($i + 1) . ": cannot convert from '{$arg->modifier} {$value->type->qualified()}' to '{$arg->modifier} {$expected->qualified()}'", $arg->value);
                }
                if ($runtime && $arg->modifier === 'out') {
                    array_push($outDefaults, ...$this->outDefaultsOf($value));
                }

                // A method of the runtime library takes the PHP array in a C# array, or any sequence.
                $code = match (true) {
                    !$runtime || !$value->type->isArray() || $arg->modifier !== null => $value->code,
                    // text.Split(separators) of null separators: a parameter that takes null gets it.
                    $param?->rawArray === 'null' && $value->items === null => $value->code === 'null' ? 'null' : $this->wrap($value, Prec::ATOM) . '?->items',
                    $param !== null && $param->rawArray !== false => $this->itemsOf($value),
                    $value->items !== null && $expected?->kind === 'iterable' => $value->items,
                    default => $value->code,
                };
                // new HashSet<int>(items) of null items, string.Join(",", sequence) of a null sequence: .NET's
                // ArgumentNullException, where the runtime method reads null as no argument.
                $notNull = $runtime && $param !== null && $arg->modifier === null && $this->mayBeNull($value, $arg->value)
                    ? ($param->notNull ? $param->name : ($alone && !$isParamsArray && !$isNullArray ? $this->sequenceRule($param, $value->type) : null))
                    : null;
                if ($notNull !== null) {
                    $code = $param->rawArray !== false && $value->type->isArray() && !$value->type->isPhpArray()
                        ? $this->classRef(Type::ARRAY_CLASS) . '::elements(' . $value->code . ', ' . PhpLiteral::string($notNull) . ')'
                        : $this->runtime('Op') . "::notNull($code, " . PhpLiteral::string($notNull) . ')';
                }
                $values[$i] = $value;
                if ($code !== '...[]') {
                    $codes[] = ($arg->name !== null ? ($param->phpName ?? $arg->name) . ': ' : '') . $code;
                }
                if ($infer !== [] && $param !== null) {
                    $this->inferTypeArguments($param->modifier === 'params' && $value->type->kind !== 'array' ? $param->type->element() : $param->type, $value->type, $infer, $inferred);
                }
            } catch (CompileError $error) {
                if ($failed === [] && $error->diagnostic->code !== 'SP1503') {
                    throw $error;
                }
                $failed[] = $error;
            }
        }
        if ($failed !== []) {
            throw CompileError::all($failed);
        }
        $codes = [...$codes, ...$this->callerInfoArguments($args, $params)];
        $this->lastOutDefaults = $outDefaults;

        return [implode(', ', $codes), $values];
    }

    /**
     * What Sum(numbers) spreads into the variadic parameter for an array passed to params as it is, or for null:
     * a method compiled from C# takes the array itself back (Array_::spread() and Array_::params()); a method of
     * the runtime library gets the elements, or does what .NET's method does with a null array (an
     * ArgumentNullException, or the elements of ParameterSymbol::$ifNullArray). Null: no elements.
     */
    private function paramsArrayElements(?Emitted $array, ParameterSymbol $param, bool $runtime, ?Type $type = null): ?string
    {
        $arrays = $this->classRef(Type::ARRAY_CLASS);
        // new[] { 1, 2 }: elements nothing else has.
        if ($array !== null && ($array->items !== null || $array->type->isPhpArray())) {
            return $this->itemsOf($array);
        }
        $code = $array === null ? 'null' : $array->code;
        if (!$runtime) {
            return "$arrays::spread($code)";
        }
        $ifNull = $this->nullArrayRule($param, $type);
        if ($array === null && str_starts_with($ifNull, '[')) {
            return $ifNull === '[]' ? null : $ifNull;
        }

        return "$arrays::elements($code, $ifNull)";
    }

    /**
     * The parameter name of a params method's ArgumentNullException for a sequence passed alone (string.Join(",",
     * names) of Join(string, IEnumerable<string> values)): "@sharp-null-params IEnumerable values". Null where the
     * method has no sequence overload (string.Format("{0}", list) formats the list).
     */
    private function sequenceRule(ParameterSymbol $param, Type $type): ?string
    {
        if ($type->kind === 'array' || $type->isString() || ($type->kind !== 'iterable' && $this->symbols->elementType($type) === null)) {
            return null;
        }
        foreach ($param->ifNullArray as [$of, $ifNull]) {
            if ($of === 'IEnumerable' && !str_starts_with($ifNull, '[')) {
                return $ifNull;
            }
        }

        return null;
    }

    /** Whether an argument may be null: not a new object, a literal, a value type or what a runtime method returns non-null. */
    private function mayBeNull(Emitted $value, Expr $expr): bool
    {
        return $value->items === null && !$value->notNull && !($value->member !== null && self::neverNull($value->member, $value))
            && !$this->isValueType($value->type) && !$value->type->isPhpArray()
            && !($expr instanceof NewExpr || $expr instanceof CollectionExpr || $expr instanceof ArrayCreationExpr || $expr instanceof InterpolatedStringExpr
                || $expr instanceof TypeOfExpr || $expr instanceof NameOfExpr || ($expr instanceof LiteralExpr && $expr->kind !== 'null'));
    }

    /**
     * What a runtime method does with a null params array of the type, for Array_::elements(): the name of the
     * parameter of its ArgumentNullException, as a PHP string, or the PHP array of the elements it takes instead.
     */
    private function nullArrayRule(ParameterSymbol $param, ?Type $type): string
    {
        foreach ($param->ifNullArray as [$of, $ifNull]) {
            if ($of === null || $type === null || $type->withNullable(false)->describe() === $of) {
                return str_starts_with($ifNull, '[') ? $ifNull : PhpLiteral::string($ifNull);
            }
        }

        return PhpLiteral::string($param->phpName ?? $param->name);
    }

    /**
     * The parameter an argument is passed to: the one it names, or the one at its position (the params parameter
     * for the arguments after the last).
     *
     * @param list<ParameterSymbol> $params
     */
    private function parameterOf(Argument $arg, int $position, array $params): ?ParameterSymbol
    {
        if ($arg->name === null) {
            $last = $params !== [] ? $params[array_key_last($params)] : null;

            return $params[$position] ?? ($last?->modifier === 'params' ? $last : null);
        }
        $param = null;
        foreach ($params as $candidate) {
            if ($candidate->name === $arg->name) {
                $param = $candidate;
            }
        }

        return $param;
    }

    /**
     * C#'s CS1620 and CS1615: ref and out are written at the call as the parameter declares them
     * (see SymbolTable::csharpModifier() for the runtime's parameters).
     */
    private function requireDeclaredModifier(Argument $arg, ParameterSymbol $param, int $number): void
    {
        $byReference = in_array($param->modifier, ['ref', 'out'], true);
        $passed = in_array($arg->modifier, ['ref', 'out'], true);
        if ($byReference && (!$passed || $arg->modifier !== $param->modifier)) {
            throw $this->error('SP1620', 'Argument ' . $number . " must be passed with the '{$param->modifier}' keyword", $arg->value);
        }
        if (!$byReference && $passed) {
            throw $this->error('SP1615', 'Argument ' . $number . " may not be passed with the '{$arg->modifier}' keyword", $arg->value);
        }
    }

    /**
     * An argument that PHP passes by reference: out var x declares x, out _ is a fresh variable nobody reads, and
     * ref x and out x pass a variable, a field or an element (SP0206 for a property or an indexer), out marking it
     * assigned.
     */
    private function variableArgument(Argument $arg, ?Type $expected): Emitted
    {
        if ($arg->value instanceof DeclarationExpr) {
            $declType = $arg->value->type !== null
                ? $this->resolveType($arg->value->type)
                : ($expected?->withNullable(false) ?? Type::mixed());
            $this->declareLocal($arg->value->name, $declType, $arg->value);

            return Emitted::value('$' . $arg->value->name, $declType);
        }
        if ($arg->modifier === 'out' && $arg->value instanceof NameExpr && $arg->value->name === '_' && $this->scope->lookup('_') === null) {
            // out _: a discard; PHP passes a variable by reference, so a fresh one nobody reads.
            return Emitted::value($this->currentFunction()->temp('discard'), $expected ?? Type::mixed());
        }
        $value = $this->place($arg->value, reference: true);
        if ($value->setter !== null) {
            throw $this->startError('SP0206', 'A non ref-returning property or indexer may not be used as an out or ref value', $arg->value);
        }
        if ($arg->modifier === 'out') {
            $this->markAssigned($arg->value);
        } elseif ($arg->value instanceof NameExpr) {
            $this->requireAssigned($arg->value->name, $arg->value);
        }

        return $value;
    }

    /**
     * The value of an argument, with the delegate type that a method group in it converts to (the parameter's, or
     * one that takes the element type of the receiver: numbers.Select(Twice)).
     */
    private function argumentExpr(Argument $arg, ?Type $expected, ?Type $elementHint): Emitted
    {
        $hint = $this->delegateHint;
        $this->delegateHint = match (true) {
            $expected?->kind === 'closure' && $expected->args !== [] && !$expected->args[0]->isUnknown() => $expected,
            $elementHint !== null && ($arg->value instanceof NameExpr || $arg->value instanceof MemberAccessExpr) => Type::closure([$elementHint, Type::mixed()]),
            default => $expected?->kind === 'closure' && $expected->args !== [] ? $expected : null,
        };
        try {
            return $this->expr($arg->value, $expected);
        } finally {
            $this->delegateHint = $hint;
        }
    }

    /**
     * An argument where PHP code takes something else than C#: typeof(Comment) where PHP takes a class name (C# has
     * no conversion from Type to string, so a string parameter can only mean that; an untyped one of PHP code too),
     * and a collection as a PHP array for an untyped parameter of PHP code (view("posts", new Dictionary<...>)).
     */
    private function phpInteropArgument(Emitted $value, Argument $arg, ?Type $expected, bool $phpCode): Emitted
    {
        if ($this->isSystemType($value->type) && ($expected?->isString() === true || ($phpCode && ($expected === null || $expected->isUnknown())))) {
            $value = $this->phpClassName($value, $arg->value);
        }
        if ($phpCode && ($expected === null || $expected->isUnknown()) && $arg->modifier === null
            && $this->conversions->collectionName($value->type) !== null) {
            $value = Emitted::value($this->runtime('Interop') . '::toArray(' . $value->code . ')', Type::phpArray($this->elementTypeOf($value->type)));
        }

        return $value;
    }

    /**
     * The arguments of a call of $member, whose type arguments they tell: C#'s CS0411 names the method, at its name.
     *
     * @param callable(): array{0: string, 1: array<int, Emitted>} $arguments
     * @return array{0: string, 1: array<int, Emitted>}
     */
    private function inferring(MemberSymbol $member, Node $at, callable $arguments): array
    {
        try {
            return $arguments();
        } catch (CompileError $e) {
            if ($e->diagnostic->code !== 'SP0411') {
                throw $e;
            }
            throw $this->error('SP0411', "The type arguments for method '{$member->displayName()}' cannot be inferred from the usage. Try specifying the type arguments explicitly.", $at);
        }
    }

    /**
     * An argument converted to its parameter's type, which the argument may tell type arguments of first
     * (IEnumerable<KeyValuePair<K, V>>: K and V are what the argument says); C#'s CS0411 for a delegate whose type
     * arguments would come from something else than a lambda or a method. Also returns the type converted to.
     *
     * @param array<string, Type> $subst
     * @param list<string> $infer
     * @return array{0: Emitted, 1: Type}
     */
    private function convertedArgument(Emitted $value, Argument $arg, int $number, Type $expected, ?Type $declared, bool $runtime, array $subst, array $infer): array
    {
        // A delegate's type arguments come from a lambda or a method, not from a number: C#'s CS0411.
        if ($declared?->kind === 'closure' && $this->mentions($declared, $infer) && !$value->type->isUnknown() && !in_array($value->type->kind, ['closure', 'null', 'typeparam'], true)) {
            throw $this->startError('SP0411', 'The type arguments for the method cannot be inferred from the usage. Try specifying the type arguments explicitly.', $arg->value);
        }
        if ($infer !== [] && $declared !== null && $declared->args !== [] && $declared->kind !== 'closure') {
            // IEnumerable<KeyValuePair<K, V>>: K and V are what the argument says.
            $known = $subst;
            $this->inferTypeArguments($declared, $value->type, $infer, $known);
            $expected = $declared->substitute($known);
        }

        return [$this->converted($value, $expected, $arg->value, $number, $runtime), $expected];
    }

    /**
     * The defaults that an out variable of a runtime method gets when the method leaves it null (TryGetValue of a
     * missing key gives 0, as in C#): a value type's default, or for a struct a copy of the one in the collection
     * (d.TryGetValue(key, out p): p is a copy of the struct in the dictionary).
     *
     * @return list<array{0: string, 1: string}>
     */
    private function outDefaultsOf(Emitted $value): array
    {
        $outDefaults = [];
        if (!$value->type->nullable && $this->isMutableStruct($value->type) && str_starts_with($value->code, '$')) {
            $outDefaults[] = [$value->code, 'copy:' . $this->defaultValue($value->type)->code];
        }
        if (!$value->type->nullable && $this->isValueType($value->type) && !$this->isMutableStruct($value->type) && str_starts_with($value->code, '$')) {
            $outDefaults[] = [$value->code, $this->defaultValue($value->type->withNullable(false))->code];
        }

        return $outDefaults;
    }

    /**
     * [CallerMemberName], [CallerLineNumber], [CallerFilePath], [CallerArgumentExpression("x")] of the parameters
     * the call leaves out: what C# passes there, as named arguments.
     *
     * @param list<Argument> $args
     * @param list<ParameterSymbol> $params
     * @return list<string>
     */
    private function callerInfoArguments(array $args, array $params): array
    {
        $codes = [];
        $positional = count(array_filter($args, static fn($a): bool => $a->name === null));
        $named = array_values(array_filter(array_map(static fn($a): ?string => $a->name, $args)));
        foreach ($params as $j => $param) {
            if ($param->callerInfo === null || $j < $positional || in_array($param->name, $named, true)) {
                continue; // no caller info, or the call passes the parameter
            }
            [$kind, $of] = $param->callerInfo;
            $value = match ($kind) {
                'MemberName' => PhpLiteral::string($this->fn?->root()->memberName ?? ''),
                'LineNumber' => (string) $this->callerLine,
                'FilePath' => PhpLiteral::string($this->file->path),
                default => null,
            };
            if ($kind === 'ArgumentExpression' && $of !== null) {
                foreach ($params as $k => $candidate) {
                    if ($candidate->name === $of) {
                        $given = array_values(array_filter($args, static fn($a): bool => $a->name === $of))[0] ?? ($args[$k] ?? null);
                        $value = $given?->text !== null ? PhpLiteral::string($given->text) : null;
                    }
                }
            }
            if ($value !== null) {
                $codes[] = $param->name . ': ' . $value;
            }
        }

        return $codes;
    }

    /**
     * string.Join(separator: ",", values: words): a named argument of a params parameter, which PHP cannot pass by name,
     * puts the arguments in the order of the parameters (when that changes nothing: they have no side effects). So does
     * one of a parameter that stands in a runtime method's variadic one (Console.WriteLine(format: "{0}", arg0: 1)):
     * in the order of the parameters already they only lose their names, and in another order with side effects they
     * are SP1010, as PHP has no way to pass them.
     *
     * @param list<Argument> $args
     * @param list<ParameterSymbol> $params
     * @return list<Argument>
     */
    private function positionalForParams(array $args, array $params): array
    {
        $last = $params === [] ? null : $params[count($params) - 1];
        $inVariadic = array_filter($args, static fn(Argument $a): bool => $a->name !== null
            && array_filter($params, static fn(ParameterSymbol $p): bool => $p->phpVariadic && $p->name === $a->name) !== []);
        if ($inVariadic === [] && ($last?->modifier !== 'params' || array_filter($args, static fn(Argument $a): bool => $a->name === $last->name) === [])) {
            return $args;
        }
        $simple = static function (Expr $e) use (&$simple): bool {
            return match (true) {
                $e instanceof \SharpPhp\Syntax\LiteralExpr, $e instanceof NameExpr, $e instanceof LambdaExpr => true,
                $e instanceof MemberAccessExpr => $simple($e->target),
                $e instanceof \SharpPhp\Syntax\ArrayCreationExpr => array_filter($e->elements ?? [], static fn(Expr $x): bool => !$simple($x)) === [],
                $e instanceof \SharpPhp\Syntax\CollectionExpr => array_filter($e->elements, static fn(Expr $x): bool => !$simple($x)) === [],
                default => false,
            };
        };
        $byPosition = [];
        $inOrder = true;
        $allSimple = true;
        foreach ($args as $i => $arg) {
            $position = $i;
            if ($arg->name !== null) {
                $position = null;
                foreach ($params as $p => $param) {
                    $position = $param->name === $arg->name ? $p : $position;
                }
            }
            if ($position === null || isset($byPosition[$position])) {
                return $args;
            }
            $inOrder = $inOrder && $position === $i;
            $allSimple = $allSimple && $simple($arg->value);
            $byPosition[$position] = (new Argument(null, $arg->modifier, $arg->value, $arg->text))->at($arg);
        }
        if (!$inOrder && !$allSimple) {
            if ($inVariadic !== []) {
                $first = $inVariadic[array_key_first($inVariadic)];
                throw $this->error('SP1010', "The named argument '{$first->name}' in another order than the method's parameters is not supported here: pass the arguments in the order of the parameters", $first->value);
            }

            return $args;
        }
        ksort($byPosition);

        return array_keys($byPosition) === range(0, count($byPosition) - 1) ? array_values($byPosition) : $args;
    }

    /** Whether a variable of one type can be passed to a ref or out parameter of another: only of the same. */
    private function samePlace(Type $variable, Type $parameter): bool
    {
        if ($variable->kind === $parameter->kind && $variable->isNumeric() && in_array(Type::UNSIZED, [$variable->param, $parameter->param], true)) {
            return true; // a number of PHP code
        }
        if (in_array($variable->kind, ['string', 'char'], true) && in_array($parameter->kind, ['string', 'char'], true)) {
            return $variable->kind === $parameter->kind || $parameter->kind === 'string';
        }
        $same = static fn(Type $t): Type => $t->withNullable(false);

        return $this->conversions->argumentConverts($same($variable), $same($parameter), null);
    }

    /**
     * C#'s constraints of type parameters, for the type arguments of a call or a constructed type:
     * CS0452 (class), CS0453 (struct), CS0310 (new()), CS0311 and CS0315 (a type to convert to).
     * Arguments whose types are not known (object, type parameters, PHP values) are not checked.
     *
     * @param array<string, list<string|Type>> $constraints
     * @param array<string, Type> $subst the type arguments by type parameter
     * @param array<string, Node> $argumentsAt where the type arguments are written, by type parameter
     */
    private function requireConstraints(array $constraints, array $subst, string $what, Node $at, array $argumentsAt = []): void
    {
        foreach ($constraints as $param => $list) {
            $argument = $subst[$param] ?? null;
            if ($argument === null || $argument->isUnknown() || $argument->kind === 'typeparam') {
                continue;
            }
            $where = $argumentsAt[$param] ?? $at;
            $kind = $this->operandKind($argument);
            $valueType = in_array($kind, ['number', 'bool', 'char', 'enum', 'struct'], true);
            $name = $argument->display();
            foreach ($list as $constraint) {
                if ($constraint === 'class' && ($valueType || ($argument->nullable && $argument->isValueType()))) {
                    throw $this->error('SP0452', "The type '$name' must be a reference type in order to use it as parameter '$param' in the generic type or method '$what'", $where);
                }
                if ($constraint === 'struct' && $kind !== null && (!$valueType || $argument->nullable)) {
                    throw $this->error('SP0453', "The type '$name' must be a non-nullable value type in order to use it as parameter '$param' in the generic type or method '$what'", $where);
                }
                if ($constraint === 'new()' && !$valueType && $kind !== null) {
                    $symbol = $kind === 'class' ? $this->symbolForType($argument) : null;
                    $parameterless = $symbol !== null && !$symbol->isAbstract && !$symbol->isInterface()
                        && (($symbol->constructorParams ?? []) === []) && in_array($symbol->constructorVisibility ?? 'public', ['public'], true);
                    if (!$parameterless && !($symbol !== null && $symbol->external && !self::isRuntimeLibrary($symbol))) {
                        throw $this->error('SP0310', "'$name' must be a non-abstract type with a public parameterless constructor in order to use it as parameter '$param' in the generic type or method '$what'", $where);
                    }
                }
                if ($constraint instanceof Type && $kind !== null) {
                    $target = $constraint->substitute($subst);
                    if (!$target->isUnknown() && $target->kind !== 'typeparam' && !$this->conversions->isImplicit($argument, $target) && !$this->conversions->meetsNumeric($argument, $target)) {
                        $conversion = $valueType ? 'boxing conversion' : 'implicit reference conversion';
                        // (Both types qualified, as C# shows the types of a conversion.)
                        throw $this->error($valueType ? 'SP0315' : 'SP0311', "The type '{$argument->qualified()}' cannot be used as type parameter '$param' in the generic type or method '$what'. There is no $conversion from '{$argument->qualified()}' to '{$target->qualified()}'.", $where);
                    }
                }
            }
        }
    }

    /** The line of the call whose arguments are being compiled, for [CallerLineNumber]. */
    private int $callerLine = 0;

    /** @var list<array{0: string, 1: string}> the out variables of the last arguments() and their defaults */
    private array $lastOutDefaults = [];

    /** The call, then each value-type out variable it left null set to its default (see arguments()). */
    private function withOutDefaults(Emitted $call): Emitted
    {
        $outs = $this->lastOutDefaults;
        $this->lastOutDefaults = [];
        if ($outs === []) {
            return $call;
        }
        $code = $call->code;
        foreach ($outs as [$variable, $default]) {
            $code = str_starts_with($default, 'copy:')
                ? $this->runtime('Op') . "::outCopy($code, $variable, " . substr($default, 5) . ')'
                : $this->runtime('Op') . "::outDefault($code, $variable, $default)";
        }

        return Emitted::value($code, $call->type);
    }

    /**
     * Arguments of a call PHP answers through __call / __callStatic, whose parameters nobody declares:
     * a List, Dictionary or HashSet goes as a PHP array, what PHP code expects
     * (Post.create(new Dictionary<string, object> { ["title"] = t }) is Post::create(['title' => $t])).
     *
     * @param list<Argument> $args
     */
    private function untypedPhpArguments(array $args): string
    {
        // arguments() passes List/Dictionary/HashSet values (and System.Type) the way PHP code takes them.
        return $this->arguments($args, [], runtime: true, phpCode: true)[0];
    }

    /**
     * The class has, or inherits from a PHP class, the magic method $magic (__call, __callStatic,
     * __get, __set) that answers names it does not declare: Eloquent's Model, Laravel's facades.
     */
    private function answersAnyName(TypeSymbol $symbol, string $magic): bool
    {
        return $this->symbols->findMember($symbol, $magic) !== null;
    }
}
