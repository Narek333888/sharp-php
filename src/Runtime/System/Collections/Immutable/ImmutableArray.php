<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\Ordering;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\Collections\Generic\IComparer;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableArray\Builder;
use SharpPhp\Runtime\System\IndexOutOfRangeException;
use SharpPhp\Runtime\System\Linq\Enumerable;
use SharpPhp\Runtime\System\NotSupportedException;
use SharpPhp\Runtime\System\NullReferenceException;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Immutable.ImmutableArray<T>: an array that does not change; what would change it gives another
 * array. Its default value has no array at all (IsDefault).
 *
 * @template T
 * @sharp-element T
 * @sharp-struct
 * @sharp-collection IList, ICollection, IReadOnlyList, IReadOnlyCollection
 * @sharp-nongeneric ICollection, IList
 * @sharp-builder createRange
 *
 * @implements \ArrayAccess<int, T>
 * @implements \IteratorAggregate<int, T>
 */
final class ImmutableArray implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    /** The number of elements. */
    public int $Length {
        get => count($this->all());
    }

    /** @internal */
    public int $Count {
        get => count($this->all());
    }

    /** @internal */
    public bool $IsReadOnly {
        get => true;
    }

    /** Whether there are no elements. */
    public bool $IsEmpty {
        get => $this->all() === [];
    }

    /** Whether it is the default value, without an array. */
    public bool $IsDefault {
        get => $this->items === null;
    }

    /** Whether it is the default value, or has no elements. */
    public bool $IsDefaultOrEmpty {
        get => $this->items === null || $this->items === [];
    }

    /**
     * @internal
     * @param list<T>|null $items
     */
    public function __construct(private readonly ?array $items = null) {}

    /** @return list<T> */
    private function all(): array
    {
        return $this->items ?? throw new NullReferenceException();
    }

    /**
     * The array without elements.
     *
     * @sharp-property
     * @return ImmutableArray<T>
     */
    public static function getEmpty(): self
    {
        return new self([]);
    }

    /**
     * An array of the elements.
     *
     * @template TItem
     * @param TItem ...$items
     * @return ImmutableArray<TItem>
     * @sharp-null-params []
     */
    public static function create(mixed ...$items): self
    {
        return new self(array_values($items));
    }

    /**
     * An array of the elements of a collection.
     *
     * @template TItem
     * @param iterable<TItem>|null $items
     * @return ImmutableArray<TItem>
     */
    public static function createRange(?iterable $items): self
    {
        return $items instanceof self ? $items : new self(array_values(Enumerable::toArray($items ?? throw new ArgumentNullException('items'))));
    }

    /**
     * An array of the elements of a collection.
     *
     * @template TSource
     * @param iterable<TSource>|null $items
     * @sharp-extension
     * @return ImmutableArray<TSource>
     */
    public static function toImmutableArray(?iterable $items): self
    {
        return self::createRange($items);
    }

    /**
     * A builder of an array: an array that changes and grows, until it is made immutable.
     *
     * @sharp-template TItem
     * @return Builder<mixed>
     * @sharp-return Builder<TItem>
     */
    public static function createBuilder(int $initialCapacity = 8): Builder
    {
        return new Builder($initialCapacity);
    }

    /**
     * A builder with the elements of this array.
     *
     * @return Builder<T>
     */
    public function toBuilder(): Builder
    {
        return new Builder($this->all());
    }

    /**
     * With an element at the end.
     *
     * @param T $item
     * @return ImmutableArray<T>
     */
    public function add(mixed $item): self
    {
        return new self([...$this->all(), $item]);
    }

    /**
     * With more elements at the end.
     *
     * @param mixed ...$items
     * @sharp-overload fn(iterable<T> $items)
     * @sharp-overload fn(T ...$items)
     * @return ImmutableArray<T>
     * @sharp-null-params items
     */
    public function addRange(mixed ...$items): self
    {
        /** @var iterable<T> $new */
        $new = count($items) === 1 && is_iterable($items[0] ?? null) ? $items[0] : $items;

        return $this->insertRange(count($this->all()), $new);
    }

    /**
     * With an element before the one at an index.
     *
     * @param T $item
     * @return ImmutableArray<T>
     */
    public function insert(int $index, mixed $item): self
    {
        return $this->insertRange($index, [$item]);
    }

    /**
     * With the elements of a collection before the one at an index.
     *
     * @param iterable<T>|null $items
     * @return ImmutableArray<T>
     */
    public function insertRange(int $index, ?iterable $items): self
    {
        $all = $this->all();
        if ($index < 0 || $index > count($all)) {
            throw new ArgumentOutOfRangeException('index');
        }
        array_splice($all, $index, 0, Enumerable::toArray($items ?? throw new ArgumentNullException('items')));

        return new self($all);
    }

    /**
     * Without the first element equal to $item.
     *
     * @param T $item
     * @param IEqualityComparer<T>|null $equalityComparer
     * @return ImmutableArray<T>
     */
    public function remove(mixed $item, ?IEqualityComparer $equalityComparer = null): self
    {
        $index = $this->indexOf($item, 0, null, $equalityComparer);

        return $index < 0 ? $this : $this->removeAt($index);
    }

    /**
     * Without the element at an index.
     *
     * @return ImmutableArray<T>
     */
    public function removeAt(int $index): self
    {
        return $this->removeRange($index, 1);
    }

    /**
     * Without $length elements from an index on; or without the elements of a collection.
     *
     * @param iterable<T>|int $index
     * @sharp-overload fn(int $index, int $length)
     * @sharp-overload fn(iterable<T> $items)
     * @return ImmutableArray<T>
     */
    public function removeRange(iterable|int $index, int $length = 0): self
    {
        if (is_iterable($index)) {
            $result = $this;
            foreach ($index as $item) {
                $result = $result->remove($item);
            }

            return $result;
        }
        $all = $this->all();
        if ($index < 0 || $index > count($all) || ($length > 0 && $index === count($all))) {
            throw new ArgumentOutOfRangeException('index');
        }
        if ($length < 0 || $index + $length > count($all)) {
            throw new ArgumentOutOfRangeException('length');
        }
        array_splice($all, $index, $length);

        return new self($all);
    }

    /**
     * Without the elements that match.
     *
     * @param \Closure(T): bool $match
     * @return ImmutableArray<T>
     */
    public function removeAll(\Closure $match): self
    {
        return new self(array_values(array_filter($this->all(), static fn(mixed $item): bool => !$match($item))));
    }

    /**
     * With another element at an index.
     *
     * @param T $item
     * @return ImmutableArray<T>
     */
    public function setItem(int $index, mixed $item): self
    {
        $all = $this->all();
        if ($index < 0 || $index >= count($all)) {
            throw new ArgumentOutOfRangeException('index');
        }
        $all[$index] = $item;

        return new self($all);
    }

    /**
     * With another element in place of the first one equal to $oldValue.
     *
     * @param T $oldValue
     * @param T $newValue
     * @param IEqualityComparer<T>|null $equalityComparer
     * @return ImmutableArray<T>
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
     * @return ImmutableArray<T>
     */
    public function sort(\Closure|IComparer|int|null $comparison = null, int $count = 0, ?IComparer $comparer = null): self
    {
        $items = $this->all();
        if (is_int($comparison)) {
            Bounds::range($comparison, $count, count($items));
            array_splice($items, $comparison, $count, Ordering::sort(array_slice($items, $comparison, $count), $comparer));

            return new self($items);
        }

        return new self(Ordering::sort($items, $comparison));
    }

    /**
     * $length elements from an index on.
     *
     * @return ImmutableArray<T>
     */
    public function slice(int $start, int $length): self
    {
        Bounds::range($start, $length, count($this->all()));

        return new self(array_slice($this->all(), $start, $length));
    }

    /**
     * Without elements.
     *
     * @return ImmutableArray<T>
     */
    public function clear(): self
    {
        return new self([]);
    }

    /**
     * Whether an element equals $item.
     *
     * @param T $item
     * @param IEqualityComparer<T>|null $equalityComparer
     */
    public function contains(mixed $item, ?IEqualityComparer $equalityComparer = null): bool
    {
        return $this->indexOf($item, 0, null, $equalityComparer) >= 0;
    }

    /**
     * The index of the first element equal to $item (of $count ones from $startIndex on), or -1.
     *
     * @param T $item
     * @param IEqualityComparer<T>|int|null $count
     * @param IEqualityComparer<T>|null $equalityComparer
     * @sharp-overload fn(T $item)
     * @sharp-overload fn(T $item, int $startIndex)
     * @sharp-overload fn(T $item, int $startIndex, int $count)
     * @sharp-overload fn(T $item, int $startIndex, IEqualityComparer<T>|null $equalityComparer)
     * @sharp-overload fn(T $item, int $startIndex, int $count, IEqualityComparer<T>|null $equalityComparer)
     */
    public function indexOf(mixed $item, int $startIndex = 0, IEqualityComparer|int|null $count = null, ?IEqualityComparer $equalityComparer = null): int
    {
        $comparer = $count instanceof IEqualityComparer ? $count : $equalityComparer;
        foreach (array_slice($this->all(), $startIndex, is_int($count) ? $count : null, true) as $i => $existing) {
            if ($comparer === null ? Op::equals($existing, $item) : $comparer->equals($existing, $item)) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * The index of the last element equal to $item (of $count ones up to $startIndex), or -1.
     *
     * @param T $item
     * @param IEqualityComparer<T>|null $equalityComparer
     */
    public function lastIndexOf(mixed $item, ?int $startIndex = null, ?int $count = null, ?IEqualityComparer $equalityComparer = null): int
    {
        $startIndex ??= count($this->all()) - 1;
        $start = $startIndex + 1 - ($count ?? $startIndex + 1);
        foreach (array_reverse(array_slice($this->all(), $start, $startIndex + 1 - $start, true), true) as $i => $existing) {
            if ($equalityComparer === null ? Op::equals($existing, $item) : $equalityComparer->equals($existing, $item)) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * Copies the elements into an array, at an index of it.
     *
     * @param Array_<T>|null $destination
     * @sharp-overload fn(T[] $destination)
     * @sharp-overload fn(T[] $destination, int $destinationIndex)
     */
    public function copyTo(?Array_ $destination, int $destinationIndex = 0): void
    {
        Bounds::copy($this->all(), $destination, $destinationIndex);
    }

    /** Whether the other has the same array. */
    public function equals(mixed $other): bool
    {
        return $other instanceof self && ($other === $this || ($other->items === null && $this->items === null));
    }

    /** A hash code of the array. */
    public function getHashCode(): int
    {
        return $this->items === null ? 0 : spl_object_id($this);
    }

    /**
     * @internal
     * @return list<T>
     */
    public function sequence(): array
    {
        return $this->all();
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        yield from $this->all();
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->all()[$offset]);
    }

    /**
     * @param int $offset
     * @return T
     */
    public function offsetGet(mixed $offset): mixed
    {
        $all = $this->all();

        return $offset >= 0 && $offset < count($all) ? $all[$offset] : throw new IndexOutOfRangeException();
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new NotSupportedException();
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new NotSupportedException();
    }

    /** The .NET type name, System.Collections.Immutable.ImmutableArray`1[System.Object]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, null);
    }
}
