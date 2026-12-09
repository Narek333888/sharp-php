<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Double (also used for float and decimal).
 */
final class Double
{
    public const float MaxValue = PHP_FLOAT_MAX;
    public const float MinValue = -PHP_FLOAT_MAX;
    /** The smallest positive double (a subnormal one), as .NET's; PHP_FLOAT_MIN is the smallest normal one. */
    public const float Epsilon = 4.9406564584124654E-324;
    public const float NaN = NAN;
    public const float PositiveInfinity = INF;
    public const float NegativeInfinity = -INF;

    /**
     * As .NET's double.Parse (NumberStyles.Float | AllowThousands, en-US): white space around, a leading
     * sign, group separators in the integer part ("1,234.5"), an exponent, "NaN", "∞" and "-∞".
     */
    public static function parse(string $s): float
    {
        if (Globalization\CultureInfo::otherNumbers() !== null) {
            return self::parseStyle($s);
        }
        return self::read($s) ?? throw new FormatException("The input string '$s' was not in a correct format.");
    }

    /** @param-out float $result */
    public static function tryParse(?string $s, ?float &$result): bool
    {
        if (Globalization\CultureInfo::otherNumbers() !== null) {
            return self::tryParseStyle($s, $result);
        }
        $value = $s === null ? null : self::read($s);
        $result = $value ?? 0.0;

        return $value !== null;
    }

    private static function read(string $s): ?float
    {
        $s = trim($s, " \t\n\r\v\f");
        switch ($s) {
            case 'NaN':
                return NAN;
            case '∞':
            case '+∞':
                return INF;
            case '-∞':
                return -INF;
        }
        if (preg_match('/^[+-]?(?:\d[\d,]*(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/', $s) !== 1) {
            return null;
        }
        $value = (float) str_replace(',', '', $s);

        return is_finite($value) ? $value : ($value > 0 ? INF : -INF);
    }

    /** double.IsNaN(x): true only for NaN; test with it, as x == double.NaN is false even when x is NaN. */
    public static function isNaN(float $value): bool
    {
        return is_nan($value);
    }

    /** double.IsInfinity(x): true for PositiveInfinity and NegativeInfinity, false for NaN. */
    public static function isInfinity(float $value): bool
    {
        return is_infinite($value);
    }

    /** double.IsPositiveInfinity(x) */
    public static function isPositiveInfinity(float $value): bool
    {
        return is_infinite($value) && $value > 0;
    }

    /** double.IsNegativeInfinity(x) */
    public static function isNegativeInfinity(float $value): bool
    {
        return is_infinite($value) && $value < 0;
    }

    /** double.IsFinite(x): false for an infinity and for NaN */
    public static function isFinite(float $value): bool
    {
        return is_finite($value);
    }

    /** double.CreateChecked(value): the number, or an OverflowException when it does not fit. */
    public static function createChecked(int|float $value): float
    {
        return (float) \SharpPhp\Runtime\Numbers::type('double')->createChecked($value);
    }

    /** double.CreateSaturating(value): the number, or the nearest one that fits. */
    public static function createSaturating(int|float $value): float
    {
        return (float) \SharpPhp\Runtime\Numbers::type('double')->createSaturating($value);
    }

    /** double.CreateTruncating(value): the low bits of the number. */
    public static function createTruncating(int|float $value): float
    {
        return (float) \SharpPhp\Runtime\Numbers::type('double')->createTruncating($value);
    }

    /** double.Max(x, y): the larger of the two. */
    public static function max(float $x, float $y): float
    {
        return max($x, $y);
    }

    /** double.Min(x, y): the smaller of the two. */
    public static function min(float $x, float $y): float
    {
        return min($x, $y);
    }

    /** double.Clamp(value, min, max): the value, or the bound it is beyond. */
    public static function clamp(float $value, float $min, float $max): float
    {
        return max($min, min($max, $value));
    }

    /** double.Abs(value): without its sign. */
    public static function abs(float $value): float
    {
        return abs($value);
    }

    /** double.Sign(value): -1, 0 or 1. */
    public static function sign(float $value): int
    {
        return $value <=> 0;
    }

    /** double.IsNegative(value): whether its sign bit is set, as .NET reads it: true for -0.0, and for double.NaN too. */
    public static function isNegative(float $value): bool
    {
        return is_nan($value) || $value < 0 || ($value == 0.0 && fdiv(1.0, $value) < 0);
    }

    /** double.IsPositive(value): whether its sign bit is not set: false for -0.0 and for double.NaN. */
    public static function isPositive(float $value): bool
    {
        return !self::isNegative($value);
    }

    /**
     * double.Parse(text, NumberStyles.HexNumber): what the styles allow.
     *
     * @internal
     */
    public static function parseStyle(string $s, ?Globalization\NumberStyles $style = null): float
    {
        return (float) \SharpPhp\Runtime\NumberReader::parse($s, 'double', $style);
    }

    /**
     * double.TryParse(text, NumberStyles.HexNumber, null, out number): what the styles allow.
     *
     * @internal
     * @param-out float $result
     */
    public static function tryParseStyle(?string $s, ?float &$result, ?Globalization\NumberStyles $style = null): bool
    {
        $found = \SharpPhp\Runtime\NumberReader::tryParse($s, $value, 'double', $style);
        $result = (float) $value;

        return $found;
    }
}
