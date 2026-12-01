<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\NotSupportedException;

/**
 * The keys or the values of a SortedList, as a read-only list: they follow its changes.
 *
 * @internal
 * @template T
 * @sharp-element T
 * @sharp-collection IList, ICollection, IReadOnlyList, IReadOnlyCollection
 *
 * @implements \ArrayAccess<int, T>
 * @implements \IteratorAggregate<int, T>
 */
final class SortedListView implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    private const string NOT_SUPPORTED = 'This operation is not supported on SortedList nested types because they require modifying the original SortedList.';

    public int $Count {
        get => $this->list->Count;
    }

    public bool $IsReadOnly {
        get => true;
    }

    /** @param SortedList<mixed, mixed> $list */
    public function __construct(private readonly SortedList $list, private readonly bool $keys)
    {
    }

    /** @param T $item */
    public function contains(mixed $item): bool
    {
        return $this->indexOf($item) >= 0;
    }

    /** @param T $item */
    public function indexOf(mixed $item): int
    {
        return $this->keys ? $this->list->indexOfKey($item) : $this->list->indexOfValue($item);
    }

    /** @param Array_<T>|null $array */
    public function copyTo(?Array_ $array, int $index): void
    {
        Bounds::copy($this->list->column($this->keys), $array, $index);
    }

    public function add(mixed $item): never
    {
        throw new NotSupportedException(self::NOT_SUPPORTED);
    }

    public function insert(int $index, mixed $item): never
    {
        throw new NotSupportedException(self::NOT_SUPPORTED);
    }

    public function remove(mixed $item): never
    {
        throw new NotSupportedException(self::NOT_SUPPORTED);
    }

    public function removeAt(int $index): never
    {
        throw new NotSupportedException(self::NOT_SUPPORTED);
    }

    public function clear(): never
    {
        throw new NotSupportedException(self::NOT_SUPPORTED);
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        foreach ($this->list->entries() as $key => $value) {
            /** @var T $item */
            $item = $this->keys ? $key : $value;
            yield $item;
        }
    }

    public function offsetExists(mixed $offset): bool
    {
        return is_int($offset) && $offset >= 0 && $offset < $this->list->Count;
    }

    /** @return T */
    public function offsetGet(mixed $offset): mixed
    {
        /** @var T */
        return $this->keys ? $this->list->getKeyAtIndex($offset) : $this->list->getValueAtIndex($offset);
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new NotSupportedException($this->keys ? 'Mutating a key collection derived from a dictionary is not allowed.' : self::NOT_SUPPORTED);
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new NotSupportedException(self::NOT_SUPPORTED);
    }

    public function toString(): string
    {
        $name = explode('[', Op::str($this->list), 2);

        return $name[0] . ($this->keys ? '+KeyList[' : '+ValueList[') . ($name[1] ?? ']');
    }
}
