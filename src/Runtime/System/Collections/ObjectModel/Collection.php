<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\ObjectModel;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMethods;
use SharpPhp\Runtime\System\Collections\Generic\List_;
use SharpPhp\Runtime\System\Linq\Enumerable;
use SharpPhp\Runtime\System\NotSupportedException;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.ObjectModel.Collection<T>: a list whose changes a derived class can control, as all of them go
 * through InsertItem, SetItem, RemoveItem and ClearItems.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection IList, ICollection, IReadOnlyList, IReadOnlyCollection
 * @sharp-inheritable
 *
 * @implements \ArrayAccess<int, T>
 * @implements \IteratorAggregate<int, T>
 */
class Collection implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    /** The number of elements. */
    public int $Count {
        get => Enumerable::count($this->list);
    }

    /** @internal */
    public bool $IsReadOnly {
        get => CollectionMethods::isReadOnly($this->list);
    }

    /**
     * The list that has the elements.
     *
     * @var iterable<T>
     * @sharp-var IList<T>
     */
    protected iterable $Items {
        get => $this->list;
    }

    /** @var iterable<T> */
    private readonly iterable $list;

    /**
     * @param iterable<T>|null $list
     * @sharp-overload ()
     * @sharp-overload (IList<T> $list)
     */
    public function __construct(?iterable $list = null, private readonly ?string $of = null)
    {
        if ($list === null && func_num_args() > 0 && $of === null) {
            throw new ArgumentNullException('list');
        }
        $this->list = $list ?? new List_([], $of);
    }

    /**
     * Adds an element at the end.
     *
     * @param T $item
     */
    public function add(mixed $item): void
    {
        $this->assertWritable();
        $this->insertItem($this->Count, $item);
    }

    /**
     * Inserts an element before the one at an index (at the end for Count).
     *
     * @param T $item
     */
    public function insert(int $index, mixed $item): void
    {
        $this->assertWritable();
        Bounds::start($index, $this->Count);
        $this->insertItem($index, $item);
    }

    /**
     * Removes the first element equal to $item; false when there is none.
     *
     * @param T $item
     */
    public function remove(mixed $item): bool
    {
        $this->assertWritable();
        $index = $this->indexOf($item);
        if ($index < 0) {
            return false;
        }
        $this->removeItem($index);

        return true;
    }

    /** Removes the element at an index. */
    public function removeAt(int $index): void
    {
        $this->assertWritable();
        Bounds::index($index, $this->Count);
        $this->removeItem($index);
    }

    /** Removes every element. */
    public function clear(): void
    {
        $this->assertWritable();
        $this->clearItems();
    }

    /**
     * Whether an element equals $item.
     *
     * @param T $item
     */
    public function contains(mixed $item): bool
    {
        return CollectionMethods::contains($this->list, $item);
    }

    /**
     * The index of the first element equal to $item, or -1.
     *
     * @param T $item
     */
    public function indexOf(mixed $item): int
    {
        return CollectionMethods::indexOf($this->list, $item);
    }

    /**
     * Copies the elements into an array, at an index of it.
     *
     * @param Array_<T>|null $array
     * @sharp-overload (T[] $array, int $index)
     */
    public function copyTo(?Array_ $array, int $index): void
    {
        Bounds::copy(Enumerable::toArray($this->list), $array, $index);
    }

    /**
     * Inserts an element: what Add and Insert do.
     *
     * @param T $item
     */
    protected function insertItem(int $index, mixed $item): void
    {
        CollectionMethods::insert($this->list, $index, $item);
    }

    /**
     * Replaces an element: what collection[index] = item does.
     *
     * @param T $item
     */
    protected function setItem(int $index, mixed $item): void
    {
        CollectionMethods::set($this->list, $index, $item);
    }

    /** Removes an element: what Remove and RemoveAt do. */
    protected function removeItem(int $index): void
    {
        CollectionMethods::removeAt($this->list, $index);
    }

    /** Removes every element: what Clear does. */
    protected function clearItems(): void
    {
        CollectionMethods::clear($this->list);
    }

    private function assertWritable(): void
    {
        if ($this->IsReadOnly) {
            throw new NotSupportedException('Collection is read-only.');
        }
    }

    /**
     * @internal
     * @return iterable<T>
     */
    public function sequence(): iterable
    {
        return Enumerable::elements($this->list);
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        yield from Enumerable::read($this->list);
    }

    public function offsetExists(mixed $offset): bool
    {
        return is_int($offset) && $offset >= 0 && $offset < $this->Count;
    }

    /**
     * @param int $offset
     * @return T
     */
    public function offsetGet(mixed $offset): mixed
    {
        /** @var T */
        return CollectionMethods::get($this->list, $offset);
    }

    /**
     * @param int|null $offset
     * @param T $value
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->add($value);

            return;
        }
        $this->assertWritable();
        Bounds::index($offset, $this->Count);
        $this->setItem($offset, $value);
    }

    public function offsetUnset(mixed $offset): void
    {
        $this->removeAt($offset);
    }

    /** The .NET type name, System.Collections.ObjectModel.Collection`1[System.Int32]. */
    public function toString(): string
    {
        return TypeName::generic(static::class, $this->of);
    }
}
