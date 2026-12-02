<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\IntegerParser;

/**
 * System.UInt16 (C# ushort). Stored as a PHP int.
 */
final class UInt16
{
    public const int MaxValue = 65535;
    public const int MinValue = 0;

    /**
     * ushort.Parse(" 42 "): an optional sign and digits, with spaces, tabs or line breaks around (no group separators or
     * decimals); FormatException otherwise, OverflowException outside 0 to 65535 ("-0" is 0).
     */
    public static function parse(string $s): int
    {
        if (Globalization\CultureInfo::otherNumbers() !== null) {
            return self::parseStyle($s);
        }
        return IntegerParser::parse($s, self::MinValue, self::MaxValue, 'a UInt16');
    }

    /** @param-out int $result */
    public static function tryParse(?string $s, ?int &$result): bool
    {
        if (Globalization\CultureInfo::otherNumbers() !== null) {
            return self::tryParseStyle($s, $result);
        }
        return IntegerParser::tryParse($s, $result, self::MinValue, self::MaxValue);
    }

    /** ushort.CreateChecked(value): the number, or an OverflowException when it does not fit. */
    public static function createChecked(int|float $value): int
    {
        return (int) \SharpPhp\Runtime\Numbers::type('ushort')->createChecked($value);
    }

    /** ushort.CreateSaturating(value): the number, or the nearest one that fits. */
    public static function createSaturating(int|float $value): int
    {
        return (int) \SharpPhp\Runtime\Numbers::type('ushort')->createSaturating($value);
    }

    /** ushort.CreateTruncating(value): the low bits of the number. */
    public static function createTruncating(int|float $value): int
    {
        return (int) \SharpPhp\Runtime\Numbers::type('ushort')->createTruncating($value);
    }

    /** ushort.Max(x, y): the larger of the two. */
    public static function max(int $x, int $y): int
    {
        return max($x, $y);
    }

    /** ushort.Min(x, y): the smaller of the two. */
    public static function min(int $x, int $y): int
    {
        return min($x, $y);
    }

    /** ushort.Clamp(value, min, max): the value, or the bound it is beyond. */
    public static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }

    /** ushort.IsEvenInteger(value): whether it is even. */
    public static function isEvenInteger(int $value): bool
    {
        return $value % 2 === 0;
    }

    /** ushort.IsOddInteger(value): whether it is odd. */
    public static function isOddInteger(int $value): bool
    {
        return $value % 2 !== 0;
    }

    /** ushort.Sign(value): -1, 0 or 1. */
    public static function sign(int $value): int
    {
        return $value <=> 0;
    }

    /** ushort.IsNegative(value): whether it is below zero. */
    public static function isNegative(int $value): bool
    {
        return $value < 0;
    }

    /** ushort.IsPositive(value): whether it is zero or above. */
    public static function isPositive(int $value): bool
    {
        return $value >= 0;
    }

    /**
     * ushort.Parse(text, NumberStyles.HexNumber): what the styles allow.
     *
     * @internal
     */
    public static function parseStyle(string $s, ?Globalization\NumberStyles $style = null): int
    {
        return (int) \SharpPhp\Runtime\NumberReader::parse($s, 'ushort', $style);
    }

    /**
     * ushort.TryParse(text, NumberStyles.HexNumber, null, out number): what the styles allow.
     *
     * @internal
     * @param-out int $result
     */
    public static function tryParseStyle(?string $s, ?int &$result, ?Globalization\NumberStyles $style = null): bool
    {
        $found = \SharpPhp\Runtime\NumberReader::tryParse($s, $value, 'ushort', $style);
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
