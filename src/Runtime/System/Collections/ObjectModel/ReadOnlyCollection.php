<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\ObjectModel;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMethods;
use SharpPhp\Runtime\System\Linq\Enumerable;
use SharpPhp\Runtime\System\NotSupportedException;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.ObjectModel.ReadOnlyCollection<T>: a read-only view of a list.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection IList, ICollection, IReadOnlyList, IReadOnlyCollection
 * @sharp-nongeneric ICollection, IList
 * @sharp-inheritable
 *
 * @implements \ArrayAccess<int, T>
 * @implements \IteratorAggregate<int, T>
 */
class ReadOnlyCollection implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    /** The number of elements. */
    public int $Count {
        get => Enumerable::count($this->list);
    }

    /** @internal */
    public bool $IsReadOnly {
        get => true;
    }

    /**
     * The list it shows.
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
     * @sharp-overload fn(IList<T> $list)
     */
    public function __construct(?iterable $list, private readonly ?string $of = null)
    {
        $this->list = $list ?? throw new ArgumentNullException('list');
    }

    /**
     * A collection without elements.
     *
     * @sharp-property
     * @return ReadOnlyCollection<T>
     */
    public static function getEmpty(): self
    {
        /** @var ReadOnlyCollection<T> */
        return new self([]);
    }

    /**
     * Whether an element equals $value.
     *
     * @param T $value
     */
    public function contains(mixed $value): bool
    {
        return CollectionMethods::contains($this->list, $value);
    }

    /**
     * The index of the first element equal to $value, or -1.
     *
     * @param T $value
     */
    public function indexOf(mixed $value): int
    {
        return CollectionMethods::indexOf($this->list, $value);
    }

    /**
     * Copies the elements into an array, at an index of it.
     *
     * @param Array_<T>|null $array
     * @sharp-overload fn(T[] $array, int $index)
     */
    public function copyTo(?Array_ $array, int $index): void
    {
        Bounds::copy(Enumerable::toArray($this->list), $array, $index);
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
        foreach (Enumerable::read($this->list) as $item) {
            yield $item;
        }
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
        /** @var T */
        return CollectionMethods::get($this->list, $offset);
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new NotSupportedException('Collection is read-only.');
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new NotSupportedException('Collection is read-only.');
    }

    /** The .NET type name, System.Collections.ObjectModel.ReadOnlyCollection`1[System.Int32]. */
    public function toString(): string
    {
        return TypeName::generic(static::class, $this->of);
    }
}
