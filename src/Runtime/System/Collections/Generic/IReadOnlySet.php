<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

/**
 * IReadOnlySet<T>: what a set tells about itself.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection IReadOnlyCollection
 *
 * @extends \IteratorAggregate<int, T>
 */
interface IReadOnlySet extends \IteratorAggregate, \Countable
{
    /** The number of items. */
    public int $Count { get; }

    /**
     * Whether an item is there.
     *
     * @param T $item
     */
    public function contains(mixed $item): bool;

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
