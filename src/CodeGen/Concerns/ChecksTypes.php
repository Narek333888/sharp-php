<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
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
        }
        $isZero = $value->type->isInt() && $value->intValue === 0;
        // byte b = 200: an int constant converts to a smaller integral type that holds it (CS0031 otherwise).
        if ($value->type->isInt() && $value->intValue !== null && $target->kind === 'int'
            && !$this->conversions->isImplicit($value->type, $target) && $value->type->integralName() === 'int') {
            [$min, $max] = Type::INTEGRAL_RANGES[$target->integralName()] ?? [PHP_INT_MIN, PHP_INT_MAX];
            if ($value->intValue < $min || $value->intValue > $max) {
                throw $this->error('SP0031', "Constant value '{$value->intValue}' cannot be converted to a '{$target->withNullable(false)->display()}'", $at);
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
            return Emitted::value($this->classRef((string) $target->class) . '::from(0)', $target->withNullable(false));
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
            $fits = $fits && $this->convertsAsDelegate($wanted[$i], $param->type);
        }
        $returns = $result->kind === 'void' ? $group->type->kind === 'void' : $group->type->kind !== 'void' && $this->convertsAsDelegate($group->type, $result);
        if ($fits && $returns) {
            return;
        }
        $delegate = $this->delegateDisplayName($target);
        throw match (true) {
            $argument !== null => $this->error('SP1503', "Argument $argument: cannot convert from 'method group' to '$delegate'", $at),
            $fits => $this->error('SP0407', "'{$group->type->display()} {$group->displayName()}' has the wrong return type", $at),
            default => $this->error('SP0123', "No overload for '{$group->name}' matches delegate '$delegate'", $at),
        };
    }

    /** What a delegate's parameter or result may be for a method's: the same type, or a reference type it converts to. */
    private function convertsAsDelegate(Type $from, Type $to): bool
    {
        if ($from->isUnknown() || $to->isUnknown() || $this->signatures->identity($from) === $this->signatures->identity($to)) {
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
