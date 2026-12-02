<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\IntegerParser;
use SharpPhp\Runtime\NumberFormat;
use SharpPhp\Runtime\NumberReader;
use SharpPhp\Runtime\Numbers;
use SharpPhp\Runtime\System\Globalization\CultureInfo;
use SharpPhp\Runtime\System\Globalization\NumberStyles;

/**
 * The static members that every integer type of .NET has (System.Byte to System.UInt64), on the type's own bits:
 * byte.RotateLeft(b, 1) turns 8 bits, int.PopCount(-1) counts 32. The class says which type it is: TYPE ("int"),
 * BITS (32), SIGNED and PARSE_NAME ("an Int32", as Parse's message names it). Its values are PHP ints, a negative
 * one of a signed type is its two's complement; a ulong is limited to long.MaxValue (one above it, from unchecked
 * code, is the negative int of the same 64 bits). "self" in the docblocks is the type (a long for Int64).
 *
 * @internal
 */
trait IntegerMembers
{
    // ---- bits ------------------------------------------------------------------------------------------------------

    /**
     * PopCount(value): how many of its bits are set (int.PopCount(-1) is 32).
     *
     * @sharp-return self
     * @sharp-param self $value
     */
    public static function popCount(int $value): int
    {
        return substr_count(decbin(self::bitsOf($value)), '1');
    }

    /**
     * LeadingZeroCount(value): the zeros before its highest bit that is set; all its bits for 0.
     *
     * @sharp-return self
     * @sharp-param self $value
     */
    public static function leadingZeroCount(int $value): int
    {
        $bits = self::bitsOf($value);

        return $bits === 0 ? self::BITS : self::BITS - strlen(decbin($bits));
    }

    /**
     * TrailingZeroCount(value): the zeros after its lowest bit that is set; all its bits for 0.
     *
     * @sharp-return self
     * @sharp-param self $value
     */
    public static function trailingZeroCount(int $value): int
    {
        $bits = decbin(self::bitsOf($value));

        return $bits === '0' ? self::BITS : strlen($bits) - strlen(rtrim($bits, '0'));
    }

    /**
     * Log2(value): the base 2 logarithm, rounded down (the place of the highest bit that is set); 0 for 0, and
     * ArgumentOutOfRangeException for a negative number.
     *
     * @sharp-return self
     * @sharp-param self $value
     */
    public static function log2(int $value): int
    {
        if (self::SIGNED && $value < 0) {
            throw new ArgumentOutOfRangeException('value', 'Non-negative number required.');
        }

        return $value === 0 ? 0 : strlen(decbin(self::bitsOf($value))) - 1;
    }

    /**
     * IsPow2(value): whether it is a power of two (exactly one bit set, and not negative).
     *
     * @sharp-param self $value
     */
    public static function isPow2(int $value): bool
    {
        return ($value > 0 || !self::SIGNED) && self::popCount($value) === 1;
    }

    /**
     * RotateLeft(value, rotateAmount): its bits turned to the left; those that leave at the top come back at the
     * bottom. Only the low bits of the amount count (as many as tell a place in the type).
     *
     * @sharp-return self
     * @sharp-param self $value
     * @sharp-param int32 $rotateAmount
     */
    public static function rotateLeft(int $value, int $rotateAmount): int
    {
        $amount = $rotateAmount & (self::BITS - 1);
        if ($amount === 0) {
            return $value;
        }
        $bits = self::bitsOf($value);
        $right = self::BITS - $amount;
        $low = ($bits >> $right) & (PHP_INT_MAX >> ($right - 1));

        return self::ofBits(($bits << $amount) | $low);
    }

    /**
     * RotateRight(value, rotateAmount): its bits turned to the right.
     *
     * @sharp-return self
     * @sharp-param self $value
     * @sharp-param int32 $rotateAmount
     */
    public static function rotateRight(int $value, int $rotateAmount): int
    {
        return self::rotateLeft($value, self::BITS - ($rotateAmount & (self::BITS - 1)));
    }

    /**
     * The bits of a value: its two's complement in the type's bits, as a non-negative int (but for 64 bits). (A shift
     * by 64 is 0 in PHP, so the mask of 64 bits is -1, all of them.)
     */
    private static function bitsOf(int $value): int
    {
        return $value & ((1 << self::BITS) - 1);
    }

    /** The value of bits: of a signed type, negative when its highest bit is set. */
    private static function ofBits(int $bits): int
    {
        $bits = self::bitsOf($bits);

        return self::SIGNED && ($bits & (1 << (self::BITS - 1))) !== 0 ? $bits | (-1 << (self::BITS - 1)) : $bits;
    }

    // ---- numbers ---------------------------------------------------------------------------------------------------

    /**
     * CreateChecked(value): the number (without the decimals of a double or a decimal), or an OverflowException when
     * it does not fit; a char is its code.
     *
     * @sharp-return self
     * @sharp-char-as-int $value
     */
    public static function createChecked(int|float|Decimal $value): int
    {
        if ($value instanceof Decimal) {
            [$min, $max] = self::range();
            $whole = self::wholeOf($value);

            return $whole !== null && $whole >= $min && $whole <= $max
                ? $whole
                : throw new OverflowException('Value was either too large or too small for ' . self::PARSE_NAME . '.');
        }

        return (int) Numbers::type(self::TYPE)->createChecked($value);
    }

    /**
     * CreateSaturating(value): the number, or the nearest one that fits (0 for NaN).
     *
     * @sharp-return self
     * @sharp-char-as-int $value
     */
    public static function createSaturating(int|float|Decimal $value): int
    {
        if (is_int($value)) {
            return (int) Numbers::type(self::TYPE)->createSaturating($value);
        }
        [$min, $max] = self::range();
        if ($value instanceof Decimal) {
            $whole = self::wholeOf($value);

            return $whole === null ? (Decimal::sign($value) < 0 ? $min : $max) : max($min, min($max, $whole));
        }

        return is_nan($value) ? 0 : (int) max($min, min($max, $value < 0 ? ceil($value) : floor($value)));
    }

    /**
     * CreateTruncating(value): the low bits of an integer (byte.CreateTruncating(300) is 44); a double or a decimal
     * is cut to the nearest that fits, as CreateSaturating does.
     *
     * @sharp-return self
     * @sharp-char-as-int $value
     */
    public static function createTruncating(int|float|Decimal $value): int
    {
        return is_int($value) ? (int) Numbers::type(self::TYPE)->createTruncating($value) : self::createSaturating($value);
    }

    /** The whole part of a decimal; null beyond a long. */
    private static function wholeOf(Decimal $value): ?int
    {
        $whole = filter_var(Decimal::truncate($value)->invariantText(), FILTER_VALIDATE_INT);

        return $whole === false ? null : $whole;
    }

    /**
     * Max(x, y): the larger of the two.
     *
     * @sharp-return self
     * @sharp-param self $x
     * @sharp-param self $y
     */
    public static function max(int $x, int $y): int
    {
        return max($x, $y);
    }

    /**
     * Min(x, y): the smaller of the two.
     *
     * @sharp-return self
     * @sharp-param self $x
     * @sharp-param self $y
     */
    public static function min(int $x, int $y): int
    {
        return min($x, $y);
    }

    /**
     * Clamp(value, min, max): the value, or the bound it is beyond; ArgumentException when min is above max.
     *
     * @sharp-return self
     * @sharp-param self $value
     * @sharp-param self $min
     * @sharp-param self $max
     */
    public static function clamp(int $value, int $min, int $max): int
    {
        if ($min > $max) {
            throw new ArgumentException("'$min' cannot be greater than $max.");
        }

        return max($min, min($max, $value));
    }

    /**
     * IsEvenInteger(value): whether it is even.
     *
     * @sharp-param self $value
     */
    public static function isEvenInteger(int $value): bool
    {
        return $value % 2 === 0;
    }

    /**
     * IsOddInteger(value): whether it is odd.
     *
     * @sharp-param self $value
     */
    public static function isOddInteger(int $value): bool
    {
        return $value % 2 !== 0;
    }

    /**
     * Sign(value): -1, 0 or 1 (an int, whatever the type).
     *
     * @sharp-return int32
     * @sharp-param self $value
     */
    public static function sign(int $value): int
    {
        return $value <=> 0;
    }

    /**
     * DivRem(left, right): the quotient (rounded toward zero) and the remainder; DivideByZeroException for 0, and
     * for an int or a long OverflowException when MinValue is divided by -1 (a narrower type wraps).
     *
     * @sharp-return object{Quotient: self, Remainder: self}
     * @sharp-param self $left
     * @sharp-param self $right
     */
    public static function divRem(int $left, int $right): ValueTuple
    {
        if ($right === 0) {
            throw new DivideByZeroException();
        }
        if ($right === -1 && self::SIGNED && $left === -1 << (self::BITS - 1)) {
            return self::BITS >= 32 ? throw new OverflowException() : new ValueTuple([$left, 0]);
        }

        return new ValueTuple([intdiv($left, $right), $left % $right]);
    }

    // ---- text ------------------------------------------------------------------------------------------------------

    /**
     * Parse(" -42 "): an optional sign and digits, with white space around (no group separators or decimals), or
     * what the styles allow, as the culture (the provider's, or the current one) writes numbers. FormatException
     * for other text, OverflowException outside the type's range.
     *
     * @sharp-return self
     * @sharp-overload fn(string $s)
     * @sharp-overload fn(string $s, NumberStyles $style)
     * @sharp-overload fn(string $s, ?IFormatProvider $provider)
     * @sharp-overload fn(string $s, NumberStyles $style, ?IFormatProvider $provider)
     */
    public static function parse(?string $s, mixed $style = null, mixed $provider = null): int
    {
        // (Mixed: as a method group, Select(int.Parse), it is given the index too.)
        if ($style instanceof IFormatProvider) {
            [$style, $provider] = [null, $style];
        }
        $style = $style instanceof NumberStyles ? $style : null;
        if ($provider instanceof IFormatProvider) {
            return CultureInfo::using($provider, static fn (): int => self::parse($s, $style));
        }
        if ($s === null) {
            throw new ArgumentNullException('s');
        }
        if ($style !== null || CultureInfo::otherNumbers() !== null) {
            return self::parseStyle($s, $style);
        }
        [$min, $max] = self::range();

        return IntegerParser::parse($s, $min, $max, self::PARSE_NAME);
    }

    /**
     * TryParse(text, out number): whether the text is a number Parse(text) reads; the number, or 0.
     *
     * @sharp-overload fn(?string $s, out self $result): bool
     */
    public static function tryParse(?string $s, ?int &$result): bool
    {
        if (CultureInfo::otherNumbers() !== null) {
            return self::tryParseStyle($s, $result);
        }
        [$min, $max] = self::range();

        return IntegerParser::tryParse($s, $result, $min, $max);
    }

    /**
     * TryParse(text, provider, out number): as the provider's culture writes numbers.
     *
     * @sharp-name TryParse
     * @sharp-overload fn(?string $s, ?IFormatProvider $provider, out self $result): bool
     */
    public static function tryParseWithProvider(?string $s, ?IFormatProvider $provider, ?int &$result): bool
    {
        return CultureInfo::using($provider, static function () use ($s, &$result): bool {
            return self::tryParse($s, $result);
        });
    }

    /**
     * TryParse(text, styles, provider, out number): what the styles allow, as the provider's culture writes numbers.
     *
     * @sharp-name TryParse
     * @sharp-overload fn(?string $s, NumberStyles $style, ?IFormatProvider $provider, out self $result): bool
     */
    public static function tryParseWithStyle(?string $s, NumberStyles $style, ?IFormatProvider $provider, ?int &$result): bool
    {
        return CultureInfo::using($provider, static function () use ($s, $style, &$result): bool {
            return self::tryParseStyle($s, $result, $style);
        });
    }

    /**
     * Parse(text, NumberStyles.HexNumber): what the styles allow (the compiler calls it for a culture too).
     *
     * @internal
     */
    public static function parseStyle(?string $s, ?NumberStyles $style = null): int
    {
        return (int) NumberReader::parse($s ?? throw new ArgumentNullException('s'), self::TYPE, $style);
    }

    /**
     * TryParse(text, NumberStyles.HexNumber, null, out number): what the styles allow.
     *
     * @internal
     * @param-out int $result
     */
    public static function tryParseStyle(?string $s, ?int &$result, ?NumberStyles $style = null): bool
    {
        $found = NumberReader::tryParse($s, $value, self::TYPE, $style);
        $result = (int) $value;

        return $found;
    }

    /**
     * value.GetTypeCode(): TypeCode.Int32 for an int, TypeCode.Byte for a byte, ...
     *
     * @internal
     * @sharp-receiver
     * @sharp-param self $value
     */
    public static function getTypeCode(int $value): TypeCode
    {
        return match (self::TYPE) {
            'sbyte' => TypeCode::SByte,
            'byte' => TypeCode::Byte,
            'short' => TypeCode::Int16,
            'ushort' => TypeCode::UInt16,
            'int' => TypeCode::Int32,
            'uint' => TypeCode::UInt32,
            'long' => TypeCode::Int64,
            default => TypeCode::UInt64,
        };
    }

    /**
     * value.TryFormat(destination, out charsWritten, format, provider): the text of ToString(format, provider) in a
     * span of chars (or, as UTF-8, of bytes) when it fits there, and how long it is; false and 0 when it does not.
     *
     * @internal
     * @sharp-receiver
     * @param Span<mixed> $destination
     * @param-out int $charsWritten
     * @sharp-overload fn(self $value, Span<char> $destination, out int32 $charsWritten, string $format = "", ?IFormatProvider $provider = null): bool
     * @sharp-overload fn(self $value, Span<byte> $utf8Destination, out int32 $bytesWritten, string $format = "", ?IFormatProvider $provider = null): bool
     */
    public static function tryFormat(int $value, Span $destination, ?int &$charsWritten, ?string $format = null, ?IFormatProvider $provider = null): bool
    {
        $text = CultureInfo::using($provider, static fn (): string => NumberFormat::format($value, $format === null || $format === '' ? 'G' : $format, self::TYPE));
        $bytes = $destination->Length > 0 && is_int($destination[0]);
        $units = $bytes ? array_map(ord(...), str_split($text)) : mb_str_split($text);
        $charsWritten = 0;
        if (count($units) > $destination->Length) {
            return false;
        }
        foreach ($units as $i => $unit) {
            $destination[$i] = $unit;
        }
        $charsWritten = count($units);

        return true;
    }

    /**
     * The smallest and the largest value (a ulong's up to long.MaxValue).
     *
     * @return array{0: int, 1: int}
     */
    private static function range(): array
    {
        $min = -1 << (self::BITS - 1);

        return self::SIGNED ? [$min, ~$min] : [0, PHP_INT_MAX >> max(0, 63 - self::BITS)];
    }
}
