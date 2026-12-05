<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

/**
 * ISet<T>: a collection without repeats.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection ICollection
 *
 * @extends \IteratorAggregate<int, T>
 */
interface ISet extends \IteratorAggregate, \Countable
{
    /** The number of items. */
    public int $Count { get; }

    /** Whether items cannot be added or removed. */
    public bool $IsReadOnly { get; }

    /**
     * Adds an item; false when an equal one is there.
     *
     * @param T $item
     */
    public function add(mixed $item): bool;

    /**
     * Removes an item; false when it is not there.
     *
     * @param T $item
     */
    public function remove(mixed $item): bool;

    /**
     * Whether an item is there.
     *
     * @param T $item
     */
    public function contains(mixed $item): bool;

    /** Removes every item. */
    public function clear(): void;

    /**
     * Adds the items of another collection.
     *
     * @param iterable<T>|null $other
     * @sharp-param iterable<T> $other
     */
    public function unionWith(?iterable $other): void;

    /**
     * Keeps the items that another collection has too.
     *
     * @param iterable<T>|null $other
     * @sharp-param iterable<T> $other
     */
    public function intersectWith(?iterable $other): void;

    /**
     * Removes the items of another collection.
     *
     * @param iterable<T>|null $other
     * @sharp-param iterable<T> $other
     */
    public function exceptWith(?iterable $other): void;

    /**
     * Keeps the items that either this set or another collection has, not those both have.
     *
     * @param iterable<T>|null $other
     * @sharp-param iterable<T> $other
     */
    public function symmetricExceptWith(?iterable $other): void;

    /**
     * Whether another collection has all the items.
     *
     * @param iterable<T>|null $other
     * @sharp-param iterable<T> $other
     */
    public function isSubsetOf(?iterable $other): bool;

    /**
     * Whether another collection has all the items, and more.
     *
     * @param iterable<T>|null $other
     * @sharp-param iterable<T> $other
     */
    public function isProperSubsetOf(?iterable $other): bool;

    /**
     * Whether the set has all the items of another collection.
     *
     * @param iterable<T>|null $other
     * @sharp-param iterable<T> $other
     */
    public function isSupersetOf(?iterable $other): bool;

    /**
     * Whether the set has all the items of another collection, and more.
     *
     * @param iterable<T>|null $other
     * @sharp-param iterable<T> $other
     */
    public function isProperSupersetOf(?iterable $other): bool;

    /**
     * Whether the set and another collection have an item in common.
     *
     * @param iterable<T>|null $other
     * @sharp-param iterable<T> $other
     */
    public function overlaps(?iterable $other): bool;

    /**
     * Whether the set and another collection have the same items.
     *
     * @param iterable<T>|null $other
     * @sharp-param iterable<T> $other
     */
    public function setEquals(?iterable $other): bool;
}
