<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections;

use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Collections\Generic\KeyValuePair;
use SharpPhp\Runtime\System\NotSupportedException;

/**
 * The members of System.Collections' non-generic IDictionary for a value of that type: a Hashtable or a dictionary of
 * the library (Dictionary<TKey, TValue>, SortedDictionary, ...), as .NET's explicit implementations of IDictionary
 * behave: the indexer gives null for a missing key, an entry is a DictionaryEntry.
 *
 *   IDictionary d = new Dictionary<string, int>();   d["a"]  =>  DictionaryMethods::get($d, 'a')
 *
 * @internal
 */
final class DictionaryMethods
{
    /**
     * dictionary[key]: the value, null where the key is not there.
     *
     * @param iterable<mixed> $dictionary
     * @sharp-param IDictionary $dictionary
     */
    public static function get(iterable $dictionary, mixed $key): mixed
    {
        $key ?? throw new ArgumentNullException('key');
        if ($dictionary instanceof Hashtable) {
            return $dictionary[$key];
        }
        $value = null;

        return is_object($dictionary) && method_exists($dictionary, 'tryGetValue') && $dictionary->tryGetValue($key, $value) ? $value : null;
    }

    /**
     * dictionary.Add(key, value): ArgumentException where the key is there already.
     *
     * @param iterable<mixed> $dictionary
     * @sharp-param IDictionary $dictionary
     */
    public static function add(iterable $dictionary, mixed $key, mixed $value): void
    {
        $key ?? throw new ArgumentNullException('key');
        $writable = self::writable($dictionary);
        method_exists($writable, 'add') ? $writable->add($key, $value) : throw new NotSupportedException('Collection is read-only.');
    }

    /**
     * dictionary.Remove(key): nothing where the key is not there.
     *
     * @param iterable<mixed> $dictionary
     * @sharp-param IDictionary $dictionary
     */
    public static function remove(iterable $dictionary, mixed $key): void
    {
        $key ?? throw new ArgumentNullException('key');
        $writable = self::writable($dictionary);
        method_exists($writable, 'remove') ? $writable->remove($key) : throw new NotSupportedException('Collection is read-only.');
    }

    /**
     * dictionary.Contains(key): whether the key is there.
     *
     * @param iterable<mixed> $dictionary
     * @sharp-param IDictionary $dictionary
     */
    public static function contains(iterable $dictionary, mixed $key): bool
    {
        $key ?? throw new ArgumentNullException('key');
        if ($dictionary instanceof Hashtable) {
            return $dictionary->contains($key);
        }
        $value = null;

        return is_object($dictionary) && method_exists($dictionary, 'tryGetValue') && $dictionary->tryGetValue($key, $value) === true;
    }

    /**
     * dictionary.Clear()
     *
     * @param iterable<mixed> $dictionary
     * @sharp-param IDictionary $dictionary
     */
    public static function clear(iterable $dictionary): void
    {
        $writable = self::writable($dictionary);
        method_exists($writable, 'clear') ? $writable->clear() : throw new NotSupportedException('Collection is read-only.');
    }

    /**
     * dictionary.CopyTo(array, index): the entries, as DictionaryEntry values.
     *
     * @param iterable<mixed> $dictionary
     * @param \SharpPhp\Runtime\System\Array_<mixed>|null $array
     * @sharp-param IDictionary $dictionary
     */
    public static function copyTo(iterable $dictionary, ?\SharpPhp\Runtime\System\Array_ $array, int $index): void
    {
        ListMethods::copyTo(self::entries($dictionary), $array, $index);
    }

    /**
     * dictionary.Keys: the keys, an ICollection.
     *
     * @param iterable<mixed> $dictionary
     * @return iterable<mixed>
     * @sharp-param IDictionary $dictionary
     * @sharp-return ICollection
     */
    public static function keys(iterable $dictionary): iterable
    {
        return self::member($dictionary, 'Keys');
    }

    /**
     * dictionary.Values: the values, an ICollection.
     *
     * @param iterable<mixed> $dictionary
     * @return iterable<mixed>
     * @sharp-param IDictionary $dictionary
     * @sharp-return ICollection
     */
    public static function values(iterable $dictionary): iterable
    {
        return self::member($dictionary, 'Values');
    }

    /**
     * dictionary.IsReadOnly: true of a read-only, immutable or frozen dictionary.
     *
     * @param iterable<mixed> $dictionary
     * @sharp-param IDictionary $dictionary
     */
    public static function isReadOnly(iterable $dictionary): bool
    {
        return !self::canChange($dictionary);
    }

    /**
     * dictionary.IsFixedSize: as IsReadOnly (a dictionary that can change can grow).
     *
     * @param iterable<mixed> $dictionary
     * @sharp-param IDictionary $dictionary
     */
    public static function isFixedSize(iterable $dictionary): bool
    {
        return !self::canChange($dictionary);
    }

    /**
     * dictionary.IsSynchronized: false, as .NET's dictionaries.
     *
     * @param iterable<mixed> $dictionary
     * @sharp-param IDictionary $dictionary
     */
    public static function isSynchronized(iterable $dictionary): bool
    {
        return false;
    }

    /**
     * dictionary.SyncRoot: the dictionary itself.
     *
     * @param iterable<mixed> $dictionary
     * @sharp-param IDictionary $dictionary
     */
    public static function syncRoot(iterable $dictionary): mixed
    {
        return $dictionary;
    }

    /**
     * dictionary.GetEnumerator(): an IDictionaryEnumerator of the entries.
     *
     * @param iterable<mixed> $dictionary
     * @sharp-param IDictionary $dictionary
     */
    public static function getEnumerator(iterable $dictionary): IDictionaryEnumerator
    {
        return new DictionaryEnumerator(iterator_to_array(self::entries($dictionary), false));
    }

    /**
     * The entries as foreach gives them for an IDictionary: DictionaryEntry values (a Dictionary<TKey, TValue> gives
     * KeyValuePairs to its own foreach).
     *
     * @param iterable<mixed> $dictionary
     * @return \Generator<int, DictionaryEntry>
     */
    public static function entries(iterable $dictionary): \Generator
    {
        foreach ($dictionary as $entry) {
            yield match (true) {
                $entry instanceof DictionaryEntry => $entry,
                $entry instanceof KeyValuePair => new DictionaryEntry($entry->Key, $entry->Value),
                default => new DictionaryEntry($entry),
            };
        }
    }

    /** @param iterable<mixed> $dictionary */
    private static function canChange(iterable $dictionary): bool
    {
        if ($dictionary instanceof Hashtable) {
            return true;
        }
        $class = is_object($dictionary) ? $dictionary::class : '';

        return !str_contains($class, '\\Immutable\\') && !str_contains($class, '\\Frozen\\') && !str_ends_with($class, '\\ReadOnlyDictionary');
    }

    /**
     * The dictionary, which Add, Remove and Clear change: NotSupportedException for a read-only one, as .NET.
     *
     * @param iterable<mixed> $dictionary
     */
    private static function writable(iterable $dictionary): object
    {
        if (!is_object($dictionary) || !self::canChange($dictionary)) {
            throw new NotSupportedException('Collection is read-only.');
        }

        return $dictionary;
    }

    /**
     * @param iterable<mixed> $dictionary
     * @return iterable<mixed>
     */
    private static function member(iterable $dictionary, string $name): iterable
    {
        $value = is_object($dictionary) ? $dictionary->{$name} : null;

        return is_iterable($value) ? $value : [];
    }
}
