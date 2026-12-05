<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable;

use SharpPhp\Runtime\Ordering;
use SharpPhp\Runtime\SortedItems;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\Collections\Generic\Comparer;
use SharpPhp\Runtime\System\Collections\Generic\IComparer;
use SharpPhp\Runtime\System\Collections\Generic\IReadOnlySet;
use SharpPhp\Runtime\System\Collections\Generic\SortedSet;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableSortedSet\Builder;
use SharpPhp\Runtime\System\NotSupportedException;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Immutable.ImmutableSortedSet<T>: a set in the order of its items that does not change; what would
 * change it gives another set, which shares most of its items.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection IList, ICollection, IReadOnlyList
 * @sharp-nongeneric ICollection, IList
 * @sharp-builder createRange
 *
 * @implements IReadOnlySet<T>
 * @implements \ArrayAccess<int, T>
 */
final class ImmutableSortedSet implements IReadOnlySet, \ArrayAccess, \JsonSerializable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    /** The number of items. */
    public int $Count {
        get => $this->items->count;
    }

    /** Whether there are no items. */
    public bool $IsEmpty {
        get => $this->items->count === 0;
    }

    /** @internal */
    public bool $IsReadOnly {
        get => true;
    }

    /**
     * The first item, or the default of T.
     *
     * @var T|null
     */
    public mixed $Min {
        get => $this->items->count === 0 ? null : $this->items->at(0)[0];
    }

    /**
     * The last item, or the default of T.
     *
     * @var T|null
     */
    public mixed $Max {
        get => $this->items->count === 0 ? null : $this->items->at($this->items->count - 1)[0];
    }

    /**
     * The order of the items.
     *
     * @var IComparer<T>
     */
    public IComparer $KeyComparer {
        get => $this->comparer ?? Comparer::getDefault();
    }

    /**
     * @internal
     * @param SortedItems<T, null> $items
     * @param IComparer<T>|null $comparer
     */
    public function __construct(private readonly SortedItems $items, private readonly ?IComparer $comparer) {}

    /**
     * The set without items.
     *
     * @sharp-property
     * @return ImmutableSortedSet<T>
     */
    public static function getEmpty(): self
    {
        /** @var ImmutableSortedSet<T>|null $empty */
        static $empty = null;

        return $empty ??= self::of([], null);
    }

    /**
     * A set of the items, which a comparer may order.
     *
     * @sharp-template TItem
     * @param mixed ...$items
     * @sharp-overload fn(IComparer<TItem>|null $comparer): ImmutableSortedSet<TItem>
     * @sharp-overload fn(TItem ...$items): ImmutableSortedSet<TItem>
     * @sharp-overload fn(IComparer<TItem>|null $comparer, TItem ...$items): ImmutableSortedSet<TItem>
     * @return ImmutableSortedSet<mixed>
     * @sharp-null-params items
     */
    public static function create(mixed ...$items): self
    {
        $comparer = ($items[0] ?? null) instanceof IComparer ? array_shift($items) : null;

        return self::of($items, $comparer instanceof IComparer ? $comparer : null);
    }

    /**
     * A set of the items of a collection.
     *
     * @template TItem
     * @param iterable<TItem>|IComparer<TItem>|null $items
     * @param iterable<TItem>|null $other
     * @sharp-overload fn(iterable<TItem> $items)
     * @sharp-overload fn(IComparer<TItem>|null $comparer, iterable<TItem> $items)
     * @return ImmutableSortedSet<TItem>
     */
    public static function createRange(iterable|IComparer|null $items, ?iterable $other = null): self
    {
        /** @var iterable<TItem>|null $source */
        $source = is_iterable($items) ? $items : $other;

        /** @var ImmutableSortedSet<TItem> */
        return self::of($source ?? throw new ArgumentNullException('items'), $items instanceof IComparer ? $items : null);
    }

    /**
     * A set of the elements of a collection.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param IComparer<TSource>|null $comparer
     * @sharp-extension
     * @return ImmutableSortedSet<TSource>
     */
    public static function toImmutableSortedSet(?iterable $source, ?IComparer $comparer = null): self
    {
        return $source instanceof self && $source->comparer === $comparer ? $source : self::of($source ?? throw new ArgumentNullException('source'), $comparer);
    }

    /**
     * @template TItem
     * @param iterable<TItem> $source
     * @param IComparer<TItem>|null $comparer
     * @return ImmutableSortedSet<TItem>
     */
    private static function of(iterable $source, ?IComparer $comparer): self
    {
        return new self(SortedItems::of($source, Ordering::by($comparer)), $comparer);
    }

    /**
     * A builder of a set: a set that changes, until it is made immutable.
     *
     * @sharp-template TItem
     * @param IComparer<mixed>|null $comparer
     * @sharp-param IComparer<TItem>|null $comparer
     * @return Builder<mixed>
     * @sharp-return Builder<TItem>
     */
    public static function createBuilder(?IComparer $comparer = null): Builder
    {
        return new Builder([], $comparer);
    }

    /**
     * A builder with the items of this set.
     *
     * @return Builder<T>
     */
    public function toBuilder(): Builder
    {
        return new Builder($this, $this->comparer);
    }

    /**
     * With an item more.
     *
     * @param T $value
     * @return ImmutableSortedSet<T>
     */
    public function add(mixed $value): self
    {
        return $this->union([$value]);
    }

    /**
     * Without an item.
     *
     * @param T $value
     * @return ImmutableSortedSet<T>
     */
    public function remove(mixed $value): self
    {
        return $this->except([$value]);
    }

    /**
     * Without items.
     *
     * @return ImmutableSortedSet<T>
     */
    public function clear(): self
    {
        return self::of([], $this->comparer);
    }

    /**
     * With the items of another collection.
     *
     * @param iterable<T>|null $other
     * @return ImmutableSortedSet<T>
     */
    public function union(?iterable $other): self
    {
        $items = clone $this->items;
        foreach ($other ?? throw new ArgumentNullException('other') as $item) {
            $items->add($item, null);
        }

        return $items->count === $this->items->count ? $this : new self($items, $this->comparer);
    }

    /**
     * Only the items that another collection has too.
     *
     * @param iterable<T>|null $other
     * @return ImmutableSortedSet<T>
     */
    public function intersect(?iterable $other): self
    {
        $set = $this->mutable();
        $set->intersectWith($other);

        return self::of($set, $this->comparer);
    }

    /**
     * Without the items of another collection.
     *
     * @param iterable<T>|null $other
     * @return ImmutableSortedSet<T>
     */
    public function except(?iterable $other): self
    {
        $items = clone $this->items;
        foreach ($other ?? throw new ArgumentNullException('other') as $item) {
            $items->remove($item);
        }

        return $items->count === $this->items->count ? $this : new self($items, $this->comparer);
    }

    /**
     * The items that either this set or another collection has, not those both have.
     *
     * @param iterable<T>|null $other
     * @return ImmutableSortedSet<T>
     */
    public function symmetricExcept(?iterable $other): self
    {
        $set = $this->mutable();
        $set->symmetricExceptWith($other);

        return self::of($set, $this->comparer);
    }

    /**
     * The same items in the order of another comparer.
     *
     * @param IComparer<T>|null $comparer
     * @return ImmutableSortedSet<T>
     */
    public function withComparer(?IComparer $comparer): self
    {
        return self::of($this, $comparer);
    }

    /**
     * Whether an item is there.
     *
     * @param T $value
     */
    public function contains(mixed $value): bool
    {
        return $this->items->has($value);
    }

    /**
     * The index of an item, or the complement (~) of where it would be.
     *
     * @param T $item
     */
    public function indexOf(mixed $item): int
    {
        return $this->items->indexOf($item);
    }

    /**
     * Gives the stored item that equals $equalValue; false when there is none.
     *
     * @param T $equalValue
     * @param-out T $actualValue
     */
    public function tryGetValue(mixed $equalValue, mixed &$actualValue): bool
    {
        $entry = $this->items->get($equalValue);
        $actualValue = $entry[0] ?? $equalValue;

        return $entry !== null;
    }

    /**
     * The items from the last to the first.
     *
     * @return iterable<T>
     */
    public function reverse(): iterable
    {
        return new \SharpPhp\Runtime\System\Array_(array_reverse($this->items->keys()));
    }

    /**
     * Whether another collection has all the items.
     *
     * @param iterable<T>|null $other
     */
    public function isSubsetOf(?iterable $other): bool
    {
        return $this->mutable()->isSubsetOf($other);
    }

    /**
     * Whether another collection has all the items, and more.
     *
     * @param iterable<T>|null $other
     */
    public function isProperSubsetOf(?iterable $other): bool
    {
        return $this->mutable()->isProperSubsetOf($other);
    }

    /**
     * Whether the set has all the items of another collection.
     *
     * @param iterable<T>|null $other
     */
    public function isSupersetOf(?iterable $other): bool
    {
        return $this->mutable()->isSupersetOf($other);
    }

    /**
     * Whether the set has all the items of another collection, and more.
     *
     * @param iterable<T>|null $other
     */
    public function isProperSupersetOf(?iterable $other): bool
    {
        return $this->mutable()->isProperSupersetOf($other);
    }

    /**
     * Whether the set and another collection have an item in common.
     *
     * @param iterable<T>|null $other
     */
    public function overlaps(?iterable $other): bool
    {
        return $this->mutable()->overlaps($other);
    }

    /**
     * Whether the set and another collection have the same items, however often and in whatever order.
     *
     * @param iterable<T>|null $other
     */
    public function setEquals(?iterable $other): bool
    {
        return $this->mutable()->setEquals($other);
    }

    /** @return SortedSet<T> */
    private function mutable(): SortedSet
    {
        return new SortedSet($this->items->keys(), $this->comparer);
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
        return $this->offsetExists($offset) ? $this->items->at($offset)[0] : throw new ArgumentOutOfRangeException('index');
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new NotSupportedException();
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new NotSupportedException();
    }

    /** The .NET type name, System.Collections.Immutable.ImmutableSortedSet`1[System.Object]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, null);
    }
}
