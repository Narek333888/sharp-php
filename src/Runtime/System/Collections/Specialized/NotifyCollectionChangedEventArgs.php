<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Specialized;

use SharpPhp\Runtime\System\Array_;

/**
 * System.Collections.Specialized.NotifyCollectionChangedEventArgs: what changed in a collection, and where.
 */
class NotifyCollectionChangedEventArgs
{
    /**
     * The elements that came in; null when there are none.
     *
     * @var iterable<mixed>|null
     * @sharp-var IList<mixed>|null
     */
    public readonly ?iterable $NewItems;

    /**
     * The elements that went out; null when there are none.
     *
     * @var iterable<mixed>|null
     * @sharp-var IList<mixed>|null
     */
    public readonly ?iterable $OldItems;

    /** The index of the new elements, or -1. */
    public readonly int $NewStartingIndex;

    /** The index the old elements had, or -1. */
    public readonly int $OldStartingIndex;

    /**
     * @param NotifyCollectionChangedAction $Action
     * @sharp-overload fn(NotifyCollectionChangedAction $action)
     * @sharp-overload fn(NotifyCollectionChangedAction $action, mixed $changedItem)
     * @sharp-overload fn(NotifyCollectionChangedAction $action, mixed $changedItem, int $index)
     * @sharp-overload fn(NotifyCollectionChangedAction $action, mixed $newItem, mixed $oldItem)
     * @sharp-overload fn(NotifyCollectionChangedAction $action, mixed $newItem, mixed $oldItem, int $index)
     * @sharp-overload fn(NotifyCollectionChangedAction $action, mixed $changedItem, int $index, int $oldIndex)
     */
    public function __construct(public readonly NotifyCollectionChangedAction $Action, mixed $item = null, mixed $other = null, int $index = -1)
    {
        $items = new Array_([$item]);
        [$this->NewItems, $this->OldItems, $this->NewStartingIndex, $this->OldStartingIndex] = match ($Action) {
            NotifyCollectionChangedAction::Add => [$items, null, is_int($other) ? $other : -1, -1],
            NotifyCollectionChangedAction::Remove => [null, $items, -1, is_int($other) ? $other : -1],
            NotifyCollectionChangedAction::Replace => [$items, new Array_([$other]), $index, $index],
            NotifyCollectionChangedAction::Move => [$items, $items, is_int($other) ? $other : -1, $index],
            NotifyCollectionChangedAction::Reset => [null, null, -1, -1],
        };
    }
}
