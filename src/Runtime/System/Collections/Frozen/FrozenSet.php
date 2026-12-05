<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Frozen;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\Collections\Generic\HashSet;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;
use SharpPhp\Runtime\System\Collections\Generic\IReadOnlySet;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableArray;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Frozen.FrozenSet<T>: a set that never changes.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection ICollection
 * @sharp-nongeneric ICollection
 * @sharp-builder create
 *
 * @implements IReadOnlySet<T>
 */
final class FrozenSet implements IReadOnlySet, \JsonSerializable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    /** The number of items. */
    public int $Count {
        get => $this->set->Count;
    }

    /** @internal */
    public bool $IsReadOnly {
        get => true;
    }

    /**
     * The items.
     *
     * @var ImmutableArray<T>
     */
    public ImmutableArray $Items {
        get => new ImmutableArray($this->set->sequence());
    }

    /**
     * What decides which items are equal.
     *
     * @var IEqualityComparer<T>
     */
    public IEqualityComparer $Comparer {
        get => $this->set->Comparer;
    }

    /** @param HashSet<T> $set */
    private function __construct(private readonly HashSet $set) {}

    /**
     * The set without items.
     *
     * @sharp-property
     * @return FrozenSet<T>
     */
    public static function getEmpty(): self
    {
        /** @var HashSet<T> $none */
        $none = new HashSet();

        return new self($none);
    }

    /**
     * A set of the items, which a comparer may compare.
     *
     * @sharp-template TItem
     * @param mixed ...$items
     * @sharp-overload fn(TItem ...$items): FrozenSet<TItem>
     * @sharp-overload fn(IEqualityComparer<TItem>|null $equalityComparer, TItem ...$items): FrozenSet<TItem>
     * @return FrozenSet<mixed>
     * @sharp-null-params []
     */
    public static function create(mixed ...$items): self
    {
        if (count($items) === 1 && is_array($items[0] ?? null)) {
            $items = $items[0]; // a collection expression
        }
        $comparer = ($items[0] ?? null) instanceof IEqualityComparer ? array_shift($items) : null;

        return self::toFrozenSet($items, $comparer instanceof IEqualityComparer ? $comparer : null);
    }

    /**
     * A set of the elements of a collection.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param IEqualityComparer<TSource>|null $comparer
     * @sharp-extension
     * @return FrozenSet<TSource>
     */
    public static function toFrozenSet(?iterable $source, ?IEqualityComparer $comparer = null): self
    {
        /** @var HashSet<TSource> $set */
        $set = new HashSet($source ?? throw new ArgumentNullException('source'), $comparer);
        $items = $set->sequence();
        // A few numbers are in order, as in .NET.
        if (count($items) <= 10 && array_filter($items, static fn(mixed $item): bool => !is_int($item) && !is_float($item)) === []) {
            sort($items);
            $set = new HashSet($items, $comparer);
        }

        return new self($set);
    }

    /**
     * Whether an item is there.
     *
     * @param T $item
     */
    public function contains(mixed $item): bool
    {
        return $this->set->contains($item);
    }

    /**
     * Gives the stored item that equals $equalValue; false when there is none.
     *
     * @param T $equalValue
     * @param-out T|null $actualValue
     */
    public function tryGetValue(mixed $equalValue, mixed &$actualValue): bool
    {
        return $this->set->tryGetValue($equalValue, $actualValue);
    }

    /**
     * Copies the items into an array, at an index of it.
     *
     * @param Array_<T>|null $destination
     * @sharp-overload fn(T[] $destination, int $destinationIndex)
     */
    public function copyTo(?Array_ $destination, int $destinationIndex): void
    {
        Bounds::copyTo($this->set->sequence(), $destination, $destinationIndex, 'destinationIndex');
    }

    /**
     * Whether another collection has all the items.
     *
     * @param iterable<T>|null $other
     */
    public function isSubsetOf(?iterable $other): bool
    {
        return $this->set->isSubsetOf($other);
    }

    /**
     * Whether another collection has all the items, and more.
     *
     * @param iterable<T>|null $other
     */
    public function isProperSubsetOf(?iterable $other): bool
    {
        return $this->set->isProperSubsetOf($other);
    }

    /**
     * Whether the set has all the items of another collection.
     *
     * @param iterable<T>|null $other
     */
    public function isSupersetOf(?iterable $other): bool
    {
        return $this->set->isSupersetOf($other);
    }

    /**
     * Whether the set has all the items of another collection, and more.
     *
     * @param iterable<T>|null $other
     */
    public function isProperSupersetOf(?iterable $other): bool
    {
        return $this->set->isProperSupersetOf($other);
    }

    /**
     * Whether the set and another collection have an item in common.
     *
     * @param iterable<T>|null $other
     */
    public function overlaps(?iterable $other): bool
    {
        return $this->set->overlaps($other);
    }

    /**
     * Whether the set and another collection have the same items, however often and in whatever order.
     *
     * @param iterable<T>|null $other
     */
    public function setEquals(?iterable $other): bool
    {
        return $this->set->setEquals($other);
    }

    /**
     * @internal
     * @return list<T>
     */
    public function sequence(): array
    {
        return $this->set->sequence();
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        yield from $this->set->sequence();
    }

    /** The .NET type name, System.Collections.Frozen.FrozenSet`1[System.Object]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, null);
    }
}
