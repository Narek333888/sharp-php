<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\Ordering;
use SharpPhp\Runtime\SortedItems;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Generic.SortedList<TKey, TValue>: a dictionary in the order of its keys, whose entries have indexes
 * too.
 *
 * @template TKey
 * @template TValue
 * @sharp-element KeyValuePair<TKey, TValue>
 *
 * @implements IDictionary<TKey, TValue>
 * @implements IReadOnlyDictionary<TKey, TValue>
 *
 * @sharp-nongeneric ICollection, IDictionary
 */
class SortedList implements IDictionary, IReadOnlyDictionary, \JsonSerializable
{
    /** @use DictionaryMembers<TKey, TValue> */
    use DictionaryMembers;

    /** @var SortedItems<TKey, TValue> */
    private readonly SortedItems $items;

    private int $capacity = 0;

    /** The number of entries. */
    public int $Count {
        get => $this->items->count;
    }

    /** @internal */
    public bool $IsReadOnly {
        get => false;
    }

    /** How many entries the list has room for before it grows; the count never is limited by it. */
    public int $Capacity {
        get => $this->capacity;
        set {
            if ($value < $this->items->count) {
                throw new ArgumentOutOfRangeException('value', $value, 'capacity was less than the current size.');
            }
            $this->capacity = $value;
        }
    }

    /**
     * The keys, in order; they follow the changes of the list.
     *
     * @var SortedListView<TKey>
     * @sharp-var IList<TKey>
     */
    public iterable $Keys {
        get {
            /** @var SortedListView<TKey> */
            return new SortedListView($this, true);
        }
    }

    /**
     * The values, in the order of their keys; they follow the changes of the list.
     *
     * @var SortedListView<TValue>
     * @sharp-var IList<TValue>
     */
    public iterable $Values {
        get {
            /** @var SortedListView<TValue> */
            return new SortedListView($this, false);
        }
    }

    /**
     * The order of the keys.
     *
     * @var IComparer<TKey>
     */
    public IComparer $Comparer {
        get => $this->comparer ?? Comparer::getDefault();
    }

    /** @var IComparer<TKey>|null */
    private readonly ?IComparer $comparer;

    /**
     * @param iterable<mixed, mixed>|IComparer<TKey>|int|null $dictionary entries to copy, a comparer or an initial capacity
     * @param IComparer<TKey>|null $comparer
     * @param array{0: string, 1: string}|null $of key and value type specs
     * @sharp-overload fn()
     * @sharp-overload fn(int $capacity)
     * @sharp-overload fn(IComparer<TKey>|null $comparer)
     * @sharp-overload fn(int $capacity, IComparer<TKey>|null $comparer)
     * @sharp-overload fn(IDictionary<TKey, TValue> $dictionary)
     * @sharp-overload fn(IDictionary<TKey, TValue> $dictionary, IComparer<TKey>|null $comparer)
     */
    public function __construct(iterable|IComparer|int|null $dictionary = null, ?IComparer $comparer = null, private readonly ?array $of = null)
    {
        $this->comparer = $dictionary instanceof IComparer ? $dictionary : $comparer;
        $this->items = new SortedItems(Ordering::by($this->comparer ?? Ordering::of($of[0] ?? null)));
        if (is_int($dictionary)) {
            Bounds::zeroOrMore($dictionary, 'capacity');
            $this->capacity = $dictionary;
        }
        foreach (is_iterable($dictionary) ? $dictionary : [] as $key => $value) {
            if ($value instanceof KeyValuePair) {
                $this->add($value->Key, $value->Value);
            } else {
                $this->add($key, $value);
            }
        }
    }

    /**
     * Adds an entry; ArgumentException when the key is there.
     *
     * @param TKey $key
     * @param TValue $value
     */
    public function add(mixed $key, mixed $value): void
    {
        if (!$this->items->add($key ?? throw new ArgumentNullException('key'), $value)) {
            throw new ArgumentException('An item with the same key has already been added. Key: ' . Op::str($key), 'key');
        }
        $this->grow();
    }

    private function grow(): void
    {
        if ($this->items->count > $this->capacity) {
            $this->capacity = max($this->capacity === 0 ? 4 : $this->capacity * 2, $this->items->count);
        }
    }

    /**
     * Whether a key is there.
     *
     * @param TKey $key
     */
    public function containsKey(mixed $key): bool
    {
        return $this->items->has($key ?? throw new ArgumentNullException('key'));
    }

    /**
     * Whether a value is there.
     *
     * @param TValue $value
     */
    public function containsValue(mixed $value): bool
    {
        return $this->indexOfValue($value) >= 0;
    }

    /**
     * The index of a key, or -1.
     *
     * @param TKey $key
     */
    public function indexOfKey(mixed $key): int
    {
        return max(-1, $this->items->indexOf($key ?? throw new ArgumentNullException('key')));
    }

    /**
     * The index of the first entry with that value, or -1.
     *
     * @param TValue $value
     */
    public function indexOfValue(mixed $value): int
    {
        foreach ($this->items->values() as $i => $existing) {
            if (Op::equals($existing, $value)) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * The key at an index.
     *
     * @return TKey
     */
    public function getKeyAtIndex(int $index): mixed
    {
        $this->requireIndex($index);

        return $this->items->at($index)[0];
    }

    /**
     * The value at an index.
     *
     * @return TValue
     */
    public function getValueAtIndex(int $index): mixed
    {
        $this->requireIndex($index);

        return $this->items->at($index)[1];
    }

    /**
     * Replaces the value at an index.
     *
     * @param TValue $value
     */
    public function setValueAtIndex(int $index, mixed $value): void
    {
        $this->requireIndex($index);
        $this->items->set($this->items->at($index)[0], $value);
    }

    /** Removes the entry at an index. */
    public function removeAt(int $index): void
    {
        $this->requireIndex($index);
        $this->items->removeAt($index);
    }

    private function requireIndex(int $index): void
    {
        if ($index < 0 || $index >= $this->items->count) {
            throw new ArgumentOutOfRangeException('index', $index, 'Index was out of range. Must be non-negative and less than the size of the collection.');
        }
    }

    /**
     * Removes the entry of a key; false when it is not there.
     *
     * @param TKey $key
     */
    public function remove(mixed $key): bool
    {
        return $this->items->remove($key ?? throw new ArgumentNullException('key'));
    }

    /**
     * Gives the value of a key; false when it is not there.
     *
     * @param TKey $key
     * @param-out TValue|null $value
     */
    public function tryGetValue(mixed $key, mixed &$value): bool
    {
        $entry = $this->items->get($key ?? throw new ArgumentNullException('key'));
        $value = $entry[1] ?? null;

        return $entry !== null;
    }

    /** Removes every entry. */
    public function clear(): void
    {
        $this->items->clear();
    }

    /** Lowers the capacity to the count when less than 90% of it is used. */
    public function trimExcess(): void
    {
        if ($this->items->count < (int) ($this->capacity * 0.9)) {
            $this->capacity = $this->items->count;
        }
    }

    /**
     * The keys or the values, for the lists of them.
     *
     * @internal
     * @return list<mixed>
     */
    public function column(bool $keys): array
    {
        return $keys ? $this->items->keys() : $this->items->values();
    }

    /**
     * @internal
     * @return \Generator<TKey, TValue>
     */
    public function entries(): \Generator
    {
        return $this->items->iterate();
    }

    /** @return \Iterator<int, KeyValuePair<TKey, TValue>> */
    public function getIterator(): \Iterator
    {
        foreach ($this->items->iterate() as $key => $value) {
            yield new KeyValuePair($key, $value);
        }
    }

    /**
     * The value of a key; KeyNotFoundException when it is not there.
     *
     * @param TKey $offset
     * @return TValue
     */
    public function offsetGet(mixed $offset): mixed
    {
        $entry = $this->items->get($offset ?? throw new ArgumentNullException('key'));

        return $entry === null ? throw new KeyNotFoundException("The given key '" . Op::str($offset) . "' was not present in the dictionary.") : $entry[1];
    }

    /**
     * Adds the entry, or replaces the value of an existing key.
     *
     * @param TKey $offset
     * @param TValue $value
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->items->set($offset ?? throw new ArgumentNullException('key'), $value);
        $this->grow();
    }

    /** The .NET type name, System.Collections.Generic.SortedList`2[System.String,System.Int32]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, $this->of);
    }
}
