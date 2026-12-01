<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable\ImmutableDictionary;

use SharpPhp\Runtime\HashItems;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Collections\Generic\DictionaryMembers;
use SharpPhp\Runtime\System\Collections\Generic\IDictionary;
use SharpPhp\Runtime\System\Collections\Generic\IReadOnlyDictionary;
use SharpPhp\Runtime\System\Collections\Generic\KeyNotFoundException;
use SharpPhp\Runtime\System\Collections\Generic\KeyValuePair;
use SharpPhp\Runtime\System\Collections\Generic\KeyView;
use SharpPhp\Runtime\System\Collections\Generic\ValueView;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableDictionary;
use SharpPhp\Runtime\System\InvalidOperationException;

/**
 * ImmutableDictionary<TKey, TValue>.Builder: a dictionary that changes, until it is made immutable.
 *
 * @template TKey
 * @template TValue
 * @sharp-element KeyValuePair<TKey, TValue>
 *
 * @implements IDictionary<TKey, TValue>
 * @implements IReadOnlyDictionary<TKey, TValue>
 */
final class Builder implements IDictionary, IReadOnlyDictionary, \JsonSerializable
{
    /** @use DictionaryMembers<TKey, TValue> */
    use DictionaryMembers;

    /** The number of entries. */
    public int $Count {
        get => $this->items->count;
    }

    /** @internal */
    public bool $IsReadOnly {
        get => false;
    }

    /**
     * The keys.
     *
     * @var iterable<TKey>
     */
    public iterable $Keys {
        get => new KeyView($this);
    }

    /**
     * The values.
     *
     * @var iterable<TValue>
     */
    public iterable $Values {
        get => new ValueView($this);
    }

    /**
     * @internal
     * @param HashItems<TKey, TValue> $items
     */
    public function __construct(private readonly HashItems $items)
    {
    }

    /**
     * An immutable dictionary of the entries it has now.
     *
     * @return ImmutableDictionary<TKey, TValue>
     */
    public function toImmutable(): ImmutableDictionary
    {
        return new ImmutableDictionary(clone $this->items);
    }

    /**
     * Adds an entry; ArgumentException when the key has another value.
     *
     * @param TKey $key
     * @param TValue $value
     */
    public function add(mixed $key, mixed $value): void
    {
        $this->items->add($key ?? throw new ArgumentNullException('key'), $value);
    }

    /**
     * Adds entries; ArgumentException when a key has another value.
     *
     * @param iterable<KeyValuePair<TKey, TValue>>|null $items
     */
    public function addRange(?iterable $items): void
    {
        foreach ($items ?? throw new ArgumentNullException('items') as $pair) {
            $this->add($pair->Key, $pair->Value);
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
     * Removes the entries of some keys.
     *
     * @param iterable<TKey>|null $keys
     */
    public function removeRange(?iterable $keys): void
    {
        foreach ($keys ?? throw new ArgumentNullException('keys') as $key) {
            $this->remove($key);
        }
    }

    /** Removes every entry. */
    public function clear(): void
    {
        $this->items->clear();
    }

    /**
     * Whether a key is there.
     *
     * @param TKey $key
     */
    public function containsKey(mixed $key): bool
    {
        return $this->items->get($key ?? throw new ArgumentNullException('key')) !== null;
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

    /**
     * The value of a key, or a default value when it is not there.
     *
     * @param TKey $key
     * @param TValue|null $defaultValue
     * @return TValue|null
     */
    public function getValueOrDefault(mixed $key, mixed $defaultValue = null): mixed
    {
        $entry = $this->items->get($key ?? throw new ArgumentNullException('key'));

        return $entry === null ? $defaultValue : $entry[1];
    }

    /**
     * Whether a value is there.
     *
     * @param TValue $value
     */
    public function containsValue(mixed $value): bool
    {
        foreach ($this->items->entries() as [, $existing]) {
            if (Op::equals($existing, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gives the stored key that equals $equalKey; false when there is none.
     *
     * @param TKey $equalKey
     * @param-out TKey $actualKey
     */
    public function tryGetKey(mixed $equalKey, mixed &$actualKey): bool
    {
        $entry = $this->items->get($equalKey ?? throw new ArgumentNullException('equalKey'));
        $actualKey = $entry[0] ?? $equalKey;

        return $entry !== null;
    }

    /** @return \Iterator<int, KeyValuePair<TKey, TValue>> */
    public function getIterator(): \Iterator
    {
        $version = $this->items->version;
        foreach ($this->items->entries() as [$key, $value]) {
            yield new KeyValuePair($key, $value);
            if ($version !== $this->items->version) {
                throw new InvalidOperationException('Collection was modified; enumeration operation may not execute.');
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
        $entry = $this->items->get($offset ?? throw new ArgumentNullException('key')) ?? throw new KeyNotFoundException("The given key '" . Op::str($offset) . "' was not present in the dictionary.");

        return $entry[1];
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
}
