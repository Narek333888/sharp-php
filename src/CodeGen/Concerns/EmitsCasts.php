<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\AsExpr;
use SharpPhp\Syntax\CastExpr;
use SharpPhp\Syntax\Node;

/**
 * Conversions and casts: (T)x with C#'s explicit conversions, as, and the conversions between chars, ints and
 * enums that C# makes implicitly.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsCasts
{
    /**
     * (T)x, C#'s explicit conversions: an object (unknown type) to a number, bool or char is checked at run time
     * (Op::cast()); an integer is narrowed by wrapping (Op::narrow()), a double truncated and saturated
     * (Op::truncate()), a constant folded, or SP0221 when out of range; an enum to its value, a number to an enum
     * (`E::from()`); (float) rounds to single precision; an int to a char by its code; to string only a reference
     * conversion (SP0030 otherwise); to a class nothing for an upcast, else a checked Op::cast().
     */
    private function cast(CastExpr $e): Emitted
    {
        $target = $this->resolveType($e->type);

        return $this->castValue($this->expr($e->expr, $target), $target, $e);
    }

    /** $value converted to $target by C#'s explicit conversion: a cast, or the elements of foreach (T x in xs). */
    /**
     * A cast from or to a T of the program without constraints: to and from object, dynamic, an interface and T itself
     * only, as in C# (SP0030: (int)t, (T)5; (int)(object)t is the way).
     */
    private function requireParamCast(Type $source, Type $target, Node $e): void
    {
        $open = fn(Type $t): bool => $t->kind === 'mixed' || $t->isNull() || ($t->isClass() && $this->symbolForType($t)?->isInterface() === true)
            || ($t->kind === 'typeparam' && !isset($this->typeParamsInScope()[(string) $t->param]));
        foreach ([[$source, $target], [$target, $source]] as [$param, $other]) {
            if ($this->isUnconstrainedParam($param) && !$open($other) && !($other->kind === 'typeparam' && $other->param === $param->param)) {
                throw $this->startError('SP0030', "Cannot convert type '{$source->qualified()}' to '{$target->qualified()}'", $e);
            }
        }
    }

    private function castValue(Emitted $value, Type $target, Node $e): Emitted
    {
        $source = $value->type;
        // (int?)null, and (string)null: null, of that type.
        if ($source->isNull() && ($target->nullable || !$this->isValueType($target)) && $target->kind !== 'typeparam') {
            return Emitted::value('null', $target->withNullable(), Prec::ATOM);
        }
        if ($source->isNull() && $target->kind !== 'typeparam' && !$target->isUnknown()) {
            throw $this->startError('SP0037', "Cannot convert null to '{$target->display()}' because it is a non-nullable value type", $e);
        }
        $this->requireParamCast($source, $target, $e);
        $sourceSymbol = $this->symbolForType($source);
        // (int)decimal.MaxValue: a constant that the type does not hold, C#'s CS0031.
        if ($source->isDecimal() && $target->kind === 'int' && $e instanceof \SharpPhp\Syntax\CastExpr && ($decimal = $this->decimalConstant($e->expr, false)) !== null) {
            $this->requireDecimalFits($decimal, $target, $e);
        }
        // (ReadOnlySpan<int>)span, (Span<int>)array, (ReadOnlySpan<char>)text: the implicit span conversions.
        if (($span = $this->conversions->spanClass($source, $target)) !== null) {
            return Emitted::value($this->spanOf($value, $span)->code, $target);
        }
        if (!$this->conversions->isStandardImplicit($source, $target) && !$this->conversions->isExplicit($source, $target, userDefined: false)
            && ($operator = $this->conversions->userConversion($source, $target, explicit: true)) !== null) {
            return $this->castValue($this->conversionCall($operator, $value, $e), $target, $e);
        }

        // bool converts to nothing, and nothing to bool; text does not convert to numbers: (bool)1, (int)true, (int)"5".
        $number = $target->isInt() || $target->isFloat() || $target->isChar();
        if ((($number || $target->isBool()) && $source->isString())
            || ($number && $source->isBool())
            || ($target->isBool() && ($source->isInt() || $source->isFloat() || $source->isChar() || $sourceSymbol?->isEnum() === true))) {
            throw $this->startError('SP0030', "Cannot convert type '{$source->qualified()}' to '{$target->qualified()}'", $e);
        }

        // (int[])o: checked at run time, as any downcast.
        if ($source->isUnknown() && $target->isArray()) {
            return Emitted::value($this->runtime('Op') . '::cast(' . $value->code . ', ' . PhpLiteral::string($target->withNullable()->runtimeSpec()) . ')', $target);
        }

        // Unboxing (object -> int, ...) is checked at runtime like in C#.
        if ($source->isUnknown() && in_array($target->kind, ['int', 'float', 'bool', 'char'], true)) {
            return Emitted::value($this->runtime('Op') . '::cast(' . $value->code . ', ' . PhpLiteral::string($target->runtimeSpec()) . ')', $target);
        }

        switch ($target->kind) {
            case 'int':
                return $this->castToIntegral($value, $target, $sourceSymbol, $e);
            case 'float':
                // (float)x is rounded to single precision; (double)f and (decimal)d keep the value.
                $plainTarget = $target->withNullable(false);
                if ($source->isFloat() && $source->floatingName() === $plainTarget->floatingName()) {
                    return new Emitted($value->code, $target, $value->prec);
                }
                $double = $source->isFloat() ? $value : Emitted::value('(float) ' . $this->wrap($this->charToInt($value), Prec::UNARY), Type::float(), Prec::UNARY);

                return $plainTarget->floatingName() === 'float'
                    ? Emitted::value($this->runtime('Op') . "::single({$double->code})", $target)
                    : new Emitted($double->code, $target, $double->prec);
            case 'bool':
                return $source->isBool() ? $value : Emitted::value('(bool) ' . $this->wrap($value, Prec::UNARY), Type::bool(), Prec::UNARY);
            case 'char':
                return $source->isChar() ? $value : $this->intToChar($this->charToInt($value));
            case 'string':
                // A reference conversion, as in C#: null stays null, an object must hold a string
                // (InvalidCastException otherwise); numbers and other types have none (CS0030).
                if ($source->isString() || $source->isNull()) {
                    return new Emitted($value->code, $target, $value->prec);
                }
                if ($source->isUnknown() || $source->kind === 'typeparam' || ($sourceSymbol !== null && $sourceSymbol->external && !self::isRuntimeLibrary($sourceSymbol))) {
                    return Emitted::value($this->runtime('Op') . '::cast(' . $value->code . ", 'string')", $target);
                }
                throw $this->startError('SP0030', "Cannot convert type '{$source->qualified()}' to 'string'", $e);
            case 'class':
                $symbol = $this->symbols->find((string) $target->class);
                if ($symbol !== null && $symbol->isEnum() && $source->isNumeric()) {
                    return Emitted::value($this->classRef($symbol->fqn) . '::from(' . $value->code . ')', $target);
                }
                if ($source->isClass() && $this->symbols->isSubtypeOf((string) $source->class, (string) $target->class)) {
                    return Emitted::value($value->code, $target, $value->prec);
                }
                $this->requireReferenceConvertible($source, $target, 'SP0030', $e);
                // (IComparable<string>)o: a number is no IComparable<string>, though it is an IComparable.
                if (isset($target->args[0]) && in_array($target->class, \SharpPhp\Runtime\TypeCheck::PRIMITIVE_INTERFACES, true)) {
                    return Emitted::value($this->runtime('Op') . '::castInterface(' . $value->code . ', ' . $this->classRef((string) $target->class) . '::class, ' . PhpLiteral::string($target->args[0]->runtimeSpec()) . ')', $target);
                }

                return Emitted::value($this->runtime('Op') . '::cast(' . $value->code . ', ' . $this->typeTestOperand($target) . ')', $target);
            case 'iterable':
                // (IList<int>)set: checked as "is IList<int>" is (InvalidCastException), unless it always converts.
                if ((!$source->isUnknown() && $this->conversions->isStandardImplicit($source, $target)) || $source->kind === 'array' || $source->isNull()) {
                    return Emitted::value($value->code, $target, $value->prec);
                }
                $this->requireReferenceConvertible($source, $target, 'SP0030', $e);
                $interface = ($target->isNonGeneric() ? 'Collections.' : '') . $target->collectionInterface();
                $element = $target->isNonGeneric() ? '' : '[' . \SharpPhp\Runtime\TypeName::ofSpec($target->element()->withNullable(false)->runtimeSpec()) . ']';
                $name = 'System.Collections.' . ($target->isNonGeneric() ? $target->collectionInterface() : 'Generic.' . $target->collectionInterface() . '`1' . $element);
                $chars = !$target->isNonGeneric() && $target->element()->isChar() ? ', true' : '';

                return Emitted::value($this->runtime('Op') . '::castSequence(' . $value->code . ', ' . PhpLiteral::string($interface) . ', ' . PhpLiteral::string($name) . $chars . ')', $target);
            default:
                return Emitted::value($value->code, $target, $value->prec);
        }
    }

    /** (int)decimal.MaxValue: a constant decimal cast to an integral type must fit it, C#'s CS0031. */
    private function requireDecimalFits(\SharpPhp\Runtime\System\Decimal $decimal, Type $target, Node $e): void
    {
        $name = $target->integralName() === Type::UNSIZED ? 'int' : $target->integralName();
        [$min, $max] = Type::INTEGRAL_RANGES[$name] ?? [PHP_INT_MIN, PHP_INT_MAX];
        $whole = \SharpPhp\Runtime\System\Decimal::truncate($decimal);
        if (\SharpPhp\Runtime\System\Decimal::compare($whole, \SharpPhp\Runtime\System\Decimal::lit((string) $min)) < 0 || \SharpPhp\Runtime\System\Decimal::compare($whole, \SharpPhp\Runtime\System\Decimal::lit((string) $max)) > 0) {
            throw $this->error('SP0031', "Constant value '{$decimal->invariantText()}' cannot be converted to a '{$target->withNullable(false)->display()}'", $e);
        }
    }

    /**
     * A cast to an integral type: of an integer or a char, a constant checked against the type's range (CS0221) or
     * a value narrowed by wrapping (Op::narrow()); of an enum, its value; of a double, a constant folded (CS0221 out
     * of range), or a value truncated and saturated (Op::truncate(); in checked code Op::checkedTruncate()).
     */
    private function castToIntegral(Emitted $value, Type $target, ?TypeSymbol $sourceSymbol, Node $e): Emitted
    {
        $source = $value->type;
        $plain = $target->withNullable(false);
        if ($source->isInt() || $source->isChar()) {
            $number = $this->charToInt($value);
            // (byte)300 as a constant: C#'s CS0221; (byte)x wraps at run time (unchecked).
            if ($number->intValue !== null) {
                [$min, $max] = Type::INTEGRAL_RANGES[$plain->integralName()] ?? [PHP_INT_MIN, PHP_INT_MAX];
                if ($number->intValue < $min || $number->intValue > $max) {
                    throw $this->error('SP0221', "Constant value '{$number->intValue}' cannot be converted to a '{$plain->display()}' (use 'unchecked' syntax to override)", $e);
                }

                return new Emitted($number->code, $target, $number->prec, intValue: $number->intValue);
            }
            if ($this->conversions->isImplicit($number->type->withNullable(false), $plain)) {
                return new Emitted($number->code, $target, $number->prec);
            }

            return $this->narrowed($number, $plain);
        }
        if ($sourceSymbol !== null && $sourceSymbol->isEnum()) {
            return $this->narrowed(Emitted::value($this->wrap($value, Prec::ATOM) . '->value', Type::int()), $plain);
        }

        // A constant: (int)3.9 is the constant 3; out of the type's range it is C#'s CS0221
        // (also (int)double.NaN, (long)double.MaxValue, (int)float.PositiveInfinity).
        $constant = $source->kind === 'float' ? $this->floatingConstant($value) : null;
        if ($constant !== null) {
            [$min, $max] = Type::INTEGRAL_RANGES[$plain->integralName()] ?? [PHP_INT_MIN, PHP_INT_MAX];
            $whole = $constant < 0 ? ceil($constant) : floor($constant);
            if ($whole < $min || $whole > $max || !is_finite($constant)) {
                // (A float as a float shows: 3.4028235E+38.)
                $shown = $source->param === 'float' ? \SharpPhp\Runtime\Op::singleText($constant) : \SharpPhp\Runtime\Op::shortest($constant);
                throw $this->error('SP0221', "Constant value '$shown' cannot be converted to a '{$plain->display()}' (use 'unchecked' syntax to override)", $e);
            }
            $folded = (int) $whole;

            return new Emitted((string) $folded, $target, $folded < 0 ? Prec::UNARY : Prec::ATOM, intValue: $folded);
        }
        // (int)3.9 is 3; out of range a double saturates (.NET 9): (int)3e10 is int.MaxValue,
        // (uint)-1.0 is 0. byte, short, ... go through int: (byte)300.7 is 44.
        $name = $plain->integralName();
        if ($this->overflow === true && $source->kind === 'float') {
            // checked((int)1e20): OverflowException, as C#'s checked conversion.
            return Emitted::value($this->runtime('Op') . '::checkedTruncate(' . $value->code . ", '" . ($name === Type::UNSIZED ? 'int' : $name) . "')", $target);
        }
        $via = in_array($name, ['long', 'ulong', 'uint'], true) ? $name : 'int';
        $truncated = Emitted::value($this->runtime('Op') . '::truncate(' . $value->code . ", '$via')", $target);

        return in_array($name, self::NARROW_INTEGRALS, true) && $name !== 'uint'
            ? $this->narrowed($truncated, $plain) : $truncated;
    }

    /**
     * (IDisposable)sealedThing, sealedThing as IDisposable: a sealed class or a struct of the program that does not
     * implement the interface is never one (C#'s CS0030, CS0039 for "as"); nor is an interface ever such a class.
     */
    private function requireReferenceConvertible(Type $source, Type $target, string $code, Node $e): void
    {
        $from = $source->isClass() ? $this->symbols->find((string) $source->class) : null;
        $to = $target->isClass() ? $this->symbols->find((string) $target->class) : null;
        $closed = static fn(TypeSymbol $s): bool => !$s->external && ($s->isSealed || $s->isStruct || $s->isStatic) && !$s->isInterface();
        // The collection interfaces (IEnumerable<int>, ICollection) are interfaces too.
        $never = ($target->kind === 'iterable' && $from !== null && $closed($from) && !$this->conversions->isStandardImplicit($source, $target))
            || ($source->kind === 'iterable' && $to !== null && $closed($to) && !$this->conversions->isStandardImplicit($target, $source));
        if (!$never && ($from === null || $to === null || $this->symbols->isSubtypeOf($from->fqn, $to->fqn) || $this->symbols->isSubtypeOf($to->fqn, $from->fqn))) {
            return;
        }
        if ($never || ($to->isInterface() && $closed($from)) || ($from->isInterface() && $closed($to))) {
            throw $this->error($code, "Cannot convert type '{$source->qualified()}' to '{$target->qualified()}'" . ($code === 'SP0039' ? ' via a reference conversion, boxing conversion, unboxing conversion, wrapping conversion, or null type conversion' : ''), $e);
        }
    }

    private function asExpr(AsExpr $e): Emitted
    {
        $value = $this->expr($e->expr);
        $type = $this->resolveType($e->type);
        // as gives null for a value of another type: the type must hold null (CS0077), a T needs a class constraint.
        if ($type->kind === 'typeparam' && isset($this->typeParamsInScope()[(string) $type->param])) {
            $constraints = $this->constraintsOfParam((string) $type->param);
            $isClass = in_array('class', $constraints, true) || in_array('class?', $constraints, true)
                || array_filter($constraints, fn(string|Type $c): bool => $c instanceof Type && $c->isClass() && $this->symbolForType($c)?->isInterface() === false) !== [];
            if (!$isClass) {
                throw $this->error('SP0413', "The type parameter '{$type->param}' cannot be used with the 'as' operator because it does not have a class type constraint nor a 'class' constraint", $e);
            }
        } elseif (!$type->nullable && $this->isValueType($type)) {
            throw $this->error('SP0077', "The as operator must be used with a reference type or nullable type ('{$type->display()}' is a non-nullable value type)", $e);
        }
        $this->requireReferenceConvertible($value->type, $type, 'SP0039', $e);

        $reified = $type->kind === 'typeparam' ? $this->reifiedParam((string) $type->param) : null;

        return Emitted::value(
            $reified !== null ? $this->runtime('Op') . "::asType({$value->code}, $reified)" : $this->runtime('Op') . '::as(' . $value->code . ', ' . $this->typeTestOperand($type) . ')',
            $type->withNullable(),
        );
    }

    /** "Foo::class" for classes, a quoted spec for primitives. */
    private function typeTestOperand(Type $type): string
    {
        return $type->isClass() ? $this->classRef((string) $type->class) . '::class' : PhpLiteral::string($type->runtimeSpec());
    }

    /**
     * The value of a double or float constant: a literal (1.5, -2e10) or a constant of System.Double or
     * System.Single (NaN, PositiveInfinity, NegativeInfinity, MaxValue, MinValue, Epsilon); null otherwise.
     */
    private function floatingConstant(Emitted $value): ?float
    {
        if (is_numeric($value->code)) {
            return (float) $value->code;
        }
        // Double::NaN, \\SharpPhp\\Runtime\\System\\Single::MaxValue: the runtime's constants.
        if (preg_match('/^\\\\?(?:[\\w\\\\]*\\\\)?(Double|Single)::(NaN|PositiveInfinity|NegativeInfinity|MaxValue|MinValue|Epsilon)$/', $value->code, $m) !== 1) {
            return null;
        }
        return (float) constant(Names::RUNTIME_NAMESPACE . '\\System\\' . $m[1] . '::' . $m[2]);
    }

    /** A char used as a number: its UTF-16 code ('A' => 65). Char literals are folded. */
    private function charToInt(Emitted $value): Emitted
    {
        if (!$value->type->isChar()) {
            return $value;
        }
        // A char's code is a ushort (char converts to ushort, int, long ...; arithmetic promotes it to int).
        if ($value->intValue !== null) {
            return new Emitted((string) $value->intValue, Type::integral('ushort'), intValue: $value->intValue);
        }

        return Emitted::value('\\mb_ord(' . $value->code . ')', Type::integral('ushort'));
    }

    /** An int converted to a char: (char)66 => 'B'. */
    private function intToChar(Emitted $value): Emitted
    {
        $code = $value->type->isInt() ? $value->code : '(int) ' . $this->wrap($value, Prec::UNARY);

        return Emitted::value('\\mb_chr(' . $code . ')', Type::char());
    }

    /** An enum used as a number: its underlying value (C# compares enums numerically). */
    private function enumValue(Emitted $value): Emitted
    {
        return $this->conversions->isEnum($value->type)
            ? Emitted::value($this->wrap($value, Prec::ATOM) . '->value', Type::int())
            : $value;
    }
}
