<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\Ordering;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\ObjectModel\ReadOnlyCollection;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\System\Linq\Enumerable;
use SharpPhp\Runtime\TypeCheck;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Generic.List<T>
 *
 * new List<int>() compiles to new List_(of: 'int'): the element type is checked at runtime.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection IList, ICollection, IReadOnlyList, IReadOnlyCollection
 * @sharp-nongeneric ICollection, IList
 *
 * @implements \ArrayAccess<int, T>
 * @implements \IteratorAggregate<int, T>
 */
class List_ implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @use EnumerableMethods<T> */
    use EnumerableMethods;

    /** @var list<T> */
    private array $items = [];

    /** What .NET's list has room for before it grows (see grow()); the count never is limited by it. */
    private int $capacity = 0;

    /**
     * Changes with every modification: a foreach over the list throws when the list changed under it.
     *
     * @internal
     */
    public private(set) int $version = 0;

    public int $Count {
        get => count($this->items);
    }

    /**
     * How many elements the list holds before it needs more room. Not a limit: adding more makes room,
     * as in .NET (the capacity doubles, from 4). Setting it below Count throws ArgumentOutOfRangeException.
     */
    public int $Capacity {
        get => $this->capacity;
        set {
            if ($value < count($this->items)) {
                throw new ArgumentOutOfRangeException('value', 'capacity was less than the current size.');
            }
            $this->capacity = $value;
        }
    }

    /**
     * @param iterable<T>|int|string|null $collection items to copy (a string's chars), or an initial capacity
     * @sharp-overload fn()
     * @sharp-overload fn(int $capacity)
     * @sharp-overload fn(iterable<T> $collection)
     * @sharp-not-null collection
     */
    public function __construct(iterable|int|string|null $collection = [], private readonly ?string $of = null)
    {
        if (is_string($collection)) {
            // new List<char>("abc"): a string is an IEnumerable<char> (T is char here)
            $collection = self::chars($collection);
        }
        if (is_int($collection)) {
            Bounds::notNegative($collection, 'capacity');
            $this->capacity = $collection;

            return;
        }
        $this->addRange($collection);
    }

    /**
     * Adds an item at the end.
     *
     * @param T $item
     */
    public function add(mixed $item): void
    {
        $this->items[] = $this->of === null ? $item : $this->checked($item);
        // grow(), inlined: Add is the hot path of every list.
        $count = count($this->items);
        if ($count > $this->capacity) {
            $this->capacity = max($this->capacity === 0 ? 4 : $this->capacity * 2, $count);
        }
        $this->version++;
    }

    /**
     * @internal
     * @return list<T>
     */
    public function sequence(): array
    {
        return $this->items;
    }

    /**
     * Adds the items at the end.
     *
     * @param iterable<T>|null $collection
     */
    public function addRange(?iterable $collection): void
    {
        $collection = self::sourceItems($collection);
        // A collection of known size makes room once (as .NET does for an ICollection<T>); a sequence
        // is added one element at a time.
        if (is_array($collection) || $collection instanceof \Countable) {
            $this->grow(count($this->items) + count($collection));
        }
        foreach ($collection as $item) {
            $this->add($item);
        }
    }

    /**
     * Makes room for at least $capacity elements and returns the new capacity.
     */
    public function ensureCapacity(int $capacity): int
    {
        Bounds::notNegative($capacity, 'capacity');
        $this->grow($capacity);

        return $this->capacity;
    }

    /** Lowers the capacity to the count when less than 90% of it is used, as .NET does. */
    public function trimExcess(): void
    {
        if (count($this->items) < (int) ($this->capacity * 0.9)) {
            $this->capacity = count($this->items);
        }
    }

    /**
     * The items of a collection to add; those of a list as they are now, which may be this one.
     *
     * @param iterable<T>|null $collection
     * @return iterable<T>
     */
    private static function sourceItems(?iterable $collection): iterable
    {
        return match (true) {
            $collection === null => throw new ArgumentNullException('collection'),
            $collection instanceof self => $collection->items,
            $collection instanceof Array_ => $collection->items,
            default => $collection,
        };
    }

    /** @return list<T> */
    private static function chars(string $text): array
    {
        /** @var list<T> $chars the compiler passes a string only for a List<char> */
        $chars = array_map(static fn(string $c): mixed => $c, mb_str_split($text));

        return $chars;
    }

    /** .NET's List<T>.Grow: double the capacity (from 4), or more when that is not enough. */
    private function grow(int $needed): void
    {
        if ($needed <= $this->capacity) {
            return;
        }
        $this->capacity = max($this->capacity === 0 ? 4 : $this->capacity * 2, $needed);
    }

    /**
     * Inserts an item before the one at an index (at the end for Count).
     *
     * @param T $item
     */
    public function insert(int $index, mixed $item): void
    {
        if ($index < 0 || $index > count($this->items)) {
            throw new ArgumentOutOfRangeException('index', 'Index must be within the bounds of the List.');
        }
        array_splice($this->items, $index, 0, [$this->checked($item)]);
        $this->grow(count($this->items));
        $this->version++;
    }

    /**
     * Inserts the items before the one at an index (at the end for Count).
     *
     * @param iterable<T>|null $collection
     */
    public function insertRange(int $index, ?iterable $collection): void
    {
        $collection = self::sourceItems($collection);
        Bounds::start($index, count($this->items));
        $items = [];
        foreach ($collection as $item) {
            $items[] = $this->checked($item);
        }
        if ($items !== []) {
            array_splice($this->items, $index, 0, $items);
            $this->grow(count($this->items));
            $this->version++;
        }
    }

    /**
     * Removes the first item equal to $item; false when there is none.
     *
     * @param T $item
     */
    public function remove(mixed $item): bool
    {
        $index = $this->indexOf($item);
        if ($index < 0) {
            return false;
        }
        array_splice($this->items, $index, 1);
        $this->version++;

        return true;
    }

    /**
     * list.RemoveAt(index): removes the element there, the later ones move down;
     * ArgumentOutOfRangeException unless 0 <= index < Count.
     */
    public function removeAt(int $index): void
    {
        $this->assertIndex($index);
        array_splice($this->items, $index, 1);
        $this->version++;
    }

    /** Removes $count items from an index on. */
    public function removeRange(int $index, int $count): void
    {
        Bounds::range($index, $count, count($this->items));
        if ($count > 0) {
            array_splice($this->items, $index, $count);
            $this->version++;
        }
    }

    /**
     * list.RemoveAll(x => ...): removes every element that matches and returns how many were removed.
     *
     * @param (\Closure(T): bool)|null $match
     * @sharp-overload fn(\Closure(T): bool $match)
     */
    public function removeAll(?\Closure $match): int
    {
        $match ??= throw new ArgumentNullException('match');
        $before = count($this->items);
        $this->items = array_values(array_filter($this->items, static fn(mixed $item): bool => !$match($item)));
        $removed = $before - count($this->items);
        if ($removed > 0) {
            $this->version++;
        }

        return $removed;
    }

    /**
     * list.Clear(): removes every element; the Capacity stays. A foreach running over the list throws
     * InvalidOperationException at its next step, as in .NET.
     */
    public function clear(): void
    {
        $this->items = [];
        $this->version++;
    }

    /**
     * Whether an item equals $item.
     *
     * @param T $item
     */
    public function contains(mixed $item): bool
    {
        return $this->indexOf($item) >= 0;
    }

    /**
     * The index of the first item equal to $item (of $count ones from $index on), or -1.
     *
     * @param T $item
     */
    public function indexOf(mixed $item, int $index = 0, ?int $count = null): int
    {
        if ($index !== 0 || $count !== null) {
            $size = count($this->items);
            Bounds::start($index, $size, $count === null && $index < 0 ? 'startIndex' : 'index');
            Bounds::count($index, $count ?? $size - $index, $size);
            $found = new self(array_slice($this->items, $index, $count))->indexOf($item);

            return $found < 0 ? -1 : $found + $index;
        }
        if (is_string($item) || ($this->of === 'int' && is_int($item))) {
            $found = array_search($item, $this->items, true);

            return $found === false ? -1 : $found;
        }
        foreach ($this->items as $i => $existing) {
            if (Op::equals($existing, $item)) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * The index of the last item equal to $item (of $count ones up to $index), or -1.
     *
     * @param T $item
     */
    public function lastIndexOf(mixed $item, ?int $index = null, ?int $count = null): int
    {
        $size = count($this->items);
        if ($size === 0) {
            return -1;
        }
        if ($index !== null) {
            if ($index < 0) {
                Bounds::notNegative($index, 'index');
            } elseif ($count === null) {
                Bounds::index($index, $size);
            }
            Bounds::notNegative($count ?? 0, 'count');
            if ($index >= $size || ($count ?? 0) > $index + 1) {
                throw new ArgumentOutOfRangeException($index >= $size ? 'index' : 'count', 'Larger than collection size.');
            }
        }
        $index ??= $size - 1;
        for ($i = $index, $end = $index - ($count ?? $index + 1); $i > $end; $i--) {
            if (Op::equals($this->items[$i], $item)) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * The index of $item in a sorted list (or in $count items of it from $index on), or the complement (~) of where it
     * would be.
     *
     * @param IComparer<T>|null $comparer
     * @sharp-overload fn(T $item)
     * @sharp-overload fn(T $item, IComparer<T>|null $comparer)
     * @sharp-overload fn(int $index, int $count, T $item, IComparer<T>|null $comparer)
     */
    public function binarySearch(mixed $item, mixed $count = null, mixed $value = null, ?IComparer $comparer = null): int
    {
        if (func_num_args() < 3) {
            return Ordering::search($this->items, 0, count($this->items) - 1, $item, $count ?? Ordering::of($this->of));
        }
        $index = is_int($item) ? $item : 0;
        $length = is_int($count) ? $count : 0;
        Bounds::range($index, $length, count($this->items));

        return Ordering::search($this->items, $index, $index + $length - 1, $value, $comparer ?? Ordering::of($this->of));
    }

    /**
     * The first item that matches, or the default of T.
     *
     * @param (\Closure(T): bool)|null $match
     * @sharp-overload fn(\Closure(T): bool $match)
     * @return T|null
     */
    public function find(?\Closure $match): mixed
    {
        $index = $this->findIndex($match);

        return $index < 0 ? null : $this->items[$index];
    }

    /**
     * The last item that matches, or the default of T.
     *
     * @param (\Closure(T): bool)|null $match
     * @sharp-overload fn(\Closure(T): bool $match)
     * @return T|null
     */
    public function findLast(?\Closure $match): mixed
    {
        $index = $this->findLastIndex($match);

        return $index < 0 ? null : $this->items[$index];
    }

    /**
     * A list of the items that match.
     *
     * @param (\Closure(T): bool)|null $match
     * @sharp-overload fn(\Closure(T): bool $match)
     * @return List_<T>
     */
    public function findAll(?\Closure $match): List_
    {
        $match ??= throw new ArgumentNullException('match');

        return new self(array_filter($this->items, static fn(mixed $item): bool => (bool) $match($item)), $this->of);
    }

    /**
     * The index of the first item that matches (of $count ones from $startIndex on), or -1.
     *
     * @sharp-overload fn(\Closure(T): bool $match)
     * @sharp-overload fn(int $startIndex, \Closure(T): bool $match)
     * @sharp-overload fn(int $startIndex, int $count, \Closure(T): bool $match)
     */
    public function findIndex(\Closure|int|null $match, \Closure|int|null $count = null, ?\Closure $predicate = null): int
    {
        $size = count($this->items);
        $start = is_int($match) ? $match : 0;
        Bounds::start($start, $size, 'startIndex');
        $length = is_int($count) ? $count : $size - $start;
        Bounds::count($start, $length, $size);
        $matches = $match instanceof \Closure ? $match : ($count instanceof \Closure ? $count : $predicate) ?? throw new ArgumentNullException('match');
        for ($i = $start, $end = $start + $length; $i < $end; $i++) {
            if ($matches($this->items[$i])) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * The index of the last item that matches (of $count ones up to $startIndex), or -1.
     *
     * @sharp-overload fn(\Closure(T): bool $match)
     * @sharp-overload fn(int $startIndex, \Closure(T): bool $match)
     * @sharp-overload fn(int $startIndex, int $count, \Closure(T): bool $match)
     */
    public function findLastIndex(\Closure|int|null $match, \Closure|int|null $count = null, ?\Closure $predicate = null): int
    {
        $size = count($this->items);
        $start = is_int($match) ? $match : $size - 1;
        $matches = $match instanceof \Closure ? $match : ($count instanceof \Closure ? $count : $predicate) ?? throw new ArgumentNullException('match');
        if ($size > 0 || $start !== -1) {
            Bounds::index($start, $size, 'startIndex');
        }
        $length = is_int($count) ? $count : $start + 1;
        if ($length < 0 || $start - $length + 1 < 0) {
            Bounds::count($start, -1, $size);
        }
        for ($i = $start, $end = $start - $length; $i > $end; $i--) {
            if ($matches($this->items[$i])) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * list.Exists(x => ...): whether any element matches.
     *
     * @param (\Closure(T): bool)|null $match
     * @sharp-overload fn(\Closure(T): bool $match)
     */
    public function exists(?\Closure $match): bool
    {
        return $this->findIndex($match) >= 0;
    }

    /**
     * list.TrueForAll(x => ...): whether every element matches; true for an empty list.
     *
     * @param (\Closure(T): bool)|null $match
     * @sharp-overload fn(\Closure(T): bool $match)
     */
    public function trueForAll(?\Closure $match): bool
    {
        $match ??= throw new ArgumentNullException('match');
        foreach ($this->items as $item) {
            if (!$match($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Calls $action with each item.
     *
     * @param (\Closure(T): void)|null $action
     * @sharp-overload fn(\Closure(T): void $action)
     */
    public function ForEach(?\Closure $action): void
    {
        $action ??= throw new ArgumentNullException('action');
        $version = $this->version;
        foreach ($this->items as $item) {
            $action($item);
            $this->assertUnchanged($version);
        }
    }

    /**
     * A list of what $converter makes of each item.
     *
     * @template TOutput
     * @param (\Closure(T): TOutput)|null $converter
     * @sharp-overload fn(\Closure(T): TOutput $converter)
     * @return List_<TOutput>
     */
    public function convertAll(?\Closure $converter): List_
    {
        $converter ??= throw new ArgumentNullException('converter');
        $result = [];
        foreach ($this->items as $item) {
            $result[] = $converter($item);
        }

        return new self($result);
    }

    /**
     * Sorts in place, by a Comparison<T> (a, b) => int or a comparer; or $count items from an index on.
     *
     * @param \Closure|IComparer<T>|int|null $comparison
     * @param IComparer<T>|null $comparer
     * @sharp-overload fn()
     * @sharp-overload fn(\Closure(T, T): int $comparison)
     * @sharp-overload fn(IComparer<T>|null $comparer)
     * @sharp-overload fn(int $index, int $count, IComparer<T>|null $comparer)
     */
    public function sort(\Closure|IComparer|int|null $comparison = null, int $count = 0, ?IComparer $comparer = null): void
    {
        if (is_int($comparison)) {
            Bounds::range($comparison, $count, count($this->items));
            array_splice($this->items, $comparison, $count, Ordering::sort(array_slice($this->items, $comparison, $count), $comparer ?? Ordering::of($this->of)));
        } else {
            $this->items = Ordering::sort($this->items, $comparison ?? Ordering::of($this->of));
        }
        $this->version++;
    }

    /** Reverses in place (C# List.Reverse()), or $count items from an index on. */
    public function reverse(int $index = 0, ?int $count = null): void
    {
        $count ??= count($this->items) - $index;
        Bounds::range($index, $count, count($this->items));
        if ($count === count($this->items)) {
            $this->items = array_reverse($this->items);
        } else {
            array_splice($this->items, $index, $count, array_reverse(array_slice($this->items, $index, $count)));
        }
        $this->version++;
    }

    /**
     * A list of $count items from an index on.
     *
     * @return List_<T>
     */
    public function getRange(int $index, int $count): List_
    {
        Bounds::range($index, $count, count($this->items));

        return new self(array_slice($this->items, $index, $count), $this->of);
    }

    /**
     * A list of $length items from an index on.
     *
     * @return List_<T>
     */
    public function slice(int $start, int $length): List_
    {
        return $this->getRange($start, $length);
    }

    /**
     * Copies the items into an array, at an index of it; or $count items from an index of the list on.
     *
     * @param Array_<T>|int|null $array
     * @param Array_<T>|int|null $arrayIndex
     * @sharp-overload fn(T[] $array)
     * @sharp-overload fn(T[] $array, int $arrayIndex)
     * @sharp-overload fn(int $index, T[] $array, int $arrayIndex, int $count)
     */
    public function copyTo(Array_|int|null $array, Array_|int|null $arrayIndex = 0, int $targetIndex = 0, int $count = 0): void
    {
        if (!is_int($array)) {
            Bounds::copy($this->items, $array, is_int($arrayIndex) ? $arrayIndex : 0);

            return;
        }
        if (count($this->items) - $array < $count) {
            Bounds::range(0, 1, 0);
        }
        if ($array < 0) {
            throw new ArgumentOutOfRangeException('sourceIndex', $array, "sourceIndex ('$array') must be greater than or equal to '0'.");
        }
        if ($count < 0) {
            throw new ArgumentOutOfRangeException('length', $count, "length ('$count') must be a non-negative value.");
        }
        Bounds::copy(array_slice($this->items, $array, $count), is_int($arrayIndex) ? null : $arrayIndex, $targetIndex);
    }

    /**
     * A read-only view of the list.
     *
     * @return ReadOnlyCollection<T>
     */
    public function asReadOnly(): ReadOnlyCollection
    {
        return new ReadOnlyCollection($this);
    }

    /**
     * A new array of the items.
     *
     * @return T[]
     */
    public function toArray(): array
    {
        return $this->items;
    }

    /**
     * list.ToString(): the .NET type name, System.Collections.Generic.List`1[System.Int32]
     * (System.Object when the element type is not known).
     */
    public function toString(): string
    {
        return 'System.Collections.Generic.List`1[' . TypeName::ofSpec($this->of ?? 'mixed') . ']';
    }

    // ---- PHP interfaces ----------------------------------------------

    /**
     * As in .NET, changing the list during a foreach over it (Add, Remove, list[i] = ...) throws
     * InvalidOperationException when the loop goes on.
     *
     * @return \Iterator<int, T>
     */
    public function getIterator(): \Iterator
    {
        $version = $this->version;
        foreach ($this->items as $index => $item) {
            yield $index => $item;
            if ($version !== $this->version) {
                $this->assertUnchanged($version);
            }
        }
    }

    private function assertUnchanged(int $version): void
    {
        if ($version !== $this->version) {
            throw new InvalidOperationException('Collection was modified; enumeration operation may not execute.');
        }
    }

    /**
     * LINQ's Count() and Count(x => ...), and Countable's count() (PHP method names ignore case,
     * so the two must be one method).
     */
    public function count(?\Closure $predicate = null): int
    {
        return $predicate === null ? count($this->items) : Enumerable::count($this->items, $predicate);
    }

    /** @param mixed $offset any value: only valid indexes exist */
    public function offsetExists(mixed $offset): bool
    {
        return is_int($offset) && $offset >= 0 && $offset < count($this->items);
    }

    /** @return T */
    public function offsetGet(mixed $offset): mixed
    {
        // list[i] is a hot path: an index that holds a value needs no further check; anything else
        // (a null element, or an index out of range) goes through assertIndex().
        if (!isset($this->items[$offset])) {
            $this->assertIndex($offset);
        }

        return $this->items[$offset];
    }

    /**
     * list[i] = value: replaces the element; ArgumentOutOfRangeException unless 0 <= i < Count (it
     * does not add). PHP's list[] = value adds, as Add.
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->add($value);

            return;
        }
        $this->assertIndex($offset);
        // An existing index (checked above) is replaced, so $items stays a list; proving that would
        // need copying the array on every write.
        $this->items[$offset] = $this->checked($value); // @phpstan-ignore assign.propertyType
        $this->version++;
    }

    /** PHP's unset(list[i]): removes the element, as list.RemoveAt(i). */
    public function offsetUnset(mixed $offset): void
    {
        $this->removeAt($offset);
    }

    /** @phpstan-assert int<0, max> $index */
    private function assertIndex(mixed $index): void
    {
        if (!is_int($index) || $index < 0 || $index >= count($this->items)) {
            throw new ArgumentOutOfRangeException('index', 'Index was out of range. Must be non-negative and less than the size of the collection.');
        }
    }

    /**
     * An item to store, checked against the element type when the list knows it (new List<int>()).
     *
     * @return T
     */
    private function checked(mixed $item): mixed
    {
        $checked = $this->of === null ? $item : TypeCheck::check($item, $this->of);
        /** @var T $checked the generated code only stores elements of the list's type */
        return $checked;
    }

    /**
     * json_encode() (and Laravel's JSON responses) write the items as a JSON array.
     *
     * @return list<mixed>
     */
    public function jsonSerialize(): array
    {
        return iterator_to_array($this, false);
    }
}
