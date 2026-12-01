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
 * System.Collections.Generic.Stack<T> (last in, first out)
 *
 * @template T
 * @sharp-element T
 * @sharp-collection IReadOnlyCollection
 *
 * @implements \IteratorAggregate<int, T>
 */
class Stack implements \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @use EnumerableMethods<T> */
    use EnumerableMethods;

    /** @var list<T> */
    private array $items = [];

    private int $capacity = 0;

    private int $version = 0;

    public int $Count {
        get => count($this->items);
    }

    /** How many elements the stack has room for before it grows; the count never is limited by it. */
    public int $Capacity {
        get => $this->capacity;
    }

    /**
     * @param iterable<T>|int|null $collection elements to push, or an initial capacity
     * @sharp-overload ()
     * @sharp-overload (int $capacity)
     * @sharp-overload (iterable<T> $collection)
     */
    public function __construct(iterable|int|null $collection = [], private readonly ?string $of = null)
    {
        if (is_int($collection)) {
            $this->capacity = self::notNegative($collection);

            return;
        }
        foreach ($collection ?? throw new ArgumentNullException('collection') as $item) {
            $this->push($item);
        }
        $this->capacity = count($this->items);
    }

    private static function notNegative(int $capacity): int
    {
        return $capacity >= 0 ? $capacity : throw new ArgumentOutOfRangeException('capacity', $capacity, "capacity ('$capacity') must be a non-negative value.");
    }

    /**
     * Adds an element at the top.
     *
     * @param T $item
     */
    public function push(mixed $item): void
    {
        $checked = $this->of === null ? $item : TypeCheck::check($item, $this->of);
        /** @var T $checked */
        $this->items[] = $checked;
        if (count($this->items) > $this->capacity) {
            $this->capacity = $this->capacity === 0 ? 4 : $this->capacity * 2;
        }
        $this->version++;
    }

    /**
     * Removes the element at the top and returns it; InvalidOperationException when there is none.
     *
     * @return T
     */
    public function pop(): mixed
    {
        if ($this->items === []) {
            throw new InvalidOperationException('Stack empty.');
        }

        $this->version++;

        return array_pop($this->items);
    }

    /**
     * The element at the top; InvalidOperationException when there is none.
     *
     * @return T
     */
    public function peek(): mixed
    {
        if ($this->items === []) {
            throw new InvalidOperationException('Stack empty.');
        }

        return $this->items[count($this->items) - 1];
    }

    /**
     * Removes the element at the top and gives it; false when there is none.
     *
     * @param-out T|null $result
     */
    public function tryPop(mixed &$result): bool
    {
        if ($this->items === []) {
            $result = null;

            return false;
        }
        $result = array_pop($this->items);
        $this->version++;

        return true;
    }

    /**
     * Gives the element at the top; false when there is none.
     *
     * @param-out T|null $result
     */
    public function tryPeek(mixed &$result): bool
    {
        $result = $this->items[count($this->items) - 1] ?? null;

        return $this->items !== [];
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
     * Copies the elements, the one at the top first, into an array, at an index of it.
     *
     * @param Array_<T>|null $array
     * @sharp-overload (T[] $array, int $arrayIndex)
     */
    public function copyTo(?Array_ $array, int $arrayIndex): void
    {
        $array ??= throw new ArgumentNullException('array');
        $size = count($array->items);
        if ($arrayIndex < 0 || $arrayIndex > $size) {
            throw new ArgumentOutOfRangeException('arrayIndex', $arrayIndex, 'Index was out of range. Must be non-negative and less than or equal to the size of the collection.');
        }
        if ($size - $arrayIndex < count($this->items)) {
            Bounds::range(0, 1, 0);
        }
        Bounds::copyTo($this->sequence(), $array, $arrayIndex);
    }

    /**
     * stack.Clear(): removes every element. A foreach running over the stack throws
     * InvalidOperationException at its next step, as in .NET.
     */
    public function clear(): void
    {
        $this->items = [];
        $this->version++;
    }

    /** Makes room for at least $capacity elements and returns the new capacity. */
    public function ensureCapacity(int $capacity): int
    {
        if (self::notNegative($capacity) > $this->capacity) {
            $this->capacity = max($capacity, $this->capacity === 0 ? 4 : $this->capacity * 2);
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
        $this->capacity = $capacity ?? ($count < (int) ($this->capacity * 0.9) ? $count : $this->capacity);
    }

    /**
     * @internal
     * @return list<T>
     */
    public function sequence(): array
    {
        return array_reverse($this->items);
    }

    /**
     * stack.ToString(): the .NET type name, System.Collections.Generic.Stack`1[System.Int32]
     * (System.Object when the element type is not known).
     */
    public function toString(): string
    {
        return 'System.Collections.Generic.Stack`1[' . TypeName::ofSpec($this->of ?? 'mixed') . ']';
    }

    /** @return \Generator<int, T> */
    public function getIterator(): \Generator
    {
        $version = $this->version;
        $items = $this->items;
        for ($i = count($items) - 1; $i >= 0; $i--) {
            yield $items[$i];
            if ($version !== $this->version) {
                throw new InvalidOperationException('Collection was modified after the enumerator was instantiated.');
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
