<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable\ImmutableArray;

use SharpPhp\Runtime\System\Collections\Generic\List_;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableArray;
use SharpPhp\Runtime\System\IndexOutOfRangeException;
use SharpPhp\Runtime\System\InvalidOperationException;

/**
 * ImmutableArray<T>.Builder: an array that changes and grows, until it is made immutable.
 *
 * @template T
 * @sharp-element T
 *
 * @extends List_<T>
 */
final class Builder extends List_
{
    /**
     * An immutable array of the elements it has now.
     *
     * @return ImmutableArray<T>
     */
    public function toImmutable(): ImmutableArray
    {
        return new ImmutableArray($this->toArray());
    }

    /**
     * An immutable array of the elements, which are no longer in the builder; InvalidOperationException unless it is full.
     *
     * @return ImmutableArray<T>
     */
    public function moveToImmutable(): ImmutableArray
    {
        if ($this->Count !== $this->Capacity) {
            throw new InvalidOperationException('MoveToImmutable can only be performed when Count equals Capacity.');
        }

        return $this->drainToImmutable();
    }

    /**
     * An immutable array of the elements, which are no longer in the builder.
     *
     * @return ImmutableArray<T>
     */
    public function drainToImmutable(): ImmutableArray
    {
        $array = $this->toImmutable();
        $this->clear();
        $this->Capacity = 0;

        return $array;
    }

    /**
     * @param int $offset
     * @return T
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->offsetExists($offset) ? parent::offsetGet($offset) : throw new IndexOutOfRangeException();
    }
}
