<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\Ordering;
use SharpPhp\Runtime\SortedItems;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Generic.SortedSet<T>: a set in the order of its items.
 *
 * @template T
 * @sharp-element T
 *
 * @implements ISet<T>
 * @implements IReadOnlySet<T>
 *
 * @sharp-nongeneric ICollection
 */
class SortedSet implements ISet, IReadOnlySet, \JsonSerializable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    /** @var SortedItems<T, null> a view shares those of its set */
    private SortedItems $items;

    /** @var array{T, T}|null the least and the greatest item of a view */
    private ?array $bounds = null;

    /** The number of items. */
    public int $Count {
        get {
            [$from, $to] = $this->span();

            return max(0, $to - $from);
        }
    }

    /**
     * ICollection<T>.IsReadOnly is explicit in .NET.
     *
     * @sharp-hidden
     */
    public bool $IsReadOnly {
        get => false;
    }

    /**
     * The first item, or the default of T.
     *
     * @var T|null
     */
    public mixed $Min {
        get {
            [$from, $to] = $this->span();

            return $from < $to ? $this->items->at($from)[0] : null;
        }
    }

    /**
     * The last item, or the default of T.
     *
     * @var T|null
     */
    public mixed $Max {
        get {
            [$from, $to] = $this->span();

            return $from < $to ? $this->items->at($to - 1)[0] : null;
        }
    }

    /**
     * The order of the items.
     *
     * @var IComparer<T>
     */
    public IComparer $Comparer {
        get => $this->comparer ?? Comparer::getDefault();
    }

    /** @var IComparer<T>|null */
    private readonly ?IComparer $comparer;

    /**
     * @param iterable<T>|IComparer<T>|null $collection items, or a comparer
     * @param IComparer<T>|null $comparer
     * @sharp-overload fn()
     * @sharp-overload fn(IComparer<T>|null $comparer)
     * @sharp-overload fn(iterable<T> $collection)
     * @sharp-overload fn(iterable<T> $collection, IComparer<T>|null $comparer)
     * @sharp-not-null collection
     */
    public function __construct(iterable|IComparer|null $collection = null, ?IComparer $comparer = null, private readonly ?string $of = null)
    {
        $this->comparer = $collection instanceof IComparer ? $collection : $comparer;
        $compare = Ordering::by($this->comparer ?? Ordering::of($of));
        /** @var SortedItems<T, null> $items */
        $items = is_iterable($collection) ? SortedItems::of($collection, $compare) : new SortedItems($compare);
        $this->items = $items;
    }

    /** @return array{int, int} the index of the first item, and the one after the last */
    private function span(): array
    {
        if ($this->bounds === null) {
            return [0, $this->items->count];
        }
        [$lower, $upper] = $this->bounds;

        return [$this->items->rank($lower), $this->items->rank($upper, true)];
    }

    private function inBounds(mixed $item): bool
    {
        if ($this->bounds === null) {
            return true;
        }
        $compare = Ordering::by($this->comparer ?? Ordering::of($this->of));
        [$lower, $upper] = $this->bounds;

        return $compare($item, $lower) >= 0 && $compare($item, $upper) <= 0;
    }

    /**
     * Adds an item; false when an equal one is there.
     *
     * @param T $item
     */
    public function add(mixed $item): bool
    {
        return $this->inBounds($item) ? $this->items->add($item, null) : throw new ArgumentOutOfRangeException('item');
    }

    /**
     * Removes an item; false when it is not there.
     *
     * @param T $item
     */
    public function remove(mixed $item): bool
    {
        return $this->inBounds($item) && $this->items->remove($item);
    }

    /**
     * Removes the items that match, and returns how many they were.
     *
     * @param (\Closure(T): bool)|null $match
     * @sharp-overload fn(\Closure(T): bool $match)
     */
    public function removeWhere(?\Closure $match): int
    {
        $match ??= throw new ArgumentNullException('match');
        $matching = array_filter($this->sequence(), $match);
        foreach ($matching as $item) {
            $this->items->remove($item);
        }

        return count($matching);
    }

    /** Removes every item. */
    public function clear(): void
    {
        if ($this->bounds === null) {
            $this->items->clear();

            return;
        }
        foreach ($this->sequence() as $item) {
            $this->items->remove($item);
        }
    }

    /**
     * Whether an item is there.
     *
     * @param T $item
     */
    public function contains(mixed $item): bool
    {
        return $this->inBounds($item) && $this->items->has($item);
    }

    /**
     * Gives the stored item that equals $equalValue; false when there is none.
     *
     * @param T $equalValue
     * @param-out T|null $actualValue
     */
    public function tryGetValue(mixed $equalValue, mixed &$actualValue): bool
    {
        $found = $this->inBounds($equalValue) ? $this->items->get($equalValue) : null;
        $actualValue = $found[0] ?? null;

        return $found !== null;
    }

    /**
     * The items from one to another one, as a set that shares them with this one.
     *
     * @param T $lowerValue
     * @param T $upperValue
     * @return SortedSet<T>
     */
    public function getViewBetween(mixed $lowerValue, mixed $upperValue): self
    {
        if (Ordering::by($this->comparer ?? Ordering::of($this->of))($lowerValue, $upperValue) > 0) {
            throw new ArgumentException('Must be less than or equal to upperValue.', 'lowerValue');
        }
        foreach (['lowerValue' => $lowerValue, 'upperValue' => $upperValue] as $name => $value) {
            if (!$this->inBounds($value)) {
                throw new ArgumentOutOfRangeException($name);
            }
        }
        $view = new self($this->comparer, null, $this->of);
        $view->items = $this->items;
        $view->bounds = [$lowerValue, $upperValue];

        return $view;
    }

    /**
     * The items from the last to the first.
     *
     * @return iterable<T>
     */
    public function reverse(): iterable
    {
        return new \SharpPhp\Runtime\Sequence(function (): \Generator {
            [$from, $to] = $this->span();
            foreach ($this->items->iterate($from, $to, true) as $item => $_) {
                yield $item;
            }
        });
    }

    /**
     * Copies the items (or $count of them) into an array, at an index of it.
     *
     * @param Array_<T>|null $array
     * @sharp-overload fn(T[] $array)
     * @sharp-overload fn(T[] $array, int $index)
     * @sharp-overload fn(T[] $array, int $index, int $count)
     */
    public function copyTo(?Array_ $array, int $index = 0, ?int $count = null): void
    {
        $array ??= throw new ArgumentNullException('array');
        Bounds::zeroOrMore($index, 'index');
        Bounds::zeroOrMore($count ?? 0, 'count');
        Bounds::copyTo(array_slice($this->sequence(), 0, $count), $array, $index);
    }

    /**
     * Adds the items of another collection.
     *
     * @param iterable<T>|null $other
     */
    public function unionWith(?iterable $other): void
    {
        foreach ($other ?? throw new ArgumentNullException('other') as $item) {
            $this->add($item);
        }
    }

    /**
     * Keeps the items that another collection has too.
     *
     * @param iterable<T>|null $other
     */
    public function intersectWith(?iterable $other): void
    {
        $keep = $this->comparable($other);
        foreach ($this->sequence() as $item) {
            if (!$keep->contains($item)) {
                $this->items->remove($item);
            }
        }
    }

    /**
     * Removes the items of another collection.
     *
     * @param iterable<T>|null $other
     */
    public function exceptWith(?iterable $other): void
    {
        foreach ($this->comparable($other)->sequence() as $item) {
            $this->remove($item);
        }
    }

    /**
     * Keeps the items that either this set or another collection has, not those both have.
     *
     * @param iterable<T>|null $other
     */
    public function symmetricExceptWith(?iterable $other): void
    {
        foreach ($this->comparable($other)->sequence() as $item) {
            if (!$this->remove($item)) {
                $this->add($item);
            }
        }
    }

    /**
     * Whether another collection has all the items.
     *
     * @param iterable<T>|null $other
     */
    public function isSubsetOf(?iterable $other): bool
    {
        return $this->isIn($this->comparable($other));
    }

    /**
     * Whether another collection has all the items, and more.
     *
     * @param iterable<T>|null $other
     */
    public function isProperSubsetOf(?iterable $other): bool
    {
        $set = $this->comparable($other);

        return $set->Count > $this->Count && $this->isIn($set);
    }

    /**
     * Whether the set has all the items of another collection.
     *
     * @param iterable<T>|null $other
     */
    public function isSupersetOf(?iterable $other): bool
    {
        return $this->comparable($other)->isIn($this);
    }

    /**
     * Whether the set has all the items of another collection, and more.
     *
     * @param iterable<T>|null $other
     */
    public function isProperSupersetOf(?iterable $other): bool
    {
        $set = $this->comparable($other);

        return $this->Count > $set->Count && $set->isIn($this);
    }

    /**
     * Whether the set and another collection have an item in common.
     *
     * @param iterable<T>|null $other
     */
    public function overlaps(?iterable $other): bool
    {
        foreach ($other ?? throw new ArgumentNullException('other') as $item) {
            if ($this->contains($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the set and another collection have the same items, however often and in whatever order.
     *
     * @param iterable<T>|null $other
     */
    public function setEquals(?iterable $other): bool
    {
        $set = $this->comparable($other);

        return $set->Count === $this->Count && $this->isIn($set);
    }

    /**
     * A comparer by which sets with the same items are equal.
     *
     * @return IEqualityComparer<SortedSet<T>>
     */
    public static function createSetComparer(): IEqualityComparer
    {
        /** @var EqualityComparer<SortedSet<T>> */
        return EqualityComparer::create(
            static fn(mixed $x, mixed $y): bool => $x instanceof self && $y instanceof self ? $x->setEquals($y) : $x === $y,
            static fn(mixed $set): int => array_reduce($set instanceof self ? $set->sequence() : [], static fn(int $hash, mixed $item): int => $hash ^ Op::hashCode($item), 0),
        );
    }

    /**
     * A collection as a set that compares as this one.
     *
     * @param iterable<T>|null $other
     * @return SortedSet<T>
     */
    private function comparable(?iterable $other): self
    {
        $other ??= throw new ArgumentNullException('other');

        /** @var SortedSet<T> */
        return $other instanceof self && $other !== $this && $other->comparer === $this->comparer ? $other : new self($other, $this->comparer);
    }

    /** @param SortedSet<T> $set */
    private function isIn(self $set): bool
    {
        foreach ($this->sequence() as $item) {
            if (!$set->contains($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @internal
     * @return list<T>
     */
    public function sequence(): array
    {
        return $this->items->keys(...$this->span());
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        [$from, $to] = $this->span();
        foreach ($this->items->iterate($from, $to) as $item => $_) {
            yield $item;
        }
    }

    /** The .NET type name, System.Collections.Generic.SortedSet`1[System.Int32]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, $this->of);
    }
}
