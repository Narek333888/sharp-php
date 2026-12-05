<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Concurrent;

use SharpPhp\Runtime\Sequence;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\IDisposable;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\System\ObjectDisposedException;
use SharpPhp\Runtime\System\Threading\CancellationToken;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Concurrent.BlockingCollection<T>: elements that some add and others take. One thread runs SharpPHP
 * code, so what would wait for another one (taking from an empty collection, adding to a full one) throws
 * InvalidOperationException.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection IReadOnlyCollection
 * @sharp-nongeneric ICollection
 *
 * @implements \IteratorAggregate<int, T>
 */
class BlockingCollection implements \IteratorAggregate, \Countable, \JsonSerializable, IDisposable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    /** @var IProducerConsumerCollection<T> */
    private readonly IProducerConsumerCollection $elements;

    private readonly int $capacity;

    private bool $complete = false;

    private bool $disposed = false;

    /** The number of elements. */
    public int $Count {
        get {
            $this->assertNotDisposed();

            return $this->elements->Count;
        }
    }

    /** How many elements it takes; -1 for any number. */
    public int $BoundedCapacity {
        get => $this->capacity;
    }

    /** Whether CompleteAdding was called. */
    public bool $IsAddingCompleted {
        get => $this->complete;
    }

    /** Whether CompleteAdding was called and all elements were taken. */
    public bool $IsCompleted {
        get => $this->complete && $this->elements->Count === 0;
    }

    /**
     * @param IProducerConsumerCollection<T>|int|null $collection what keeps the elements, or the capacity
     * @sharp-overload fn()
     * @sharp-overload fn(int $boundedCapacity)
     * @sharp-overload fn(IProducerConsumerCollection<T> $collection)
     * @sharp-overload fn(IProducerConsumerCollection<T> $collection, int $boundedCapacity)
     */
    public function __construct(IProducerConsumerCollection|int|null $collection = null, ?int $boundedCapacity = null, private readonly ?string $of = null)
    {
        $capacity = is_int($collection) ? $collection : $boundedCapacity;
        if ($capacity !== null && $capacity < 1) {
            throw new ArgumentOutOfRangeException('boundedCapacity', $capacity, "boundedCapacity ('$capacity') must be a non-negative and non-zero value.");
        }
        if ($collection === null && func_num_args() > 0 && $of === null) {
            throw new ArgumentNullException('collection');
        }
        $this->capacity = $capacity ?? -1;
        $this->elements = $collection instanceof IProducerConsumerCollection ? $collection : new ConcurrentQueue([], $of);
    }

    /**
     * Adds an element.
     *
     * @param T $item
     */
    public function add(mixed $item, ?CancellationToken $cancellationToken = null): void
    {
        $cancellationToken?->throwIfCancellationRequested();
        if (!$this->tryAdd($item)) {
            throw new InvalidOperationException('The collection is full, and no other thread could take an element.');
        }
    }

    /**
     * Adds an element; false when the collection is full.
     *
     * @param T $item
     */
    public function tryAdd(mixed $item, int $millisecondsTimeout = 0, ?CancellationToken $cancellationToken = null): bool
    {
        $cancellationToken?->throwIfCancellationRequested();
        $this->assertNotDisposed();
        if ($this->complete) {
            throw new InvalidOperationException('The collection has been marked as complete with regards to additions.');
        }

        return ($this->capacity < 0 || $this->elements->Count < $this->capacity) && $this->elements->tryAdd($item);
    }

    /**
     * Removes an element and returns it.
     *
     * @return T
     */
    public function take(?CancellationToken $cancellationToken = null): mixed
    {
        $cancellationToken?->throwIfCancellationRequested();
        if (!$this->tryTake($item, 0, $cancellationToken)) {
            throw new InvalidOperationException($this->complete
                ? 'The collection argument is empty and has been marked as complete with regards to additions.'
                : 'The collection is empty, and no other thread could add an element.');
        }

        /** @var T $item */
        return $item;
    }

    /**
     * Removes an element and gives it; false when there is none.
     *
     * @param-out T|null $item
     */
    public function tryTake(mixed &$item, int $millisecondsTimeout = 0, ?CancellationToken $cancellationToken = null): bool
    {
        $cancellationToken?->throwIfCancellationRequested();
        $this->assertNotDisposed();

        return $this->elements->tryTake($item);
    }

    /** No more elements are added. */
    public function completeAdding(): void
    {
        $this->assertNotDisposed();
        $this->complete = true;
    }

    /**
     * Takes the elements one by one, until there are no more.
     *
     * @return iterable<T>
     */
    public function getConsumingEnumerable(?CancellationToken $cancellationToken = null): iterable
    {
        return new Sequence(function () use ($cancellationToken): \Generator {
            while ($this->tryTake($item, 0, $cancellationToken)) {
                yield $item;
            }
            if (!$this->complete) {
                throw new InvalidOperationException('The collection is empty, and no other thread could add an element.');
            }
        });
    }

    /**
     * A new array of the elements.
     *
     * @return T[]
     */
    public function toArray(): array
    {
        return $this->elements->toArray();
    }

    /** Ends the use of the collection. */
    public function dispose(): void
    {
        $this->disposed = true;
    }

    private function assertNotDisposed(): void
    {
        if ($this->disposed) {
            throw new ObjectDisposedException('System.Collections.Concurrent.BlockingCollection`1');
        }
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        $this->assertNotDisposed();
        yield from $this->elements->toArray();
    }

    /** The .NET type name, System.Collections.Concurrent.BlockingCollection`1[System.Int32]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, $this->of);
    }
}
