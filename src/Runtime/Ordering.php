<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

use SharpPhp\Runtime\System\Collections\Generic\IComparer;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\System\StringComparer;

/**
 * Sorting and searching as .NET's arrays and lists do it.
 *
 * @internal
 */
final class Ordering
{
    /**
     * The comparison of a comparer, a Comparison<T>, or (null) the default order.
     *
     * @return \Closure(mixed, mixed): int
     */
    public static function by(mixed $comparer): \Closure
    {
        if ($comparer instanceof \Closure) {
            /** @var \Closure(mixed, mixed): int $comparer */
            return $comparer;
        }
        if ($comparer instanceof StringComparer) {
            /** @var \Closure(mixed, mixed): int */
            return $comparer->order();
        }
        if ($comparer instanceof IComparer || $comparer instanceof System\Collections\IComparer) {
            return $comparer->compare(...);
        }

        return Op::compare(...);
    }

    /**
     * The comparer of a type when it is not the default one: chars are compared by their codes.
     *
     * @return IComparer<mixed>|null
     */
    public static function of(?string $type): ?IComparer
    {
        return $type === 'char' ? StringComparer::getOrdinal() : null;
    }

    /**
     * The values in order, as List<T>.Sort() and Array.Sort() leave them. They do not keep the order of equal values, but
     * what becomes of it is always the same: only when there are such values, .NET's own algorithm sorts them.
     *
     * @template T
     * @param list<T> $items
     * @return list<T>
     */
    public static function sort(array $items, mixed $comparer = null): array
    {
        if (count($items) < 2) {
            return $items;
        }
        if ($comparer === null && self::areNumbers($items)) {
            sort($items, SORT_NUMERIC); // @phpstan-ignore argument.type (numbers, see areNumbers())

            return $items;
        }
        // Decimals: by numbers that PHP sorts itself.
        if ($comparer === null && $items[0] instanceof System\Decimal && ($numbers = System\Decimal::sortKeys($items)) !== null) {
            asort($numbers, SORT_NUMERIC);

            return array_map(static fn(int $i): mixed => $items[$i], array_keys($numbers));
        }
        // Strings in the default order: by ICU's sort keys, which PHP sorts itself, when no two are equal.
        if ($comparer === null && is_string($items[0]) && array_filter($items, static fn(mixed $x): bool => !is_string($x)) === []) {
            $keys = Op::sortKeys($items);
            if ($keys !== null && count(array_unique($keys)) === count($keys)) {
                asort($keys, SORT_STRING);

                return array_map(static fn(int $i): mixed => $items[$i], array_keys($keys));
            }
        }
        $compare = self::by($comparer);
        $sorted = $items;
        try {
            usort($sorted, $compare);
            for ($i = count($sorted) - 1; $i > 0; $i--) {
                if ($sorted[$i - 1] !== $sorted[$i] && $compare($sorted[$i - 1], $sorted[$i]) === 0) {
                    break;
                }
            }
            if ($i === 0) {
                return $sorted;
            }
            self::introSort($items, 0, count($items), 2 * strlen(decbin(count($items))), $compare);
        } catch (\Throwable $e) {
            throw new InvalidOperationException('Failed to compare two elements in the array.', $e);
        }

        return array_values($items);
    }

    /**
     * The positions of the values, in the order of the values (Array.Sort(keys, items)).
     *
     * @param list<mixed> $keys
     * @return list<int>
     */
    public static function order(array $keys, mixed $comparer = null): array
    {
        $compare = self::by($comparer);

        return self::sort(array_keys($keys), static fn(int $a, int $b): int => $compare($keys[$a], $keys[$b]));
    }

    /**
     * The index of a value in sorted ones, or the complement (~) of where it would be.
     *
     * @param array<int, mixed> $items
     * @param int $low the first index to look at
     * @param int $high the last one
     */
    public static function search(array $items, int $low, int $high, mixed $value, mixed $comparer = null): int
    {
        $compare = self::by($comparer);
        while ($low <= $high) {
            $middle = $low + (($high - $low) >> 1);
            try {
                $order = $compare($items[$middle], $value);
            } catch (\Throwable $e) {
                throw new InvalidOperationException('Failed to compare two elements in the array.', $e);
            }
            if ($order === 0) {
                return $middle;
            }
            if ($order < 0) {
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        return ~$low;
    }

    /**
     * Whether the values are ints, or floats without NaN: PHP sorts those itself.
     *
     * @param list<mixed> $items
     */
    private static function areNumbers(array $items): bool
    {
        foreach ($items as $item) {
            if (!is_int($item) && (!is_float($item) || is_nan($item))) {
                return false;
            }
        }

        return true;
    }

    /**
     * .NET's introspective sort of $keys[$start .. $start + $size - 1].
     *
     * @param array<int, mixed> $keys
     * @param \Closure(mixed, mixed): int $compare
     */
    private static function introSort(array &$keys, int $start, int $size, int $depth, \Closure $compare): void
    {
        while ($size > 1) {
            if ($size === 2) {
                self::swapIfGreater($keys, $start, $start + 1, $compare);

                return;
            }
            if ($size === 3) {
                self::swapIfGreater($keys, $start, $start + 1, $compare);
                self::swapIfGreater($keys, $start, $start + 2, $compare);
                self::swapIfGreater($keys, $start + 1, $start + 2, $compare);

                return;
            }
            if ($size <= 16) {
                self::insertionSort($keys, $start, $size, $compare);

                return;
            }
            if ($depth === 0) {
                self::heapSort($keys, $start, $size, $compare);

                return;
            }
            $depth--;
            $pivot = self::partition($keys, $start, $size, $compare);
            self::introSort($keys, $start + $pivot + 1, $size - $pivot - 1, $depth, $compare);
            $size = $pivot;
        }
    }

    /**
     * Moves the smaller values before a pivot and the others after it; where the pivot is, counted from $start.
     *
     * @param array<int, mixed> $keys
     * @param \Closure(mixed, mixed): int $compare
     */
    private static function partition(array &$keys, int $start, int $size, \Closure $compare): int
    {
        $high = $start + $size - 1;
        $middle = $start + (($size - 1) >> 1);
        self::swapIfGreater($keys, $start, $middle, $compare);
        self::swapIfGreater($keys, $start, $high, $compare);
        self::swapIfGreater($keys, $middle, $high, $compare);
        $pivot = $keys[$middle];
        [$keys[$middle], $keys[$high - 1]] = [$keys[$high - 1], $keys[$middle]];
        $left = $start;
        $right = $high - 1;
        while ($left < $right) {
            do {
                $left++;
            } while ($compare($keys[$left], $pivot) < 0);
            do {
                $right--;
            } while ($compare($pivot, $keys[$right]) < 0);
            if ($left >= $right) {
                break;
            }
            [$keys[$left], $keys[$right]] = [$keys[$right], $keys[$left]];
        }
        if ($left !== $high - 1) {
            [$keys[$left], $keys[$high - 1]] = [$keys[$high - 1], $keys[$left]];
        }

        return $left - $start;
    }

    /**
     * @param array<int, mixed> $keys
     * @param \Closure(mixed, mixed): int $compare
     */
    private static function swapIfGreater(array &$keys, int $i, int $j, \Closure $compare): void
    {
        if ($compare($keys[$i], $keys[$j]) > 0) {
            [$keys[$i], $keys[$j]] = [$keys[$j], $keys[$i]];
        }
    }

    /**
     * @param array<int, mixed> $keys
     * @param \Closure(mixed, mixed): int $compare
     */
    private static function insertionSort(array &$keys, int $start, int $size, \Closure $compare): void
    {
        for ($i = $start; $i < $start + $size - 1; $i++) {
            $key = $keys[$i + 1];
            for ($j = $i; $j >= $start && $compare($key, $keys[$j]) < 0; $j--) {
                $keys[$j + 1] = $keys[$j];
            }
            $keys[$j + 1] = $key;
        }
    }

    /**
     * @param array<int, mixed> $keys
     * @param \Closure(mixed, mixed): int $compare
     */
    private static function heapSort(array &$keys, int $start, int $size, \Closure $compare): void
    {
        for ($i = $size >> 1; $i >= 1; $i--) {
            self::downHeap($keys, $start, $i, $size, $compare);
        }
        for ($i = $size; $i > 1; $i--) {
            [$keys[$start], $keys[$start + $i - 1]] = [$keys[$start + $i - 1], $keys[$start]];
            self::downHeap($keys, $start, 1, $i - 1, $compare);
        }
    }

    /**
     * @param array<int, mixed> $keys
     * @param \Closure(mixed, mixed): int $compare
     */
    private static function downHeap(array &$keys, int $start, int $i, int $size, \Closure $compare): void
    {
        $key = $keys[$start + $i - 1];
        while ($i <= $size >> 1) {
            $child = 2 * $i;
            if ($child < $size && $compare($keys[$start + $child - 1], $keys[$start + $child]) < 0) {
                $child++;
            }
            if ($compare($key, $keys[$start + $child - 1]) >= 0) {
                break;
            }
            $keys[$start + $i - 1] = $keys[$start + $child - 1];
            $i = $child;
        }
        $keys[$start + $i - 1] = $key;
    }
}
