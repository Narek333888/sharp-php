<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;

/**
 * System.Array static helpers. Arrays are passed by reference where C# mutates them in place.
 */
final class Array_
{
    /** @param array<mixed> $array */
    public static function sort(array &$array, ?\Closure $comparison = null): void
    {
        usort($array, $comparison ?? Op::compare(...));
    }

    /** @param array<mixed> $array */
    public static function reverse(array &$array): void
    {
        $array = array_reverse($array);
    }

    /** @param array<mixed> $array */
    public static function indexOf(array $array, mixed $value): int
    {
        foreach ($array as $i => $item) {
            if (Op::equals($item, $value)) {
                return $i;
            }
        }

        return -1;
    }

    /** @param array<mixed> $array */
    public static function exists(array $array, \Closure $match): bool
    {
        foreach ($array as $item) {
            if ($match($item)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<mixed> $array */
    public static function find(array $array, \Closure $match): mixed
    {
        foreach ($array as $item) {
            if ($match($item)) {
                return $item;
            }
        }

        return null;
    }

    /** @param array<mixed> $array */
    public static function fill(array &$array, mixed $value): void
    {
        $array = array_fill(0, count($array), $value);
    }

    /**
     * @param array<mixed>|null $array
     * @param-out list<mixed> $array
     * @param mixed $fill the elements' default value: the compiler passes 0 for an int[], ... (C#'s default(T))
     */
    public static function resize(?array &$array, int $newSize, mixed $fill = null): void
    {
        $array ??= [];
        $array = array_values(count($array) >= $newSize ? array_slice($array, 0, $newSize) : array_pad($array, $newSize, $fill));
    }

    /** @return mixed[] */
    public static function Empty(): array
    {
        return [];
    }
}
