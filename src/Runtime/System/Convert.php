<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;

/**
 * System.Convert
 */
final class Convert
{
    /** @sharp-char-as-int $value Convert.ToInt32('A') is 65, as in C# */
    private const RANGES = [
        'sbyte' => [-128, 127], 'byte' => [0, 255], 'short' => [-32768, 32767], 'ushort' => [0, 65535],
        'int' => [-2147483648, 2147483647], 'uint' => [0, 4294967295], 'long' => [PHP_INT_MIN, PHP_INT_MAX], 'ulong' => [0, PHP_INT_MAX],
    ];

    /**
     * Rounds doubles to the nearest integer (2.5 => 2); OverflowException out of int's range.
     *
     * @sharp-char-as-int $value Convert.ToInt32('A') is 65, as in C#
     */
    public static function toInt32(mixed $value, mixed $fromBaseOrProvider = null): int
    {
        if (is_int($fromBaseOrProvider) && is_string($value)) {
            return self::fromBase($value, $fromBaseOrProvider, 'int');
        }

        return self::integral($value, 'int', 'an Int32', Int32::parse(...));
    }

    /**
     * @sharp-return byte
     * @sharp-char-as-int $value
     */
    public static function toByte(mixed $value, mixed $fromBaseOrProvider = null): int
    {
        if (is_int($fromBaseOrProvider) && is_string($value)) {
            return self::fromBase($value, $fromBaseOrProvider, 'byte');
        }

        return self::integral($value, 'byte', 'an unsigned byte', Byte::parse(...));
    }

    /**
     * @sharp-return sbyte
     * @sharp-char-as-int $value
     */
    public static function toSByte(mixed $value): int
    {
        return self::integral($value, 'sbyte', 'a signed byte', SByte::parse(...));
    }

    /**
     * @sharp-return short
     * @sharp-char-as-int $value
     */
    public static function toInt16(mixed $value, mixed $fromBaseOrProvider = null): int
    {
        if (is_int($fromBaseOrProvider) && is_string($value)) {
            return self::fromBase($value, $fromBaseOrProvider, 'short');
        }

        return self::integral($value, 'short', 'an Int16', Int16::parse(...));
    }

    /**
     * @sharp-return ushort
     * @sharp-char-as-int $value
     */
    public static function toUInt16(mixed $value): int
    {
        return self::integral($value, 'ushort', 'a UInt16', UInt16::parse(...));
    }

    /**
     * @sharp-return uint
     * @sharp-char-as-int $value
     */
    public static function toUInt32(mixed $value): int
    {
        return self::integral($value, 'uint', 'a UInt32', UInt32::parse(...));
    }

    /**
     * @sharp-return long
     * @sharp-char-as-int $value
     */
    public static function toInt64(mixed $value, mixed $fromBaseOrProvider = null): int
    {
        if (is_int($fromBaseOrProvider) && is_string($value)) {
            return self::fromBase($value, $fromBaseOrProvider, 'long');
        }

        return self::integral($value, 'long', 'an Int64', Int64::parse(...));
    }

    /**
     * @sharp-return ulong
     * @sharp-char-as-int $value
     */
    public static function toUInt64(mixed $value): int
    {
        return self::integral($value, 'ulong', 'a UInt64', UInt64::parse(...));
    }

    /**
     * A char from its code (Convert.ToChar(65) is 'A') or a one-character string.
     *
     * @sharp-return char
     * @sharp-char-as-int $value
     */
    public static function toChar(mixed $value): string
    {
        if (is_string($value)) {
            return mb_strlen($value) === 1 ? $value : throw new FormatException('String must be exactly one character long.');
        }
        $code = self::integral($value, 'ushort', 'a character', static fn (string $s): int => throw new FormatException());

        return mb_chr($code);
    }

    /** @param \Closure(string): int $parse */
    private static function integral(mixed $value, string $type, string $name, \Closure $parse): int
    {
        $number = match (true) {
            is_int($value) => $value,
            is_float($value) => is_finite($value) && abs($value) < 9.3e18 ? (int) round($value, 0, PHP_ROUND_HALF_EVEN) : null,
            $value instanceof Decimal => Decimal::toInt64(Decimal::round($value)),
            is_bool($value) => (int) $value,
            $value === null => 0,
            $value instanceof \BackedEnum || $value instanceof \SharpPhp\Runtime\FlagsValue => (int) $value->value,
            default => $parse(Op::str($value)),
        };
        [$min, $max] = self::RANGES[$type];
        if ($number === null || $number < $min || $number > $max) {
            throw new OverflowException("Value was either too large or too small for $name.");
        }

        return $number;
    }

    /**
     * Convert.ToDouble(value): a number as a double, true as 1 and false as 0, null as 0. Anything else (a char or an
     * enum too) is turned into text and read by double.Parse ("1,234.5"): FormatException when it is no number.
     */
    public static function toDouble(mixed $value): float
    {
        if ($value instanceof Decimal) {
            return Decimal::toDouble($value);
        }
        return match (true) {
            is_int($value), is_float($value), is_bool($value) => (float) $value,
            $value === null => 0.0,
            $value instanceof \BackedEnum || $value instanceof \SharpPhp\Runtime\FlagsValue => (float) $value->value,
            $value instanceof \SharpPhp\Runtime\TypedNumber, is_string($value) => Double::parse(Op::str($value)),
            default => self::notConvertible($value, 'Double'),
        };
    }

    /**
     * Convert.ToBoolean(value): a string by bool.Parse ("true" or "false" in any case, else FormatException), a number is
     * true when it is not 0 (NaN too), null is false; any other value by PHP's (bool) cast (an object is true).
     */
    public static function toBoolean(mixed $value): bool
    {
        return match (true) {
            is_string($value) => Boolean::parse($value),
            is_int($value), is_float($value), is_bool($value), $value === null => (bool) $value,
            $value instanceof \BackedEnum || $value instanceof \SharpPhp\Runtime\FlagsValue => $value->value !== 0,
            $value instanceof \SharpPhp\Runtime\TypedNumber => Op::str($value) !== '0',
            $value instanceof Decimal => Decimal::sign($value) !== 0,
            default => self::notConvertible($value, 'Boolean'),
        };
    }

    /** @sharp-typed-numbers $value */
    public static function toString(mixed $value, mixed $toBaseOrProvider = null): string
    {
        if (is_int($toBaseOrProvider) && is_int($value)) {
            // Convert.ToString(-1, 16) is the 32 bits of an int: ffffffff.
            $bits = $value < 0 && $value >= -2147483648 ? $value & 0xFFFFFFFF : $value;

            return match ($toBaseOrProvider) {
                2 => decbin($bits),
                8 => decoct($bits),
                10 => (string) $value,
                16 => dechex($bits),
                default => throw new ArgumentException('Invalid Base.'),
            };
        }

        return Op::str($value);
    }

    /**
     * Convert.ToDouble('5'), Convert.ToBoolean('x'): .NET has the overloads, which only throw.
     *
     * @internal the compiler calls it for a char argument
     */
    public static function invalidCast(string $from, string $to): never
    {
        throw new InvalidCastException("Invalid cast from '$from' to '$to'.");
    }

    private static function notConvertible(mixed $value, string $to): never
    {
        if ($value instanceof DateTime) {
            self::invalidCast('DateTime', $to);
        }
        throw new InvalidCastException("Unable to cast object of type '" . \SharpPhp\Runtime\TypeName::of($value) . "' to type 'System.IConvertible'.");
    }

    /**
     * Bytes as base64 text.
     *
     * @param Array_<int> $inArray
     * @sharp-param byte[] $inArray
     */
    public static function toBase64String(Array_ $inArray): string
    {
        return base64_encode(self::text($inArray));
    }

    /**
     * The bytes of base64 text.
     *
     * @return Array_<int>
     * @sharp-return byte[]
     */
    public static function fromBase64String(string $s): Array_
    {
        $bytes = base64_decode($s, true);
        if ($bytes === false || strlen((string) preg_replace('/\s+/', '', $s)) % 4 !== 0) {
            throw new FormatException('The input is not a valid Base-64 string as it contains a non-base 64 character, more than two padding characters, or an illegal character among the padding characters.');
        }

        return Array_::bytes($bytes);
    }

    /**
     * Bytes as hexadecimal text.
     *
     * @param Array_<int> $inArray
     * @sharp-param byte[] $inArray
     */
    public static function toHexString(Array_ $inArray): string
    {
        return strtoupper(bin2hex(self::text($inArray)));
    }

    /**
     * The bytes of hexadecimal text.
     *
     * @return Array_<int>
     * @sharp-return byte[]
     */
    public static function fromHexString(string $s): Array_
    {
        if (strlen($s) % 2 !== 0 || !ctype_xdigit($s)) {
            throw new FormatException('The input is not a valid hex string as its length is not a multiple of 2.');
        }

        return Array_::bytes((string) hex2bin($s));
    }

    /** @param Array_<int> $bytes */
    private static function text(Array_ $bytes): string
    {
        return $bytes->items === [] ? '' : pack('C*', ...$bytes->items);
    }

    /** Convert.ToDecimal(value): a number, a bool or the text of a number; FormatException for other text. */
    public static function toDecimal(mixed $value): Decimal
    {
        return match (true) {
            $value instanceof Decimal => $value,
            is_string($value) => Decimal::parse($value),
            is_bool($value) => Decimal::lit($value ? '1' : '0'),
            is_int($value), is_float($value) => new Decimal($value),
            $value === null => Decimal::lit('0'),
            default => new Decimal(self::toDouble($value)),
        };
    }

    /** Convert.ToSingle(value): a number, a bool or the text of a number. */
    public static function toSingle(mixed $value): float
    {
        return is_string($value) ? Single::parse($value) : (float) \SharpPhp\Runtime\Op::single(self::toDouble($value));
    }

    /** Convert.ToDateTime(text): DateTime.Parse(text). */
    public static function toDateTime(mixed $value): DateTime
    {
        return match (true) {
            $value instanceof DateTime => $value,
            is_string($value) => DateTime::parse($value),
            default => throw new InvalidCastException(),
        };
    }

    /** Convert.ToInt32("ff", 16): the digits of a base, two's complement for the type's bits. */
    private static function fromBase(string $value, int $base, string $type): int
    {
        if (!in_array($base, [2, 8, 10, 16], true)) {
            throw new ArgumentException('Invalid Base.');
        }
        $digits = $base === 16 ? (string) preg_replace('/^0x/i', '', trim($value)) : trim($value);
        $pattern = ['2' => '/^[01]+$/', '8' => '/^[0-7]+$/', '10' => '/^-?\d+$/', '16' => '/^[0-9a-f]+$/i'][(string) $base];
        if (preg_match($pattern, $digits) !== 1) {
            throw new FormatException('Could not find any recognizable digits.');
        }
        if ($base === 10) {
            return self::integral($digits, $type, 'the type', static fn (string $s): int => (int) $s);
        }
        $bits = ['byte' => 8, 'short' => 16, 'int' => 32, 'long' => 64][$type] ?? 64;
        $number = (int) base_convert($digits, $base, 10);
        if (strlen(ltrim(base_convert($digits, $base, 2), '0')) > $bits) {
            throw new OverflowException('Value was either too large or too small for the type.');
        }

        return $bits < 64 && $type !== 'byte' && $number >= 1 << ($bits - 1) ? $number - (1 << $bits) : $number;
    }
}
