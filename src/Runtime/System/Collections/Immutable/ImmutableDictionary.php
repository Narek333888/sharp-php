<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable;

use SharpPhp\Runtime\HashItems;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\DictionaryMembers;
use SharpPhp\Runtime\System\Collections\Generic\EqualityComparer;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;
use SharpPhp\Runtime\System\Collections\Generic\IReadOnlyDictionary;
use SharpPhp\Runtime\System\Collections\Generic\KeyNotFoundException;
use SharpPhp\Runtime\System\Collections\Generic\KeyValuePair;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableDictionary\Builder;
use SharpPhp\Runtime\System\NotSupportedException;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Immutable.ImmutableDictionary<TKey, TValue>: a dictionary that does not change; what would change it
 * gives another dictionary, which shares most of its entries.
 *
 * @template TKey
 * @template TValue
 * @sharp-element KeyValuePair<TKey, TValue>
 * @sharp-collection ICollection
 * @sharp-nongeneric ICollection, IDictionary
 *
 * @implements IReadOnlyDictionary<TKey, TValue>
 */
final class ImmutableDictionary implements IReadOnlyDictionary, \JsonSerializable
{
    /** @use DictionaryMembers<TKey, TValue> */
    use DictionaryMembers;

    /** @var ImmutableDictionary<mixed, mixed>|null */
    private static ?self $empty = null;

    /** The number of entries. */
    public int $Count {
        get => $this->items->count;
    }

    /** Whether there are no entries. */
    public bool $IsEmpty {
        get => $this->items->count === 0;
    }

    /** @internal */
    public bool $IsReadOnly {
        get => true;
    }

    /**
     * The keys.
     *
     * @var iterable<TKey>
     */
    public iterable $Keys {
        get => new Array_(array_column($this->items->entries(), 0));
    }

    /**
     * The values.
     *
     * @var iterable<TValue>
     */
    public iterable $Values {
        get => new Array_(array_column($this->items->entries(), 1));
    }

    /**
     * What decides which keys are equal.
     *
     * @var IEqualityComparer<TKey>
     */
    public IEqualityComparer $KeyComparer {
        get => $this->items->comparer ?? EqualityComparer::getDefault();
    }

    /**
     * @internal
     * @param HashItems<TKey, TValue> $items
     */
    public function __construct(private readonly HashItems $items) {}

    /**
     * The dictionary without entries.
     *
     * @sharp-property
     * @return ImmutableDictionary<TKey, TValue>
     */
    public static function getEmpty(): self
    {
        /** @var ImmutableDictionary<TKey, TValue> */
        return self::$empty ??= new self(new HashItems());
    }

    /**
     * A dictionary without entries, which compares keys with a comparer.
     *
     * @sharp-template TNewKey
     * @sharp-template TNewValue
     * @param IEqualityComparer<mixed>|null $keyComparer
     * @sharp-param IEqualityComparer<TNewKey>|null $keyComparer
     * @return ImmutableDictionary<mixed, mixed>
     * @sharp-return ImmutableDictionary<TNewKey, TNewValue>
     */
    public static function create(?IEqualityComparer $keyComparer = null): self
    {
        return $keyComparer === null ? self::getEmpty() : new self(new HashItems($keyComparer));
    }

    /**
     * A dictionary of the entries of a collection.
     *
     * @template TNewKey
     * @template TNewValue
     * @param iterable<KeyValuePair<TNewKey, TNewValue>>|IEqualityComparer<TNewKey>|null $items
     * @param iterable<KeyValuePair<TNewKey, TNewValue>>|null $other
     * @sharp-overload fn(iterable<KeyValuePair<TNewKey, TNewValue>> $items)
     * @sharp-overload fn(IEqualityComparer<TNewKey>|null $keyComparer, iterable<KeyValuePair<TNewKey, TNewValue>> $items)
     * @return ImmutableDictionary<TNewKey, TNewValue>
     */
    public static function createRange(iterable|IEqualityComparer|null $items, ?iterable $other = null): self
    {
        /** @var ImmutableDictionary<TNewKey, TNewValue> $empty */
        $empty = self::create($items instanceof IEqualityComparer ? $items : null);

        /** @var iterable<KeyValuePair<TNewKey, TNewValue>>|null $pairs */
        $pairs = $items instanceof IEqualityComparer ? $other : $items;

        return $empty->addRange($pairs);
    }

    /**
     * A dictionary of the elements by key, or of what the second selector makes of them; without selectors, of pairs.
     *
     * @sharp-template TSource
     * @template TNewKey
     * @sharp-template TNewValue
     * @param iterable<mixed>|null $source
     * @param \Closure|IEqualityComparer<mixed>|null $keySelector
     * @param \Closure|IEqualityComparer<mixed>|null $elementSelector
     * @param IEqualityComparer<TNewKey>|null $keyComparer
     * @sharp-extension
     * @sharp-overload fn(iterable<KeyValuePair<TNewKey, TNewValue>> $source): ImmutableDictionary<TNewKey, TNewValue>
     * @sharp-overload fn(iterable<KeyValuePair<TNewKey, TNewValue>> $source, IEqualityComparer<TNewKey>|null $keyComparer): ImmutableDictionary<TNewKey, TNewValue>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TNewKey $keySelector): ImmutableDictionary<TNewKey, TSource>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TNewKey $keySelector, IEqualityComparer<TNewKey>|null $keyComparer): ImmutableDictionary<TNewKey, TSource>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TNewKey $keySelector, \Closure(TSource): TNewValue $elementSelector): ImmutableDictionary<TNewKey, TNewValue>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TNewKey $keySelector, \Closure(TSource): TNewValue $elementSelector, IEqualityComparer<TNewKey>|null $keyComparer): ImmutableDictionary<TNewKey, TNewValue>
     * @phpstan-return ImmutableDictionary<mixed, mixed>
     */
    public static function toImmutableDictionary(?iterable $source, \Closure|IEqualityComparer|null $keySelector = null, \Closure|IEqualityComparer|null $elementSelector = null, ?IEqualityComparer $keyComparer = null): self
    {
        foreach ([$keySelector, $elementSelector] as $argument) {
            $keyComparer = $argument instanceof IEqualityComparer ? $argument : $keyComparer;
        }
        if ($source instanceof self && $keySelector === null) {
            return $source;
        }
        /** @var HashItems<mixed, mixed> $items */
        $items = new HashItems($keyComparer);
        foreach ($source ?? throw new ArgumentNullException('source') as $item) {
            if ($keySelector instanceof \Closure) {
                $items->add(self::key($keySelector($item)), $elementSelector instanceof \Closure ? $elementSelector($item) : $item);
            } elseif ($item instanceof KeyValuePair) {
                $items->add(self::key($item->Key), $item->Value);
            }
        }

        return new self($items);
    }

    /**
     * A builder of a dictionary: a dictionary that changes, until it is made immutable.
     *
     * @sharp-template TNewKey
     * @sharp-template TNewValue
     * @param IEqualityComparer<mixed>|null $keyComparer
     * @sharp-param IEqualityComparer<TNewKey>|null $keyComparer
     * @return Builder<mixed, mixed>
     * @sharp-return Builder<TNewKey, TNewValue>
     */
    public static function createBuilder(?IEqualityComparer $keyComparer = null): Builder
    {
        return new Builder(new HashItems($keyComparer));
    }

    /**
     * A builder with the entries of this dictionary.
     *
     * @return Builder<TKey, TValue>
     */
    public function toBuilder(): Builder
    {
        return new Builder(clone $this->items);
    }

    private static function key(mixed $key): mixed
    {
        return $key ?? throw new ArgumentNullException('key');
    }

    /**
     * With an entry more; ArgumentException when the key has another value.
     *
     * @param TKey $key
     * @param TValue $value
     * @return ImmutableDictionary<TKey, TValue>
     */
    public function add(mixed $key, mixed $value): self
    {
        $items = clone $this->items;

        return $items->add(self::key($key), $value) ? new self($items) : $this;
    }

    /**
     * With the entries of a collection; ArgumentException when a key has another value.
     *
     * @param iterable<KeyValuePair<TKey, TValue>>|null $pairs
     * @return ImmutableDictionary<TKey, TValue>
     */
    public function addRange(?iterable $pairs): self
    {
        $items = clone $this->items;
        foreach ($pairs ?? throw new ArgumentNullException('pairs') as $pair) {
            $items->add(self::key($pair->Key), $pair->Value);
        }

        return $items->count === $this->items->count ? $this : new self($items);
    }

    /**
     * With a value for a key, added or in place of another.
     *
     * @param TKey $key
     * @param TValue $value
     * @return ImmutableDictionary<TKey, TValue>
     */
    public function setItem(mixed $key, mixed $value): self
    {
        $entry = $this->items->get(self::key($key));
        if ($entry !== null && Op::equals($entry[1], $value)) {
            return $this;
        }
        $items = clone $this->items;
        $items->set($key, $value);

        return new self($items);
    }

    /**
     * With values for keys, added or in place of others.
     *
     * @param iterable<KeyValuePair<TKey, TValue>>|null $items
     * @return ImmutableDictionary<TKey, TValue>
     */
    public function setItems(?iterable $items): self
    {
        $result = $this;
        foreach ($items ?? throw new ArgumentNullException('items') as $pair) {
            $result = $result->setItem($pair->Key, $pair->Value);
        }

        return $result;
    }

    /**
     * Without the entry of a key.
     *
     * @param TKey $key
     * @return ImmutableDictionary<TKey, TValue>
     */
    public function remove(mixed $key): self
    {
        $items = clone $this->items;

        return $items->remove(self::key($key)) ? new self($items) : $this;
    }

    /**
     * Without the entries of some keys.
     *
     * @param iterable<TKey>|null $keys
     * @return ImmutableDictionary<TKey, TValue>
     */
    public function removeRange(?iterable $keys): self
    {
        $result = $this;
        foreach ($keys ?? throw new ArgumentNullException('keys') as $key) {
            $result = $result->remove($key);
        }

        return $result;
    }

    /**
     * Without entries.
     *
     * @return ImmutableDictionary<TKey, TValue>
     */
    public function clear(): self
    {
        /** @var ImmutableDictionary<TKey, TValue> */
        return self::create($this->items->comparer);
    }

    /**
     * The same entries, with other comparers.
     *
     * @param IEqualityComparer<TKey>|null $keyComparer
     * @return ImmutableDictionary<TKey, TValue>
     */
    public function withComparers(?IEqualityComparer $keyComparer): self
    {
        return self::createRange($keyComparer, $this);
    }

    /**
     * Whether a key is there.
     *
     * @param TKey $key
     */
    public function containsKey(mixed $key): bool
    {
        return $this->items->get(self::key($key)) !== null;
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
     * Gives the value of a key; false when it is not there.
     *
     * @param TKey $key
     * @param-out TValue|null $value
     */
    public function tryGetValue(mixed $key, mixed &$value): bool
    {
        $entry = $this->items->get(self::key($key));
        $value = $entry[1] ?? null;

        return $entry !== null;
    }

    /**
     * Gives the stored key that equals $equalKey; false when there is none.
     *
     * @param TKey $equalKey
     * @param-out TKey $actualKey
     */
    public function tryGetKey(mixed $equalKey, mixed &$actualKey): bool
    {
        $entry = $this->items->get(self::key($equalKey));
        $actualKey = $entry[0] ?? $equalKey;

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
        $entry = $this->items->get(self::key($key));

        return $entry === null ? $defaultValue : $entry[1];
    }

    /** @return \Iterator<int, KeyValuePair<TKey, TValue>> */
    public function getIterator(): \Iterator
    {
        foreach ($this->items->entries() as [$key, $value]) {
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
        $entry = $this->items->get(self::key($offset)) ?? throw new KeyNotFoundException("The given key '" . Op::str($offset) . "' was not present in the dictionary.");

        return $entry[1];
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new NotSupportedException();
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new NotSupportedException();
    }

    /** The .NET type name, System.Collections.Immutable.ImmutableDictionary`2[System.Object,System.Object]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, null);
    }
}
