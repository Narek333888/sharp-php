<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\Dictionary\KeyCollection;
use SharpPhp\Runtime\System\Collections\Generic\Dictionary\ValueCollection;
use SharpPhp\Runtime\System\Linq\Enumerable;
use SharpPhp\Runtime\TypeCheck;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Generic.Dictionary<TKey, TValue>
 * Keys keep their type (unlike PHP array keys) and may be objects or enums.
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
class Dictionary implements IDictionary, IReadOnlyDictionary, \JsonSerializable
{
    /** @use EnumerableMethods<KeyValuePair<TKey, TValue>> */
    use EnumerableMethods;
    use EqualityKeys;
    use SlotOrder;

    /** @var array<string, TKey> */
    private array $keys = [];

    /** @var array<string, TValue> */
    private array $values = [];

    private readonly ?string $keyType;
    private readonly ?string $valueType;

    /** The capacity the dictionary was made or grown for. */
    private int $reserved = 0;

    public int $Count {
        get => count($this->keys);
    }

    /** @internal */
    public bool $IsReadOnly {
        get => false;
    }

    /**
     * The keys; they follow the changes of the dictionary.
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
     * The values; they follow the changes of the dictionary.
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
     * What decides which keys are equal.
     *
     * @var IEqualityComparer<TKey>
     */
    public IEqualityComparer $Comparer {
        get => $this->givenComparer ?? EqualityComparer::getDefault();
    }

    /** How many entries the dictionary has room for before it grows; the count never is limited by it. */
    public int $Capacity {
        get => Primes::capacity(count($this->keys), $this->reserved);
    }

    /**
     * @param iterable<mixed, mixed>|IEqualityComparer<TKey>|int|null $collection pairs, or key => value; a comparer or an initial capacity
     * @param IEqualityComparer<TKey>|array{0: string, 1: string}|null $comparer
     * @param array{0: string, 1: string}|null $of key and value type specs
     * @sharp-overload fn()
     * @sharp-overload fn(int $capacity)
     * @sharp-overload fn(IEqualityComparer<TKey>|null $comparer)
     * @sharp-overload fn(int $capacity, IEqualityComparer<TKey>|null $comparer)
     * @sharp-overload fn(IDictionary<TKey, TValue> $dictionary)
     * @sharp-overload fn(IDictionary<TKey, TValue> $dictionary, IEqualityComparer<TKey>|null $comparer)
     * @sharp-overload fn(iterable<KeyValuePair<TKey, TValue>> $collection)
     * @sharp-overload fn(iterable<KeyValuePair<TKey, TValue>> $collection, IEqualityComparer<TKey>|null $comparer)
     * @sharp-not-null dictionary collection
     */
    public function __construct(iterable|IEqualityComparer|int|null $collection = [], IEqualityComparer|array|null $comparer = null, ?array $of = null)
    {
        $of = is_array($comparer) ? $comparer : $of; // (PHP code may pass the types second)
        $this->keyType = $of[0] ?? null;
        $this->valueType = $of[1] ?? null;
        if ($collection instanceof IEqualityComparer || $comparer instanceof IEqualityComparer) {
            $this->compareWith($collection instanceof IEqualityComparer ? $collection : $comparer);
        }
        if (is_int($collection)) {
            $this->reserved = $collection < 0 ? throw new ArgumentOutOfRangeException('capacity') : $collection;

            return;
        }
        foreach (is_iterable($collection) ? $collection : [] as $key => $value) {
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
        $hash = $this->hash($key);
        if (array_key_exists($hash, $this->keys)) {
            throw new ArgumentException('An item with the same key has already been added. Key: ' . Op::str($key));
        }
        $this->store($hash, $key, $value);
    }

    /**
     * dict.TryAdd(key, value): adds the entry and returns true; returns false, keeping the stored
     * value, when the key is already there. ArgumentNullException for a null key.
     *
     * @param TKey $key
     * @param TValue $value
     */
    public function tryAdd(mixed $key, mixed $value): bool
    {
        $hash = $this->hash($key);
        if (array_key_exists($hash, $this->keys)) {
            return false;
        }
        $this->store($hash, $key, $value);

        return true;
    }

    /**
     * Whether a key is there.
     *
     * @param TKey $key
     */
    public function containsKey(mixed $key): bool
    {
        return array_key_exists($this->hash($key), $this->keys);
    }

    /**
     * Whether a value is there.
     *
     * @param TValue $value
     */
    public function containsValue(mixed $value): bool
    {
        foreach ($this->values as $existing) {
            if (Op::equals($existing, $value)) {
                return true;
            }
        }

        return false;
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
        if (!array_key_exists($hash, $this->keys)) {
            $value = null;

            return false;
        }
        $value = $this->values[$hash];
        $this->slotRemoved($hash, $this->keys);
        unset($this->keys[$hash], $this->values[$hash]);
        $this->keyRemoved($hash);

        return true;
    }

    /**
     * Gives the value of a key; false when it is not there.
     *
     * @param TKey $key
     * @param-out TValue|null $value
     */
    public function tryGetValue(mixed $key, mixed &$value): bool
    {
        $hash = $this->hash($key);
        if (array_key_exists($hash, $this->keys)) {
            $value = $this->values[$hash];

            return true;
        }
        $value = null;

        return false;
    }

    /**
     * The value of a key, or a default value when it is not there.
     *
     * @param TKey $key
     * @param TValue|null $defaultValue
     * @return TValue|null
     */
    public function getValueOrDefault(mixed $key, mixed $defaultValue = null): mixed
    {
        $hash = $this->hash($key);

        return array_key_exists($hash, $this->keys) ? $this->values[$hash] : $defaultValue;
    }

    /** dict.Clear(): removes every entry; like Remove, allowed while a foreach runs over the dictionary, as in .NET. */
    public function clear(): void
    {
        $this->keys = [];
        $this->values = [];
        $this->hashBuckets = [];
        $this->slotsCleared();
    }

    /**
     * Makes room for at least $capacity entries and returns the new capacity.
     */
    public function ensureCapacity(int $capacity): int
    {
        if ($capacity < 0) {
            throw new ArgumentOutOfRangeException('capacity');
        }
        $this->reserved = max($this->reserved, $capacity);
        $this->version++; // as .NET: a foreach over the dictionary throws

        return $this->Capacity;
    }

    /** Lowers the capacity to what the entries (or $capacity of them) need. */
    public function trimExcess(?int $capacity = null): void
    {
        if ($capacity !== null && $capacity < count($this->keys)) {
            throw new ArgumentOutOfRangeException('capacity');
        }
        $this->reserved = $capacity ?? 0;
        $this->version++;
    }

    /**
     * Copies the entries into an array.
     *
     * @internal what ICollection<KeyValuePair<TKey, TValue>>.CopyTo calls
     * @param Array_<mixed>|null $array
     */
    public function copyTo(?Array_ $array, int $index): void
    {
        if ($array !== null && $index > count($array->items)) {
            Bounds::notNegative(-1, 'index');
        }
        Bounds::copyTo($this->toArray(), $array, $index, 'index');
    }

    /**
     * The entries in the order in which they were added.
     *
     * @internal
     * @return list<array{TKey, TValue}>
     */
    public function entries(): array
    {
        return array_map(fn(string $hash): array => [$this->keys[$hash], $this->values[$hash]], array_keys($this->keys));
    }

    /**
     * Its keys or its values, for the collections of them.
     *
     * @internal
     * @return \Iterator<int, mixed>
     */
    public function iterate(bool $keys): \Iterator
    {
        $version = $this->version;
        $removals = $this->removals;
        foreach ($this->slots === null ? $this->keys : array_fill_keys($this->orderedHashes($this->keys), null) as $hash => $key) {
            if ($version !== $this->version) {
                $this->assertNoAdditions($version, $removals);
                if (!array_key_exists($hash, $this->keys)) {
                    continue;
                }
            }
            yield $keys ? $this->keys[$hash] : $this->values[$hash];
        }
        if ($version !== $this->version) {
            $this->assertNoAdditions($version, $removals);
        }
    }

    /**
     * dict.ToString(): the .NET type name, System.Collections.Generic.Dictionary`2[System.String,System.Int32]
     * (System.Object where a type is not known).
     */
    public function toString(): string
    {
        return 'System.Collections.Generic.Dictionary`2[' . TypeName::ofSpec($this->keyType ?? 'mixed') . ',' . TypeName::ofSpec($this->valueType ?? 'mixed') . ']';
    }

    // ---- PHP interfaces ----------------------------------------------

    /** @return \Iterator<int, KeyValuePair<TKey, TValue>> */
    public function getIterator(): \Iterator
    {
        $version = $this->version;
        $removals = $this->removals;
        // Insertion order is the slot order while no slot is tracked. Entries removed while enumerating
        // (which .NET allows) are skipped; an addition throws at the next step, also after the last entry.
        if ($this->slots === null) {
            foreach ($this->keys as $hash => $key) {
                if ($version !== $this->version) {
                    $this->assertNoAdditions($version, $removals);
                    if (!array_key_exists($hash, $this->keys)) {
                        continue;
                    }
                }
                yield new KeyValuePair($key, $this->values[$hash]);
            }
        } else {
            foreach ($this->orderedHashes($this->keys) as $hash) {
                if ($version !== $this->version) {
                    $this->assertNoAdditions($version, $removals);
                    if (!array_key_exists($hash, $this->keys)) {
                        continue;
                    }
                }
                yield new KeyValuePair($this->keys[$hash], $this->values[$hash]);
            }
        }
        if ($version !== $this->version) {
            $this->assertNoAdditions($version, $removals);
        }
    }

    /**
     * LINQ's Count() and Count(x => ...), and Countable's count() (PHP method names ignore case,
     * so the two must be one method).
     */
    public function count(?\Closure $predicate = null): int
    {
        return $predicate === null ? count($this->keys) : Enumerable::count($this, $predicate);
    }

    /** PHP's isset(dict[key]): whether the key is there, as dict.ContainsKey(key). */
    public function offsetExists(mixed $offset): bool
    {
        return $this->containsKey($offset);
    }

    /**
     * The value of a key; KeyNotFoundException when it is not there.
     *
     * @param TKey $offset
     * @return TValue
     */
    public function offsetGet(mixed $offset): mixed
    {
        $hash = $this->hash($offset);
        if (!array_key_exists($hash, $this->keys)) {
            throw new KeyNotFoundException("The given key '" . Op::str($offset) . "' was not present in the dictionary.");
        }

        return $this->values[$hash];
    }

    /**
     * dict[key] = value: adds the entry, or replaces the value of an existing key (the stored key
     * stays); ArgumentNullException for a null key.
     *
     * @param TKey $offset
     * @param TValue $value
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->store($this->hash($offset), $offset, $value);
    }

    /** PHP's unset(dict[key]): removes the entry, as dict.Remove(key); nothing happens when the key is missing. */
    public function offsetUnset(mixed $offset): void
    {
        $this->remove($offset);
    }

    private function store(string $hash, mixed $key, mixed $value): void
    {
        $new = !array_key_exists($hash, $this->keys);
        if ($new) {
            // A key equal to a stored one keeps the stored one, as in .NET.
            $this->keys[$hash] = $this->keyType === null ? $key : TypeCheck::check($key, $this->keyType);
        }
        $this->values[$hash] = $this->valueType === null ? $value : TypeCheck::check($value, $this->valueType);
        if ($new) {
            // (Inlined: this runs for every new key.)
            $this->version++;
            if ($hash[0] === 'h') {
                $this->keyAdded($hash);
            }
            if ($this->slots !== null) {
                $this->slotAdded($hash);
            }
        }
    }

    private function storedAt(string $key): mixed
    {
        return $this->keys[$key];
    }

    private function hash(mixed $key): string
    {
        // The common keys first, without another call (see EqualityKeys).
        if ($this->comparer === null) {
            if (is_int($key)) {
                return 'i:' . $key;
            }
            if (is_string($key)) {
                return 's:' . $key;
            }
        }

        return $key === null ? throw new ArgumentNullException('key') : $this->keyOf($key);
    }

    /** json_encode() (and Laravel's JSON responses) write a JSON object: {"key": value, ...}. */
    public function jsonSerialize(): \stdClass
    {
        $object = new \stdClass();
        foreach ($this as $pair) {
            $object->{Op::str($pair->Key)} = $pair->Value;
        }

        return $object;
    }
}
