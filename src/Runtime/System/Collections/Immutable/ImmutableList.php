<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\Ordering;
use SharpPhp\Runtime\SortedItems;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\Collections\Generic\IComparer;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableList\Builder;
use SharpPhp\Runtime\System\Linq\Enumerable;
use SharpPhp\Runtime\System\NotSupportedException;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Immutable.ImmutableList<T>: a list that does not change; what would change it gives another list,
 * which shares most of its elements.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection IList, ICollection, IReadOnlyList, IReadOnlyCollection
 * @sharp-nongeneric ICollection, IList
 * @sharp-builder createRange
 *
 * @implements \ArrayAccess<int, T>
 * @implements \IteratorAggregate<int, T>
 */
final class ImmutableList implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    /** @var ImmutableList<mixed>|null */
    private static ?self $empty = null;

    /** The number of elements. */
    public int $Count {
        get => $this->items->count;
    }

    /** Whether there are no elements. */
    public bool $IsEmpty {
        get => $this->items->count === 0;
    }

    /** @internal */
    public bool $IsReadOnly {
        get => true;
    }

    /**
     * @internal
     * @param SortedItems<T, null> $items
     */
    public function __construct(private readonly SortedItems $items) {}

    /**
     * The list without elements.
     *
     * @sharp-property
     * @return ImmutableList<T>
     */
    public static function getEmpty(): self
    {
        /** @var ImmutableList<T> */
        return self::$empty ??= new self(new SortedItems(Op::compare(...))); // @phpstan-ignore argument.type
    }

    /**
     * A list of the elements.
     *
     * @template TItem
     * @param TItem ...$items
     * @return ImmutableList<TItem>
     * @sharp-null-params items
     */
    public static function create(mixed ...$items): self
    {
        return self::createRange($items);
    }

    /**
     * A list of the elements of a collection.
     *
     * @template TItem
     * @param iterable<TItem>|null $items
     * @return ImmutableList<TItem>
     */
    public static function createRange(?iterable $items): self
    {
        if ($items instanceof self) {
            return $items;
        }

        return self::ofItems(array_values(Enumerable::toArray($items ?? throw new ArgumentNullException('items'))));
    }

    /**
     * A list of the elements of a collection.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @sharp-extension
     * @return ImmutableList<TSource>
     */
    public static function toImmutableList(?iterable $source): self
    {
        /** @var ImmutableList<TSource> */
        return self::createRange($source instanceof Builder ? $source->toImmutable() : ($source ?? throw new ArgumentNullException('source')));
    }

    /**
     * A builder of a list: a list that changes, until it is made immutable.
     *
     * @sharp-template TItem
     * @return Builder<mixed>
     * @sharp-return Builder<TItem>
     */
    public static function createBuilder(): Builder
    {
        return new Builder();
    }

    /**
     * A builder with the elements of this list.
     *
     * @return Builder<T>
     */
    public function toBuilder(): Builder
    {
        return new Builder($this->items->keys());
    }

    /**
     * @param \Closure(SortedItems<T, null>): void $change
     * @return ImmutableList<T>
     */
    private function with(\Closure $change): self
    {
        $items = clone $this->items;
        $change($items);

        return $items->count === 0 ? self::getEmpty() : new self($items);
    }

    /**
     * @template TItem
     * @param list<TItem> $items
     * @return ImmutableList<TItem>
     */
    private static function ofItems(array $items): self
    {
        /** @var ImmutableList<TItem> $empty */
        $empty = self::getEmpty();

        return $items === [] ? $empty : new self(SortedItems::ofList($items, Op::compare(...)));
    }

    /**
     * With an element at the end.
     *
     * @param T $value
     * @return ImmutableList<T>
     */
    public function add(mixed $value): self
    {
        return $this->with(static fn(SortedItems $items) => $items->insertAt($items->count, $value, null));
    }

    /**
     * With the elements of a collection at the end.
     *
     * @param iterable<T>|null $items
     * @return ImmutableList<T>
     */
    public function addRange(?iterable $items): self
    {
        return $this->insertRange($this->items->count, $items);
    }

    /**
     * With an element before the one at an index.
     *
     * @param T $element
     * @return ImmutableList<T>
     */
    public function insert(int $index, mixed $element): self
    {
        self::requirePosition($index, $this->items->count);

        return $this->with(static fn(SortedItems $items) => $items->insertAt($index, $element, null));
    }

    /**
     * With the elements of a collection before the one at an index.
     *
     * @param iterable<T>|null $items
     * @return ImmutableList<T>
     */
    public function insertRange(int $index, ?iterable $items): self
    {
        self::requirePosition($index, $this->items->count);
        $new = array_values(Enumerable::toArray($items ?? throw new ArgumentNullException('items')));

        return $this->with(static function (SortedItems $list) use ($index, $new): void {
            foreach ($new as $i => $item) {
                $list->insertAt($index + $i, $item, null);
            }
        });
    }

    /**
     * Without the first element equal to $value.
     *
     * @param T $value
     * @param IEqualityComparer<T>|null $equalityComparer
     * @return ImmutableList<T>
     */
    public function remove(mixed $value, ?IEqualityComparer $equalityComparer = null): self
    {
        $index = $this->indexOf($value, 0, null, $equalityComparer);

        return $index < 0 ? $this : $this->removeAt($index);
    }

    /**
     * Without the element at an index.
     *
     * @return ImmutableList<T>
     */
    public function removeAt(int $index): self
    {
        $this->requireIndex($index);

        return $this->with(static fn(SortedItems $items) => $items->removeAt($index));
    }

    /**
     * Without $count elements from an index on; or without the elements of a collection.
     *
     * @param iterable<T>|int $index
     * @param IEqualityComparer<T>|int|null $count
     * @sharp-overload fn(int $index, int $count)
     * @sharp-overload fn(iterable<T> $items)
     * @sharp-overload fn(iterable<T> $items, IEqualityComparer<T>|null $equalityComparer)
     * @return ImmutableList<T>
     */
    public function removeRange(iterable|int $index, IEqualityComparer|int|null $count = null): self
    {
        if (is_int($index)) {
            $length = is_int($count) ? $count : 0;
            self::requirePosition($index, $this->items->count);
            if ($length < 0 || $index + $length > $this->items->count) {
                throw new ArgumentOutOfRangeException('count');
            }
            $items = $this->items->keys();
            array_splice($items, $index, $length);

            return $length === 0 ? $this : self::ofItems($items);
        }
        $result = $this;
        foreach ($index as $item) {
            $result = $result->remove($item, $count instanceof IEqualityComparer ? $count : null);
        }

        return $result;
    }

    /**
     * Without the elements that match.
     *
     * @param \Closure(T): bool $match
     * @return ImmutableList<T>
     */
    public function removeAll(\Closure $match): self
    {
        $kept = array_values(array_filter($this->items->keys(), static fn(mixed $item): bool => !$match($item)));

        return count($kept) === $this->items->count ? $this : self::ofItems($kept);
    }

    /**
     * With another element at an index.
     *
     * @param T $value
     * @return ImmutableList<T>
     */
    public function setItem(int $index, mixed $value): self
    {
        $this->requireIndex($index);

        return $this->with(static fn(SortedItems $items) => $items->setAt($index, $value));
    }

    /**
     * With another element in place of the first one equal to $oldValue.
     *
     * @param T $oldValue
     * @param T $newValue
     * @param IEqualityComparer<T>|null $equalityComparer
     * @return ImmutableList<T>
     */
    public function replace(mixed $oldValue, mixed $newValue, ?IEqualityComparer $equalityComparer = null): self
    {
        $index = $this->indexOf($oldValue, 0, null, $equalityComparer);

        return $index < 0 ? throw new ArgumentException('Cannot find the old value', 'oldValue') : $this->setItem($index, $newValue);
    }

    /**
     * Sorted, by a Comparison<T> or a comparer.
     *
     * @param \Closure|IComparer<T>|int|null $comparison
     * @param IComparer<T>|null $comparer
     * @sharp-overload fn()
     * @sharp-overload fn(\Closure(T, T): int $comparison)
     * @sharp-overload fn(IComparer<T>|null $comparer)
     * @sharp-overload fn(int $index, int $count, IComparer<T>|null $comparer)
     * @return ImmutableList<T>
     */
    public function sort(\Closure|IComparer|int|null $comparison = null, int $count = 0, ?IComparer $comparer = null): self
    {
        $items = $this->items->keys();
        if (is_int($comparison)) {
            Bounds::range($comparison, $count, count($items));
            array_splice($items, $comparison, $count, Ordering::sort(array_slice($items, $comparison, $count), $comparer));
        } else {
            $items = Ordering::sort($items, $comparison);
        }

        return self::ofItems($items);
    }

    /**
     * From the last element to the first, or $count elements from an index on.
     *
     * @return ImmutableList<T>
     */
    public function reverse(int $index = 0, ?int $count = null): self
    {
        $items = $this->items->keys();
        $count ??= count($items) - $index;
        Bounds::range($index, $count, count($items));
        array_splice($items, $index, $count, array_reverse(array_slice($items, $index, $count)));

        return self::ofItems($items);
    }

    /**
     * $count elements from an index on.
     *
     * @return ImmutableList<T>
     */
    public function getRange(int $index, int $count): self
    {
        Bounds::range($index, $count, $this->items->count);

        return self::ofItems($this->items->keys($index, $index + $count));
    }

    /**
     * What $converter makes of the elements.
     *
     * @template TOutput
     * @param \Closure(T): TOutput $converter
     * @return ImmutableList<TOutput>
     */
    public function convertAll(\Closure $converter): self
    {
        return self::ofItems(array_map($converter, $this->items->keys()));
    }

    /**
     * The elements that match.
     *
     * @param \Closure(T): bool $match
     * @return ImmutableList<T>
     */
    public function findAll(\Closure $match): self
    {
        return self::ofItems(array_values(array_filter($this->items->keys(), $match)));
    }

    /**
     * Without elements.
     *
     * @return ImmutableList<T>
     */
    public function clear(): self
    {
        return self::getEmpty();
    }

    /**
     * The first element that matches, or the default of T.
     *
     * @param \Closure(T): bool $match
     * @return T|null
     */
    public function find(\Closure $match): mixed
    {
        return Enumerable::firstOrDefault($this->items->keys(), $match);
    }

    /**
     * The last element that matches, or the default of T.
     *
     * @param \Closure(T): bool $match
     * @return T|null
     */
    public function findLast(\Closure $match): mixed
    {
        return Enumerable::lastOrDefault($this->items->keys(), $match);
    }

    /**
     * The index of the first element that matches (of $count ones from $startIndex on), or -1.
     *
     * @sharp-overload fn(\Closure(T): bool $match)
     * @sharp-overload fn(int $startIndex, \Closure(T): bool $match)
     * @sharp-overload fn(int $startIndex, int $count, \Closure(T): bool $match)
     */
    public function findIndex(\Closure|int $match, \Closure|int|null $count = null, ?\Closure $predicate = null): int
    {
        return $this->toBuilder()->findIndex($match, $count, $predicate);
    }

    /**
     * The index of the last element that matches (of $count ones up to $startIndex), or -1.
     *
     * @sharp-overload fn(\Closure(T): bool $match)
     * @sharp-overload fn(int $startIndex, \Closure(T): bool $match)
     * @sharp-overload fn(int $startIndex, int $count, \Closure(T): bool $match)
     */
    public function findLastIndex(\Closure|int $match, \Closure|int|null $count = null, ?\Closure $predicate = null): int
    {
        return $this->toBuilder()->findLastIndex($match, $count, $predicate);
    }

    /**
     * Whether an element matches.
     *
     * @param \Closure(T): bool $match
     */
    public function exists(\Closure $match): bool
    {
        return $this->findIndex($match) >= 0;
    }

    /**
     * Whether every element matches.
     *
     * @param \Closure(T): bool $match
     */
    public function trueForAll(\Closure $match): bool
    {
        return Enumerable::all($this->items->keys(), $match);
    }

    /**
     * Calls $action with each element.
     *
     * @param \Closure(T): void $action
     */
    public function ForEach(\Closure $action): void
    {
        foreach ($this->items->keys() as $item) {
            $action($item);
        }
    }

    /**
     * Whether an element equals $value.
     *
     * @param T $value
     */
    public function contains(mixed $value): bool
    {
        return $this->indexOf($value) >= 0;
    }

    /**
     * The index of the first element equal to $value (of $count ones from $index on), or -1.
     *
     * @param T $value
     * @param IEqualityComparer<T>|null $equalityComparer
     */
    public function indexOf(mixed $value, int $index = 0, ?int $count = null, ?IEqualityComparer $equalityComparer = null): int
    {
        Bounds::range($index, $count ?? 0, $this->items->count);
        foreach (array_slice($this->items->keys(), $index, $count, true) as $i => $item) {
            if ($equalityComparer === null ? Op::equals($item, $value) : $equalityComparer->equals($item, $value)) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * The index of the last element equal to $value (of $count ones up to $index), or -1.
     *
     * @param T $value
     * @param IEqualityComparer<T>|null $equalityComparer
     */
    public function lastIndexOf(mixed $value, ?int $index = null, ?int $count = null, ?IEqualityComparer $equalityComparer = null): int
    {
        $index ??= $this->items->count - 1;
        $start = $index + 1 - ($count ?? $index + 1);
        foreach (array_reverse(array_slice($this->items->keys(), $start, $index + 1 - $start, true), true) as $i => $item) {
            if ($equalityComparer === null ? Op::equals($item, $value) : $equalityComparer->equals($item, $value)) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * The index of $item in a sorted list (or in $count elements of it from $index on), or the complement (~) of where it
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
            return Ordering::search($this->items->keys(), 0, $this->items->count - 1, $item, $count);
        }
        $index = is_int($item) ? $item : 0;
        $length = is_int($count) ? $count : 0;
        Bounds::range($index, $length, $this->items->count);

        return Ordering::search($this->items->keys(), $index, $index + $length - 1, $value, $comparer);
    }

    /**
     * Copies the elements into an array, at an index of it.
     *
     * @param Array_<T>|null $array
     * @sharp-overload fn(T[] $array)
     * @sharp-overload fn(T[] $array, int $arrayIndex)
     */
    public function copyTo(?Array_ $array, int $arrayIndex = 0): void
    {
        Bounds::copyTo($this->items->keys(), $array, $arrayIndex);
    }

    private function requireIndex(int $index): void
    {
        if ($index < 0 || $index >= $this->items->count) {
            throw new ArgumentOutOfRangeException('index');
        }
    }

    private static function requirePosition(int $index, int $count): void
    {
        if ($index < 0 || $index > $count) {
            throw new ArgumentOutOfRangeException('index');
        }
    }

    /**
     * @internal
     * @return list<T>
     */
    public function sequence(): array
    {
        return $this->items->keys();
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        yield from $this->items->keys();
    }

    public function offsetExists(mixed $offset): bool
    {
        return $offset >= 0 && $offset < $this->items->count;
    }

    /**
     * @param int $offset
     * @return T
     */
    public function offsetGet(mixed $offset): mixed
    {
        $this->requireIndex($offset);

        return $this->items->at($offset)[0];
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new NotSupportedException();
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new NotSupportedException();
    }

    /** The .NET type name, System.Collections.Immutable.ImmutableList`1[System.Object]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, null);
    }
}
