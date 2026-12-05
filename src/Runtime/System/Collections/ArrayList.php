<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\Collections\Generic\Comparer;
use SharpPhp\Runtime\System\Collections\Generic\List_;
use SharpPhp\Runtime\System\Type;

/**
 * System.Collections.ArrayList: a list of any objects.
 *
 * @sharp-element mixed
 * @sharp-nongeneric ICollection, IList
 * @sharp-inheritable
 *
 * @implements \ArrayAccess<int, mixed>
 * @implements \IteratorAggregate<int, mixed>
 */
class ArrayList implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable, \SharpPhp\Runtime\System\ICloneable
{
    /** @use CollectionMembers<mixed> */
    use CollectionMembers;

    /** @var List_<mixed> */
    private readonly List_ $list;

    /** The number of elements. */
    public int $Count {
        get => $this->list->Count;
    }

    /** How many elements the list has room for before it grows; the count never is limited by it. */
    public int $Capacity {
        get => $this->list->Capacity;
        set {
            $this->list->Capacity = $value;
        }
    }

    public bool $IsFixedSize {
        get => false;
    }

    public bool $IsReadOnly {
        get => false;
    }

    public bool $IsSynchronized {
        get => false;
    }

    /**
     * @param iterable<mixed>|int|null $c
     * @sharp-overload fn()
     * @sharp-overload fn(int $capacity)
     * @sharp-overload fn(iterable<mixed> $c)
     */
    public function __construct(iterable|int|null $c = [])
    {
        if (is_int($c) && $c < 0) {
            throw new ArgumentOutOfRangeException('capacity', "'capacity' must be non-negative.");
        }
        $this->list = new List_($c ?? throw new ArgumentNullException('c'));
    }

    /**
     * A list of $count times the same element.
     */
    public static function repeat(mixed $value, int $count): self
    {
        if ($count < 0) {
            throw new ArgumentOutOfRangeException('count', 'Non-negative number required.');
        }

        return new self(array_fill(0, $count, $value));
    }

    /** Adds an element at the end and returns its index. */
    public function add(mixed $value): int
    {
        $this->list->add($value);

        return $this->list->Count - 1;
    }

    /**
     * Adds the elements of a collection at the end.
     *
     * @param iterable<mixed>|null $c
     */
    public function addRange(?iterable $c): void
    {
        $this->list->addRange($c ?? throw new ArgumentNullException('c'));
    }

    /** Inserts an element before the one at an index (at the end for Count). */
    public function insert(int $index, mixed $value): void
    {
        Bounds::start($index, $this->list->Count);
        $this->list->insert($index, $value);
    }

    /**
     * Inserts the elements of a collection before the one at an index.
     *
     * @param iterable<mixed>|null $c
     */
    public function insertRange(int $index, ?iterable $c): void
    {
        $this->list->insertRange($index, $c ?? throw new ArgumentNullException('c'));
    }

    /** Removes the first element equal to $obj, if there is one. */
    public function remove(mixed $obj): void
    {
        $this->list->remove($obj);
    }

    /** Removes the element at an index. */
    public function removeAt(int $index): void
    {
        $this->list->removeAt($index);
    }

    /** Removes $count elements from an index on. */
    public function removeRange(int $index, int $count): void
    {
        $this->list->removeRange($index, $count);
    }

    /** Removes every element. */
    public function clear(): void
    {
        $this->list->clear();
    }

    /** Whether an element equals $item. */
    public function contains(mixed $item): bool
    {
        return $this->list->contains($item);
    }

    /** The index of the first element equal to $value (of $count ones from $startIndex on), or -1. */
    public function indexOf(mixed $value, int $startIndex = 0, ?int $count = null): int
    {
        return $this->list->indexOf($value, $startIndex, $count);
    }

    /** The index of the last element equal to $value (of $count ones up to $startIndex), or -1. */
    public function lastIndexOf(mixed $value, ?int $startIndex = null, ?int $count = null): int
    {
        return $this->list->lastIndexOf($value, $startIndex, $count);
    }

    /**
     * The index of $value in a sorted list, or the complement (~) of where it would be.
     *
     * @sharp-overload fn(mixed $value)
     * @sharp-overload fn(mixed $value, IComparer|null $comparer)
     * @sharp-overload fn(int $index, int $count, mixed $value, IComparer|null $comparer)
     */
    public function binarySearch(mixed $value, mixed $comparer = null, mixed $searched = null, ?IComparer $last = null): int
    {
        return func_num_args() < 3
            ? $this->list->binarySearch($value, $comparer instanceof IComparer ? Comparer::create($comparer->compare(...)) : null)
            : $this->list->binarySearch($value, $comparer, $searched, $last !== null ? Comparer::create($last->compare(...)) : null);
    }

    /**
     * Sorts in place.
     *
     * @sharp-overload fn()
     * @sharp-overload fn(IComparer|null $comparer)
     * @sharp-overload fn(int $index, int $count, IComparer|null $comparer)
     */
    public function sort(IComparer|int|null $index = null, int $count = 0, ?IComparer $comparer = null): void
    {
        if (is_int($index)) {
            $this->list->sort($index, $count, $comparer !== null ? Comparer::create($comparer->compare(...)) : null);
        } else {
            $this->list->sort($index !== null ? $index->compare(...) : null);
        }
    }

    /** Reverses in place, or $count elements from an index on. */
    public function reverse(int $index = 0, ?int $count = null): void
    {
        $this->list->reverse($index, $count);
    }

    /** A list of $count elements from an index on. */
    public function getRange(int $index, int $count): self
    {
        return new self($this->list->getRange($index, $count));
    }

    /**
     * Copies the elements of a collection over those from an index on.
     *
     * @param iterable<mixed> $c
     */
    public function setRange(int $index, iterable $c): void
    {
        foreach ($c as $item) {
            $this->list[$index++] = $item;
        }
    }

    /**
     * Copies the elements into an array, at an index of it.
     *
     * @param Array_<mixed>|null $array
     * @sharp-overload fn(mixed[] $array)
     * @sharp-overload fn(mixed[] $array, int $arrayIndex)
     */
    public function copyTo(?Array_ $array, int $arrayIndex = 0): void
    {
        $this->list->copyTo($array, $arrayIndex);
    }

    /**
     * A new array of the elements (of a type).
     *
     * @return Array_<mixed>
     * @sharp-overload fn(): mixed[]
     * @sharp-overload fn(Type $type): mixed[]
     */
    public function toArray(?Type $type = null): Array_
    {
        $items = [];
        foreach ($this->list as $item) {
            $items[] = $item;
        }
        $array = Array_::createInstance($type ?? Type::named('System.Object'), count($items));
        $array->items = $items;

        return $array;
    }

    /** A new list of the same elements. */
    public function clone(): mixed
    {
        return new self($this->list);
    }

    /** Lowers the capacity to the count. */
    public function trimToSize(): void
    {
        $this->list->Capacity = $this->list->Count;
    }

    /**
     * @internal
     * @return list<mixed>
     */
    public function sequence(): array
    {
        return $this->list->sequence();
    }

    /** @return \Iterator<int, mixed> */
    public function getIterator(): \Iterator
    {
        return $this->list->getIterator();
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->list->offsetExists($offset);
    }

    /** @param int $offset */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->list[$offset];
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->list[$offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        $this->list->removeAt($offset);
    }

    /** The type name System.Collections.ArrayList. */
    public function toString(): string
    {
        return 'System.Collections.ArrayList';
    }
}
