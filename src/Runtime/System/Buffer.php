<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Buffer: copies bytes between arrays.
 */
final class Buffer
{
    /**
     * Copies $count bytes of a byte[] to another (or the same) one.
     *
     * @param Array_<int> $src
     * @sharp-param byte[] $src
     * @param Array_<int> $dst
     * @sharp-param byte[] $dst
     */
    public static function blockCopy(Array_ $src, int $srcOffset, Array_ $dst, int $dstOffset, int $count): void
    {
        if ($src->of !== 'byte' || $dst->of !== 'byte') {
            throw new NotSupportedException('Buffer.BlockCopy takes byte[] here.');
        }
        Array_::copy($src, $srcOffset, $dst, $dstOffset, $count);
    }

    /**
     * The number of bytes of a byte[].
     *
     * @param Array_<int> $array
     * @sharp-param byte[] $array
     */
    public static function byteLength(Array_ $array): int
    {
        return count($array->items);
    }
}
