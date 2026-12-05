<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable;

use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Immutable.ImmutableStack<T>: a stack that does not change; what would change it gives another stack.
 *
 * @template T
 * @sharp-element T
 * @sharp-builder createRange
 *
 * @implements \IteratorAggregate<int, T>
 */
final class ImmutableStack implements \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    /** @internal */
    public int $Count {
        get => iterator_count($this->getIterator());
    }

    /** Whether there are no elements. */
    public bool $IsEmpty {
        get => $this->below === null;
    }

    /**
     * @param T|null $top
     * @param ImmutableStack<T>|null $below
     */
    private function __construct(private readonly mixed $top = null, private readonly ?self $below = null) {}

    /**
     * The stack without elements.
     *
     * @sharp-property
     * @return ImmutableStack<T>
     */
    public static function getEmpty(): self
    {
        /** @var ImmutableStack<T>|null $empty */
        static $empty = null;

        return $empty ??= new self(); // @phpstan-ignore return.type
    }

    /**
     * A stack of the elements, the last one at the top.
     *
     * @template TItem
     * @param TItem ...$items
     * @return ImmutableStack<TItem>
     * @sharp-null-params items
     */
    public static function create(mixed ...$items): self
    {
        return self::createRange($items);
    }

    /**
     * A stack of the elements of a collection, the last one at the top.
     *
     * @template TItem
     * @param iterable<TItem>|null $items
     * @return ImmutableStack<TItem>
     */
    public static function createRange(?iterable $items): self
    {
        /** @var ImmutableStack<TItem> $stack */
        $stack = self::getEmpty();
        foreach ($items ?? throw new ArgumentNullException('items') as $item) {
            $stack = $stack->push($item);
        }

        return $stack;
    }

    /**
     * With an element at the top.
     *
     * @param T $value
     * @return ImmutableStack<T>
     */
    public function push(mixed $value): self
    {
        return new self($value, $this);
    }

    /**
     * Without the element at the top, which it gives; InvalidOperationException when there is none.
     *
     * @param-out T $value
     * @sharp-overload fn()
     * @sharp-overload fn(out T $value)
     * @return ImmutableStack<T>
     */
    public function pop(mixed &$value = null): self
    {
        $value = $this->peek();

        return $this->below ?? self::getEmpty();
    }

    /**
     * The element at the top; InvalidOperationException when there is none.
     *
     * @return T
     */
    public function peek(): mixed
    {
        if ($this->below === null) {
            throw new InvalidOperationException('This operation does not apply to an empty instance.');
        }
        /** @var T $top */
        $top = $this->top;

        return $top;
    }

    /**
     * Without elements.
     *
     * @return ImmutableStack<T>
     */
    public function clear(): self
    {
        return self::getEmpty();
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        for ($stack = $this; $stack->below !== null; $stack = $stack->below) {
            /** @var T $top */
            $top = $stack->top;
            yield $top;
        }
    }

    /** The .NET type name, System.Collections.Immutable.ImmutableStack`1[System.Object]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, null);
    }
}
