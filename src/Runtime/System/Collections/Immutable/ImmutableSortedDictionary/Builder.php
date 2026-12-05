<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable\ImmutableSortedDictionary;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\Collections\Generic\KeyValuePair;
use SharpPhp\Runtime\System\Collections\Generic\SortedDictionary;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableSortedDictionary;

/**
 * ImmutableSortedDictionary<TKey, TValue>.Builder: a sorted dictionary that changes, until it is made immutable.
 *
 * @template TKey
 * @template TValue
 * @sharp-element KeyValuePair<TKey, TValue>
 *
 * @extends SortedDictionary<TKey, TValue>
 *
 * A list or set of the library in PHP; what .NET's builder lacks is not its.
 *
 * @sharp-hidden Comparer, CopyTo
 */
final class Builder extends SortedDictionary
{
    /**
     * An immutable dictionary of the entries it has now.
     *
     * @return ImmutableSortedDictionary<TKey, TValue>
     */
    public function toImmutable(): ImmutableSortedDictionary
    {
        return ImmutableSortedDictionary::createRange($this->Comparer, $this);
    }

    /**
     * Adds an entry; ArgumentException when the key has another value.
     *
     * @param TKey $key
     * @param TValue $value
     */
    public function add(mixed $key, mixed $value): void
    {
        if (!$this->tryGetValue($key, $existing)) {
            parent::add($key, $value);
        } elseif (!Op::equals($existing, $value)) {
            throw new ArgumentException("An element with the same key but a different value already exists. Key: '" . Op::str($key) . "'");
        }
    }

    /**
     * Removes the entries of some keys.
     *
     * @param iterable<TKey> $keys
     */
    public function removeRange(iterable $keys): void
    {
        foreach ($keys as $key) {
            $this->remove($key);
        }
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
        return $this->tryGetValue($key, $value) ? $value : $defaultValue;
    }

    /**
     * Adds entries; ArgumentException when a key has another value.
     *
     * @param iterable<KeyValuePair<TKey, TValue>> $items
     */
    public function addRange(iterable $items): void
    {
        foreach ($items as $pair) {
            $this->add($pair->Key, $pair->Value);
        }
    }
}
