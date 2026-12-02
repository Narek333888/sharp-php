<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Linq;

use SharpPhp\Runtime\System\Collections\Generic\EnumerableMethods;
use SharpPhp\Runtime\System\NotSupportedException;

/**
 * Result element of GroupBy: a key plus the items that share it.
 *
 * @template TKey
 * @template TElement
 * @sharp-element TElement
 * @sharp-collection IList, ICollection
 *
 * @implements IGrouping<TKey, TElement>
 * @implements \ArrayAccess<int, TElement>
 */
final class Grouping implements IGrouping, \ArrayAccess, \JsonSerializable
{
    /** @use EnumerableMethods<TElement> */
    use EnumerableMethods;

    /**
     * @param TKey $Key
     * @param list<TElement> $items
     */
    public function __construct(
        public readonly mixed $Key,
        private readonly array $items,
    ) {
    }

    /**
     * @internal
     * @return list<TElement>
     */
    public function sequence(): array
    {
        return $this->items;
    }

    /** @return \Iterator<int, TElement> */
    public function getIterator(): \Iterator
    {
        return new \ArrayIterator($this->items);
    }

    /**
     * LINQ's Count() and Count(x => ...), and Countable's count() (PHP method names ignore case,
     * so the two must be one method).
     */
    public function count(?\Closure $predicate = null): int
    {
        return $predicate === null ? count($this->items) : Enumerable::count($this, $predicate);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->items[$offset]);
    }

    /** @return TElement */
    public function offsetGet(mixed $offset): mixed
    {
        return Enumerable::elementAt($this->items, $offset);
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new NotSupportedException('Collection is read-only.');
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new NotSupportedException('Collection is read-only.');
    }

    /** @return list<TElement> */
    public function jsonSerialize(): array
    {
        return $this->items;
    }

    /** group.ToString(): the type name "System.Linq.Grouping", without .NET's type arguments. */
    public function toString(): string
    {
        return 'System.Linq.Grouping';
    }
}
