<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Semantics\Type;

/**
 * C#'s numeric arithmetic on PHP's numbers: numeric promotion, integers of 8 to 64 bits that wrap (unchecked) or
 * throw (checked) on overflow, and float results rounded to single precision.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsArithmetic
{
    /**
     * The type of arithmetic on two integers, as C#'s binary numeric promotion: int unless an operand is
     * long (long), ulong (ulong), or uint (uint; long with a signed operand). byte, short, char: int.
     */
    private static function promotedIntegral(Type $a, Type $b): Type
    {
        $names = [$a->kind === 'int' ? $a->integralName() : 'int', $b->kind === 'int' ? $b->integralName() : 'int'];
        if (in_array(Type::UNSIZED, $names, true)) {
            return Type::integral(Type::UNSIZED);
        }

        return match (true) {
            in_array('ulong', $names, true) => Type::integral('ulong'),
            in_array('long', $names, true) => Type::integral('long'),
            in_array('uint', $names, true) => array_diff($names, ['uint', 'byte', 'ushort']) === [] ? Type::integral('uint') : Type::integral('long'),
            default => Type::int(),
        };
    }

    /**
     * The type of arithmetic with a double, float or decimal operand, as C#'s numeric promotion: double
     * when one is a double, else float when one is a float, decimal with integers. A decimal with a double
     * or a float is CS0019 (there is no implicit conversion between them).
     */
    private function promotedFloating(Type $l, Type $r, string $op, \SharpPhp\Syntax\Node $at): Type
    {
        $names = [$l->isFloat() ? $l->floatingName() : 'integral', $r->isFloat() ? $r->floatingName() : 'integral'];
        if (in_array('decimal', $names, true) && (in_array('double', $names, true) || in_array('float', $names, true))
            && $l->isNumeric() && $r->isNumeric()) {
            throw $this->error('SP0019', "Operator '$op' cannot be applied to operands of type '{$l->describe()}' and '{$r->describe()}'", $at);
        }
        foreach (['decimal', 'double', Type::UNSIZED, 'float'] as $name) {
            if (in_array($name, $names, true)) {
                return $name === Type::UNSIZED ? Type::float() : Type::floating($name);
            }
        }

        return Type::float();
    }

    /** Integral types smaller than PHP's int (or unsigned): what C# stores in them wraps around. */
    private const NARROW_INTEGRALS = ['sbyte', 'byte', 'short', 'ushort', 'uint'];

    /**
     * A number cut to an integral type as C# does without overflow checks: (byte)300 is 44, (int)x of a
     * long keeps its low 32 bits. Types of 64 bits (and unknown sizes) are PHP's int already.
     */
    private function narrowed(Emitted $value, Type $target): Emitted
    {
        $name = $target->integralName();
        if (in_array($name, ['long', 'ulong', Type::UNSIZED], true)) {
            return new Emitted($value->code, $target, $value->prec);
        }

        return Emitted::value($this->runtime('Op') . ($this->overflow === true ? '::checked(' : '::narrow(') . $value->code . ", '$name')", $target);
    }

    /**
     * Integer arithmetic in checked (an overflow throws) or unchecked (it wraps) code.
     *
     * @template R
     * @param callable(): R $emit
     * @return R
     */
    private function withOverflow(bool $checked, callable $emit): mixed
    {
        $outer = $this->overflow;
        $this->overflow = $checked;
        try {
            return $emit();
        } finally {
            $this->overflow = $outer;
        }
    }

    /** A variable that a for statement steps while a condition keeps it in range: its ++ cannot overflow. */
    private ?string $boundedStep = null;

    /**
     * int and long arithmetic outside checked and unchecked: it wraps, as in C# (int.MaxValue + 1 is int.MinValue);
     * constants that overflow are CS0220. PHP's integers have 64 bits, so an expression of ints is computed as it is
     * and cut to 32 bits once, (a * 31 + b) << 32 >> 32, while its value fits 62 bits; a long is computed by PHP,
     * and again by Op::wrapLong() when PHP made a float of it.
     */
    private function wrapped(string $op, Emitted $l, Emitted $r, Emitted $result, \SharpPhp\Syntax\Node $at): Emitted
    {
        $type = $result->type->integralName();
        if (!in_array($type, ['int', 'uint', 'long', 'ulong'], true) || $l->type->isChar() || $r->type->isChar()) {
            return $result; // an integer of PHP code, whose size the compiler does not know
        }
        // Constants are computed by the compiler: int.MaxValue + 1 is CS0220.
        if ($l->intValue !== null && $r->intValue !== null) {
            try {
                $constant = \SharpPhp\Runtime\Op::checked(match ($op) {
                    '+' => $l->intValue + $r->intValue,
                    '-' => $l->intValue - $r->intValue,
                    default => $l->intValue * $r->intValue,
                }, $type);
            } catch (\SharpPhp\Runtime\System\OverflowException) {
                throw $this->error('SP0220', 'The operation overflows at compile time in checked mode', $at);
            }

            return new Emitted($result->code, $result->type, $result->prec, intValue: $constant);
        }
        $runtime = $this->runtime('Op');
        if ($type === 'uint') {
            return $op === '*'
                ? Emitted::value("$runtime::wrapLong({$l->code}, '*', {$r->code}) & 4294967295", $result->type, Prec::BAND)
                : Emitted::value($this->wrap($result, Prec::BAND + 1) . ' & 4294967295', $result->type, Prec::BAND);
        }
        if ($type === 'int') {
            // The operands as they are before their own wrap, while the whole fits PHP's integer.
            $bitsOf = static fn (Emitted $v): int => $v->intValue !== null ? strlen(decbin(abs($v->intValue))) : 31;
            /** @return array{0: Emitted, 1: int}|null the operand before its wrap, and its bits */
            $open = static fn (Emitted $v): ?array => $v->lazy !== null && $v->lazy[2] === null && $v->type->isInt() && !$v->type->nullable && $v->type->integralName() === 'int'
                ? [$v->lazy[0], $v->lazy[1]]
                : null;
            [$lo, $ro] = [$open($l), $open($r)];
            $lb = $lo[1] ?? $bitsOf($l);
            $rb = $ro[1] ?? $bitsOf($r);
            $bits = $op === '*' ? $lb + $rb : max($lb, $rb) + 1;
            $native = $result;
            if ($bits <= 62 && ($lo !== null || $ro !== null)) {
                $native = $this->uncheckedOperation($op, $lo[0] ?? $l, $ro[0] ?? $r, $at);
            } else {
                $bits = $op === '*' ? $bitsOf($l) + $bitsOf($r) : max($bitsOf($l), $bitsOf($r)) + 1;
            }
            $wrapped = Emitted::value($this->wrap($native, Prec::SHIFT + 1) . ' << 32 >> 32', $result->type, Prec::SHIFT);
            $wrapped->lazy = [$native, $bits, null];

            return $wrapped;
        }
        // A long: PHP's result, unless it is a float; then the operands again, exactly.
        if ($this->fn === null) {
            return Emitted::value("$runtime::wrapLong({$l->code}, '$op', {$r->code})", $result->type);
        }
        $operand = function (Emitted $v): array {
            $isLong = $v->type->isInt() && !$v->type->nullable && in_array($v->type->integralName(), ['long', 'ulong'], true);
            if ($v->lazy !== null && $v->lazy[2] !== null && $isLong) {
                return [$v->lazy[0], $v->lazy[2]];
            }
            if ($v->isSimple() || $v->intValue !== null || preg_match('/^-?\d+$/', $v->code) === 1) {
                return [$v, $v->code];
            }
            $temp = $this->currentFunction()->temp();

            return [Emitted::value("($temp = {$v->code})", $v->type), $temp];
        };
        [$ln, $lx] = $operand($l);
        [$rn, $rx] = $operand($r);
        $native = $this->uncheckedOperation($op, $ln, $rn, $at);
        $exact = "$runtime::wrapLong($lx, '$op', $rx)";
        $temp = $this->currentFunction()->temp();
        $wrapped = Emitted::value("(\\is_int($temp = {$native->code}) ? $temp : $exact)", $result->type);
        $wrapped->lazy = [$native, 0, $exact];

        return $wrapped;
    }

    /** A float (System.Single) result is rounded to single precision, as C# computes float arithmetic. */
    private function singleRounded(Emitted $value): Emitted
    {
        return $value->type->kind === 'float' && $value->type->floatingName() === 'float'
            ? Emitted::value($this->runtime('Op') . "::single({$value->code})", $value->type)
            : $value;
    }
}
