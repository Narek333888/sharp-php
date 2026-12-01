<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\System\Linq\Enumerable;
use SharpPhp\Runtime\TypeCheck;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Generic.Queue<T>
 *
 * @template T
 * @sharp-element T
 * @sharp-collection IReadOnlyCollection
 *
 * @implements \IteratorAggregate<int, T>
 */
class Queue implements \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @use EnumerableMethods<T> */
    use EnumerableMethods;

    /** @var array<int, T> the elements, from the index $head on */
    private array $items = [];

    private int $head = 0;

    private int $capacity = 0;

    private int $version = 0;

    public int $Count {
        get => count($this->items);
    }

    /** How many elements the queue has room for before it grows; the count never is limited by it. */
    public int $Capacity {
        get => $this->capacity;
    }

    /**
     * @param iterable<T>|int|null $collection elements to enqueue, or an initial capacity
     * @sharp-overload ()
     * @sharp-overload (int $capacity)
     * @sharp-overload (iterable<T> $collection)
     */
    public function __construct(iterable|int|null $collection = [], private readonly ?string $of = null)
    {
        if (is_int($collection)) {
            $this->capacity = $collection < 0
                ? throw new ArgumentOutOfRangeException('capacity', $collection, "capacity ('$collection') must be a non-negative value.")
                : $collection;

            return;
        }
        foreach ($collection ?? throw new ArgumentNullException('collection') as $item) {
            $this->enqueue($item);
        }
    }

    /**
     * Adds an element at the end.
     *
     * @param T $item
     */
    public function enqueue(mixed $item): void
    {
        $checked = $this->of === null ? $item : TypeCheck::check($item, $this->of);
        /** @var T $checked */
        $this->items[] = $checked;
        if (count($this->items) > $this->capacity) {
            $this->capacity = max($this->capacity * 2, $this->capacity + 4);
        }
        $this->version++;
    }

    /**
     * Removes the first element and returns it; InvalidOperationException when there is none.
     *
     * @return T
     */
    public function dequeue(): mixed
    {
        if ($this->items === []) {
            throw new InvalidOperationException('Queue empty.');
        }

        return $this->shift();
    }

    /**
     * The first element; InvalidOperationException when there is none.
     *
     * @return T
     */
    public function peek(): mixed
    {
        if ($this->items === []) {
            throw new InvalidOperationException('Queue empty.');
        }

        return $this->items[$this->head];
    }

    /**
     * Removes the first element and gives it; false when there is none.
     *
     * @param-out T|null $result
     */
    public function tryDequeue(mixed &$result): bool
    {
        if ($this->items === []) {
            $result = null;

            return false;
        }
        $result = $this->shift();

        return true;
    }

    /**
     * Gives the first element; false when there is none.
     *
     * @param-out T|null $result
     */
    public function tryPeek(mixed &$result): bool
    {
        $result = $this->items[$this->head] ?? null;

        return $this->items !== [];
    }

    /** @return T */
    private function shift(): mixed
    {
        $item = $this->items[$this->head];
        unset($this->items[$this->head]);
        $this->head++;
        $this->version++;
        // The array keeps the room of what was removed: now and then the rest moves to a new one.
        if ($this->head >= 256 && $this->head > count($this->items)) {
            $this->items = array_values($this->items);
            $this->head = 0;
        } elseif ($this->items === []) {
            $this->items = [];
            $this->head = 0;
        }

        return $item;
    }

    /**
     * Whether an element equals $item.
     *
     * @param T $item
     */
    public function contains(mixed $item): bool
    {
        foreach ($this->items as $existing) {
            if (Op::equals($existing, $item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Copies the elements into an array, at an index of it.
     *
     * @param Array_<T>|null $array
     * @sharp-overload (T[] $array, int $arrayIndex)
     */
    public function copyTo(?Array_ $array, int $arrayIndex): void
    {
        $array ??= throw new ArgumentNullException('array');
        Bounds::start($arrayIndex, count($array->items), 'arrayIndex');
        if (count($array->items) - $arrayIndex < count($this->items)) {
            Bounds::range(0, 1, 0);
        }
        Bounds::copyTo($this->sequence(), $array, $arrayIndex);
    }

    /**
     * queue.Clear(): removes every element. A foreach running over the queue throws
     * InvalidOperationException at its next step, as in .NET.
     */
    public function clear(): void
    {
        $this->items = [];
        $this->head = 0;
        $this->version++;
    }

    /** Makes room for at least $capacity elements and returns the new capacity. */
    public function ensureCapacity(int $capacity): int
    {
        if ($capacity < 0) {
            throw new ArgumentOutOfRangeException('capacity', $capacity, "capacity ('$capacity') must be a non-negative value.");
        }
        if ($capacity > $this->capacity) {
            $this->capacity = max($capacity, $this->capacity * 2, $this->capacity + 4);
            $this->version++;
        }

        return $this->capacity;
    }

    /** Lowers the capacity to $capacity, or to the count when less than 90% of it is used. */
    public function trimExcess(?int $capacity = null): void
    {
        $count = count($this->items);
        if ($capacity !== null && $capacity < $count) {
            throw new ArgumentOutOfRangeException('capacity', $capacity, "capacity ('$capacity') must be greater than or equal to '$count'.");
        }
        $new = $capacity ?? ($count < (int) ($this->capacity * 0.9) ? $count : $this->capacity);
        if ($new !== $this->capacity) {
            $this->capacity = $new;
            $this->version++;
        }
    }

    /**
     * @internal
     * @return list<T>
     */
    public function sequence(): array
    {
        return array_values($this->items);
    }

    /**
     * queue.ToString(): the .NET type name, System.Collections.Generic.Queue`1[System.Int32]
     * (System.Object when the element type is not known).
     */
    public function toString(): string
    {
        return 'System.Collections.Generic.Queue`1[' . TypeName::ofSpec($this->of ?? 'mixed') . ']';
    }

    /** @return \Generator<int, T> */
    public function getIterator(): \Generator
    {
        $version = $this->version;
        $i = 0;
        foreach ($this->items as $item) {
            yield $i++ => $item;
            if ($version !== $this->version) {
                throw new InvalidOperationException('Collection was modified; enumeration operation may not execute.');
            }
        }
    }

    /**
     * LINQ's Count() and Count(x => ...), and Countable's count() (PHP method names ignore case,
     * so the two must be one method).
     */
    public function count(?\Closure $predicate = null): int
    {
        return $predicate === null ? count($this->items) : Enumerable::count($this, $predicate);
    }

    /**
     * json_encode() (and Laravel's JSON responses) write the items as a JSON array.
     *
     * @return list<mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->sequence();
    }
}
