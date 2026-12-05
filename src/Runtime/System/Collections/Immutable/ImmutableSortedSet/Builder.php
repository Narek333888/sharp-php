<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable\ImmutableSortedSet;

use SharpPhp\Runtime\System\Collections\Generic\IComparer;
use SharpPhp\Runtime\System\Collections\Generic\SortedSet;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableSortedSet;
use SharpPhp\Runtime\System\NotSupportedException;

/**
 * ImmutableSortedSet<T>.Builder: a sorted set that changes, until it is made immutable.
 *
 * @template T
 * @sharp-element T
 *
 * @extends SortedSet<T>
 * @implements \ArrayAccess<int, T>
 *
 * A list or set of the library in PHP; what .NET's builder lacks is not its.
 *
 * @sharp-hidden Comparer, CopyTo, CreateSetComparer, GetViewBetween, IsReadOnly, RemoveWhere
 */
final class Builder extends SortedSet implements \ArrayAccess
{
    /**
     * The order of the items.
     *
     * @var IComparer<T>
     */
    public IComparer $KeyComparer {
        get => $this->Comparer;
    }

    /**
     * The index of an item, or the complement (~) of where it would be.
     *
     * @param T $item
     */
    public function indexOf(mixed $item): int
    {
        return $this->toImmutable()->indexOf($item);
    }

    public function offsetExists(mixed $offset): bool
    {
        return $offset >= 0 && $offset < $this->Count;
    }

    /**
     * @param int $offset
     * @return T
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->toImmutable()[$offset];
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new NotSupportedException();
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new NotSupportedException();
    }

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
