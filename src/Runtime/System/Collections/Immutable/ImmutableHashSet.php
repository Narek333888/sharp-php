<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable;

use SharpPhp\Runtime\HashItems;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\Collections\Generic\EqualityComparer;
use SharpPhp\Runtime\System\Collections\Generic\HashSet;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;
use SharpPhp\Runtime\System\Collections\Generic\IReadOnlySet;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableHashSet\Builder;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Immutable.ImmutableHashSet<T>: a set that does not change; what would change it gives another set,
 * which shares most of its items.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection ICollection
 * @sharp-nongeneric ICollection
 * @sharp-builder createRange
 *
 * @implements IReadOnlySet<T>
 */
final class ImmutableHashSet implements IReadOnlySet, \JsonSerializable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    /** @var ImmutableHashSet<mixed>|null */
    private static ?self $empty = null;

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
     * What decides which items are equal.
     *
     * @var IEqualityComparer<T>
     */
    public IEqualityComparer $KeyComparer {
        get => $this->items->comparer ?? EqualityComparer::getDefault();
    }

    /**
     * @internal
     * @param HashItems<T, null> $items
     */
    public function __construct(private readonly HashItems $items) {}

    /**
     * The set without items.
     *
     * @sharp-property
     * @return ImmutableHashSet<T>
     */
    public static function getEmpty(): self
    {
        /** @var ImmutableHashSet<T> */
        return self::$empty ??= new self(new HashItems()); // @phpstan-ignore argument.type
    }

    /**
     * A set of the items, which a comparer may compare.
     *
     * @sharp-template TItem
     * @param mixed ...$items
     * @sharp-overload fn(IEqualityComparer<TItem>|null $equalityComparer): ImmutableHashSet<TItem>
     * @sharp-overload fn(TItem ...$items): ImmutableHashSet<TItem>
     * @sharp-overload fn(IEqualityComparer<TItem>|null $equalityComparer, TItem ...$items): ImmutableHashSet<TItem>
     * @return ImmutableHashSet<mixed>
     * @sharp-null-params items
     */
    public static function create(mixed ...$items): self
    {
        $comparer = ($items[0] ?? null) instanceof IEqualityComparer ? array_shift($items) : null;

        return self::of($items, $comparer instanceof IEqualityComparer ? $comparer : null);
    }

    /**
     * A set of the items of a collection.
     *
     * @template TItem
     * @param iterable<TItem>|IEqualityComparer<TItem>|null $items
     * @param iterable<TItem>|null $other
     * @sharp-overload fn(iterable<TItem> $items)
     * @sharp-overload fn(IEqualityComparer<TItem>|null $equalityComparer, iterable<TItem> $items)
     * @return ImmutableHashSet<TItem>
     */
    public static function createRange(iterable|IEqualityComparer|null $items, ?iterable $other = null): self
    {
        /** @var iterable<TItem>|null $source */
        $source = is_iterable($items) ? $items : $other;

        /** @var ImmutableHashSet<TItem> */
        return self::of($source ?? throw new ArgumentNullException('items'), $items instanceof IEqualityComparer ? $items : null);
    }

    /**
     * A set of the elements of a collection.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param IEqualityComparer<TSource>|null $equalityComparer
     * @sharp-extension
     * @return ImmutableHashSet<TSource>
     */
    public static function toImmutableHashSet(?iterable $source, ?IEqualityComparer $equalityComparer = null): self
    {
        return $source instanceof self && $source->items->comparer === $equalityComparer ? $source : self::of($source ?? throw new ArgumentNullException('source'), $equalityComparer);
    }

    /**
     * @template TItem
     * @param iterable<TItem> $source
     * @param IEqualityComparer<TItem>|null $comparer
     * @return ImmutableHashSet<TItem>
     */
    private static function of(iterable $source, ?IEqualityComparer $comparer): self
    {
        /** @var HashItems<TItem, null> $items */
        $items = new HashItems($comparer);
        foreach ($source as $item) {
            $items->set($item, null);
        }

        return new self($items);
    }

    /**
     * A builder of a set: a set that changes, until it is made immutable.
     *
     * @sharp-template TItem
     * @param IEqualityComparer<mixed>|null $equalityComparer
     * @sharp-param IEqualityComparer<TItem>|null $equalityComparer
     * @return Builder<mixed>
     * @sharp-return Builder<TItem>
     */
    public static function createBuilder(?IEqualityComparer $equalityComparer = null): Builder
    {
        return new Builder(new HashItems($equalityComparer)); // @phpstan-ignore argument.type
    }

    /**
     * A builder with the items of this set.
     *
     * @return Builder<T>
     */
    public function toBuilder(): Builder
    {
        return new Builder(clone $this->items);
    }

    /**
     * With an item more.
     *
     * @param T $item
     * @return ImmutableHashSet<T>
     */
    public function add(mixed $item): self
    {
        return $this->union([$item]);
    }

    /**
     * Without an item.
     *
     * @param T $item
     * @return ImmutableHashSet<T>
     */
    public function remove(mixed $item): self
    {
        return $this->except([$item]);
    }

    /**
     * Without items.
     *
     * @return ImmutableHashSet<T>
     */
    public function clear(): self
    {
        return $this->items->comparer === null ? self::getEmpty() : new self(new HashItems($this->items->comparer)); // @phpstan-ignore argument.type
    }

    /**
     * With the items of another collection.
     *
     * @param iterable<T>|null $other
     * @return ImmutableHashSet<T>
     */
    public function union(?iterable $other): self
    {
        $items = clone $this->items;
        foreach ($other ?? throw new ArgumentNullException('other') as $item) {
            $items->add($item, null);
        }

        return $items->count === $this->items->count ? $this : new self($items);
    }

    /**
     * Only the items that another collection has too.
     *
     * @param iterable<T>|null $other
     * @return ImmutableHashSet<T>
     */
    public function intersect(?iterable $other): self
    {
        /** @var HashItems<T, null> $items (no values: a set) */
        $items = new HashItems($this->items->comparer);
        foreach ($other ?? throw new ArgumentNullException('other') as $item) {
            $own = $this->items->get($item);
            if ($own !== null) {
                $items->set($own[0], null);
            }
        }

        return new self($items);
    }

    /**
     * Without the items of another collection.
     *
     * @param iterable<T>|null $other
     * @return ImmutableHashSet<T>
     */
    public function except(?iterable $other): self
    {
        $items = clone $this->items;
        foreach ($other ?? throw new ArgumentNullException('other') as $item) {
            $items->remove($item);
        }

        return $items->count === $this->items->count ? $this : new self($items);
    }

    /**
     * The items that either this set or another collection has, not those both have.
     *
     * @param iterable<T>|null $other
     * @return ImmutableHashSet<T>
     */
    public function symmetricExcept(?iterable $other): self
    {
        $set = self::of($other ?? throw new ArgumentNullException('other'), $this->items->comparer);

        return $this->except($set)->union($set->except($this));
    }

    /**
     * The same items, compared by another comparer.
     *
     * @param IEqualityComparer<T>|null $equalityComparer
     * @return ImmutableHashSet<T>
     */
    public function withComparer(?IEqualityComparer $equalityComparer): self
    {
        return self::of($this, $equalityComparer);
    }

    /**
     * Whether an item is there.
     *
     * @param T $item
     */
    public function contains(mixed $item): bool
    {
        return $this->items->get($item) !== null;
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

    /** @return HashSet<T> */
    private function mutable(): HashSet
    {
        return new HashSet($this->sequence(), $this->items->comparer);
    }

    /**
     * @internal
     * @return list<T>
     */
    public function sequence(): array
    {
        return array_column($this->items->entries(), 0);
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        yield from $this->sequence();
    }

    /** The .NET type name, System.Collections.Immutable.ImmutableHashSet`1[System.Object]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, null);
    }
}
