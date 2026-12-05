<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable\ImmutableList;

use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;
use SharpPhp\Runtime\System\Collections\Generic\List_;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableList;

/**
 * ImmutableList<T>.Builder: a list that changes, until it is made immutable.
 *
 * @template T
 * @sharp-element T
 *
 * @extends List_<T>
 *
 * A list or set of the library in PHP; what .NET's builder lacks is not its.
 *
 * @sharp-hidden Capacity, EnsureCapacity, Slice, TrimExcess
 */
final class Builder extends List_
{
    /**
     * An immutable list of the elements it has now.
     *
     * @return ImmutableList<T>
     */
    public function toImmutable(): ImmutableList
    {
        return ImmutableList::createRange($this->toArray());
    }

    /**
     * Removes the first element equal to $item; false when there is none.
     *
     * @param T $item
     * @param IEqualityComparer<T>|null $equalityComparer
     */
    public function remove(mixed $item, ?IEqualityComparer $equalityComparer = null): bool
    {
        $index = $this->position($item, $equalityComparer);
        if ($index >= 0) {
            $this->removeAt($index);
        }

        return $index >= 0;
    }

    /**
     * Removes $count elements from an index on; or the elements of a collection.
     *
     * @param iterable<T>|int $index
     * @param IEqualityComparer<T>|int|null $count
     * @sharp-overload fn(int $index, int $count)
     * @sharp-overload fn(iterable<T> $items)
     * @sharp-overload fn(iterable<T> $items, IEqualityComparer<T>|null $equalityComparer)
     */
    public function removeRange(iterable|int $index, IEqualityComparer|int|null $count = null): void
    {
        if (is_int($index)) {
            parent::removeRange($index, is_int($count) ? $count : 0);

            return;
        }
        foreach ($index as $item) {
            $this->remove($item, $count instanceof IEqualityComparer ? $count : null);
        }
    }

    /**
     * Puts another element in place of the first one equal to $oldValue.
     *
     * @param T $oldValue
     * @param T $newValue
     * @param IEqualityComparer<T>|null $equalityComparer
     */
    public function replace(mixed $oldValue, mixed $newValue, ?IEqualityComparer $equalityComparer = null): void
    {
        $index = $this->position($oldValue, $equalityComparer);
        if ($index < 0) {
            throw new ArgumentException('Cannot find the old value', 'oldValue');
        }
        $this[$index] = $newValue;
    }

    /**
     * @param T $item
     * @param IEqualityComparer<T>|null $comparer
     */
    private function position(mixed $item, ?IEqualityComparer $comparer): int
    {
        return $comparer === null ? $this->indexOf($item) : $this->findIndex(static fn(mixed $x): bool => $comparer->equals($x, $item));
    }
}
