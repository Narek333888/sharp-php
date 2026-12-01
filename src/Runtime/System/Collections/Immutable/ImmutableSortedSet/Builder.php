<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable\ImmutableSortedSet;

use SharpPhp\Runtime\System\Collections\Generic\SortedSet;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableSortedSet;

/**
 * ImmutableSortedSet<T>.Builder: a sorted set that changes, until it is made immutable.
 *
 * @template T
 * @sharp-element T
 *
 * @extends SortedSet<T>
 */
final class Builder extends SortedSet
{
    /**
     * An immutable set of the items it has now.
     *
     * @return ImmutableSortedSet<T>
     */
    public function toImmutable(): ImmutableSortedSet
    {
        return ImmutableSortedSet::createRange($this->Comparer, $this);
    }
}
