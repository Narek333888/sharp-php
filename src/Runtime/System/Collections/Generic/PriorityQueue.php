<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\Ordering;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Generic.PriorityQueue<TElement, TPriority>: gives the element of the least priority first; of equal
 * priorities in the same order as .NET, whose heap it is.
 *
 * @template TElement
 * @template TPriority
 */
class PriorityQueue implements \Countable
{
    /** @var list<array{TElement, TPriority}> a heap in which a node has four children */
    private array $nodes = [];

    private int $capacity = 0;

    /** The number of elements. */
    public int $Count {
        get => count($this->nodes);
    }

    /**
     * The elements with their priorities, in the order of the heap (not by priority), as .NET's UnorderedItems.
     *
     * @var iterable<mixed>
     * @sharp-var IReadOnlyCollection<object{Element: TElement, Priority: TPriority}>
     */
    public iterable $UnorderedItems {
        get => new \SharpPhp\Runtime\System\Collections\ObjectModel\ReadOnlyCollection(array_map(static fn(array $node): \SharpPhp\Runtime\System\ValueTuple => new \SharpPhp\Runtime\System\ValueTuple([$node[0], $node[1]]), $this->nodes));
    }

    /** How many elements the queue has room for before it grows; the count never is limited by it. */
    public int $Capacity {
        get => max($this->capacity, count($this->nodes));
    }

    /**
     * The order of the priorities.
     *
     * @var IComparer<TPriority>
     */
    public IComparer $Comparer {
        get => $this->comparer ?? Comparer::getDefault();
    }

    /** @var IComparer<TPriority>|null */
    private readonly ?IComparer $comparer;

    /** @var \Closure(mixed, mixed): int */
    private readonly \Closure $compare;

    /**
     * @param IComparer<TPriority>|int|null $comparer a comparer, or an initial capacity
     * @param IComparer<TPriority>|null $other
     * @param array{0: string, 1: string}|null $of
     * @sharp-overload fn()
     * @sharp-overload fn(int $initialCapacity)
     * @sharp-overload fn(IComparer<TPriority>|null $comparer)
     * @sharp-overload fn(int $initialCapacity, IComparer<TPriority>|null $comparer)
     */
    public function __construct(IComparer|int|null $comparer = null, ?IComparer $other = null, private readonly ?array $of = null)
    {
        if (is_int($comparer)) {
            Bounds::zeroOrMore($comparer, 'initialCapacity');
            $this->capacity = $comparer;
        }
        $this->comparer = is_int($comparer) ? $other : $comparer;
        $this->compare = Ordering::by($this->comparer ?? Ordering::of($of[1] ?? null));
    }

    /**
     * Adds an element with a priority.
     *
     * @param TElement $element
     * @param TPriority $priority
     */
    public function enqueue(mixed $element, mixed $priority): void
    {
        $this->grow(count($this->nodes) + 1);
        $this->moveUp([$element, $priority], count($this->nodes));
    }

    /**
     * Adds elements with a priority.
     *
     * @param iterable<TElement>|null $elements
     * @param TPriority $priority
     */
    public function enqueueRange(?iterable $elements, mixed $priority): void
    {
        $elements ??= throw new ArgumentNullException('elements');
        if ($this->nodes === []) {
            foreach ($elements as $element) {
                $this->nodes[] = [$element, $priority];
            }
            $this->grow(count($this->nodes));

            return;
        }
        foreach ($elements as $element) {
            $this->enqueue($element, $priority);
        }
    }

    /**
     * The element of the least priority; InvalidOperationException when there is none.
     *
     * @return TElement
     */
    public function peek(): mixed
    {
        return ($this->nodes[0] ?? throw new InvalidOperationException('Queue empty.'))[0];
    }

    /**
     * Removes the element of the least priority and returns it; InvalidOperationException when there is none.
     *
     * @return TElement
     */
    public function dequeue(): mixed
    {
        $element = $this->peek();
        $this->removeRoot();

        return $element;
    }

    /**
     * Removes the element of the least priority, then adds one; returns the removed one.
     *
     * @param TElement $element
     * @param TPriority $priority
     * @return TElement
     */
    public function dequeueEnqueue(mixed $element, mixed $priority): mixed
    {
        $root = $this->nodes[0] ?? throw new InvalidOperationException('Queue empty.');
        if (($this->compare)($priority, $root[1]) > 0) {
            $this->moveDown([$element, $priority], 0);
        } else {
            $this->nodes[0] = [$element, $priority];
        }

        return $root[0];
    }

    /**
     * Adds an element, then removes the one of the least priority and returns it.
     *
     * @param TElement $element
     * @param TPriority $priority
     * @return TElement
     */
    public function enqueueDequeue(mixed $element, mixed $priority): mixed
    {
        $root = $this->nodes[0] ?? null;
        if ($root !== null && ($this->compare)($priority, $root[1]) > 0) {
            $this->moveDown([$element, $priority], 0);

            return $root[0];
        }

        return $element;
    }

    /**
     * Gives the element of the least priority, and the priority; false when there is none.
     *
     * @param-out TElement|null $element
     * @param-out TPriority|null $priority
     */
    public function tryPeek(mixed &$element, mixed &$priority): bool
    {
        [$element, $priority] = $this->nodes[0] ?? [null, null];

        return $this->nodes !== [];
    }

    /**
     * Removes the element of the least priority and gives it, and the priority; false when there is none.
     *
     * @param-out TElement|null $element
     * @param-out TPriority|null $priority
     */
    public function tryDequeue(mixed &$element, mixed &$priority): bool
    {
        if (!$this->tryPeek($element, $priority)) {
            return false;
        }
        $this->removeRoot();

        return true;
    }

    /**
     * Removes the first element equal to $element, and gives what was removed; false when there is none.
     *
     * @param TElement $element
     * @param IEqualityComparer<TElement>|null $equalityComparer
     * @param-out TElement|null $removedElement
     * @param-out TPriority|null $priority
     */
    public function remove(mixed $element, mixed &$removedElement, mixed &$priority, ?IEqualityComparer $equalityComparer = null): bool
    {
        foreach ($this->nodes as $index => $node) {
            if ($equalityComparer === null ? Op::equals($element, $node[0]) : $equalityComparer->equals($element, $node[0])) {
                [$removedElement, $priority] = $node;
                $last = array_pop($this->nodes);
                if ($index < count($this->nodes)) {
                    if (($this->compare)($last[1], $priority) < 0) {
                        $this->moveUp($last, $index);
                    } else {
                        $this->moveDown($last, $index);
                    }
                }

                return true;
            }
        }
        $removedElement = $priority = null;

        return false;
    }

    /** Removes every element. */
    public function clear(): void
    {
        $this->nodes = [];
    }

    /** Makes room for at least $capacity elements and returns the new capacity. */
    public function ensureCapacity(int $capacity): int
    {
        Bounds::zeroOrMore($capacity, 'capacity');
        $this->grow($capacity);

        return $this->capacity;
    }

    /** Lowers the capacity to the count when less than 90% of it is used. */
    public function trimExcess(): void
    {
        if (count($this->nodes) < (int) ($this->capacity * 0.9)) {
            $this->capacity = count($this->nodes);
        }
    }

    private function grow(int $needed): void
    {
        if ($needed > $this->capacity) {
            $this->capacity = max($this->capacity * 2, $this->capacity + 4, $needed);
        }
    }

    private function removeRoot(): void
    {
        $last = array_pop($this->nodes);
        if ($this->nodes !== [] && $last !== null) {
            $this->moveDown($last, 0);
        }
    }

    /** @param array{TElement, TPriority} $node */
    private function moveUp(array $node, int $index): void
    {
        while ($index > 0) {
            $parent = ($index - 1) >> 2;
            if (($this->compare)($node[1], $this->nodes[$parent][1]) >= 0) {
                break;
            }
            $this->nodes[$index] = $this->nodes[$parent];
            $index = $parent;
        }
        $this->nodes[$index] = $node;
    }

    /** @param array{TElement, TPriority} $node */
    private function moveDown(array $node, int $index): void
    {
        $count = count($this->nodes);
        while (($child = ($index << 2) + 1) < $count) {
            $least = $child;
            for ($i = $child + 1, $end = min($child + 4, $count); $i < $end; $i++) {
                if (($this->compare)($this->nodes[$i][1], $this->nodes[$least][1]) < 0) {
                    $least = $i;
                }
            }
            if (($this->compare)($node[1], $this->nodes[$least][1]) <= 0) {
                break;
            }
            $this->nodes[$index] = $this->nodes[$least];
            $index = $least;
        }
        $this->nodes[$index] = $node;
    }

    public function count(): int
    {
        return count($this->nodes);
    }

    /** The .NET type name, System.Collections.Generic.PriorityQueue`2[System.String,System.Int32]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, $this->of);
    }
}
