<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.BitConverter: numbers as bytes (little-endian, as on every common processor) and back.
 */
final class BitConverter
{
    /** Whether numbers start with their least significant byte: true. */
    public const bool IsLittleEndian = true;

    /**
     * "01-FF": the bytes in hexadecimal.
     *
     * @param Array_<int> $value
     * @sharp-param byte[] $value
     */
    public static function toString(Array_ $value, int $startIndex = 0, ?int $length = null): string
    {
        return implode('-', array_map(static fn (int $b): string => sprintf('%02X', $b), array_slice($value->items, $startIndex, $length)));
    }

    /**
     * The four bytes of an int.
     *
     * @return Array_<int>
     * @sharp-return byte[]
     */
    public static function getBytes(int|float|bool $value): Array_
    {
        $bytes = match (true) {
            is_bool($value) => chr($value ? 1 : 0),
            is_float($value) => pack('e', $value),
            default => pack('V', $value & 0xFFFFFFFF),
        };

        return Array_::bytes($bytes);
    }

    /**
     * @param Array_<int> $value
     * @sharp-param byte[] $value
     */
    public static function toInt32(Array_ $value, int $startIndex = 0): int
    {
        $number = self::read($value, $startIndex, 4);

        return $number > 0x7FFFFFFF ? $number - 0x100000000 : $number;
    }

    /**
     * @param Array_<int> $value
     * @sharp-param byte[] $value
     */
    public static function toInt16(Array_ $value, int $startIndex = 0): int
    {
        $number = self::read($value, $startIndex, 2);

        return $number > 0x7FFF ? $number - 0x10000 : $number;
    }

    /**
     * @param Array_<int> $value
     * @sharp-param byte[] $value
     */
    public static function toInt64(Array_ $value, int $startIndex = 0): int
    {
        return self::read($value, $startIndex, 8);
    }

    /** @param Array_<int> $value */
    private static function read(Array_ $value, int $start, int $count): int
    {
        if ($start < 0 || $start + $count > count($value->items)) {
            throw new ArgumentException('Destination array is not long enough to copy all the items in the collection. Check array index and length.');
        }
        $number = 0;
        for ($i = $count - 1; $i >= 0; $i--) {
            $number = ($number << 8) | $value->items[$start + $i];
        }

        return $number;
    }
}
