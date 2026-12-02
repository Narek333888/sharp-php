<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Decimal. Its values are PHP floats (doubles): see the README's notes on decimal.
 */
final class Decimal
{
    /** 79228162514264337593543950335, as near as a double comes. */
    public const float MaxValue = 7.922816251426434E+28;
    public const float MinValue = -7.922816251426434E+28;
    public const float One = 1.0;
    public const float Zero = 0.0;
    public const float MinusOne = -1.0;

    /**
     * As .NET's decimal.Parse (NumberStyles.Number, en-US): white space around, a leading sign, group
     * separators in the integer part ("1,234.50"); no exponent.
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
        if (preg_match('/^[+-]?(?:\d[\d,]*(?:\.\d*)?|\.\d+)$/', $s) !== 1) {
            return null;
        }
        $value = (float) str_replace(',', '', $s);
        if (abs($value) > self::MaxValue) {
            throw new OverflowException('Value was either too large or too small for a Decimal.');
        }

        return $value;
    }

    /** decimal.CreateChecked(value): the number, or an OverflowException when it does not fit. */
    public static function createChecked(int|float $value): float
    {
        return (float) \SharpPhp\Runtime\Numbers::type('decimal')->createChecked($value);
    }

    /** decimal.CreateSaturating(value): the number, or the nearest one that fits. */
    public static function createSaturating(int|float $value): float
    {
        return (float) \SharpPhp\Runtime\Numbers::type('decimal')->createSaturating($value);
    }

    /** decimal.CreateTruncating(value): the low bits of the number. */
    public static function createTruncating(int|float $value): float
    {
        return (float) \SharpPhp\Runtime\Numbers::type('decimal')->createTruncating($value);
    }

    /** decimal.Max(x, y): the larger of the two. */
    public static function max(float $x, float $y): float
    {
        return max($x, $y);
    }

    /** decimal.Min(x, y): the smaller of the two. */
    public static function min(float $x, float $y): float
    {
        return min($x, $y);
    }

    /** decimal.Clamp(value, min, max): the value, or the bound it is beyond. */
    public static function clamp(float $value, float $min, float $max): float
    {
        return max($min, min($max, $value));
    }

    /** decimal.Abs(value): without its sign. */
    public static function abs(float $value): float
    {
        return abs($value);
    }

    /** decimal.Sign(value): -1, 0 or 1. */
    public static function sign(float $value): int
    {
        return $value <=> 0;
    }

    /** decimal.IsNegative(value): whether it is below zero. */
    public static function isNegative(float $value): bool
    {
        return $value < 0;
    }

    /** decimal.IsPositive(value): whether it is zero or above. */
    public static function isPositive(float $value): bool
    {
        return $value >= 0;
    }

    /**
     * decimal.Parse(text, NumberStyles.HexNumber): what the styles allow.
     *
     * @internal
     */
    public static function parseStyle(string $s, ?Globalization\NumberStyles $style = null): float
    {
        return (float) \SharpPhp\Runtime\NumberReader::parse($s, 'decimal', $style);
    }

    /**
     * decimal.TryParse(text, NumberStyles.HexNumber, null, out number): what the styles allow.
     *
     * @internal
     * @param-out float $result
     */
    public static function tryParseStyle(?string $s, ?float &$result, ?Globalization\NumberStyles $style = null): bool
    {
        $found = \SharpPhp\Runtime\NumberReader::tryParse($s, $value, 'decimal', $style);
        $result = (float) $value;

        return $found;
    }
}
