<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Concurrent;

use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\Collections\Generic\Stack;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Concurrent.ConcurrentBag<T>: elements in no order; one thread takes the one that it added last.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection IReadOnlyCollection
 * @sharp-nongeneric ICollection
 *
 * @implements IProducerConsumerCollection<T>
 */
class ConcurrentBag implements IProducerConsumerCollection, \JsonSerializable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    /** @var Stack<T> */
    private readonly Stack $stack;

    /** The number of elements. */
    public int $Count {
        get => $this->stack->Count;
    }

    /** Whether there are no elements. */
    public bool $IsEmpty {
        get => $this->stack->Count === 0;
    }

    /**
     * @param iterable<T>|null $collection
     * @sharp-overload fn()
     * @sharp-overload fn(iterable<T> $collection)
     */
    public function __construct(?iterable $collection = [], private readonly ?string $of = null)
    {
        $this->stack = new Stack($collection ?? throw new ArgumentNullException('collection'), $of);
    }

    /**
     * Adds an element.
     *
     * @param T $item
     */
    public function add(mixed $item): void
    {
        $this->stack->push($item);
    }

    /**
     * Removes an element and gives it; false when there is none.
     *
     * @param-out T|null $result
     */
    public function tryTake(mixed &$result): bool
    {
        return $this->stack->tryPop($result);
    }

    /**
     * Gives an element; false when there is none.
     *
     * @param-out T|null $result
     */
    public function tryPeek(mixed &$result): bool
    {
        return $this->stack->tryPeek($result);
    }

    /** @internal what IProducerConsumerCollection<T> asks for */
    public function tryAdd(mixed $item): bool
    {
        $this->stack->push($item);

        return true;
    }

    /** Removes every element. */
    public function clear(): void
    {
        $this->stack->clear();
    }

    /**
     * A new array of the elements.
     *
     * @return T[]
     */
    public function toArray(): array
    {
        return $this->stack->sequence();
    }

    /**
     * Copies the elements into an array, at an index of it.
     *
     * @param Array_<T>|null $array
     * @sharp-overload fn(T[] $array, int $index)
     */
    public function copyTo(?Array_ $array, int $index): void
    {
        $array ??= throw new ArgumentNullException('array');
        if ($index < 0) {
            throw new ArgumentOutOfRangeException('index');
        }
        if ($index + $this->Count > count($array->items)) {
            throw new ArgumentException('The number of elements in the collection is greater than the available space from index to the end of the destination array.', 'index');
        }
        foreach ($this->toArray() as $item) {
            $array->items[$index++] = $item;
        }
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        yield from $this->stack->sequence();
    }

    /** The .NET type name, System.Collections.Concurrent.ConcurrentBag`1[System.Int32]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, $this->of);
    }
}
