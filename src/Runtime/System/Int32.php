<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\IntegerParser;

/**
 * System.Int32 (C# int). Stored as a PHP int.
 */
final class Int32
{
    public const int MaxValue = 2147483647;
    public const int MinValue = -2147483648;

    /**
     * int.Parse(" -42 "): an optional sign and digits, with spaces, tabs or line breaks around (no group separators or
     * decimals); FormatException otherwise, OverflowException outside int's range.
     */
    public static function parse(string $s): int
    {
        if (Globalization\CultureInfo::otherNumbers() !== null) {
            return self::parseStyle($s);
        }
        return IntegerParser::parse($s, self::MinValue, self::MaxValue, 'an Int32');
    }

    /** @param-out int $result */
    public static function tryParse(?string $s, ?int &$result): bool
    {
        if (Globalization\CultureInfo::otherNumbers() !== null) {
            return self::tryParseStyle($s, $result);
        }
        return IntegerParser::tryParse($s, $result, self::MinValue, self::MaxValue);
    }

    /** int.CreateChecked(value): the number, or an OverflowException when it does not fit. */
    public static function createChecked(int|float $value): int
    {
        return (int) \SharpPhp\Runtime\Numbers::type('int')->createChecked($value);
    }

    /** int.CreateSaturating(value): the number, or the nearest one that fits. */
    public static function createSaturating(int|float $value): int
    {
        return (int) \SharpPhp\Runtime\Numbers::type('int')->createSaturating($value);
    }

    /** int.CreateTruncating(value): the low bits of the number. */
    public static function createTruncating(int|float $value): int
    {
        return (int) \SharpPhp\Runtime\Numbers::type('int')->createTruncating($value);
    }

    /** int.Max(x, y): the larger of the two. */
    public static function max(int $x, int $y): int
    {
        return max($x, $y);
    }

    /** int.Min(x, y): the smaller of the two. */
    public static function min(int $x, int $y): int
    {
        return min($x, $y);
    }

    /** int.Clamp(value, min, max): the value, or the bound it is beyond. */
    public static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }

    /** int.IsEvenInteger(value): whether it is even. */
    public static function isEvenInteger(int $value): bool
    {
        return $value % 2 === 0;
    }

    /** int.IsOddInteger(value): whether it is odd. */
    public static function isOddInteger(int $value): bool
    {
        return $value % 2 !== 0;
    }

    /** int.Abs(value): without its sign. */
    public static function abs(int $value): int
    {
        return abs($value);
    }

    /** int.Sign(value): -1, 0 or 1. */
    public static function sign(int $value): int
    {
        return $value <=> 0;
    }

    /** int.IsNegative(value): whether it is below zero. */
    public static function isNegative(int $value): bool
    {
        return $value < 0;
    }

    /** int.IsPositive(value): whether it is zero or above. */
    public static function isPositive(int $value): bool
    {
        return $value >= 0;
    }

    /**
     * int.Parse(text, NumberStyles.HexNumber): what the styles allow.
     *
     * @internal
     */
    public static function parseStyle(string $s, ?Globalization\NumberStyles $style = null): int
    {
        return (int) \SharpPhp\Runtime\NumberReader::parse($s, 'int', $style);
    }

    /**
     * int.TryParse(text, NumberStyles.HexNumber, null, out number): what the styles allow.
     *
     * @internal
     * @param-out int $result
     */
    public static function tryParseStyle(?string $s, ?int &$result, ?Globalization\NumberStyles $style = null): bool
    {
        $found = \SharpPhp\Runtime\NumberReader::tryParse($s, $value, 'int', $style);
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
