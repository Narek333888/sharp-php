<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\IntegerParser;

/**
 * System.Byte (C# byte). Stored as a PHP int.
 */
final class Byte
{
    public const int MaxValue = 255;
    public const int MinValue = 0;

    /**
     * byte.Parse(" 42 "): an optional sign and digits, with spaces, tabs or line breaks around (no group separators or
     * decimals); FormatException otherwise, OverflowException outside 0 to 255 ("-0" is 0).
     */
    public static function parse(string $s): int
    {
        if (Globalization\CultureInfo::otherNumbers() !== null) {
            return self::parseStyle($s);
        }
        return IntegerParser::parse($s, self::MinValue, self::MaxValue, 'an unsigned byte');
    }

    /** @param-out int $result */
    public static function tryParse(?string $s, ?int &$result): bool
    {
        if (Globalization\CultureInfo::otherNumbers() !== null) {
            return self::tryParseStyle($s, $result);
        }
        return IntegerParser::tryParse($s, $result, self::MinValue, self::MaxValue);
    }

    /** byte.CreateChecked(value): the number, or an OverflowException when it does not fit. */
    public static function createChecked(int|float $value): int
    {
        return (int) \SharpPhp\Runtime\Numbers::type('byte')->createChecked($value);
    }

    /** byte.CreateSaturating(value): the number, or the nearest one that fits. */
    public static function createSaturating(int|float $value): int
    {
        return (int) \SharpPhp\Runtime\Numbers::type('byte')->createSaturating($value);
    }

    /** byte.CreateTruncating(value): the low bits of the number. */
    public static function createTruncating(int|float $value): int
    {
        return (int) \SharpPhp\Runtime\Numbers::type('byte')->createTruncating($value);
    }

    /** byte.Max(x, y): the larger of the two. */
    public static function max(int $x, int $y): int
    {
        return max($x, $y);
    }

    /** byte.Min(x, y): the smaller of the two. */
    public static function min(int $x, int $y): int
    {
        return min($x, $y);
    }

    /** byte.Clamp(value, min, max): the value, or the bound it is beyond. */
    public static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }

    /** byte.IsEvenInteger(value): whether it is even. */
    public static function isEvenInteger(int $value): bool
    {
        return $value % 2 === 0;
    }

    /** byte.IsOddInteger(value): whether it is odd. */
    public static function isOddInteger(int $value): bool
    {
        return $value % 2 !== 0;
    }

    /** byte.Sign(value): -1, 0 or 1. */
    public static function sign(int $value): int
    {
        return $value <=> 0;
    }

    /** byte.IsNegative(value): whether it is below zero. */
    public static function isNegative(int $value): bool
    {
        return $value < 0;
    }

    /** byte.IsPositive(value): whether it is zero or above. */
    public static function isPositive(int $value): bool
    {
        return $value >= 0;
    }

    /**
     * byte.Parse(text, NumberStyles.HexNumber): what the styles allow.
     *
     * @internal
     */
    public static function parseStyle(string $s, ?Globalization\NumberStyles $style = null): int
    {
        return (int) \SharpPhp\Runtime\NumberReader::parse($s, 'byte', $style);
    }

    /**
     * byte.TryParse(text, NumberStyles.HexNumber, null, out number): what the styles allow.
     *
     * @internal
     * @param-out int $result
     */
    public static function tryParseStyle(?string $s, ?int &$result, ?Globalization\NumberStyles $style = null): bool
    {
        $found = \SharpPhp\Runtime\NumberReader::tryParse($s, $value, 'byte', $style);
        $result = (int) $value;

        return $found;
    }

    /**
     * The quotient and the remainder.
     *
     * @sharp-return object{Quotient: int, Remainder: int}
     */
    public static function divRem(int $left, int $right): ValueTuple
    {
        return Math::divRem($left, $right);
    }
}
