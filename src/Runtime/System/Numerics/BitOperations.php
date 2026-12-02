<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Numerics;

/**
 * System.Numerics.BitOperations: the bits of an uint (or of an ulong that does not fit one).
 */
final class BitOperations
{
    /** The number of bits that are set. */
    public static function popCount(int $value): int
    {
        return substr_count(decbin($value), '1');
    }

    /** The zeros before the first bit that is set. */
    public static function leadingZeroCount(int $value): int
    {
        $bits = $value < 0 || $value > 0xFFFFFFFF ? 64 : 32;

        return $value === 0 ? $bits : $bits - strlen(decbin($value));
    }

    /** The zeros after the last bit that is set. */
    public static function trailingZeroCount(int $value): int
    {
        return $value === 0 ? 32 : strlen(decbin($value)) - strlen(rtrim(decbin($value), '0'));
    }

    /** The base 2 logarithm, rounded down; 0 for 0. */
    public static function log2(int $value): int
    {
        return $value === 0 ? 0 : strlen(decbin($value)) - 1;
    }

    /** Whether exactly one bit is set. */
    public static function isPow2(int $value): bool
    {
        return $value > 0 && ($value & ($value - 1)) === 0;
    }

    /** The power of two that is not smaller. */
    public static function roundUpToPowerOf2(int $value): int
    {
        return $value <= 1 ? $value : 1 << strlen(decbin($value - 1));
    }

    /** The 32 bits, turned to the left. */
    public static function rotateLeft(int $value, int $offset): int
    {
        $offset &= 31;

        return (($value << $offset) | ($value >> (32 - $offset))) & 0xFFFFFFFF;
    }

    /** The 32 bits, turned to the right. */
    public static function rotateRight(int $value, int $offset): int
    {
        return self::rotateLeft($value, 32 - ($offset & 31));
    }
}
