<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Concurrent;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\Collections\Generic\Stack;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Concurrent.ConcurrentStack<T>: a stack that may be changed while a foreach runs over it.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection IReadOnlyCollection
 * @sharp-nongeneric ICollection
 *
 * @implements IProducerConsumerCollection<T>
 */
class ConcurrentStack implements IProducerConsumerCollection, \JsonSerializable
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
     * Adds an element at the top.
     *
     * @param T $item
     */
    public function push(mixed $item): void
    {
        $this->stack->push($item);
    }

    /**
     * Adds elements (or $count of them from $startIndex on) at the top, the last one at last.
     *
     * @param Array_<T>|null $items
     * @sharp-overload fn(T[] $items)
     * @sharp-overload fn(T[] $items, int $startIndex, int $count)
     */
    public function pushRange(?Array_ $items, int $startIndex = 0, ?int $count = null): void
    {
        foreach ($this->part($items, $startIndex, $count) as $item) {
            $this->stack->push($item);
        }
    }

    /**
     * Removes the element at the top and gives it; false when there is none.
     *
     * @param-out T|null $result
     */
    public function tryPop(mixed &$result): bool
    {
        return $this->stack->tryPop($result);
    }

    /**
     * Removes elements from the top into an array (or $count of it from $startIndex on); returns how many.
     *
     * @param Array_<T>|null $items
     * @sharp-overload fn(T[] $items)
     * @sharp-overload fn(T[] $items, int $startIndex, int $count)
     */
    public function tryPopRange(?Array_ $items, int $startIndex = 0, ?int $count = null): int
    {
        $room = count($this->part($items, $startIndex, $count));
        for ($taken = 0; $taken < $room && $this->stack->tryPop($item); $taken++) {
            $items?->setValue($item, $startIndex + $taken);
        }

        return $taken;
    }

    /**
     * @param Array_<T>|null $items
     * @return array<int, T>
     */
    private function part(?Array_ $items, int $startIndex, ?int $count): array
    {
        $items ??= throw new ArgumentNullException('items');
        $count ??= count($items->items) - $startIndex;
        Bounds::zeroOrMore($count, 'count');
        Bounds::zeroOrMore($startIndex, 'startIndex');
        if ($startIndex + $count > count($items->items)) {
            throw new ArgumentException("The sum of the startIndex and count arguments must be less than or equal to the collection's Count.");
        }

        return array_slice($items->items, $startIndex, $count);
    }

    /**
     * Gives the element at the top; false when there is none.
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

    /** @internal what IProducerConsumerCollection<T> asks for */
    public function tryTake(mixed &$item): bool
    {
        return $this->stack->tryPop($item);
    }

    /** Removes every element. */
    public function clear(): void
    {
        $this->stack->clear();
    }

    /**
     * A new array of the elements, the one at the top first.
     *
     * @return T[]
     */
    public function toArray(): array
    {
        return $this->stack->sequence();
    }

    /**
     * Copies the elements, the one at the top first, into an array, at an index of it.
     *
     * @param Array_<T>|null $array
     * @sharp-overload fn(T[] $array, int $index)
     */
    public function copyTo(?Array_ $array, int $index): void
    {
        if ($array === null) {
            throw new ArgumentNullException('array');
        }
        Bounds::copy($this->toArray(), $array, $index);
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        yield from $this->stack->sequence();
    }

    /** The .NET type name, System.Collections.Concurrent.ConcurrentStack`1[System.Int32]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, $this->of);
    }
}
