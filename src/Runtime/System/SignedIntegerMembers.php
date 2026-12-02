<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * The static members that only the signed integer types of .NET have (System.SByte, Int16, Int32, Int64), as they
 * compute them: MinValue has no positive counterpart, so Abs(MinValue) throws and MaxMagnitude takes it as the
 * largest. "self" in the docblocks is the type (a long for Int64).
 *
 * @internal
 */
trait SignedIntegerMembers
{
    /**
     * Abs(value): without its sign; OverflowException for MinValue.
     *
     * @sharp-return self
     * @sharp-param self $value
     */
    public static function abs(int $value): int
    {
        return $value === self::MinValue ? throw self::negatingMinValue() : abs($value);
    }

    /**
     * CopySign(value, sign): the value with the sign of the other (zero counts as positive); OverflowException when
     * MinValue is to be positive.
     *
     * @sharp-return self
     * @sharp-param self $value
     * @sharp-param self $sign
     */
    public static function copySign(int $value, int $sign): int
    {
        if ($value === self::MinValue) {
            return $sign >= 0 ? throw self::negatingMinValue() : $value;
        }

        return $sign >= 0 ? abs($value) : -abs($value);
    }

    /**
     * MaxMagnitude(x, y): the one further from zero; MinValue is, and of two as far the positive one.
     *
     * @sharp-return self
     * @sharp-param self $x
     * @sharp-param self $y
     */
    public static function maxMagnitude(int $x, int $y): int
    {
        if ($x === self::MinValue || $y === self::MinValue) {
            return $x === self::MinValue ? $x : $y;
        }

        return match (abs($x) <=> abs($y)) {
            1 => $x,
            0 => $x < 0 ? $y : $x,
            default => $y,
        };
    }

    /**
     * MinMagnitude(x, y): the one nearer to zero; of two as near the negative one.
     *
     * @sharp-return self
     * @sharp-param self $x
     * @sharp-param self $y
     */
    public static function minMagnitude(int $x, int $y): int
    {
        if ($x === self::MinValue || $y === self::MinValue) {
            return $x === self::MinValue ? $y : $x;
        }

        return match (abs($x) <=> abs($y)) {
            -1 => $x,
            0 => $x < 0 ? $x : $y,
            default => $y,
        };
    }

    /**
     * IsNegative(value): whether it is below zero.
     *
     * @sharp-param self $value
     */
    public static function isNegative(int $value): bool
    {
        return $value < 0;
    }

    /**
     * IsPositive(value): whether it is zero or above.
     *
     * @sharp-param self $value
     */
    public static function isPositive(int $value): bool
    {
        return $value >= 0;
    }

    private static function negatingMinValue(): OverflowException
    {
        return new OverflowException('Negating the minimum value of a twos complement number is invalid.');
    }
}
