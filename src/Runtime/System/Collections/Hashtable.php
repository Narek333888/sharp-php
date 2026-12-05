<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Collections\Generic\Dictionary;
use SharpPhp\Runtime\System\Collections\Generic\EnumerableMethods;
use SharpPhp\Runtime\System\Collections\Generic\EqualityComparer;
use SharpPhp\Runtime\System\Collections\Generic\Primes;
use SharpPhp\Runtime\System\Collections\ObjectModel\ReadOnlyCollection;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\System\Linq\Enumerable;

/**
 * System.Collections.Hashtable: a dictionary of any objects, which gives null for a missing key.
 *
 * @sharp-element DictionaryEntry
 * @sharp-nongeneric ICollection, IDictionary
 * @sharp-inheritable
 *
 * @implements \ArrayAccess<mixed, mixed>
 * @implements \IteratorAggregate<int, DictionaryEntry>
 */
class Hashtable implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable, \SharpPhp\Runtime\System\ICloneable
{
    /** @use EnumerableMethods<DictionaryEntry> */
    use EnumerableMethods;

    /** @var Dictionary<mixed, mixed> */
    private readonly Dictionary $entries;

    private int $version = 0;

    /** The number of entries. */
    public int $Count {
        get => $this->entries->Count;
    }

    public bool $IsFixedSize {
        get => false;
    }

    public bool $IsReadOnly {
        get => false;
    }

    public bool $IsSynchronized {
        get => false;
    }

    /**
     * The keys.
     *
     * @var ReadOnlyCollection<mixed>
     * @sharp-var ICollection<mixed>
     */
    public iterable $Keys {
        get => new ReadOnlyCollection(array_column($this->ordered(), 0));
    }

    /**
     * The values.
     *
     * @var ReadOnlyCollection<mixed>
     * @sharp-var ICollection<mixed>
     */
    public iterable $Values {
        get => new ReadOnlyCollection(array_column($this->ordered(), 1));
    }

    /**
     * @param iterable<mixed>|IEqualityComparer|int|null $d entries to copy (System.Collections' IDictionary: a Hashtable
     *                                                     or a dictionary of the library), a comparer or an initial capacity
     * @sharp-overload fn()
     * @sharp-overload fn(int $capacity)
     * @sharp-overload fn(IEqualityComparer|null $equalityComparer)
     * @sharp-overload fn(IDictionary $d)
     * @sharp-overload fn(int $capacity, IEqualityComparer|null $equalityComparer)
     * @sharp-overload fn(IDictionary $d, IEqualityComparer|null $equalityComparer)
     * @sharp-not-null d
     */
    public function __construct(iterable|IEqualityComparer|int|null $d = null, ?IEqualityComparer $equalityComparer = null)
    {
        $comparer = $d instanceof IEqualityComparer ? $d : $equalityComparer;
        $this->entries = new Dictionary($comparer !== null ? EqualityComparer::create($comparer->equals(...), $comparer->getHashCode(...)) : null);
        foreach (is_iterable($d) ? $d : [] as $entry) {
            /** @var DictionaryEntry|\SharpPhp\Runtime\System\Collections\Generic\KeyValuePair<mixed, mixed> $entry */
            $this->entries->add($entry->Key, $entry->Value);
        }
    }

    /** The enumerator of the entries, an IDictionaryEnumerator (Key, Value, Entry). */
    public function getEnumerator(): IDictionaryEnumerator
    {
        return DictionaryMethods::getEnumerator($this);
    }

    /** Adds an entry; ArgumentException when the key is there. */
    public function add(mixed $key, mixed $value): void
    {
        if (!$this->entries->tryAdd($key, $value)) {
            throw new ArgumentException("Item has already been added. Key in dictionary: '" . Op::str($key) . "'  Key being added: '" . Op::str($key) . "'");
        }
        $this->version++;
    }

    /** Removes the entry of a key, if it is there. */
    public function remove(mixed $key): void
    {
        if ($this->entries->remove($key)) {
            $this->version++;
        }
    }

    /** Removes every entry. */
    public function clear(): void
    {
        $this->entries->clear();
        $this->version++;
    }

    /** Whether a key is there. */
    public function contains(mixed $key): bool
    {
        return $this->entries->containsKey($key);
    }

    /** Whether a key is there. */
    public function containsKey(mixed $key): bool
    {
        return $this->entries->containsKey($key);
    }

    /** Whether a value is there. */
    public function containsValue(mixed $value): bool
    {
        return $this->entries->containsValue($value);
    }

    /** A new table of the same entries. */
    public function clone(): mixed
    {
        return new self($this);
    }

    /**
     * The entries in the order of .NET's hash table, from its last bucket to its first. (Strings have random hash codes
     * there: they come in the order of their addition.)
     *
     * @return list<array{mixed, mixed}>
     */
    private function ordered(): array
    {
        $entries = $this->entries->entries();
        foreach ($entries as [$key]) {
            if (is_string($key) || (is_object($key) && !$key instanceof \UnitEnum)) {
                return $entries;
            }
        }
        $hashes = array_map(static fn(array $entry): int => Op::hashCode($entry[0]) & 0x7FFFFFFF, $entries);
        $size = 3;
        $table = [];
        /**
         * @param array<int, int> $table
         * @return array<int, int>
         */
        $place = static function (array $table, int $i, int $size) use ($hashes): array {
            $step = 1 + ($hashes[$i] * 101) % ($size - 1);
            for ($bucket = $hashes[$i] % $size; isset($table[$bucket]); $bucket = ($bucket + $step) % $size);
            $table[$bucket] = $i;

            return $table;
        };
        foreach ($entries as $i => $_) {
            if ($i >= (int) (0.72 * $size)) {
                $size = Primes::from($size * 2);
                krsort($table);
                $old = array_reverse($table);
                $table = [];
                foreach ($old as $j) {
                    /** @var int $j */
                    $table = $place($table, $j, $size);
                }
            }
            $table = $place($table, $i, $size);
        }
        krsort($table);

        /** @var array<int, int> $table */

        return array_values(array_map(static fn(int $i): array => $entries[$i], $table));
    }

    /** @return \Iterator<int, DictionaryEntry> */
    public function getIterator(): \Iterator
    {
        $version = $this->version;
        foreach ($this->ordered() as [$key, $value]) {
            yield new DictionaryEntry($key, $value);
            if ($version !== $this->version) {
                throw new InvalidOperationException('Collection was modified; enumeration operation may not execute.');
            }
        }
    }

    /**
     * LINQ's Count() and Count(x => ...), and Countable's count() (PHP method names ignore case,
     * so the two must be one method).
     *
     * @sharp-return int
     * @return int<0, max>
     */
    public function count(?\Closure $predicate = null): int
    {
        return $predicate === null ? max(0, $this->entries->Count) : Enumerable::count($this, $predicate);
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->entries->containsKey($offset);
    }

    /** The value of a key; null when it is not there. */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->entries->getValueOrDefault($offset ?? throw new ArgumentNullException('key'));
    }

    /** Adds the entry, or replaces the value of an existing key. */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->entries[$offset] = $value;
        $this->version++;
    }

    public function offsetUnset(mixed $offset): void
    {
        $this->remove($offset);
    }

    /** json_encode() (and Laravel's JSON responses) write a JSON object: {"key": value, ...}. */
    public function jsonSerialize(): \stdClass
    {
        return $this->entries->jsonSerialize();
    }

    /** The type name System.Collections.Hashtable. */
    public function toString(): string
    {
        return 'System.Collections.Hashtable';
    }
}
