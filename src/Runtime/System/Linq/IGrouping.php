<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Linq;

/**
 * IGrouping<TKey, TElement>: the elements of a sequence that have the same key, as GroupBy and ToLookup give them.
 *
 * @template-covariant TKey
 * @template-covariant TElement
 * @sharp-element TElement
 *
 * @extends \IteratorAggregate<int, TElement>
 */
interface IGrouping extends \IteratorAggregate, \Countable
{
    /**
     * The key that the elements have in common.
     *
     * @var TKey
     */
    public mixed $Key { get; }
}
