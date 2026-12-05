<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Concurrent;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Collections\Generic\Dictionary;
use SharpPhp\Runtime\System\Collections\Generic\DictionaryMembers;
use SharpPhp\Runtime\System\Collections\Generic\IDictionary;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;
use SharpPhp\Runtime\System\Collections\Generic\IReadOnlyDictionary;
use SharpPhp\Runtime\System\Collections\Generic\KeyValuePair;
use SharpPhp\Runtime\System\Collections\Generic\List_;
use SharpPhp\Runtime\System\Collections\Generic\Primes;
use SharpPhp\Runtime\System\Collections\ObjectModel\ReadOnlyCollection;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Concurrent.ConcurrentDictionary<TKey, TValue>: a dictionary with operations that do several things
 * at once, and that may be changed while a foreach runs over it.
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
class ConcurrentDictionary implements IDictionary, IReadOnlyDictionary, \JsonSerializable
{
    /** @use DictionaryMembers<TKey, TValue> */
    use DictionaryMembers;

    /** What .NET's dictionary has room for at first: the capacity that is asked for by default. */
    private const int DEFAULT_CAPACITY = 31;

    /** @var Dictionary<TKey, TValue> */
    private readonly Dictionary $entries;

    private readonly int $buckets;

    private readonly int $locks;

    /** The number of entries. */
    public int $Count {
        get => $this->entries->Count;
    }

    /** Whether there are no entries. */
    public bool $IsEmpty {
        get => $this->entries->Count === 0;
    }

    /** @internal */
    public bool $IsReadOnly {
        get => false;
    }

    /**
     * The keys it has now.
     *
     * @var ReadOnlyCollection<TKey>
     * @sharp-var ICollection<TKey>
     */
    public iterable $Keys {
        get => new ReadOnlyCollection(new List_(array_column($this->ordered(), 0), $this->of[0] ?? null), $this->of[0] ?? null);
    }

    /**
     * The values it has now.
     *
     * @var ReadOnlyCollection<TValue>
     * @sharp-var ICollection<TValue>
     */
    public iterable $Values {
        get => new ReadOnlyCollection(new List_(array_column($this->ordered(), 1), $this->of[1] ?? null), $this->of[1] ?? null);
    }

    /**
     * What decides which keys are equal.
     *
     * @var IEqualityComparer<TKey>
     */
    public IEqualityComparer $Comparer {
        get => $this->entries->Comparer;
    }

    /**
     * @param iterable<mixed, mixed>|IEqualityComparer<TKey>|int|null $collection entries to copy, a comparer or a concurrency level
     * @param iterable<mixed, mixed>|IEqualityComparer<TKey>|int|null $capacity
     * @param IEqualityComparer<TKey>|null $comparer
     * @param array{0: string, 1: string}|null $of key and value type specs
     * @sharp-overload fn()
     * @sharp-overload fn(int $concurrencyLevel, int $capacity)
     * @sharp-overload fn(iterable<KeyValuePair<TKey, TValue>> $collection)
     * @sharp-overload fn(IEqualityComparer<TKey>|null $comparer)
     * @sharp-overload fn(iterable<KeyValuePair<TKey, TValue>> $collection, IEqualityComparer<TKey>|null $comparer)
     * @sharp-overload fn(int $concurrencyLevel, iterable<KeyValuePair<TKey, TValue>> $collection, IEqualityComparer<TKey>|null $comparer)
     * @sharp-overload fn(int $concurrencyLevel, int $capacity, IEqualityComparer<TKey>|null $comparer)
     */
    public function __construct(iterable|IEqualityComparer|int|null $collection = [], iterable|IEqualityComparer|int|null $capacity = null, ?IEqualityComparer $comparer = null, private readonly ?array $of = null)
    {
        if (is_int($collection) && $collection < 1 && $collection !== -1) {
            throw new ArgumentOutOfRangeException('concurrencyLevel', 'The concurrencyLevel argument must be positive, or -1 to indicate a default level.');
        }
        Bounds::zeroOrMore(is_int($capacity) ? $capacity : 0, 'capacity');
        foreach ([$collection, $capacity] as $argument) {
            $comparer = $argument instanceof IEqualityComparer ? $argument : $comparer;
        }
        $this->locks = is_int($collection) && $collection > 0 ? $collection : 8;
        $this->buckets = Primes::from(max(is_int($capacity) ? $capacity : self::DEFAULT_CAPACITY, is_int($collection) ? $collection : 0));
        /** @var Dictionary<TKey, TValue> $entries */
        $entries = new Dictionary([], $comparer);
        $this->entries = $entries;
        $source = is_iterable($collection) ? $collection : (is_iterable($capacity) ? $capacity : []);
        foreach ($collection === null && $comparer === null ? throw new ArgumentNullException('collection') : $source as $key => $value) {
            if (!($value instanceof KeyValuePair ? $this->tryAdd($value->Key, $value->Value) : $this->tryAdd($key, $value))) {
                throw new ArgumentException('The source argument contains duplicate keys.');
            }
        }
    }

    /**
     * Adds an entry; false when the key is there.
     *
     * @param TKey $key
     * @param TValue $value
     */
    public function tryAdd(mixed $key, mixed $value): bool
    {
        return $this->entries->tryAdd($key, $value);
    }

    /**
     * @internal what IDictionary<TKey, TValue>.Add calls
     * @param TKey $key
     * @param TValue $value
     */
    public function add(mixed $key, mixed $value): void
    {
        if (!$this->tryAdd($key, $value)) {
            throw new ArgumentException('The key already existed in the dictionary.');
        }
    }

    /**
     * Gives the value of a key; false when it is not there.
     *
     * @param TKey $key
     * @param-out TValue|null $value
     */
    public function tryGetValue(mixed $key, mixed &$value): bool
    {
        $found = $this->entries->tryGetValue($key, $found_);
        /** @var TValue|null $found_ */
        $value = $found_;

        return $found;
    }

    /**
     * Removes the entry of a key, and gives its value; or removes an entry if it has that value.
     *
     * @param-out TValue|null $value
     * @sharp-overload fn(TKey $key, out TValue $value)
     * @sharp-overload fn(KeyValuePair<TKey, TValue> $item)
     */
    public function tryRemove(mixed $key, mixed &$value = null): bool
    {
        if ($key instanceof KeyValuePair && func_num_args() === 1) {
            return $this->tryGetValue($key->Key, $value) && Op::equals($value, $key->Value) && $this->entries->remove($key->Key);
        }
        $removed = $this->entries->remove($key, $old);
        /** @var TValue|null $old */
        $value = $old;

        return $removed;
    }

    /**
     * @internal what IDictionary<TKey, TValue>.Remove calls
     * @param TKey $key
     */
    public function remove(mixed $key): bool
    {
        return $this->entries->remove($key);
    }

    /**
     * Replaces the value of a key when it equals $comparisonValue.
     *
     * @param TKey $key
     * @param TValue $newValue
     * @param TValue $comparisonValue
     */
    public function tryUpdate(mixed $key, mixed $newValue, mixed $comparisonValue): bool
    {
        if (!$this->entries->tryGetValue($key, $value) || !Op::equals($value, $comparisonValue)) {
            return false;
        }
        $this->entries[$key] = $newValue;

        return true;
    }

    /**
     * The value of a key, which is added when it is not there: the value given, or what a function makes of the key.
     *
     * @template TArg
     * @param TKey $key
     * @param TArg $factoryArgument
     * @sharp-overload fn(TKey $key, \Closure(TKey): TValue $valueFactory)
     * @sharp-overload fn(TKey $key, TValue $value)
     * @sharp-overload fn(TKey $key, \Closure(TKey, TArg): TValue $valueFactory, TArg $factoryArgument)
     * @return TValue
     */
    public function getOrAdd(mixed $key, mixed $value, mixed $factoryArgument = null): mixed
    {
        if (!$this->entries->tryGetValue($key, $result)) {
            $result = $value instanceof \Closure ? (func_num_args() > 2 ? $value($key, $factoryArgument) : $value($key)) : $value;
            $this->entries[$key] = $result;
        }

        return $result;
    }

    /**
     * Adds an entry, or replaces the value of an existing key by what a function makes of the key and the value.
     *
     * @template TArg
     * @param TKey $key
     * @param \Closure $updateValueFactory
     * @param TArg $factoryArgument
     * @sharp-overload fn(TKey $key, \Closure(TKey): TValue $addValueFactory, \Closure(TKey, TValue): TValue $updateValueFactory)
     * @sharp-overload fn(TKey $key, TValue $addValue, \Closure(TKey, TValue): TValue $updateValueFactory)
     * @sharp-overload fn(TKey $key, \Closure(TKey, TArg): TValue $addValueFactory, \Closure(TKey, TValue, TArg): TValue $updateValueFactory, TArg $factoryArgument)
     * @return TValue
     */
    public function addOrUpdate(mixed $key, mixed $addValue, \Closure $updateValueFactory, mixed $factoryArgument = null): mixed
    {
        $argument = func_num_args() > 3 ? [$factoryArgument] : [];
        /** @var TValue $result */
        $result = match (true) {
            $this->entries->tryGetValue($key, $value) => $updateValueFactory($key, $value, ...$argument),
            $addValue instanceof \Closure => $addValue($key, ...$argument),
            default => $addValue,
        };
        $this->entries[$key] = $result;

        return $result;
    }

    /**
     * Whether a key is there.
     *
     * @param TKey $key
     */
    public function containsKey(mixed $key): bool
    {
        return $this->entries->containsKey($key);
    }

    /** Removes every entry. */
    public function clear(): void
    {
        $this->entries->clear();
    }

    /**
     * A new array of the entries.
     *
     * @return KeyValuePair<TKey, TValue>[]
     */
    public function toArray(): array
    {
        return array_map(static fn(array $entry): KeyValuePair => new KeyValuePair($entry[0], $entry[1]), $this->ordered());
    }

    /**
     * The entries in the order of .NET's hash table: by bucket, in a bucket the newest first. (The table grows as the
     * entries are added; in which steps, depends there on the number of processors.)
     *
     * @return list<array{TKey, TValue}>
     */
    private function ordered(): array
    {
        $entries = $this->entries->entries();
        $hashes = array_map(static fn(array $entry): int => self::hash($entry[0]) & 0xFFFFFFFF, $entries);
        $size = $this->buckets;
        $locks = $this->locks;
        $budget = max(1, intdiv($size, $locks));
        $table = [];
        $perLock = [];
        foreach ($hashes as $i => $hash) {
            $bucket = $hash % $size;
            $table[$bucket] = [$i, ...($table[$bucket] ?? [])];
            $lock = $bucket % $locks;
            $perLock[$lock] = ($perLock[$lock] ?? 0) + 1;
            if ($perLock[$lock] <= $budget) {
                continue;
            }
            if ($i + 1 < intdiv($size, 4)) {
                $budget *= 2;
                continue;
            }
            $size = Primes::from($size * 2);
            $locks = min($locks * 2, 1024);
            ksort($table);
            $grown = [];
            $perLock = [];
            foreach ($table as $chain) {
                foreach ($chain as $j) {
                    $bucket = $hashes[$j] % $size;
                    $grown[$bucket] = [$j, ...($grown[$bucket] ?? [])];
                    $perLock[$bucket % $locks] = ($perLock[$bucket % $locks] ?? 0) + 1;
                }
            }
            $table = $grown;
            $budget = max(1, intdiv($size, $locks));
        }
        ksort($table);

        return array_map(static fn(int $i): array => $entries[$i], array_merge(...array_values($table)));
    }

    /** The hash code by which the key's bucket is found; that of a string is not a random one here. */
    private static function hash(mixed $key): int
    {
        if (!is_string($key)) {
            return Op::hashCode($key);
        }
        $units = array_values(unpack('v*', mb_convert_encoding($key, 'UTF-16LE', 'UTF-8')) ?: []);
        $length = count($units);
        /** @var list<int> $units */
        $units = [...$units, 0, 0, 0, 0];
        $one = $two = (5381 << 16) + 5381;
        $mix = static fn(int $hash, int $at): int => ((((($hash << 5) | ($hash >> 27)) & 0xFFFFFFFF) + $hash) & 0xFFFFFFFF) ^ ($units[$at] | $units[$at + 1] << 16);
        $at = 0;
        for (; $length > 2; $length -= 4, $at += 4) {
            $one = $mix($one, $at);
            $two = $mix($two, $at + 2);
        }
        if ($length > 0) {
            $two = $mix($two, $at);
        }

        return ($one + (($two * 1566083941) & 0xFFFFFFFF)) & 0xFFFFFFFF;
    }

    /** @return \Iterator<int, KeyValuePair<TKey, TValue>> */
    public function getIterator(): \Iterator
    {
        yield from $this->toArray();
    }

    /**
     * The value of a key; KeyNotFoundException when it is not there.
     *
     * @param TKey $offset
     * @return TValue
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->entries[$offset];
    }

    /**
     * Adds the entry, or replaces the value of an existing key.
     *
     * @param TKey $offset
     * @param TValue $value
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->entries[$offset] = $value;
    }

    /** The .NET type name, System.Collections.Concurrent.ConcurrentDictionary`2[System.String,System.Int32]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, $this->of);
    }
}
