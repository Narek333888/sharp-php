<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\TypeCheck;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Generic.LinkedList<T>: a list whose elements know their neighbours, for adding and removing
 * anywhere without moving others.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection ICollection, IReadOnlyCollection
 *
 * @implements \IteratorAggregate<int, T>
 */
class LinkedList implements \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @use CollectionMembers<T> */
    use CollectionMembers;

    private int $count = 0;

    private int $version = 0;

    /** @var LinkedListNode<T>|null */
    private ?LinkedListNode $head = null;

    /** @var LinkedListNode<T>|null */
    private ?LinkedListNode $tail = null;

    /** The number of elements. */
    public int $Count {
        get => $this->count;
    }

    /**
     * The first node; null in an empty list.
     *
     * @var LinkedListNode<T>|null
     */
    public ?LinkedListNode $First {
        get => $this->head;
    }

    /**
     * The last node; null in an empty list.
     *
     * @var LinkedListNode<T>|null
     */
    public ?LinkedListNode $Last {
        get => $this->tail;
    }

    /**
     * @param iterable<T>|null $collection
     * @sharp-overload ()
     * @sharp-overload (iterable<T> $collection)
     */
    public function __construct(?iterable $collection = [], private readonly ?string $of = null)
    {
        foreach ($collection ?? throw new ArgumentNullException('collection') as $item) {
            $this->addLast($item);
        }
    }

    /**
     * @internal what ICollection<T>.Add calls
     * @param T $item
     */
    public function add(mixed $item): void
    {
        $this->addLast($item);
    }

    /**
     * Adds an element (or a node) before the first one.
     *
     * @param LinkedListNode<T>|T $value
     * @sharp-overload (T $value): LinkedListNode<T>
     * @sharp-overload (LinkedListNode<T> $node): void
     * @return LinkedListNode<T>
     */
    public function addFirst(mixed $value): LinkedListNode
    {
        return $this->insert($this->nodeOf($value), null, $this->head);
    }

    /**
     * Adds an element (or a node) after the last one.
     *
     * @param LinkedListNode<T>|T $value
     * @sharp-overload (T $value): LinkedListNode<T>
     * @sharp-overload (LinkedListNode<T> $node): void
     * @return LinkedListNode<T>
     */
    public function addLast(mixed $value): LinkedListNode
    {
        return $this->insert($this->nodeOf($value), $this->tail, null);
    }

    /**
     * Adds an element (or a node) after a node.
     *
     * @param LinkedListNode<T>|null $node
     * @param LinkedListNode<T>|T $value
     * @sharp-overload (LinkedListNode<T> $node, T $value): LinkedListNode<T>
     * @sharp-overload (LinkedListNode<T> $node, LinkedListNode<T> $newNode): void
     * @return LinkedListNode<T>
     */
    public function addAfter(?LinkedListNode $node, mixed $value): LinkedListNode
    {
        $node = $this->own($node);

        return $this->insert($this->nodeOf($value), $node, $node->next);
    }

    /**
     * Adds an element (or a node) before a node.
     *
     * @param LinkedListNode<T>|null $node
     * @param LinkedListNode<T>|T $value
     * @sharp-overload (LinkedListNode<T> $node, T $value): LinkedListNode<T>
     * @sharp-overload (LinkedListNode<T> $node, LinkedListNode<T> $newNode): void
     * @return LinkedListNode<T>
     */
    public function addBefore(?LinkedListNode $node, mixed $value): LinkedListNode
    {
        $node = $this->own($node);

        return $this->insert($this->nodeOf($value), $node->previous, $node);
    }

    /**
     * Removes the first element equal to $value (false when there is none), or a node.
     *
     * @param LinkedListNode<T>|T $value
     * @sharp-overload (T $value): bool
     * @sharp-overload (LinkedListNode<T> $node): void
     */
    public function remove(mixed $value): bool
    {
        $node = $value instanceof LinkedListNode ? $this->own($value) : $this->find($value);
        if ($node !== null) {
            $this->cut($node);
        }

        return $node !== null;
    }

    /** Removes the first element; InvalidOperationException when there is none. */
    public function removeFirst(): void
    {
        $this->cut($this->head ?? throw new InvalidOperationException('The LinkedList is empty.'));
    }

    /** Removes the last element; InvalidOperationException when there is none. */
    public function removeLast(): void
    {
        $this->cut($this->tail ?? throw new InvalidOperationException('The LinkedList is empty.'));
    }

    /** Removes every element. */
    public function clear(): void
    {
        for ($node = $this->head; $node !== null; $node = $next) {
            $next = $node->next;
            $node->list = $node->next = $node->previous = null;
        }
        $this->head = $this->tail = null;
        $this->count = 0;
        $this->version++;
    }

    /**
     * The first node whose element equals $value; null when there is none.
     *
     * @param T $value
     * @return LinkedListNode<T>|null
     */
    public function find(mixed $value): ?LinkedListNode
    {
        for ($node = $this->head; $node !== null && !Op::equals($node->Value, $value); $node = $node->next);

        return $node;
    }

    /**
     * The last node whose element equals $value; null when there is none.
     *
     * @param T $value
     * @return LinkedListNode<T>|null
     */
    public function findLast(mixed $value): ?LinkedListNode
    {
        for ($node = $this->tail; $node !== null && !Op::equals($node->Value, $value); $node = $node->previous);

        return $node;
    }

    /**
     * Whether an element equals $value.
     *
     * @param T $value
     */
    public function contains(mixed $value): bool
    {
        return $this->find($value) !== null;
    }

    /**
     * Copies the elements into an array, at an index of it.
     *
     * @param Array_<T>|null $array
     * @sharp-overload (T[] $array, int $index)
     */
    public function copyTo(?Array_ $array, int $index): void
    {
        $array ??= throw new ArgumentNullException('array');
        Bounds::zeroOrMore($index, 'index');
        if ($index > count($array->items)) {
            throw new ArgumentOutOfRangeException('index', $index, 'Must be less than or equal to the size of the collection.');
        }
        Bounds::copyTo($this->toArray(), $array, $index, 'index', 'Insufficient space in the target location to copy the information.');
    }

    /**
     * @param LinkedListNode<T>|T $value
     * @return LinkedListNode<T>
     */
    private function nodeOf(mixed $value): LinkedListNode
    {
        if (!$value instanceof LinkedListNode) {
            $checked = $this->of === null ? $value : TypeCheck::check($value, $this->of);

            /** @var LinkedListNode<T> */
            return new LinkedListNode($checked);
        }
        if ($value->list !== null) {
            throw new InvalidOperationException('The LinkedList node already belongs to a LinkedList.');
        }

        return $value;
    }

    /**
     * @param LinkedListNode<T>|null $node
     * @return LinkedListNode<T>
     */
    private function own(?LinkedListNode $node): LinkedListNode
    {
        if ($node === null) {
            throw new ArgumentNullException('node');
        }

        return $node->list === $this ? $node : throw new InvalidOperationException('The LinkedList node does not belong to current LinkedList.');
    }

    /**
     * @param LinkedListNode<T> $node
     * @param LinkedListNode<T>|null $previous
     * @param LinkedListNode<T>|null $next
     * @return LinkedListNode<T>
     */
    private function insert(LinkedListNode $node, ?LinkedListNode $previous, ?LinkedListNode $next): LinkedListNode
    {
        $node->list = $this;
        $node->previous = $previous;
        $node->next = $next;
        if ($previous === null) {
            $this->head = $node;
        } else {
            $previous->next = $node;
        }
        if ($next === null) {
            $this->tail = $node;
        } else {
            $next->previous = $node;
        }
        $this->count++;
        $this->version++;

        return $node;
    }

    /** @param LinkedListNode<T> $node */
    private function cut(LinkedListNode $node): void
    {
        if ($node->previous === null) {
            $this->head = $node->next;
        } else {
            $node->previous->next = $node->next;
        }
        if ($node->next === null) {
            $this->tail = $node->previous;
        } else {
            $node->next->previous = $node->previous;
        }
        $node->list = $node->next = $node->previous = null;
        $this->count--;
        $this->version++;
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        $version = $this->version;
        for ($node = $this->head; $node !== null; $node = $node->next) {
            yield $node->Value;
            if ($version !== $this->version) {
                throw new InvalidOperationException('Collection was modified after the enumerator was instantiated.');
            }
        }
    }

    /** The .NET type name, System.Collections.Generic.LinkedList`1[System.Int32]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, $this->of);
    }
}
