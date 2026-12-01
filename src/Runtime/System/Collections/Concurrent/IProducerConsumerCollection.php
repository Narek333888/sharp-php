<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Concurrent;

use SharpPhp\Runtime\System\Array_;

/**
 * IProducerConsumerCollection<T>: a collection to which some add elements and from which others take them.
 *
 * @template T
 * @sharp-element T
 *
 * @extends \IteratorAggregate<int, T>
 */
interface IProducerConsumerCollection extends \IteratorAggregate, \Countable
{
    /** The number of elements. */
    public int $Count { get; }

    /**
     * Adds an element; false when that is not possible.
     *
     * @param T $item
     */
    public function tryAdd(mixed $item): bool;

    /**
     * Removes an element and gives it; false when there is none.
     *
     * @param-out T|null $item
     */
    public function tryTake(mixed &$item): bool;

    /**
     * Copies the elements into an array, at an index of it.
     *
     * @param Array_<T>|null $array
     * @sharp-overload fn(T[] $array, int $index)
     */
    public function copyTo(?Array_ $array, int $index): void;

    /**
     * A new array of the elements.
     *
     * @return T[]
     */
    public function toArray(): array;
}
