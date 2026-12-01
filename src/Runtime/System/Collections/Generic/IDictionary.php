<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

/**
 * IDictionary<TKey, TValue>: values that are found by their keys.
 *
 * @template TKey
 * @template TValue
 * @sharp-element KeyValuePair<TKey, TValue>
 * @sharp-collection ICollection
 *
 * @extends \ArrayAccess<TKey, TValue>
 * @extends \IteratorAggregate<int, KeyValuePair<TKey, TValue>>
 */
interface IDictionary extends \ArrayAccess, \IteratorAggregate, \Countable
{
    /** The number of entries. */
    public int $Count { get; }

    /** Whether entries cannot be added, changed or removed. */
    public bool $IsReadOnly { get; }

    /**
     * The keys.
     *
     * @var iterable<TKey>
     * @sharp-var ICollection<TKey>
     */
    public iterable $Keys { get; }

    /**
     * The values.
     *
     * @var iterable<TValue>
     * @sharp-var ICollection<TValue>
     */
    public iterable $Values { get; }

    /**
     * Adds an entry; ArgumentException when the key is there.
     *
     * @param TKey $key
     * @param TValue $value
     */
    public function add(mixed $key, mixed $value): void;

    /**
     * Whether a key is there.
     *
     * @param TKey $key
     */
    public function containsKey(mixed $key): bool;

    /**
     * Removes the entry of a key; false when it is not there.
     *
     * @param TKey $key
     */
    public function remove(mixed $key): bool;

    /**
     * Gives the value of a key; false when it is not there.
     *
     * @param TKey $key
     * @param-out TValue|null $value
     */
    public function tryGetValue(mixed $key, mixed &$value): bool;

    /** Removes every entry. */
    public function clear(): void;

    /**
     * The value of a key; KeyNotFoundException when it is not there.
     *
     * @param TKey $offset
     * @return TValue
     */
    public function offsetGet(mixed $offset): mixed;

    /**
     * Adds the entry, or replaces the value of an existing key.
     *
     * @param TKey $offset
     * @param TValue $value
     */
    public function offsetSet(mixed $offset, mixed $value): void;
}
