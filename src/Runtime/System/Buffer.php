<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Buffer: the bytes of arrays of primitive types (byte, int, double, char, bool, ...), little-endian as on
 * every machine .NET and PHP run on: Buffer.BlockCopy(ints, 0, bytes, 0, 8) copies two ints' bytes.
 */
final class Buffer
{
    /** Bytes of each element, by the array's element type. */
    private const array SIZES = ['bool' => 1, 'byte' => 1, 'sbyte' => 1, 'short' => 2, 'ushort' => 2, 'char' => 2, 'int' => 4, 'uint' => 4, 'float' => 4, 'long' => 8, 'ulong' => 8, 'double' => 8];

    /**
     * Copies $count bytes from $src (from byte $srcOffset) to $dst (from byte $dstOffset).
     *
     * @param Array_<mixed> $src
     * @sharp-param Array_ $src
     * @param Array_<mixed> $dst
     * @sharp-param Array_ $dst
     */
    public static function blockCopy(?Array_ $src, int $srcOffset, ?Array_ $dst, int $dstOffset, int $count): void
    {
        $from = self::bytesOf($src, 'src');
        $to = self::bytesOf($dst, 'dst');
        if ($srcOffset < 0) {
            throw new ArgumentOutOfRangeException('srcOffset', 'Non-negative number required.');
        }
        if ($dstOffset < 0) {
            throw new ArgumentOutOfRangeException('dstOffset', 'Non-negative number required.');
        }
        if ($count < 0) {
            throw new ArgumentOutOfRangeException('count', 'Non-negative number required.');
        }
        if ($srcOffset + $count > strlen($from) || $dstOffset + $count > strlen($to)) {
            throw new ArgumentException('Offset and length were out of bounds for the array or count is greater than the number of elements from index to the end of the source collection.');
        }
        assert($dst !== null);
        self::store($dst, substr_replace($to, substr($from, $srcOffset, $count), $dstOffset, $count));
    }

    /**
     * The number of bytes of an array of a primitive type.
     *
     * @param Array_<mixed> $array
     * @sharp-param Array_ $array
     */
    public static function byteLength(?Array_ $array): int
    {
        return strlen(self::bytesOf($array, 'array'));
    }

    /**
     * The byte at $index of the array's bytes.
     *
     * @param Array_<mixed> $array
     * @sharp-param Array_ $array
     * @sharp-return byte
     */
    public static function getByte(?Array_ $array, int $index): int
    {
        $bytes = self::bytesOf($array, 'array');
        if ($index < 0 || $index >= strlen($bytes)) {
            throw new ArgumentOutOfRangeException('index', 'Index was out of range. Must be non-negative and less than the size of the collection.');
        }

        return ord($bytes[$index]);
    }

    /**
     * Sets the byte at $index of the array's bytes.
     *
     * @param Array_<mixed> $array
     * @sharp-param Array_ $array
     * @sharp-param byte $value
     */
    public static function setByte(?Array_ $array, int $index, int $value): void
    {
        $bytes = self::bytesOf($array, 'array');
        if ($index < 0 || $index >= strlen($bytes)) {
            throw new ArgumentOutOfRangeException('index', 'Index was out of range. Must be non-negative and less than the size of the collection.');
        }
        $bytes[$index] = chr($value & 0xFF);
        assert($array !== null);
        self::store($array, $bytes);
    }

    /**
     * The array's bytes; ArgumentException for an array of another element type.
     *
     * @param Array_<mixed>|null $array
     */
    private static function bytesOf(?Array_ $array, string $name): string
    {
        if ($array === null) {
            throw new ArgumentNullException($name);
        }
        $of = $array->of;
        if ($of === null || !isset(self::SIZES[$of])) {
            throw new ArgumentException('Object must be an array of primitives.', $name);
        }
        $bytes = '';
        foreach ($array->items as $item) {
            $bytes .= match ($of) {
                'bool' => $item ? "\x01" : "\x00",
                'byte', 'sbyte' => chr(self::integer($item) & 0xFF),
                'short', 'ushort' => pack('v', self::integer($item) & 0xFFFF),
                'char' => pack('v', (is_string($item) ? mb_ord($item) : 0) & 0xFFFF),
                'int', 'uint' => pack('V', self::integer($item) & 0xFFFFFFFF),
                'long', 'ulong' => pack('P', self::integer($item)),
                'float' => pack('g', self::real($item)),
                default => pack('e', self::real($item)),
            };
        }

        return $bytes;
    }

    /**
     * Sets the array's elements from its bytes.
     *
     * @param Array_<mixed> $array
     */
    private static function store(Array_ $array, string $bytes): void
    {
        $size = self::SIZES[$array->of ?? 'byte'];
        foreach ($array->items as $i => $_) {
            $chunk = substr($bytes, $i * $size, $size);
            $array->items[$i] = match ($array->of) {
                'bool' => $chunk !== "\x00",
                'byte' => ord($chunk),
                'sbyte' => ord($chunk) >= 128 ? ord($chunk) - 256 : ord($chunk),
                'short' => ($v = self::unpacked('v', $chunk)) >= 0x8000 ? $v - 0x10000 : $v,
                'ushort' => self::unpacked('v', $chunk),
                'char' => mb_chr(self::unpacked('v', $chunk)) ?: "\0",
                'int' => ($v = self::unpacked('V', $chunk)) >= 0x80000000 ? $v - 0x100000000 : $v,
                'uint' => self::unpacked('V', $chunk),
                'long', 'ulong' => self::unpacked('P', $chunk),
                'float' => self::unpackedReal('g', $chunk),
                default => self::unpackedReal('e', $chunk),
            };
        }
    }

    private static function integer(mixed $value): int
    {
        return is_int($value) ? $value : (is_float($value) ? (int) $value : (int) (bool) $value);
    }

    private static function real(mixed $value): float
    {
        return is_float($value) || is_int($value) ? (float) $value : 0.0;
    }

    private static function unpacked(string $format, string $chunk): int
    {
        $value = (unpack($format, $chunk) ?: [])[1] ?? 0;

        return is_int($value) ? $value : 0;
    }

    private static function unpackedReal(string $format, string $chunk): float
    {
        $value = (unpack($format, $chunk) ?: [])[1] ?? 0.0;

        return is_float($value) || is_int($value) ? (float) $value : 0.0;
    }
}
