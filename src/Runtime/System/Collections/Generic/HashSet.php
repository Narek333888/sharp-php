<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Linq\Enumerable;
use SharpPhp\Runtime\TypeCheck;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Generic.HashSet<T>
 *
 * @template T
 * @sharp-element T
 *
 * @implements ISet<T>
 * @implements IReadOnlySet<T>
 */
class HashSet implements ISet, IReadOnlySet, \JsonSerializable
{
    /** @use EnumerableMethods<T> */
    use EnumerableMethods;
    use EqualityKeys;
    use SlotOrder;

    /** @var array<string, T> */
    private array $items = [];

    public int $Count {
        get => count($this->items);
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
     * What decides which items are equal.
     *
     * @var IEqualityComparer<T>
     */
    public IEqualityComparer $Comparer {
        get => $this->givenComparer ?? EqualityComparer::getDefault();
    }

    /** How many items the set has room for before it grows; the count never is limited by it. */
    public int $Capacity {
        get => Primes::capacity(count($this->items), $this->reserved);
    }

    private int $reserved = 0;

    private readonly ?string $of;

    /**
     * @param iterable<T>|IEqualityComparer<T>|int|null $collection items, a comparer or an initial capacity
     * @param IEqualityComparer<T>|string|null $comparer
     * @sharp-overload fn()
     * @sharp-overload fn(IEqualityComparer<T>|null $comparer)
     * @sharp-overload fn(int $capacity)
     * @sharp-overload fn(int $capacity, IEqualityComparer<T>|null $comparer)
     * @sharp-overload fn(iterable<T> $collection)
     * @sharp-overload fn(iterable<T> $collection, IEqualityComparer<T>|null $comparer)
     * @sharp-not-null collection
     */
    public function __construct(iterable|IEqualityComparer|int|null $collection = [], IEqualityComparer|string|null $comparer = null, ?string $of = null)
    {
        $this->of = is_string($comparer) ? $comparer : $of;
        $this->compareWith($collection instanceof IEqualityComparer ? $collection : (is_string($comparer) ? null : $comparer));
        if (is_iterable($collection)) {
            foreach ($collection as $item) {
                $this->add($item);
            }
        } elseif (is_int($collection)) {
            $this->reserved = $collection < 0 ? throw new ArgumentOutOfRangeException('capacity') : $collection;
        } elseif ($collection === null && func_num_args() > 1 && is_object($comparer)) {
            throw new ArgumentNullException('collection');
        }
    }

    /**
     * Adds an item; false when an equal one is there.
     *
     * @param T $item
     */
    public function add(mixed $item): bool
    {
        $key = is_int($item) && $this->comparer === null ? 'i:' . $item : $this->keyOf($item);
        if (array_key_exists($key, $this->items)) {
            return false;
        }
        $this->items[$key] = $this->of === null ? $item : TypeCheck::check($item, $this->of);
        // (Inlined: this runs for every new item.)
        $this->version++;
        if ($key[0] === 'h') {
            $this->keyAdded($key);
        }
        if ($this->slots !== null) {
            $this->slotAdded($key);
        }

        return true;
    }

    /**
     * Removes an item; false when it is not there.
     *
     * @param T $item
     */
    public function remove(mixed $item): bool
    {
        $key = $this->keyOf($item);
        if (!array_key_exists($key, $this->items)) {
            return false;
        }
        $this->removeKey($key);

        return true;
    }

    private function removeKey(string $key): void
    {
        $this->slotRemoved($key, $this->items);
        unset($this->items[$key]);
        $this->keyRemoved($key);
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
        $removed = 0;
        foreach ($this->orderedHashes($this->items) as $key) {
            if (array_key_exists($key, $this->items) && $match($this->items[$key])) {
                $this->removeKey($key);
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Whether an item is there.
     *
     * @param T $item
     */
    public function contains(mixed $item): bool
    {
        return array_key_exists(is_int($item) && $this->comparer === null ? 'i:' . $item : $this->keyOf($item), $this->items);
    }

    /**
     * Gives the stored item that equals $equalValue; false when there is none.
     *
     * @param T $equalValue
     * @param-out T|null $actualValue
     */
    public function tryGetValue(mixed $equalValue, mixed &$actualValue): bool
    {
        $key = $this->keyOf($equalValue);
        $found = array_key_exists($key, $this->items);
        $actualValue = $found ? $this->items[$key] : null;

        return $found;
    }

    /** set.Clear(): removes every item. Like Remove, it is allowed while a foreach runs over the set. */
    public function clear(): void
    {
        $this->items = [];
        $this->hashBuckets = [];
        $this->slotsCleared();
    }

    /**
     * Copies the items (or $count of them) into an array, at an index of it.
     *
     * @param Array_<T>|null $array
     * @sharp-overload fn(T[] $array)
     * @sharp-overload fn(T[] $array, int $arrayIndex)
     * @sharp-overload fn(T[] $array, int $arrayIndex, int $count)
     */
    public function copyTo(?Array_ $array, int $arrayIndex = 0, ?int $count = null): void
    {
        $array ??= throw new ArgumentNullException('array');
        Bounds::zeroOrMore($arrayIndex, 'arrayIndex');
        Bounds::zeroOrMore($count ?? 0, 'count');
        Bounds::copyTo(array_slice($this->sequence(), 0, $count), $array, $arrayIndex);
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
        $other ??= throw new ArgumentNullException('other');
        if ($other === $this || $this->items === []) {
            return;
        }
        $keep = $this->comparable($other);
        foreach ($this->orderedHashes($this->items) as $key) {
            if (!$keep->contains($this->items[$key])) {
                $this->removeKey($key);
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
        $other ??= throw new ArgumentNullException('other');
        if ($other === $this) {
            $this->clear();

            return;
        }
        foreach ($other as $item) {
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
        $other ??= throw new ArgumentNullException('other');
        if ($other === $this) {
            $this->clear();

            return;
        }
        if ($other instanceof self && $other->givenComparer === $this->givenComparer) {
            foreach ($other as $item) {
                if (!$this->remove($item)) {
                    $this->add($item);
                }
            }

            return;
        }
        // As .NET: what is there before is removed at the end, so that its place is not taken meanwhile.
        $before = $this->items;
        $added = [];
        $remove = [];
        foreach ($other as $item) {
            $key = $this->keyOf($item);
            if (!array_key_exists($key, $this->items)) {
                $this->add($item);
                $added[$key] = true;
            } elseif (!isset($added[$key]) && array_key_exists($key, $before)) {
                $remove[$key] = true;
            }
        }
        foreach ($this->orderedHashes($this->items) as $key) {
            if (isset($remove[$key])) {
                $this->removeKey($key);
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
        return $this->missingIn($this->comparable($other)) === 0;
    }

    /**
     * Whether another collection has all the items, and more.
     *
     * @param iterable<T>|null $other
     */
    public function isProperSubsetOf(?iterable $other): bool
    {
        $set = $this->comparable($other);

        return count($set->items) > count($this->items) && $this->missingIn($set) === 0;
    }

    /**
     * Whether the set has all the items of another collection.
     *
     * @param iterable<T>|null $other
     */
    public function isSupersetOf(?iterable $other): bool
    {
        foreach ($other ?? throw new ArgumentNullException('other') as $item) {
            if (!$this->contains($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the set has all the items of another collection, and more.
     *
     * @param iterable<T>|null $other
     */
    public function isProperSupersetOf(?iterable $other): bool
    {
        $set = $this->comparable($other);

        return count($this->items) > count($set->items) && $set->missingIn($this) === 0;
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

        return count($set->items) === count($this->items) && $this->missingIn($set) === 0;
    }

    /**
     * A comparer by which sets with the same items are equal.
     *
     * @return IEqualityComparer<HashSet<T>>
     */
    public static function createSetComparer(): IEqualityComparer
    {
        /** @var EqualityComparer<HashSet<T>> */
        return EqualityComparer::create(
            static fn(mixed $x, mixed $y): bool => $x instanceof self && $y instanceof self ? $x->setEquals($y) : $x === $y,
            static fn(mixed $set): int => array_reduce($set instanceof self ? $set->sequence() : [], static fn(int $hash, mixed $item): int => $hash ^ Op::hashCode($item), 0),
        );
    }

    /**
     * Makes room for at least $capacity items and returns the new capacity.
     */
    public function ensureCapacity(int $capacity): int
    {
        if ($capacity < 0) {
            throw new ArgumentOutOfRangeException('capacity');
        }
        $this->reserved = max($this->reserved, $capacity);

        return $this->Capacity;
    }

    /** Lowers the capacity to what the items (or $capacity of them) need. */
    public function trimExcess(?int $capacity = null): void
    {
        if ($capacity !== null && $capacity < count($this->items)) {
            throw new ArgumentOutOfRangeException('capacity');
        }
        $this->reserved = $capacity ?? 0;
    }

    /**
     * A collection as a set that compares as this one.
     *
     * @param iterable<T>|null $other
     * @return HashSet<T>
     */
    private function comparable(?iterable $other): self
    {
        $other ??= throw new ArgumentNullException('other');

        /** @var HashSet<T> */
        return $other instanceof self && $other->givenComparer === $this->givenComparer ? $other : new self($other, $this->givenComparer);
    }

    /**
     * How many items $set does not have.
     *
     * @param HashSet<T> $set
     */
    private function missingIn(self $set): int
    {
        $missing = 0;
        foreach ($this->items as $item) {
            if (!$set->contains($item)) {
                $missing++;
            }
        }

        return $missing;
    }

    /**
     * set.ToString(): the .NET type name, System.Collections.Generic.HashSet`1[System.String]
     * (System.Object when the element type is not known).
     */
    public function toString(): string
    {
        return 'System.Collections.Generic.HashSet`1[' . TypeName::ofSpec($this->of ?? 'mixed') . ']';
    }

    /** @return \Generator<int, T> */
    public function getIterator(): \Generator
    {
        $version = $this->version;
        $removals = $this->removals;
        // Insertion order is the slot order while no slot is tracked. Items removed while enumerating
        // (which .NET allows) are skipped; an addition throws at the next step, also after the last item.
        if ($this->slots === null) {
            foreach ($this->items as $key => $item) {
                if ($version !== $this->version) {
                    $this->assertNoAdditions($version, $removals);
                    if (!array_key_exists($key, $this->items)) {
                        continue;
                    }
                }
                yield $item;
            }
        } else {
            foreach ($this->orderedHashes($this->items) as $key) {
                if ($version !== $this->version) {
                    $this->assertNoAdditions($version, $removals);
                    if (!array_key_exists($key, $this->items)) {
                        continue;
                    }
                }
                yield $this->items[$key];
            }
        }
        if ($version !== $this->version) {
            $this->assertNoAdditions($version, $removals);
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

    private function storedAt(string $key): mixed
    {
        return $this->items[$key];
    }

    /**
     * The items in enumeration order, for LINQ (an array is faster to walk).
     *
     * @internal
     * @return list<T>
     */
    public function sequence(): array
    {
        return $this->slots === null ? array_values($this->items) : array_map(fn(string $key): mixed => $this->items[$key], $this->orderedHashes($this->items));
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
