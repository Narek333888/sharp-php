<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

/**
 * IReadOnlyDictionary<TKey, TValue>: values that are found by their keys.
 *
 * @template TKey
 * @template TValue
 * @sharp-element KeyValuePair<TKey, TValue>
 * @sharp-collection IReadOnlyCollection
 *
 * @extends \ArrayAccess<TKey, TValue>
 * @extends \IteratorAggregate<int, KeyValuePair<TKey, TValue>>
 */
interface IReadOnlyDictionary extends \ArrayAccess, \IteratorAggregate, \Countable
{
    /** The number of entries. */
    public int $Count { get; }

    /**
     * The keys.
     *
     * @var iterable<TKey>
     */
    public iterable $Keys { get; }

    /**
     * The values.
     *
     * @var iterable<TValue>
     */
    public iterable $Values { get; }

    /**
     * Whether a key is there.
     *
     * @param TKey $key
     */
    public function containsKey(mixed $key): bool;

    /**
     * Gives the value of a key; false when it is not there.
     *
     * @param TKey $key
     * @param-out TValue|null $value
     */
    public function tryGetValue(mixed $key, mixed &$value): bool;

    /**
     * The value of a key; KeyNotFoundException when it is not there.
     *
     * @param TKey $offset
     * @return TValue
     */
    public function offsetGet(mixed $offset): mixed;
}
