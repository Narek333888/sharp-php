<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\ObjectModel;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Collections\Generic\List_;
use SharpPhp\Runtime\System\Collections\Specialized\INotifyCollectionChanged;
use SharpPhp\Runtime\System\Collections\Specialized\NotifyCollectionChangedAction;
use SharpPhp\Runtime\System\Collections\Specialized\NotifyCollectionChangedEventArgs;
use SharpPhp\Runtime\System\ComponentModel\INotifyPropertyChanged;
use SharpPhp\Runtime\System\ComponentModel\PropertyChangedEventArgs;
use SharpPhp\Runtime\System\Delegate;
use SharpPhp\Runtime\System\InvalidOperationException;

/**
 * System.Collections.ObjectModel.ObservableCollection<T>: a list that tells about its changes.
 *
 * @template T
 * @sharp-element T
 * @sharp-inheritable
 *
 * @extends Collection<T>
 */
class ObservableCollection extends Collection implements INotifyCollectionChanged, INotifyPropertyChanged
{
    /**
     * Raised when the collection changed.
     *
     * @sharp-event
     * @var \Closure(mixed, NotifyCollectionChangedEventArgs): void|null
     */
    public ?\Closure $CollectionChanged = null;

    /**
     * Raised when a property changed; a class derived from it raises it with OnPropertyChanged.
     *
     * @internal C# code reaches it through INotifyPropertyChanged
     * @var \Closure(mixed, PropertyChangedEventArgs): void|null
     */
    public ?\Closure $PropertyChanged = null;

    /** How many handlers of CollectionChanged are running. */
    private int $raising = 0;

    /**
     * @param iterable<T>|null $collection
     * @sharp-overload fn()
     * @sharp-overload fn(iterable<T> $collection)
     */
    public function __construct(?iterable $collection = [], ?string $of = null)
    {
        parent::__construct(new List_($collection ?? throw new ArgumentNullException('collection'), $of), $of);
    }

    /** Moves an element to another index. */
    public function move(int $oldIndex, int $newIndex): void
    {
        $this->moveItem($oldIndex, $newIndex);
    }

    /** Moves an element: what Move does. */
    protected function moveItem(int $oldIndex, int $newIndex): void
    {
        $this->checkReentrancy();
        $item = $this[$oldIndex];
        Bounds::index($newIndex, $this->Count);
        parent::removeItem($oldIndex);
        parent::insertItem($newIndex, $item);
        $this->changed(false, new NotifyCollectionChangedEventArgs(NotifyCollectionChangedAction::Move, $item, $newIndex, $oldIndex));
    }

    /** @param T $item */
    protected function insertItem(int $index, mixed $item): void
    {
        $this->checkReentrancy();
        parent::insertItem($index, $item);
        $this->changed(true, new NotifyCollectionChangedEventArgs(NotifyCollectionChangedAction::Add, $item, $index));
    }

    /** @param T $item */
    protected function setItem(int $index, mixed $item): void
    {
        $this->checkReentrancy();
        $old = $this[$index];
        parent::setItem($index, $item);
        $this->changed(false, new NotifyCollectionChangedEventArgs(NotifyCollectionChangedAction::Replace, $item, $old, $index));
    }

    protected function removeItem(int $index): void
    {
        $this->checkReentrancy();
        $old = $this[$index];
        parent::removeItem($index);
        $this->changed(true, new NotifyCollectionChangedEventArgs(NotifyCollectionChangedAction::Remove, $old, $index));
    }

    protected function clearItems(): void
    {
        $this->checkReentrancy();
        parent::clearItems();
        $this->changed(true, new NotifyCollectionChangedEventArgs(NotifyCollectionChangedAction::Reset));
    }

    private function changed(bool $count, NotifyCollectionChangedEventArgs $e): void
    {
        foreach ($count ? ['Count', 'Item[]'] : ['Item[]'] as $property) {
            $this->onPropertyChanged(new PropertyChangedEventArgs($property));
        }
        $this->onCollectionChanged($e);
    }

    /** Raises CollectionChanged. */
    protected function onCollectionChanged(NotifyCollectionChangedEventArgs $e): void
    {
        if ($this->CollectionChanged === null) {
            return;
        }
        $this->raising++;
        try {
            ($this->CollectionChanged)($this, $e);
        } finally {
            $this->raising--;
        }
    }

    /** Raises PropertyChanged. */
    protected function onPropertyChanged(PropertyChangedEventArgs $e): void
    {
        if ($this->PropertyChanged !== null) {
            ($this->PropertyChanged)($this, $e);
        }
    }

    /** InvalidOperationException for a change made by one of several handlers, which would not see the changes in order. */
    protected function checkReentrancy(): void
    {
        if ($this->raising > 0 && $this->CollectionChanged !== null && count(Delegate::getInvocationList($this->CollectionChanged)) > 1) {
            throw new InvalidOperationException('Cannot change ObservableCollection during a CollectionChanged event.');
        }
    }
}
