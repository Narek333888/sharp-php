<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\Compiler\CompileError;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\Node;

/**
 * Reports values that do not convert to the type of the slot they are stored in
 * (int x = "text"; if (count) ...; Sq("abc")). The rules are in {@see \SharpPhp\Semantics\Conversions}.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait ChecksTypes
{
    /**
     * Emits $e for a slot of type $target, rejecting values C# would not implicitly convert.
     *
     * @param ?int $argument 1-based argument position, for "Argument 2: cannot convert ..."
     * @param bool $runtimeParameter the slot is a parameter of the runtime library, whose string
     *                               parameters stand for C#'s char overloads too
     */
    private function convert(Expr $e, Type $target, ?int $argument = null, bool $runtimeParameter = false): Emitted
    {
        if (!$runtimeParameter) {
            $this->requireLambdaArity($e, $target);
        }
        $hint = $this->delegateHint;
        $converting = $this->converting;
        $this->delegateHint = $target->kind === 'closure' ? $target : null;
        $this->converting = [$e, $target];
        try {
            $value = $this->expr($e, $target);
        } finally {
            $this->delegateHint = $hint;
            $this->converting = $converting;
        }

        return $this->converted($value, $target, $e, $argument, $runtimeParameter);
    }

    /** Like convert(), for a value that has already been emitted. */
    private function converted(Emitted $value, Type $target, Node $at, ?int $argument = null, bool $runtimeParameter = false): Emitted
    {
        if ($value->group !== null) {
            $this->requireGroupConversion($value, $target, $at, $argument);
            $value = $this->runtimeGroupAs($value, $target, $at, $argument) ?? $value;
        }
        $isZero = $value->type->isInt() && $value->intValue === 0;
        // byte b = 200: an int constant converts to a smaller integral type that holds it (CS0031 otherwise); ulong u =
        // 1L: a long one to ulong.
        if ($value->type->isInt() && $value->intValue !== null && $target->kind === 'int'
            && !$this->conversions->isImplicit($value->type, $target)
            && ($value->type->integralName() === 'int' || ($value->type->integralName() === 'long' && $target->integralName() === 'ulong' && $value->intValue >= 0))) {
            [$min, $max] = Type::INTEGRAL_RANGES[$target->integralName()] ?? [PHP_INT_MIN, PHP_INT_MAX];
            if ($value->intValue < $min || $value->intValue > $max) {
                // F(1000) of F(byte b): as any argument that does not convert (CS1503), byte b = 1000 CS0031.
                throw $argument !== null
                    ? $this->conversionError($value, $target, $at, $argument)
                    : $this->error('SP0031', "Constant value '{$value->intValue}' cannot be converted to a '{$target->withNullable(false)->display()}'", $at);
            }

            return new Emitted($value->code, $target, $value->prec, intValue: $value->intValue);
        }
        // float f = 1.5: a double literal does not convert to float or decimal (CS0664: 1.5f, 1.5m).
        if ($value->type->kind === 'float' && $value->type->floatingName() === 'double' && is_numeric($value->code)
            && ($target->isDecimal() || ($target->kind === 'float' && $target->floatingName() === 'float'))) {
            $suffix = $target->isDecimal() ? 'M' : 'F';
            throw $this->error('SP0664', "Literal of type double cannot be implicitly converted to type '{$target->withNullable(false)->display()}'; use an '$suffix' suffix to create a literal of this type", $at);
        }
        $this->requireParamConversion($value, $target, $at, $argument);
        if (!$this->conversions->isStandardImplicit($value->type, $target, $isZero, $runtimeParameter)) {
            $operator = $this->conversions->userConversion($value->type, $target);
            if ($operator !== null) {
                return $this->converted($this->conversionCall($operator, $value, $at), $target, $at);
            }
            throw $this->conversionError($value, $target, $at, $argument);
        }
        // float f = n: an integer (or a PHP float) becomes a float of single precision.
        if ($target->kind === 'float' && $target->floatingName() === 'float' && !($value->type->kind === 'float' && $value->type->floatingName() === 'float')
            && $value->type->isNumeric() && !is_numeric($value->code)) {
            return Emitted::value($this->runtime('Op') . "::single({$value->code})", $target);
        }
        // Color c = 0;  =>  Color::from(0)
        if ($isZero && $this->conversions->isEnum($target)) {
            return Emitted::value($this->enumOf($target->withNullable(false), '0'), $target->withNullable(false));
        }
        if ($target->isString() && \SharpPhp\Semantics\Conversions::isCharSpan($value->type)) {
            return Emitted::value($this->wrap($value, \SharpPhp\CodeGen\Prec::ATOM) . '->toString()', Type::string());
        }
        if ($this->conversions->isIndexConversion($value->type, $target)) {
            return Emitted::value('new ' . $this->classRef((string) $target->class) . "({$value->code})", $target->withNullable(false));
        }
        $span = $this->conversions->spanClass($value->type, $target);
        if ($span !== null) {
            return Emitted::value($this->spanOf($value, $span)->code, $target);
        }
        if ($this->conversions->isPhpArrayBoundary($value->type, $target)) {
            return $this->convertedAtPhpBoundary($value, $target);
        }
        // string[] tags = post.tags; of a value whose type the compiler does not know: PHP code's array becomes that collection.
        if ($value->type->kind === 'mixed' && !$value->type->isNull() && $this->conversions->collectionName($target, exact: true) !== null) {
            $name = (string) $this->conversions->collectionName($target, exact: true);
            $symbol = $this->symbols->symbolForType($target);
            $of = $target->isArray() ? $this->arraySpec($target->element()) : ($symbol !== null ? $this->collectionElementSpec($target, $symbol) : null);

            return Emitted::value($this->runtime('Interop') . "::from{$name}Like({$value->code}" . ($of !== null ? ", $of" : '') . ')', $target);
        }
        // A string is an IEnumerable<char> ("abc".SequenceEqual("abc"), new HashSet<char>(word)).
        if ($value->type->isString() && $target->kind === 'iterable') {
            return Emitted::value($this->runtime('System\\String_') . '::chars(' . $value->code . ')', Type::iterable(Type::char())->withNullable($value->type->nullable));
        }

        return $this->copied($value);
    }

    /**
     * A value that is stored, passed or returned: a struct is copied, as C# does, so that changing the copy leaves
     * the original alone. Not needed for a struct that was just made, nor for one that cannot change.
     */
    private function copied(Emitted $value): Emitted
    {
        if (!$this->isMutableStruct($value->type) || preg_match('/^\(?(?:new|clone)\b|^[\\\\\w]*Op::(?:copy|defaultStruct)\(/', $value->code) === 1) {
            return $value;
        }

        return $value->type->nullable
            ? Emitted::value($this->runtime('Op') . "::copy({$value->code})", $value->type)
            : new Emitted('clone ' . $this->wrap($value, \SharpPhp\CodeGen\Prec::ATOM), $value->type, \SharpPhp\CodeGen\Prec::UNARY);
    }

    /** A struct of the project with something that can be assigned: a field, a settable property, or such a struct inside. */
    private function isMutableStruct(Type $type): bool
    {
        $symbol = $type->kind === 'class' ? $this->symbols->symbolForType($type) : null;
        if ($symbol === null || !$symbol->isStruct || $symbol->external) {
            return false;
        }
        if (!isset($this->mutableStructs[$symbol->fqn])) {
            $this->mutableStructs[$symbol->fqn] = false; // a struct cannot contain itself
            foreach ($symbol->members as $member) {
                $mutable = ($member->kind === 'field' && !$member->isReadonly)
                    || ($member->kind === 'property' && $member->isAutoProperty && $member->setter !== null && $member->setter !== 'init');
                if (!$member->isStatic && ($mutable || ($member->isValue() && $this->isMutableStruct($member->type)))) {
                    $this->mutableStructs[$symbol->fqn] = true;
                    break;
                }
            }
        }

        return $this->mutableStructs[$symbol->fqn];
    }

    /**
     * Whether an expression of a struct type is a variable (a local, a field, an array element, this), which can be
     * changed in place; what a property, an indexer or a method returns is a copy.
     */
    private function isStructVariable(\SharpPhp\Syntax\Expr $e, Emitted $value): bool
    {
        return match (true) {
            $e instanceof \SharpPhp\Syntax\ThisExpr, $e instanceof \SharpPhp\Syntax\BaseExpr, $e instanceof \SharpPhp\CodeGen\EmittedExpr => true,
            $e instanceof \SharpPhp\Syntax\NameExpr, $e instanceof \SharpPhp\Syntax\MemberAccessExpr => $value->local !== null || $value->member === null || $value->member->kind === 'field',
            $e instanceof \SharpPhp\Syntax\ElementAccessExpr => $this->elementReceiver?->kind === 'array',
            default => false,
        };
    }

    /**
     * List / Dictionary / HashSet <=> PHP array:
     *   PHP function taking an array  <=  Interop::toArray($list)
     *   Dictionary<string, int> d = phpArray  =>  Interop::toDictionary($array, ['string', 'int'])
     */
    private function convertedAtPhpBoundary(Emitted $value, Type $target): Emitted
    {
        $interop = $this->runtime('Interop');
        if ($target->isPhpArray()) {
            if ($value->items !== null && $this->holdsNoArrays($value->type->element())) {
                return Emitted::value($value->items, $target);
            }

            return Emitted::value("$interop::toArray({$value->code})", $target->withNullable($value->type->nullable));
        }
        if ($target->isArray()) {
            $spec = $this->arraySpec($target->element());

            return Emitted::value($this->classRef(Type::ARRAY_CLASS) . "::of({$value->code}" . ($spec !== null ? ", $spec" : '') . ')', $target->withNullable($value->type->nullable));
        }
        $name = (string) $this->conversions->collectionName($target, exact: true);
        $symbol = $this->symbols->symbolForType($target);
        $of = $symbol !== null ? $this->collectionElementSpec($target, $symbol) : null;

        return Emitted::value("$interop::to$name({$value->code}" . ($of !== null ? ", $of" : '') . ')', $target->withNullable($value->type->nullable));
    }

    /** Whether elements of the type need no conversion to be given to PHP code: no collections or arrays inside. */
    private function holdsNoArrays(Type $element): bool
    {
        return in_array($element->kind, ['int', 'float', 'string', 'bool', 'char'], true);
    }

    /**
     * A T of the program without constraints converts implicitly to object, dynamic and T only: CS0029 (CS0266 to an
     * interface, CS1503 for an argument). Null converts to it only with the class constraint (T? of struct T too):
     * CS0403, default(T) is the value.
     */
    private function requireParamConversion(Emitted $value, Type $target, Node $at, ?int $argument): void
    {
        if ($value->type->isNull() && $this->isUnconstrainedParam($target)) {
            $constraints = $this->constraintsOfParam((string) $target->param);
            if (!in_array('class', $constraints, true) && !in_array('class?', $constraints, true) && !($target->nullable && in_array('struct', $constraints, true))) {
                throw $this->error('SP0403', "Cannot convert null to type parameter '{$target->param}' because it could be a non-nullable value type. Consider using 'default({$target->param})' instead.", $at);
            }

            return;
        }
        if (!$this->isUnconstrainedParam($value->type) || $target->kind === 'mixed'
            || ($target->kind === 'typeparam' && ($target->param === $value->type->param || !isset($this->typeParamsInScope()[(string) $target->param])))) {
            return;
        }
        $from = $value->type->qualified();
        $to = $target->qualified();
        if ($argument !== null) {
            throw $this->startError('SP1503', "Argument $argument: cannot convert from '$from' to '$to'", $at);
        }
        if ($target->isClass() && $this->symbolForType($target)?->isInterface() === true) {
            throw $this->startError('SP0266', "Cannot implicitly convert type '$from' to '$to'. An explicit conversion exists (are you missing a cast?)", $at);
        }
        throw $this->startError('SP0029', "Cannot implicitly convert type '$from' to '$to'", $at);
    }

    /**
     * A method group converts to a delegate whose parameters it takes and whose result it gives, as they are or as
     * references (CS0123, CS0407: no int for a Func<long>), not to another type (CS0428); to object only when it is
     * one method, whose delegate type C# infers (CS8917).
     */
    private function requireGroupConversion(Emitted $value, Type $target, Node $at, ?int $argument): void
    {
        $group = $value->group ?? throw new \LogicException('A method group');
        if ($target->kind !== 'closure') {
            $natural = $target->isUnknown() || $target->isObject()
                || in_array($target->class, ['System\\Delegate', 'System\\MulticastDelegate', \SharpPhp\Semantics\Names::RUNTIME_NAMESPACE . '\\System\\Delegate'], true);
            if ($natural && $value->overloads > 1) {
                throw $this->error('SP8917', 'The delegate type could not be inferred.', $at);
            }
            if (!$natural) {
                throw $argument !== null
                    ? $this->error('SP1503', "Argument $argument: cannot convert from 'method group' to '{$target->qualified()}'", $at)
                    : $this->error('SP0428', "Cannot convert method group '{$group->name}' to non-delegate type '{$target->display()}'. Did you intend to invoke the method?", $at);
            }

            return;
        }
        // (The runtime's methods stand for .NET's overloads; generic ones would need their type arguments.)
        if ($group->owner->external || $group->typeParams !== [] || $group->owner->typeParams !== [] || $target->args === []) {
            return;
        }
        $wanted = array_slice($target->args, 0, -1);
        $result = $target->args[array_key_last($target->args)];
        $types = [...$wanted, $result, $group->type, ...array_map(static fn(\SharpPhp\Semantics\ParameterSymbol $p): Type => $p->type, $group->params)];
        if (array_filter($types, static fn(Type $t): bool => self::mentionsTypeParam($t)) !== []) {
            return;
        }
        $fits = count($group->params) === count($wanted);
        foreach ($fits ? $group->params : [] as $i => $param) {
            $fits = $fits && $this->convertsAsDelegate($wanted[$i], $param->type) && $this->sameRefKind($param, $target, $i);
        }
        $returns = $result->kind === 'void' ? $group->type->kind === 'void' : $group->type->kind !== 'void' && $this->convertsAsDelegate($group->type, $result);
        if ($fits && $returns) {
            return;
        }
        throw $this->groupConversionError($group, $target, $at, $argument);
    }

    /**
     * The error of a method group that does not convert to a delegate, as C# reports it: the method that a call with
     * the delegate's parameter types picks has the wrong return type (CS0407) or parameters it takes only by a boxing
     * or a numeric conversion (CS0123, naming it: 'Console.Write(int)' for an Action<short>); with no such method,
     * an argument does not convert (CS1503), or no overload matches (CS0123, naming the group).
     */
    private function groupConversionError(MemberSymbol $group, Type $target, Node $at, ?int $argument): CompileError
    {
        $delegate = $this->delegateDisplayName($target);
        $wanted = array_slice($target->args, 0, -1);
        $result = $target->closureReturn();
        $picked = $this->pickedForDelegate($group, $wanted, $target);
        if ($picked !== null) {
            $fits = true;
            foreach ($picked->params as $i => $param) {
                $fits = $fits && $this->convertsAsDelegate($wanted[$i], $param->type, exactObject: $picked->dynamic !== null);
            }
            if ($fits && !($result->kind === 'void' ? $picked->type->kind === 'void' : $picked->type->kind !== 'void' && $this->convertsAsDelegate($picked->type, $result))) {
                return $this->error('SP0407', "'{$picked->type->display()} {$picked->displayName()}' has the wrong return type", $at);
            }

            return $this->error('SP0123', "No overload for '{$picked->displayName()}' matches delegate '$delegate'", $at);
        }

        return $argument !== null
            ? $this->error('SP1503', "Argument $argument: cannot convert from 'method group' to '{$target->qualified()}'", $at)
            : $this->error('SP0123', "No overload for '{$group->name}' matches delegate '$delegate'", $at);
    }

    /**
     * The method of a group that a call with arguments of $wanted types picks (C#'s overload resolution, for
     * converting the group to a delegate): the one that takes them by implicit conversions and is better than the
     * others for each. Null when none is, or when that is not one method.
     *
     * @param list<Type> $wanted
     */
    private function pickedForDelegate(MemberSymbol $group, array $wanted, ?Type $target = null): ?MemberSymbol
    {
        $applicable = [];
        foreach ($this->signatures->methods($group->owner, $group->name) as $candidate) {
            $fits = $candidate->typeParams === [] && count($candidate->params) === count($wanted);
            foreach ($fits ? $candidate->params : [] as $i => $param) {
                $fits = $fits && $this->sameRefKind($param, $target, $i) && $this->conversions->isImplicit($wanted[$i], $param->type);
            }
            if ($fits) {
                $applicable[] = $candidate;
            }
        }
        foreach ($applicable as $a) {
            $best = true;
            foreach ($applicable as $b) {
                if ($a === $b) {
                    continue;
                }
                $better = false;
                foreach ($a->params as $i => $param) {
                    $comparison = $this->betterConversion($wanted[$i], $param->type, $b->params[$i]->type);
                    $best = $best && $comparison >= 0;
                    $better = $better || $comparison > 0;
                }
                $best = $best && $better;
            }
            if ($best) {
                return $a;
            }
        }

        return null;
    }

    /**
     * A method group of a runtime method with .NET's overloads as a delegate: the overload whose parameters the
     * delegate's are (list.ForEach(Console.Write) is Write(int) for an Action<int>), so the group is of the delegate's
     * type; SP0123 when none is. Null for other groups.
     */
    private function runtimeGroupAs(Emitted $value, Type $target, Node $at, ?int $argument): ?Emitted
    {
        $group = $value->group;
        if ($group === null || !$group->owner->external || $target->kind !== 'closure' || $target->args === [] || $group->typeParams !== [] || $group->dynamic === null) {
            return null;
        }
        $wanted = array_slice($target->args, 0, -1);
        $result = $target->args[array_key_last($target->args)];
        foreach ($this->signatures->methods($group->owner, $group->name) as $candidate) {
            $fits = count($candidate->params) === count($wanted) && $candidate->typeParams === [];
            foreach ($fits ? $candidate->params : [] as $i => $param) {
                $fits = $fits && $this->sameRefKind($param, $target, $i) && $this->convertsAsDelegate($wanted[$i], $param->type, exactObject: true);
            }
            $returns = $result->kind === 'void' || ($candidate->type->kind !== 'void' && $this->convertsAsDelegate($candidate->type, $result));
            if ($fits && $returns) {
                $chars = $this->consoleCharsGroup($candidate);

                return $chars !== null ? Emitted::value($chars, $target, \SharpPhp\CodeGen\Prec::LOWEST) : new Emitted($value->code, $target, $value->prec);
            }
        }

        throw $this->groupConversionError($group, $target, $at, $argument);
    }

    /**
     * Whether a method's parameter is passed as the delegate's is: by value, or with the same ref, out or in
     * (delegate bool TryParse(string s, out int value) for int.TryParse).
     */
    private function sameRefKind(\SharpPhp\Semantics\ParameterSymbol $param, ?Type $delegate, int $i): bool
    {
        $kind = in_array($param->modifier, ['ref', 'out', 'in'], true) ? (string) $param->modifier : '';

        return $kind === ($delegate?->delegateShape()['refs'][$i] ?? '');
    }

    /**
     * Console.Write and WriteLine as a delegate of their char[] overloads (Action<char[], int, int> w = Console.Write):
     * a closure that writes the chars, as a call of them does (see argumentsByType()). Null for another overload.
     */
    private function consoleCharsGroup(MemberSymbol $candidate): ?string
    {
        $first = $candidate->params[0] ?? null;
        if ($first === null || strcasecmp($candidate->owner->fqn, \SharpPhp\Semantics\Names::RUNTIME_NAMESPACE . '\\System\\Console') !== 0
            || !$first->type->isArray() || !$first->type->element()->isChar() || !in_array(count($candidate->params), [1, 3], true)) {
            return null;
        }
        $console = $this->runtime('System\\Console');
        $name = $candidate->emittedName();

        return count($candidate->params) === 3
            ? "static fn (\$buffer, \$index, \$count) => $console::$name($console::charRange(\$buffer, \$index, \$count))"
            : "static fn (\$buffer) => $console::$name(\\implode('', \$buffer->items ?? []))";
    }

    /** What a delegate's parameter or result may be for a method's: the same type, or a reference type it converts to. */
    private function convertsAsDelegate(Type $from, Type $to, bool $exactObject = false): bool
    {
        // (A PHP number of no known size, of a runtime method's int or float, is an int or a double.)
        $sized = static fn(Type $t): Type => match (true) {
            $t->isInt() && $t->integralName() === Type::UNSIZED => Type::int()->withNullable($t->nullable),
            $t->kind === 'float' && $t->floatingName() === Type::UNSIZED => Type::float()->withNullable($t->nullable),
            default => $t,
        };
        [$from, $to] = [$sized($from), $sized($to)];
        if ($this->signatures->identity($from) === $this->signatures->identity($to)) {
            return true;
        }
        // $exactObject: $to is .NET's own object (a parameter of a runtime method's C# overload), which takes a
        // reference only: an Action<Guid> is no Console.Write(object?), which would box. (Elsewhere the runtime
        // library's "mixed" stands for any type.)
        if ($exactObject && $to->isObject() && !$from->isUnknown()) {
            return !$this->isValueType($from);
        }
        if ($from->isUnknown() || $to->isUnknown()) {
            return true;
        }

        return !$this->isValueType($from) && !$this->isValueType($to) && $this->conversions->isImplicit($from, $to);
    }

    /** Whether a type parameter is in $type (T, List<T>, Func<T, int>). */
    private static function mentionsTypeParam(Type $type): bool
    {
        if ($type->kind === 'typeparam') {
            return true;
        }
        foreach ($type->args as $arg) {
            if (self::mentionsTypeParam($arg)) {
                return true;
            }
        }

        return false;
    }

    private function conversionError(Emitted $value, Type $target, Node $at, ?int $argument): \SharpPhp\Compiler\CompileError
    {
        // A declared delegate (Summer) and an anonymous one (var f = Sum of Sum(params int[] xs)) by their names.
        $from = $value->type->delegateShape() !== null ? $this->delegateDisplayName($value->type) : $value->type->qualified();
        $to = $target->delegateShape() !== null ? $this->delegateDisplayName($target) : $target->qualified();

        return match (true) {
            $argument !== null => $this->startError('SP1503', "Argument $argument: cannot convert from '$from' to '$to'", $at),
            $value->type->isNull() => $this->startError('SP0037', "Cannot convert null to '{$target->display()}' because it is a non-nullable value type", $at),
            $this->conversions->isExplicit($value->type, $target) => $this->startError('SP0266', "Cannot implicitly convert type '$from' to '$to'. An explicit conversion exists (are you missing a cast?)", $at),
            default => $this->startError('SP0029', "Cannot implicitly convert type '$from' to '$to'", $at),
        };
    }
}
