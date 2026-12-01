<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.ArraySegment<T>: part of an array.
 *
 * @template T
 * @sharp-element T
 * @implements \ArrayAccess<int, T>
 * @implements \IteratorAggregate<int, T>
 */
final class ArraySegment implements \ArrayAccess, \IteratorAggregate, \Countable
{
    /** The number of elements. */
    public private(set) int $Count;

    /** Where it starts in the array. */
    public private(set) int $Offset;

    /**
     * The whole array.
     *
     * @var Array_<T>
     */
    private Array_ $array;

    /**
     * @param Array_<T> $array
     * @sharp-param T[] $array
     */
    public function __construct(Array_ $array, int $offset = 0, ?int $count = null)
    {
        $count ??= count($array->items) - $offset;
        if ($offset < 0 || $count < 0 || $offset + $count > count($array->items)) {
            throw new ArgumentException('Offset and length were out of bounds for the array or count is greater than the number of elements from index to the end of the source collection.');
        }
        $this->array = $array;
        $this->Offset = $offset;
        $this->Count = $count;
    }

    /**
     * A new array of its elements.
     *
     * @return Array_<T>
     * @sharp-return T[]
     */
    public function toArray(): Array_
    {
        return new Array_(array_slice($this->array->items, $this->Offset, $this->Count), $this->array->of);
    }

    /**
     * A part of it.
     *
     * @return self<T>
     */
    public function slice(int $index, ?int $count = null): self
    {
        return new self($this->array, $this->Offset + $index, $count ?? $this->Count - $index);
    }

    public function count(): int
    {
        return max(0, $this->Count);
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        return new \ArrayIterator($this->toArray()->items);
    }

    public function offsetExists(mixed $offset): bool
    {
        return $offset >= 0 && $offset < $this->Count;
    }

    /** @return T */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->array->items[$this->at($offset)];
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->array->items[$this->at($offset)] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new NotSupportedException();
    }

    private function at(?int $index): int
    {
        if ($index === null || $index < 0 || $index >= $this->Count) {
            throw new ArgumentOutOfRangeException('index', 'Index was out of range. Must be non-negative and less than the size of the collection.');
        }

        return $this->Offset + $index;
    }
}
