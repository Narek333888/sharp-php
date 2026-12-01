<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\ValueType;

/**
 * A tuple: (1, "a"). Compiled code changes an element of a copy, so a tuple can be shared freely.
 *
 * PHP code can take one apart ([$x, $y] = $point) and index it ($point[0]).
 *
 * @sharp-struct
 * @implements \ArrayAccess<int, mixed>
 * @implements \IteratorAggregate<int, mixed>
 */
final class ValueTuple implements ValueType, \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @internal @param list<mixed> $items */
    public function __construct(
        /**
         * @internal
         * @var list<mixed>
         */
        public array $items = [],
    ) {
    }

    /**
     * A tuple of the arguments: ValueTuple.Create(1, "a").
     *
     * @sharp-return mixed
     */
    public static function create(mixed ...$items): self
    {
        return new self(array_values($items));
    }

    public function __clone()
    {
        foreach ($this->items as $i => $item) {
            if ($item instanceof ValueType && !$item instanceof self) {
                $this->items[$i] = clone $item;
            }
        }
    }

    /** Whether the other is a tuple with equal elements. */
    public function equals(mixed $other): bool
    {
        if (!$other instanceof self || count($other->items) !== count($this->items)) {
            return false;
        }
        foreach ($this->items as $i => $item) {
            if (!Op::equals($item, $other->items[$i])) {
                return false;
            }
        }

        return true;
    }

    /** Equal tuples have equal hash codes. */
    public function getHashCode(): int
    {
        return Op::fieldsHash((object) $this->items);
    }

    /** Compares element by element: the first difference decides. */
    public function compareTo(mixed $other): int
    {
        if (!$other instanceof self) {
            throw new ArgumentException('Argument must be of type ValueTuple.');
        }
        foreach ($this->items as $i => $item) {
            $order = Op::compare($item, $other->items[$i] ?? null);
            if ($order !== 0) {
                return $order;
            }
        }

        return 0;
    }

    /** (1, a) */
    public function toString(): string
    {
        return '(' . implode(', ', array_map(Op::str(...), $this->items)) . ')';
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    public function count(): int
    {
        return count($this->items);
    }

    /** @return \Iterator<int, mixed> */
    public function getIterator(): \Iterator
    {
        return new \ArrayIterator($this->items);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->items[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->items[$offset] ?? throw new IndexOutOfRangeException();
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new NotSupportedException();
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new NotSupportedException();
    }

    /** @return list<mixed> */
    public function jsonSerialize(): array
    {
        return $this->items;
    }
}
