<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable;

use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Collections\Generic\CollectionMembers;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Immutable.ImmutableQueue<T>: a queue that does not change; what would change it gives another queue.
 *
 * @template T
 * @sharp-element T
 * @sharp-builder createRange
 *
 * @implements \IteratorAggregate<int, T>
 */
final class ImmutableQueue implements \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    /** @internal */
    public int $Count {
        get => iterator_count($this->getIterator());
    }

    /** Whether there are no elements. */
    public bool $IsEmpty {
        get => $this->front->IsEmpty;
    }

    /**
     * The first elements in order, and the last ones backwards; there are none of these without the others.
     *
     * @param ImmutableStack<T> $front
     * @param ImmutableStack<T> $back
     */
    private function __construct(private readonly ImmutableStack $front, private readonly ImmutableStack $back) {}

    /**
     * The queue without elements.
     *
     * @sharp-property
     * @return ImmutableQueue<T>
     */
    public static function getEmpty(): self
    {
        /** @var ImmutableQueue<T>|null $empty */
        static $empty = null;

        return $empty ??= new self(ImmutableStack::getEmpty(), ImmutableStack::getEmpty()); // @phpstan-ignore return.type
    }

    /**
     * A queue of the elements.
     *
     * @template TItem
     * @param TItem ...$items
     * @return ImmutableQueue<TItem>
     * @sharp-null-params items
     */
    public static function create(mixed ...$items): self
    {
        return self::createRange($items);
    }

    /**
     * A queue of the elements of a collection.
     *
     * @template TItem
     * @param iterable<TItem>|null $items
     * @return ImmutableQueue<TItem>
     */
    public static function createRange(?iterable $items): self
    {
        /** @var ImmutableQueue<TItem> $queue */
        $queue = self::getEmpty();
        foreach ($items ?? throw new ArgumentNullException('items') as $item) {
            $queue = $queue->enqueue($item);
        }

        return $queue;
    }

    /**
     * With an element at the end.
     *
     * @param T $value
     * @return ImmutableQueue<T>
     */
    public function enqueue(mixed $value): self
    {
        return $this->front->IsEmpty ? new self($this->front->push($value), $this->back) : new self($this->front, $this->back->push($value));
    }

    /**
     * Without the first element, which it gives; InvalidOperationException when there is none.
     *
     * @param-out T $value
     * @sharp-overload fn()
     * @sharp-overload fn(out T $value)
     * @return ImmutableQueue<T>
     */
    public function dequeue(mixed &$value = null): self
    {
        $value = $this->peek();
        $front = $this->front->pop();

        return match (true) {
            !$front->IsEmpty => new self($front, $this->back),
            $this->back->IsEmpty => self::getEmpty(),
            default => new self(ImmutableStack::createRange($this->back), $front),
        };
    }

    /**
     * The first element; InvalidOperationException when there is none.
     *
     * @return T
     */
    public function peek(): mixed
    {
        return $this->front->IsEmpty ? throw new InvalidOperationException('This operation does not apply to an empty instance.') : $this->front->peek();
    }

    /**
     * Without elements.
     *
     * @return ImmutableQueue<T>
     */
    public function clear(): self
    {
        return self::getEmpty();
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        yield from $this->front;
        yield from ImmutableStack::createRange($this->back);
    }

    /** The .NET type name, System.Collections.Immutable.ImmutableQueue`1[System.Object]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, null);
    }
}
