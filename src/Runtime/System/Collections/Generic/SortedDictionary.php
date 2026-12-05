<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\Ordering;
use SharpPhp\Runtime\SortedItems;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\SortedDictionary\KeyCollection;
use SharpPhp\Runtime\System\Collections\Generic\SortedDictionary\ValueCollection;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Generic.SortedDictionary<TKey, TValue>: a dictionary in the order of its keys.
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
class SortedDictionary implements IDictionary, IReadOnlyDictionary, \JsonSerializable
{
    /** @use DictionaryMembers<TKey, TValue> */
    use DictionaryMembers;

    /** @var SortedItems<TKey, TValue> */
    private readonly SortedItems $items;

    /** The number of entries. */
    public int $Count {
        get => $this->items->count;
    }

    /** @internal */
    public bool $IsReadOnly {
        get => false;
    }

    /**
     * The keys, in order; they follow the changes of the dictionary.
     *
     * @var KeyCollection<TKey, TValue>
     */
    public iterable $Keys {
        get {
            /** @var KeyCollection<TKey, TValue> */
            return new KeyCollection($this);
        }
    }

    /**
     * The values, in the order of their keys; they follow the changes of the dictionary.
     *
     * @var ValueCollection<TKey, TValue>
     */
    public iterable $Values {
        get {
            /** @var ValueCollection<TKey, TValue> */
            return new ValueCollection($this);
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
     * @param iterable<mixed, mixed>|IComparer<TKey>|null $dictionary entries to copy, or a comparer
     * @param IComparer<TKey>|null $comparer
     * @param array{0: string, 1: string}|null $of key and value type specs
     * @sharp-overload fn()
     * @sharp-overload fn(IComparer<TKey>|null $comparer)
     * @sharp-overload fn(IDictionary<TKey, TValue> $dictionary)
     * @sharp-overload fn(IDictionary<TKey, TValue> $dictionary, IComparer<TKey>|null $comparer)
     * @sharp-not-null dictionary
     */
    public function __construct(iterable|IComparer|null $dictionary = null, ?IComparer $comparer = null, private readonly ?array $of = null)
    {
        $this->comparer = $dictionary instanceof IComparer ? $dictionary : $comparer;
        $this->items = new SortedItems(Ordering::by($this->comparer ?? Ordering::of($of[0] ?? null)));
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
            throw new ArgumentException('An item with the same key has already been added. Key: ' . Op::str(new KeyValuePair($key, $value)));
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
        foreach ($this->items->values() as $existing) {
            if (Op::equals($existing, $value)) {
                return true;
            }
        }

        return false;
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

    /**
     * Copies the entries into an array, at an index of it.
     *
     * @param Array_<mixed>|null $array
     * @sharp-overload fn(KeyValuePair<TKey, TValue>[] $array, int $index)
     */
    public function copyTo(?Array_ $array, int $index): void
    {
        if ($array !== null) {
            Bounds::zeroOrMore($index, 'index');
        }
        Bounds::copyTo($this->toArray(), $array, $index, 'index');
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
    }

    /** The .NET type name, System.Collections.Generic.SortedDictionary`2[System.String,System.Int32]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, $this->of);
    }
}
