<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Linq;

/**
 * ILookup<TKey, TElement>: keys with several elements each, as ToLookup gives them.
 *
 * @template TKey
 * @template TElement
 * @sharp-element IGrouping<TKey, TElement>
 *
 * @extends \ArrayAccess<TKey, iterable<TElement>>
 * @extends \IteratorAggregate<int, IGrouping<TKey, TElement>>
 */
interface ILookup extends \ArrayAccess, \IteratorAggregate, \Countable
{
    /** The number of keys. */
    public int $Count { get; }

    /**
     * Whether there are elements of that key.
     *
     * @param TKey $key
     */
    public function contains(mixed $key): bool;

    /**
     * The elements of the key; none for a key that is not there.
     *
     * @param TKey $offset
     * @return iterable<TElement>
     */
    public function offsetGet(mixed $offset): iterable;
}
