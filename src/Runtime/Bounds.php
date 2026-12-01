<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;

/**
 * The checks of indexes and ranges that .NET's collections share.
 *
 * @internal
 */
final class Bounds
{
    /** ArgumentOutOfRangeException for a negative number. */
    public static function notNegative(int $value, string $name): void
    {
        if ($value < 0) {
            throw new ArgumentOutOfRangeException($name, 'Non-negative number required.');
        }
    }

    /** ArgumentOutOfRangeException for a negative number, as newer methods of .NET word it. */
    public static function zeroOrMore(int $value, string $name): void
    {
        if ($value < 0) {
            throw new ArgumentOutOfRangeException($name, $value, "$name ('$value') must be a non-negative value.");
        }
    }

    /** ArgumentOutOfRangeException unless 0 <= index < size. */
    public static function index(mixed $index, int $size, string $name = 'index'): void
    {
        if (!is_int($index) || $index < 0 || $index >= $size) {
            throw new ArgumentOutOfRangeException($name, 'Index was out of range. Must be non-negative and less than the size of the collection.');
        }
    }

    /** ArgumentOutOfRangeException unless 0 <= index <= size. */
    public static function start(int $index, int $size, string $name = 'index'): void
    {
        if ($index < 0 || $index > $size) {
            throw new ArgumentOutOfRangeException($name, 'Index was out of range. Must be non-negative and less than or equal to the size of the collection.');
        }
    }

    /** ArgumentException unless there are $count elements from $index on. */
    public static function range(int $index, int $count, int $size): void
    {
        self::notNegative($index, 'index');
        self::notNegative($count, 'count');
        if ($index + $count > $size) {
            throw new ArgumentException('Offset and length were out of bounds for the array or count is greater than the number of elements from index to the end of the source collection.');
        }
    }

    /** ArgumentOutOfRangeException unless there are $count elements from $index on, for a search. */
    public static function count(int $index, int $count, int $size): void
    {
        if ($count < 0 || $index + $count > $size) {
            throw new ArgumentOutOfRangeException('count', 'Count must be positive and count must refer to a location within the string/array/collection.');
        }
    }

    /**
     * Copies the values into an array, as Array.Copy() does.
     *
     * @param array<int, mixed> $items
     * @param Array_<mixed>|null $target
     */
    public static function copy(array $items, ?Array_ $target, int $index): void
    {
        if ($target === null) {
            throw new ArgumentNullException('destinationArray');
        }
        if ($index < 0) {
            throw new ArgumentOutOfRangeException('destinationIndex', $index, "destinationIndex ('$index') must be greater than or equal to '0'.");
        }
        if ($index + count($items) > count($target->items)) {
            throw new ArgumentException("Destination array was not long enough. Check the destination index, length, and the array's lower bounds.", 'destinationArray');
        }
        foreach (Op::copyElements($items) as $item) {
            $target->items[$index++] = $item;
        }
    }

    /**
     * Copies the values into an array, as most collections check it.
     *
     * @param array<int, mixed> $items
     * @param Array_<mixed>|null $target
     */
    public static function copyTo(array $items, ?Array_ $target, int $index, string $indexName = 'arrayIndex', string $message = 'Destination array is not long enough to copy all the items in the collection. Check array index and length.'): void
    {
        if ($target === null) {
            throw new ArgumentNullException('array');
        }
        self::notNegative($index, $indexName);
        if ($index > count($target->items) || $index + count($items) > count($target->items)) {
            throw new ArgumentException($message);
        }
        foreach (Op::copyElements($items) as $item) {
            $target->items[$index++] = $item;
        }
    }
}
