<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable\ImmutableHashSet;

use SharpPhp\Runtime\HashItems;
use SharpPhp\Runtime\System\Collections\Generic\HashSet;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableHashSet;

/**
 * ImmutableHashSet<T>.Builder: a set that changes, until it is made immutable.
 *
 * @template T
 * @sharp-element T
 *
 * @extends HashSet<T>
 *
 * A list or set of the library in PHP; what .NET's builder lacks is not its.
 *
 * @sharp-hidden Capacity, Comparer, CopyTo, CreateSetComparer, EnsureCapacity, IsReadOnly, RemoveWhere, TrimExcess
 */
final class Builder extends HashSet
{
    /**
     * What decides which items are equal.
     *
     * @var IEqualityComparer<T>
     */
    public IEqualityComparer $KeyComparer {
        get => $this->Comparer;
    }

    /**
     * @internal
     * @param HashItems<T, null> $items
     */
    public function __construct(HashItems $items)
    {
        parent::__construct(array_column($items->entries(), 0), $items->comparer);
    }

    /**
     * An immutable set of the items it has now.
     *
     * @return ImmutableHashSet<T>
     */
    public function toImmutable(): ImmutableHashSet
    {
        return ImmutableHashSet::createRange($this->Comparer, $this);
    }

    /**
     * The items in the order of the immutable set.
     *
     * @return \Generator<int, T>
     */
    public function getIterator(): \Generator
    {
        $before = $this->Count;
        foreach (ImmutableHashSet::createRange($this->Comparer, $this->sequence()) as $item) {
            yield $item;
            if ($before !== $this->Count) {
                throw new \SharpPhp\Runtime\System\InvalidOperationException('Collection was modified; enumeration operation may not execute.');
            }
        }
    }
}
