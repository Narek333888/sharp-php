<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\TypeCheck;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Generic.OrderedDictionary<TKey, TValue>: a dictionary whose entries stay in their order, and have
 * indexes too.
 *
 * @template TKey
 * @template TValue
 * @sharp-element KeyValuePair<TKey, TValue>
 * @sharp-collection IList, IReadOnlyList
 * @sharp-nongeneric ICollection, IList, IDictionary
 *
 * @implements IDictionary<TKey, TValue>
 * @implements IReadOnlyDictionary<TKey, TValue>
 */
class OrderedDictionary implements IDictionary, IReadOnlyDictionary, \JsonSerializable
{
    /** @use DictionaryMembers<TKey, TValue> */
    use DictionaryMembers;
    use EqualityKeys;

    /** @var array<string, array{TKey, TValue}> */
    private array $entries = [];

    /** @var list<string>|null the keys of $entries, when they were asked for since the last change of them */
    private ?array $hashes = null;

    private int $reserved = 0;

    private int $version = 0;

    /** The number of entries. */
    public int $Count {
        get => count($this->entries);
    }

    /** @internal */
    public bool $IsReadOnly {
        get => false;
    }

    /** How many entries the dictionary has room for before it grows; the count never is limited by it. */
    public int $Capacity {
        get => Primes::capacity(count($this->entries), $this->reserved);
    }

    /**
     * The keys, in order; they follow the changes of the dictionary.
     *
     * @var KeyView<TKey>
     */
    public iterable $Keys {
        get {
            /** @var KeyView<TKey> */
            return new KeyView($this);
        }
    }

    /**
     * The values, in order; they follow the changes of the dictionary.
     *
     * @var ValueView<TValue>
     */
    public iterable $Values {
        get {
            /** @var ValueView<TValue> */
            return new ValueView($this);
        }
    }

    /**
     * What decides which keys are equal.
     *
     * @var IEqualityComparer<TKey>
     */
    public IEqualityComparer $Comparer {
        get => $this->givenComparer ?? EqualityComparer::getDefault();
    }

    /**
     * @param iterable<mixed, mixed>|IEqualityComparer<TKey>|int|null $dictionary entries to copy, a comparer or an initial capacity
     * @param IEqualityComparer<TKey>|null $comparer
     * @param array{0: string, 1: string}|null $of key and value type specs
     * @sharp-overload fn()
     * @sharp-overload fn(int $capacity)
     * @sharp-overload fn(IEqualityComparer<TKey>|null $comparer)
     * @sharp-overload fn(int $capacity, IEqualityComparer<TKey>|null $comparer)
     * @sharp-overload fn(IDictionary<TKey, TValue> $dictionary)
     * @sharp-overload fn(IDictionary<TKey, TValue> $dictionary, IEqualityComparer<TKey>|null $comparer)
     * @sharp-overload fn(iterable<KeyValuePair<TKey, TValue>> $collection)
     * @sharp-overload fn(iterable<KeyValuePair<TKey, TValue>> $collection, IEqualityComparer<TKey>|null $comparer)
     */
    public function __construct(iterable|IEqualityComparer|int|null $dictionary = null, ?IEqualityComparer $comparer = null, private readonly ?array $of = null)
    {
        $this->compareWith($dictionary instanceof IEqualityComparer ? $dictionary : $comparer);
        if (is_int($dictionary)) {
            Bounds::zeroOrMore($dictionary, 'capacity');
            $this->reserved = $dictionary;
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
     * Adds an entry at the end; ArgumentException when the key is there.
     *
     * @param TKey $key
     * @param TValue $value
     */
    public function add(mixed $key, mixed $value): void
    {
        $this->requireNew($hash = $this->hash($key), $key);
        $this->append($hash, $key, $value);
    }

    /**
     * Adds an entry at the end; false when the key is there.
     *
     * @param TKey $key
     * @param TValue $value
     * @param-out int $index
     * @sharp-overload fn(TKey $key, TValue $value)
     * @sharp-overload fn(TKey $key, TValue $value, out int $index)
     */
    public function tryAdd(mixed $key, mixed $value, mixed &$index = null): bool
    {
        $hash = $this->hash($key);
        $added = !isset($this->entries[$hash]);
        if ($added) {
            $this->append($hash, $key, $value);
        }
        $index = $this->indexOf($key);

        return $added;
    }

    /**
     * Inserts an entry before the one at an index; ArgumentException when the key is there.
     *
     * @param TKey $key
     * @param TValue $value
     */
    public function insert(int $index, mixed $key, mixed $value): void
    {
        if ($index < 0 || $index > count($this->entries)) {
            throw new ArgumentOutOfRangeException('index');
        }
        $this->requireNew($hash = $this->hash($key), $key);
        $after = array_splice($this->entries, $index);
        $this->append($hash, $key, $value);
        $this->entries += $after;
    }

    /**
     * Whether a key is there.
     *
     * @param TKey $key
     */
    public function containsKey(mixed $key): bool
    {
        return isset($this->entries[$this->hash($key)]);
    }

    /**
     * Whether a value is there.
     *
     * @param TValue $value
     */
    public function containsValue(mixed $value): bool
    {
        foreach ($this->entries as [, $existing]) {
            if (Op::equals($existing, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The index of a key, or -1.
     *
     * @param TKey $key
     */
    public function indexOf(mixed $key): int
    {
        $index = array_search($this->hash($key), $this->hashes(), true);

        return $index === false ? -1 : $index;
    }

    /**
     * The entry at an index.
     *
     * @return KeyValuePair<TKey, TValue>
     */
    public function getAt(int $index): KeyValuePair
    {
        return new KeyValuePair(...$this->entries[$this->hashAt($index)]);
    }

    /**
     * Replaces the value (or the key and the value) at an index.
     *
     * @sharp-overload fn(int $index, TValue $value)
     * @sharp-overload fn(int $index, TKey $key, TValue $value)
     */
    public function setAt(int $index, mixed $key, mixed $value = null): void
    {
        $hash = $this->hashAt($index);
        if (func_num_args() === 2) {
            /** @var TValue $key */
            $this->entries[$hash][1] = $key;

            return;
        }
        /** @var TKey $key */
        $new = $this->hash($key);
        if ($new === $hash) {
            /** @var TValue $value */
            $this->entries[$hash] = [$key, $value];

            return;
        }
        $this->requireNew($new, $key);
        $this->removeAt($index);
        $this->insert($index, $key, $value);
    }

    /**
     * Removes the entry of a key, and gives its value; false when the key is not there.
     *
     * @param TKey $key
     * @param-out TValue|null $value
     * @sharp-overload fn(TKey $key)
     * @sharp-overload fn(TKey $key, out TValue $value)
     */
    public function remove(mixed $key, mixed &$value = null): bool
    {
        $hash = $this->hash($key);
        $value = $this->entries[$hash][1] ?? null;
        if (!isset($this->entries[$hash])) {
            return false;
        }
        $this->cut($hash);

        return true;
    }

    /** Removes the entry at an index. */
    public function removeAt(int $index): void
    {
        $this->cut($this->hashAt($index));
    }

    /**
     * Gives the value of a key (and its index); false when it is not there.
     *
     * @param TKey $key
     * @param-out TValue|null $value
     * @param-out int $index
     * @sharp-overload fn(TKey $key, out TValue $value)
     * @sharp-overload fn(TKey $key, out TValue $value, out int $index)
     */
    public function tryGetValue(mixed $key, mixed &$value, mixed &$index = null): bool
    {
        $hash = $this->hash($key);
        $value = $this->entries[$hash][1] ?? null;
        $index = func_num_args() > 2 ? $this->indexOf($key) : -1;

        return isset($this->entries[$hash]);
    }

    /** Removes every entry. */
    public function clear(): void
    {
        $this->entries = $this->hashBuckets = [];
        $this->hashes = null;
        $this->version++;
    }

    /** Makes room for at least $capacity entries and returns the new capacity. */
    public function ensureCapacity(int $capacity): int
    {
        Bounds::zeroOrMore($capacity, 'capacity');
        $this->reserved = max($this->reserved, $capacity);

        return $this->Capacity;
    }

    /** Lowers the capacity to what the entries (or $capacity of them) need. */
    public function trimExcess(?int $capacity = null): void
    {
        if ($capacity !== null && $capacity < count($this->entries)) {
            throw new ArgumentOutOfRangeException('capacity');
        }
        $this->reserved = $capacity ?? 0;
    }

    /** @param TKey $key */
    private function requireNew(string $hash, mixed $key): void
    {
        if (isset($this->entries[$hash])) {
            throw new ArgumentException('An item with the same key has already been added. Key: ' . Op::str($key), 'key');
        }
    }

    /**
     * @param TKey $key
     * @param TValue $value
     */
    private function append(string $hash, mixed $key, mixed $value): void
    {
        $checked = $this->of === null ? $value : TypeCheck::check($value, $this->of[1]);
        /** @var TValue $checked */
        $this->entries[$hash] = [$key, $checked];
        $this->keyAdded($hash);
        $this->hashes = null;
        $this->version++;
    }

    private function cut(string $hash): void
    {
        unset($this->entries[$hash]);
        $this->keyRemoved($hash);
        $this->hashes = null;
        $this->version++;
    }

    /** @return list<string> */
    private function hashes(): array
    {
        return $this->hashes ??= array_keys($this->entries);
    }

    private function hashAt(int $index): string
    {
        return $this->hashes()[$index] ?? throw new ArgumentOutOfRangeException('index');
    }

    private function storedAt(string $key): mixed
    {
        return $this->entries[$key][0];
    }

    private function hash(mixed $key): string
    {
        return $key === null ? throw new ArgumentNullException('key') : $this->keyOf($key);
    }

    /** @return \Iterator<int, KeyValuePair<TKey, TValue>> */
    public function getIterator(): \Iterator
    {
        $version = $this->version;
        foreach ($this->hashes() as $hash) {
            yield new KeyValuePair(...$this->entries[$hash]);
            if ($version !== $this->version) {
                throw new InvalidOperationException('Collection was modified after the enumerator was instantiated.');
            }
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
        $entry = $this->entries[$this->hash($offset)] ?? throw new KeyNotFoundException("The given key '" . Op::str($offset) . "' was not present in the dictionary.");

        return $entry[1];
    }

    /**
     * Adds the entry at the end, or replaces the value of an existing key.
     *
     * @param TKey $offset
     * @param TValue $value
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $hash = $this->hash($offset);
        if (isset($this->entries[$hash])) {
            $this->entries[$hash][1] = $value;
        } else {
            $this->append($hash, $offset, $value);
        }
    }

    /** The .NET type name, System.Collections.Generic.OrderedDictionary`2[System.String,System.Int32]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, $this->of);
    }
}
