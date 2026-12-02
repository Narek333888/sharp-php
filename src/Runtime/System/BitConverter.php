<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.BitConverter: numbers as bytes (little-endian, as on every common processor) and back. A ulong is limited to
 * long.MaxValue in SharpPHP: one with the highest bit set (from ToUInt64, DoubleToUInt64Bits) is the negative long of
 * the same 64 bits. A char is the code of a UTF-16 unit (two bytes). Half, Int128 and UInt128 are not in SharpPHP.
 */
final class BitConverter
{
    /** Whether numbers start with their least significant byte: true. */
    public const bool IsLittleEndian = true;

    // ---- to bytes --------------------------------------------------------------------------------------------------

    /**
     * The bytes of a bool (1), a char (2), an int or a uint (4), or a double (8).
     *
     * @return Array_<int>
     * @sharp-return byte[]
     * @sharp-overload fn(bool $value): byte[]
     * @sharp-overload fn(char $value): byte[]
     * @sharp-overload fn(int32 $value): byte[]
     * @sharp-overload fn(uint $value): byte[]
     * @sharp-overload fn(double $value): byte[]
     */
    public static function getBytes(int|float|bool|string $value): Array_
    {
        return Array_::bytes(self::packed($value));
    }

    /**
     * The two bytes of a short or a ushort.
     *
     * @return Array_<int>
     * @sharp-name GetBytes
     * @sharp-overload fn(short $value): byte[]
     * @sharp-overload fn(ushort $value): byte[]
     */
    public static function getBytesOfShort(int $value): Array_
    {
        return Array_::bytes(pack('v', $value & 0xFFFF));
    }

    /**
     * The eight bytes of a long or a ulong.
     *
     * @return Array_<int>
     * @sharp-name GetBytes
     * @sharp-overload fn(long $value): byte[]
     * @sharp-overload fn(ulong $value): byte[]
     */
    public static function getBytesOfLong(int $value): Array_
    {
        return Array_::bytes(pack('P', $value));
    }

    /**
     * The four bytes of a float.
     *
     * @return Array_<int>
     * @sharp-name GetBytes
     * @sharp-overload fn(single $value): byte[]
     */
    public static function getBytesOfSingle(float $value): Array_
    {
        return Array_::bytes(self::singleBytes($value));
    }

    /**
     * TryWriteBytes(destination, value): the bytes of a bool, a char, an int, a uint or a double at the start of the
     * span; false (and nothing written) when they do not fit.
     *
     * @param Span<int> $destination
     * @sharp-overload fn(Span<byte> $destination, bool $value): bool
     * @sharp-overload fn(Span<byte> $destination, char $value): bool
     * @sharp-overload fn(Span<byte> $destination, int32 $value): bool
     * @sharp-overload fn(Span<byte> $destination, uint $value): bool
     * @sharp-overload fn(Span<byte> $destination, double $value): bool
     */
    public static function tryWriteBytes(Span $destination, int|float|bool|string $value): bool
    {
        return self::write($destination, self::packed($value));
    }

    /**
     * TryWriteBytes(destination, value) of a short or a ushort.
     *
     * @param Span<int> $destination
     * @sharp-name TryWriteBytes
     * @sharp-overload fn(Span<byte> $destination, short $value): bool
     * @sharp-overload fn(Span<byte> $destination, ushort $value): bool
     */
    public static function tryWriteBytesOfShort(Span $destination, int $value): bool
    {
        return self::write($destination, pack('v', $value & 0xFFFF));
    }

    /**
     * TryWriteBytes(destination, value) of a long or a ulong.
     *
     * @param Span<int> $destination
     * @sharp-name TryWriteBytes
     * @sharp-overload fn(Span<byte> $destination, long $value): bool
     * @sharp-overload fn(Span<byte> $destination, ulong $value): bool
     */
    public static function tryWriteBytesOfLong(Span $destination, int $value): bool
    {
        return self::write($destination, pack('P', $value));
    }

    /**
     * TryWriteBytes(destination, value) of a float.
     *
     * @param Span<int> $destination
     * @sharp-name TryWriteBytes
     * @sharp-overload fn(Span<byte> $destination, single $value): bool
     */
    public static function tryWriteBytesOfSingle(Span $destination, float $value): bool
    {
        return self::write($destination, self::singleBytes($value));
    }

    // ---- from bytes ------------------------------------------------------------------------------------------------

    /**
     * ToBoolean(bytes, startIndex): whether the byte is not 0.
     *
     * @param Array_<int>|ReadOnlySpan<int>|Span<int>|null $value
     * @sharp-overload fn(byte[] $value, int32 $startIndex): bool
     * @sharp-overload fn(ReadOnlySpan<byte> $value): bool
     */
    public static function toBoolean(Array_|ReadOnlySpan|Span|null $value, ?int $startIndex = null): bool
    {
        return self::read($value, $startIndex, 1) !== 0;
    }

    /**
     * ToChar(bytes, startIndex): the char of two bytes (a UTF-16 unit).
     *
     * @param Array_<int>|ReadOnlySpan<int>|Span<int>|null $value
     * @sharp-return char
     * @sharp-overload fn(byte[] $value, int32 $startIndex): char
     * @sharp-overload fn(ReadOnlySpan<byte> $value): char
     */
    public static function toChar(Array_|ReadOnlySpan|Span|null $value, ?int $startIndex = null): string
    {
        $code = self::read($value, $startIndex, 2);

        // (A lone surrogate is no character of a PHP string: U+FFFD stands for it.)
        return $code >= 0xD800 && $code <= 0xDFFF ? "\u{FFFD}" : (string) mb_chr($code, 'UTF-8');
    }

    /**
     * ToInt16(bytes, startIndex): the short of two bytes.
     *
     * @param Array_<int>|ReadOnlySpan<int>|Span<int>|null $value
     * @sharp-return short
     * @sharp-overload fn(byte[] $value, int32 $startIndex): short
     * @sharp-overload fn(ReadOnlySpan<byte> $value): short
     */
    public static function toInt16(Array_|ReadOnlySpan|Span|null $value, ?int $startIndex = null): int
    {
        $number = self::read($value, $startIndex, 2);

        return $number > 0x7FFF ? $number - 0x10000 : $number;
    }

    /**
     * ToUInt16(bytes, startIndex): the ushort of two bytes.
     *
     * @param Array_<int>|ReadOnlySpan<int>|Span<int>|null $value
     * @sharp-return ushort
     * @sharp-overload fn(byte[] $value, int32 $startIndex): ushort
     * @sharp-overload fn(ReadOnlySpan<byte> $value): ushort
     */
    public static function toUInt16(Array_|ReadOnlySpan|Span|null $value, ?int $startIndex = null): int
    {
        return self::read($value, $startIndex, 2);
    }

    /**
     * ToInt32(bytes, startIndex): the int of four bytes.
     *
     * @param Array_<int>|ReadOnlySpan<int>|Span<int>|null $value
     * @sharp-return int32
     * @sharp-overload fn(byte[] $value, int32 $startIndex): int32
     * @sharp-overload fn(ReadOnlySpan<byte> $value): int32
     */
    public static function toInt32(Array_|ReadOnlySpan|Span|null $value, ?int $startIndex = null): int
    {
        $number = self::read($value, $startIndex, 4);

        return $number > 0x7FFFFFFF ? $number - 0x100000000 : $number;
    }

    /**
     * ToUInt32(bytes, startIndex): the uint of four bytes.
     *
     * @param Array_<int>|ReadOnlySpan<int>|Span<int>|null $value
     * @sharp-return uint
     * @sharp-overload fn(byte[] $value, int32 $startIndex): uint
     * @sharp-overload fn(ReadOnlySpan<byte> $value): uint
     */
    public static function toUInt32(Array_|ReadOnlySpan|Span|null $value, ?int $startIndex = null): int
    {
        return self::read($value, $startIndex, 4);
    }

    /**
     * ToInt64(bytes, startIndex): the long of eight bytes.
     *
     * @param Array_<int>|ReadOnlySpan<int>|Span<int>|null $value
     * @sharp-return long
     * @sharp-overload fn(byte[] $value, int32 $startIndex): long
     * @sharp-overload fn(ReadOnlySpan<byte> $value): long
     */
    public static function toInt64(Array_|ReadOnlySpan|Span|null $value, ?int $startIndex = null): int
    {
        return self::read($value, $startIndex, 8);
    }

    /**
     * ToUInt64(bytes, startIndex): the ulong of eight bytes (with the highest bit set, the negative long of them).
     *
     * @param Array_<int>|ReadOnlySpan<int>|Span<int>|null $value
     * @sharp-return ulong
     * @sharp-overload fn(byte[] $value, int32 $startIndex): ulong
     * @sharp-overload fn(ReadOnlySpan<byte> $value): ulong
     */
    public static function toUInt64(Array_|ReadOnlySpan|Span|null $value, ?int $startIndex = null): int
    {
        return self::read($value, $startIndex, 8);
    }

    /**
     * ToSingle(bytes, startIndex): the float of four bytes.
     *
     * @param Array_<int>|ReadOnlySpan<int>|Span<int>|null $value
     * @sharp-return single
     * @sharp-overload fn(byte[] $value, int32 $startIndex): single
     * @sharp-overload fn(ReadOnlySpan<byte> $value): single
     */
    public static function toSingle(Array_|ReadOnlySpan|Span|null $value, ?int $startIndex = null): float
    {
        return self::int32BitsToSingle(self::toInt32($value, $startIndex));
    }

    /**
     * ToDouble(bytes, startIndex): the double of eight bytes.
     *
     * @param Array_<int>|ReadOnlySpan<int>|Span<int>|null $value
     * @sharp-return double
     * @sharp-overload fn(byte[] $value, int32 $startIndex): double
     * @sharp-overload fn(ReadOnlySpan<byte> $value): double
     */
    public static function toDouble(Array_|ReadOnlySpan|Span|null $value, ?int $startIndex = null): float
    {
        return self::int64BitsToDouble(self::read($value, $startIndex, 8));
    }

    /**
     * "01-FF": the bytes in hexadecimal, from startIndex on (length of them).
     *
     * @param Array_<int>|null $value
     * @sharp-param byte[] $value
     */
    public static function toString(?Array_ $value, int $startIndex = 0, ?int $length = null): string
    {
        if ($value === null) {
            throw new ArgumentNullException('value');
        }
        $count = count($value->items);
        if ($startIndex < 0 || ($startIndex >= $count && $startIndex > 0)) {
            throw new ArgumentOutOfRangeException('startIndex', 'Index was out of range. Must be non-negative and less than the size of the collection.');
        }
        $length ??= $count - $startIndex;
        if ($length < 0) {
            throw new ArgumentOutOfRangeException('length', $length, "length ('$length') must be a non-negative value.");
        }
        if ($startIndex > $count - $length) {
            throw new ArgumentException('The array starting from the specified index is not long enough to read a value of the specified type.', 'value');
        }

        return implode('-', array_map(static fn (int $b): string => sprintf('%02X', $b), array_slice($value->items, $startIndex, $length)));
    }

    // ---- bits of floating-point numbers ----------------------------------------------------------------------------

    /**
     * DoubleToInt64Bits(value): the 64 bits of a double, as a long.
     *
     * @sharp-param double $value
     * @sharp-return long
     */
    public static function doubleToInt64Bits(float $value): int
    {
        return self::unpacked('q', self::doubleBytes($value));
    }

    /**
     * DoubleToUInt64Bits(value): the 64 bits of a double, as a ulong (a negative double's is the negative long of them).
     *
     * @sharp-param double $value
     * @sharp-return ulong
     */
    public static function doubleToUInt64Bits(float $value): int
    {
        return self::doubleToInt64Bits($value);
    }

    /**
     * Int64BitsToDouble(value): the double of 64 bits.
     *
     * @sharp-param long $value
     * @sharp-return double
     */
    public static function int64BitsToDouble(int $value): float
    {
        return self::unpackedFloat('d', pack('q', $value));
    }

    /**
     * UInt64BitsToDouble(value): the double of 64 bits.
     *
     * @sharp-param ulong $value
     * @sharp-return double
     */
    public static function uInt64BitsToDouble(int $value): float
    {
        return self::int64BitsToDouble($value);
    }

    /**
     * SingleToInt32Bits(value): the 32 bits of a float, as an int.
     *
     * @sharp-param single $value
     * @sharp-return int32
     */
    public static function singleToInt32Bits(float $value): int
    {
        return self::unpacked('l', pack('V', self::singleToUInt32Bits($value)));
    }

    /**
     * SingleToUInt32Bits(value): the 32 bits of a float, as a uint.
     *
     * @sharp-param single $value
     * @sharp-return uint
     */
    public static function singleToUInt32Bits(float $value): int
    {
        return self::unpacked('V', self::singleBytes($value));
    }

    /**
     * Int32BitsToSingle(value): the float of 32 bits.
     *
     * @sharp-param int32 $value
     * @sharp-return single
     */
    public static function int32BitsToSingle(int $value): float
    {
        return self::unpackedFloat('g', pack('V', $value & 0xFFFFFFFF));
    }

    /**
     * UInt32BitsToSingle(value): the float of 32 bits.
     *
     * @sharp-param uint $value
     * @sharp-return single
     */
    public static function uInt32BitsToSingle(int $value): float
    {
        return self::int32BitsToSingle($value);
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /** The bytes of a bool, a char (a UTF-16 unit), an int or a uint, or a double. */
    private static function packed(int|float|bool|string $value): string
    {
        return match (true) {
            is_bool($value) => chr($value ? 1 : 0),
            is_string($value) => pack('v', (mb_ord($value, 'UTF-8') ?: 0) & 0xFFFF),
            is_float($value) => self::doubleBytes($value),
            default => pack('V', $value & 0xFFFFFFFF),
        };
    }

    /**
     * The eight bytes of a double, little-endian. PHP's NaN (NAN, 0.0 / 0.0) is the one of .NET's double.NaN, whose
     * sign bit is set (FFF8000000000000).
     */
    private static function doubleBytes(float $value): string
    {
        $bytes = pack('e', $value);

        return $bytes === "\0\0\0\0\0\0\xF8\x7F" ? "\0\0\0\0\0\0\xF8\xFF" : $bytes;
    }

    /** The four bytes of a float, little-endian; PHP's NaN is the one of .NET's float.NaN (FFC00000). */
    private static function singleBytes(float $value): string
    {
        $bytes = pack('g', $value);

        return $bytes === "\0\0\xC0\x7F" ? "\0\0\xC0\xFF" : $bytes;
    }

    /** @param Span<int> $destination */
    private static function write(Span $destination, string $bytes): bool
    {
        if (strlen($bytes) > $destination->Length) {
            return false;
        }
        foreach (str_split($bytes) as $i => $byte) {
            $destination[$i] = ord($byte);
        }

        return true;
    }

    private static function unpacked(string $format, string $bytes): int
    {
        $values = unpack($format, $bytes);

        return is_array($values) && is_int($values[1] ?? null) ? $values[1] : 0;
    }

    private static function unpackedFloat(string $format, string $bytes): float
    {
        $values = unpack($format, $bytes);

        return is_array($values) && is_float($values[1] ?? null) ? $values[1] : 0.0;
    }

    /**
     * The number of $count bytes (little-endian, unsigned but for 8 of them) at $start of an array; of a span (no
     * start) from its first.
     *
     * @param Array_<int>|ReadOnlySpan<int>|Span<int>|null $value
     */
    private static function read(Array_|ReadOnlySpan|Span|null $value, ?int $start, int $count): int
    {
        if ($value === null) {
            throw new ArgumentNullException('value');
        }
        $bytes = $value instanceof Array_ ? $value->items : $value->toArray()->items;
        if ($start === null || !$value instanceof Array_) {
            if (count($bytes) < $count) {
                throw new ArgumentOutOfRangeException('value');
            }
            $start = 0;
        } elseif ($start < 0 || $start >= count($bytes)) {
            throw new ArgumentOutOfRangeException('startIndex', 'Index was out of range. Must be non-negative and less than the size of the collection.');
        } elseif ($start > count($bytes) - $count) {
            throw new ArgumentException('The array starting from the specified index is not long enough to read a value of the specified type.', 'value');
        }
        $number = 0;
        for ($i = $count - 1; $i >= 0; $i--) {
            $number = ($number << 8) | ($bytes[$start + $i] & 0xFF);
        }

        return $number;
    }
}
