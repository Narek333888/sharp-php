<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;

/**
 * System.Single (float): a 32-bit floating-point number. Its values are PHP floats rounded to single
 * precision (16777217f is 16777216).
 */
final class Single
{
    public const float MaxValue = 3.4028234663852886E+38;
    public const float MinValue = -3.4028234663852886E+38;
    /** The smallest positive float (a subnormal one). */
    public const float Epsilon = 1.401298464324817E-45;
    public const float NaN = NAN;
    public const float PositiveInfinity = INF;
    public const float NegativeInfinity = -INF;

    /** As double.Parse, then rounded to single precision. */
    public static function parse(string $s): float
    {
        if (Globalization\CultureInfo::otherNumbers() !== null) {
            return self::parseStyle($s);
        }
        return (float) Op::single(Double::parse($s));
    }

    /** @param-out float $result */
    public static function tryParse(?string $s, ?float &$result): bool
    {
        if (Globalization\CultureInfo::otherNumbers() !== null) {
            return self::tryParseStyle($s, $result);
        }
        $ok = Double::tryParse($s, $value);
        $result = (float) Op::single($value);

        return $ok;
    }

    /** float.IsNaN(x): true only for NaN; test with it, as x == float.NaN is false even when x is NaN. */
    public static function isNaN(float $value): bool
    {
        return is_nan($value);
    }

    /** float.IsInfinity(x): true for PositiveInfinity and NegativeInfinity, false for NaN. */
    public static function isInfinity(float $value): bool
    {
        return is_infinite($value);
    }

    /** float.IsPositiveInfinity(x): true only for PositiveInfinity (not for NegativeInfinity or NaN). */
    public static function isPositiveInfinity(float $value): bool
    {
        return $value === INF;
    }

    /** float.IsNegativeInfinity(x): true only for NegativeInfinity (not for PositiveInfinity or NaN). */
    public static function isNegativeInfinity(float $value): bool
    {
        return $value === -INF;
    }

    /** float.IsFinite(x): true unless x is NaN or an infinity. */
    public static function isFinite(float $value): bool
    {
        return is_finite($value);
    }

    /** float.CreateChecked(value): the number, or an OverflowException when it does not fit. */
    public static function createChecked(int|float $value): float
    {
        return (float) \SharpPhp\Runtime\Numbers::type('float')->createChecked($value);
    }

    /** float.CreateSaturating(value): the number, or the nearest one that fits. */
    public static function createSaturating(int|float $value): float
    {
        return (float) \SharpPhp\Runtime\Numbers::type('float')->createSaturating($value);
    }

    /** float.CreateTruncating(value): the low bits of the number. */
    public static function createTruncating(int|float $value): float
    {
        return (float) \SharpPhp\Runtime\Numbers::type('float')->createTruncating($value);
    }

    /** float.Max(x, y): the larger of the two. */
    public static function max(float $x, float $y): float
    {
        return max($x, $y);
    }

    /** float.Min(x, y): the smaller of the two. */
    public static function min(float $x, float $y): float
    {
        return min($x, $y);
    }

    /** float.Clamp(value, min, max): the value, or the bound it is beyond. */
    public static function clamp(float $value, float $min, float $max): float
    {
        return max($min, min($max, $value));
    }

    /** float.Abs(value): without its sign. */
    public static function abs(float $value): float
    {
        return abs($value);
    }

    /** float.Sign(value): -1, 0 or 1. */
    public static function sign(float $value): int
    {
        return $value <=> 0;
    }

    /** float.IsNegative(value): whether its sign bit is set, as .NET reads it: true for -0.0, and for float.NaN too. */
    public static function isNegative(float $value): bool
    {
        return is_nan($value) || $value < 0 || ($value == 0.0 && fdiv(1.0, $value) < 0);
    }

    /** float.IsPositive(value): whether its sign bit is not set: false for -0.0 and for float.NaN. */
    public static function isPositive(float $value): bool
    {
        return !self::isNegative($value);
    }

    /**
     * float.Parse(text, NumberStyles.HexNumber): what the styles allow.
     *
     * @internal
     */
    public static function parseStyle(string $s, ?Globalization\NumberStyles $style = null): float
    {
        return (float) \SharpPhp\Runtime\NumberReader::parse($s, 'float', $style);
    }

    /**
     * float.TryParse(text, NumberStyles.HexNumber, null, out number): what the styles allow.
     *
     * @internal
     * @param-out float $result
     */
    public static function tryParseStyle(?string $s, ?float &$result, ?Globalization\NumberStyles $style = null): bool
    {
        $found = \SharpPhp\Runtime\NumberReader::tryParse($s, $value, 'float', $style);
        $result = (float) $value;

        return $found;
    }
}
