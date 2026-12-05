<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Concurrent;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\Collections\Generic\Queue;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Concurrent.ConcurrentQueue<T>: a queue that may be changed while a foreach runs over it.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection IReadOnlyCollection
 * @sharp-nongeneric ICollection
 *
 * @implements IProducerConsumerCollection<T>
 */
class ConcurrentQueue implements IProducerConsumerCollection, \JsonSerializable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    /** @var Queue<T> */
    private readonly Queue $queue;

    /** The number of elements. */
    public int $Count {
        get => $this->queue->Count;
    }

    /** Whether there are no elements. */
    public bool $IsEmpty {
        get => $this->queue->Count === 0;
    }

    /**
     * @param iterable<T>|null $collection
     * @sharp-overload fn()
     * @sharp-overload fn(iterable<T> $collection)
     */
    public function __construct(?iterable $collection = [], private readonly ?string $of = null)
    {
        $this->queue = new Queue($collection ?? throw new ArgumentNullException('collection'), $of);
    }

    /**
     * Adds an element at the end.
     *
     * @param T $item
     */
    public function enqueue(mixed $item): void
    {
        $this->queue->enqueue($item);
    }

    /**
     * Removes the first element and gives it; false when there is none.
     *
     * @param-out T|null $result
     */
    public function tryDequeue(mixed &$result): bool
    {
        return $this->queue->tryDequeue($result);
    }

    /**
     * Gives the first element; false when there is none.
     *
     * @param-out T|null $result
     */
    public function tryPeek(mixed &$result): bool
    {
        return $this->queue->tryPeek($result);
    }

    /** @internal what IProducerConsumerCollection<T> asks for */
    public function tryAdd(mixed $item): bool
    {
        $this->queue->enqueue($item);

        return true;
    }

    /** @internal what IProducerConsumerCollection<T> asks for */
    public function tryTake(mixed &$item): bool
    {
        return $this->queue->tryDequeue($item);
    }

    /** Removes every element. */
    public function clear(): void
    {
        $this->queue->clear();
    }

    /**
     * A new array of the elements.
     *
     * @return T[]
     */
    public function toArray(): array
    {
        return $this->queue->sequence();
    }

    /**
     * Copies the elements into an array, at an index of it.
     *
     * @param Array_<T>|null $array
     * @sharp-overload fn(T[] $array, int $index)
     */
    public function copyTo(?Array_ $array, int $index): void
    {
        if ($index < 0 && $array !== null) {
            throw new ArgumentOutOfRangeException('index');
        }
        Bounds::copyTo($this->toArray(), $array, $index, 'index');
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        yield from $this->queue->sequence();
    }

    /** The .NET type name, System.Collections.Concurrent.ConcurrentQueue`1[System.Int32]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, $this->of);
    }
}
