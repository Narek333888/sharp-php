<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Collections\ObjectModel\ReadOnlyCollection;
use SharpPhp\Runtime\System\Collections\ObjectModel\ReadOnlyDictionary;

/**
 * Extension methods of the dictionary interfaces and lists.
 */
final class CollectionExtensions
{
    /**
     * The value of a key, or a default value when it is not there.
     *
     * @template TKey
     * @template TValue
     * @param IReadOnlyDictionary<TKey, TValue>|null $dictionary
     * @param TKey $key
     * @param TValue|null $defaultValue
     * @sharp-extension
     * @sharp-overload fn(IReadOnlyDictionary<TKey, TValue> $dictionary, TKey $key)
     * @sharp-overload fn(IReadOnlyDictionary<TKey, TValue> $dictionary, TKey $key, TValue $defaultValue)
     * @sharp-default TValue $defaultValue
     * @return TValue
     */
    public static function getValueOrDefault(?IReadOnlyDictionary $dictionary, mixed $key, mixed $defaultValue = null): mixed
    {
        $dictionary ??= throw new ArgumentNullException('dictionary');

        /** @var TValue */
        return $dictionary->tryGetValue($key, $value) ? $value : $defaultValue;
    }

    /**
     * Adds an entry; false when the key is there.
     *
     * @template TKey
     * @template TValue
     * @param IDictionary<TKey, TValue>|null $dictionary
     * @param TKey $key
     * @param TValue $value
     * @sharp-extension
     */
    public static function tryAdd(?IDictionary $dictionary, mixed $key, mixed $value): bool
    {
        $dictionary ??= throw new ArgumentNullException('dictionary');
        if ($dictionary->containsKey($key)) {
            return false;
        }
        $dictionary->add($key, $value);

        return true;
    }

    /**
     * Removes the entry of a key, and gives its value; false when the key is not there.
     *
     * @template TKey
     * @template TValue
     * @param IDictionary<TKey, TValue>|null $dictionary
     * @param TKey $key
     * @param-out TValue|null $value
     * @sharp-extension
     */
    public static function remove(?IDictionary $dictionary, mixed $key, mixed &$value): bool
    {
        $dictionary ??= throw new ArgumentNullException('dictionary');

        return $dictionary->tryGetValue($key, $value) && $dictionary->remove($key);
    }

    /**
     * A read-only view of a dictionary.
     *
     * @template TKey
     * @template TValue
     * @param IDictionary<TKey, TValue>|null $dictionary
     * @sharp-extension
     * @return ReadOnlyDictionary<TKey, TValue>
     */
    public static function asReadOnly(?IDictionary $dictionary): ReadOnlyDictionary
    {
        return new ReadOnlyDictionary($dictionary ?? throw new ArgumentNullException('dictionary'));
    }

    /**
     * A read-only view of a list.
     *
     * @template T
     * @param iterable<T>|null $list
     * @sharp-name AsReadOnly
     * @sharp-extension
     * @sharp-overload fn(IList<T> $list)
     * @return ReadOnlyCollection<T>
     */
    public static function listAsReadOnly(?iterable $list): ReadOnlyCollection
    {
        return new ReadOnlyCollection($list ?? throw new ArgumentNullException('list'));
    }
}
