<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Immutable;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\Ordering;
use SharpPhp\Runtime\SortedItems;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\Comparer;
use SharpPhp\Runtime\System\Collections\Generic\DictionaryMembers;
use SharpPhp\Runtime\System\Collections\Generic\IComparer;
use SharpPhp\Runtime\System\Collections\Generic\IReadOnlyDictionary;
use SharpPhp\Runtime\System\Collections\Generic\KeyNotFoundException;
use SharpPhp\Runtime\System\Collections\Generic\KeyValuePair;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableSortedDictionary\Builder;
use SharpPhp\Runtime\System\NotSupportedException;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Immutable.ImmutableSortedDictionary<TKey, TValue>: a dictionary in the order of its keys that does
 * not change; what would change it gives another dictionary, which shares most of its entries.
 *
 * @template TKey
 * @template TValue
 * @sharp-element KeyValuePair<TKey, TValue>
 * @sharp-collection ICollection
 * @sharp-nongeneric ICollection, IDictionary
 *
 * @implements IReadOnlyDictionary<TKey, TValue>
 */
final class ImmutableSortedDictionary implements IReadOnlyDictionary, \JsonSerializable
{
    /** @use DictionaryMembers<TKey, TValue> */
    use DictionaryMembers;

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
     * The keys, in order.
     *
     * @var iterable<TKey>
     */
    public iterable $Keys {
        get => new Array_($this->items->keys());
    }

    /**
     * The values, in the order of their keys.
     *
     * @var iterable<TValue>
     */
    public iterable $Values {
        get => new Array_($this->items->values());
    }

    /**
     * The order of the keys.
     *
     * @var IComparer<TKey>
     */
    public IComparer $KeyComparer {
        get => $this->comparer ?? Comparer::getDefault();
    }

    /**
     * @internal
     * @param SortedItems<TKey, TValue> $items
     * @param IComparer<TKey>|null $comparer
     */
    public function __construct(private readonly SortedItems $items, private readonly ?IComparer $comparer) {}

    /**
     * The dictionary without entries.
     *
     * @sharp-property
     * @return ImmutableSortedDictionary<TKey, TValue>
     */
    public static function getEmpty(): self
    {
        /** @var ImmutableSortedDictionary<TKey, TValue>|null $empty */
        static $empty = null;

        return $empty ??= self::create(); // @phpstan-ignore return.type
    }

    /**
     * A dictionary without entries, in the order of a comparer.
     *
     * @sharp-template TNewKey
     * @sharp-template TNewValue
     * @param IComparer<mixed>|null $keyComparer
     * @sharp-param IComparer<TNewKey>|null $keyComparer
     * @return ImmutableSortedDictionary<mixed, mixed>
     * @sharp-return ImmutableSortedDictionary<TNewKey, TNewValue>
     */
    public static function create(?IComparer $keyComparer = null): self
    {
        return new self(new SortedItems(Ordering::by($keyComparer)), $keyComparer);
    }

    /**
     * A dictionary of the entries of a collection.
     *
     * @template TNewKey
     * @template TNewValue
     * @param iterable<KeyValuePair<TNewKey, TNewValue>>|IComparer<TNewKey>|null $items
     * @param iterable<KeyValuePair<TNewKey, TNewValue>>|null $other
     * @sharp-overload fn(iterable<KeyValuePair<TNewKey, TNewValue>> $items)
     * @sharp-overload fn(IComparer<TNewKey>|null $keyComparer, iterable<KeyValuePair<TNewKey, TNewValue>> $items)
     * @return ImmutableSortedDictionary<TNewKey, TNewValue>
     */
    public static function createRange(iterable|IComparer|null $items, ?iterable $other = null): self
    {
        /** @var ImmutableSortedDictionary<TNewKey, TNewValue> $empty */
        $empty = self::create($items instanceof IComparer ? $items : null);

        /** @var iterable<KeyValuePair<TNewKey, TNewValue>>|null $pairs */
        $pairs = $items instanceof IComparer ? $other : $items;

        return $empty->addRange($pairs);
    }

    /**
     * A dictionary of the elements by key, or of what the second selector makes of them; without selectors, of pairs.
     *
     * @sharp-template TSource
     * @template TNewKey
     * @sharp-template TNewValue
     * @param iterable<mixed>|null $source
     * @param \Closure|IComparer<mixed>|null $keySelector
     * @param IComparer<TNewKey>|null $keyComparer
     * @sharp-extension
     * @sharp-overload fn(iterable<KeyValuePair<TNewKey, TNewValue>> $source): ImmutableSortedDictionary<TNewKey, TNewValue>
     * @sharp-overload fn(iterable<KeyValuePair<TNewKey, TNewValue>> $source, IComparer<TNewKey>|null $keyComparer): ImmutableSortedDictionary<TNewKey, TNewValue>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TNewKey $keySelector, \Closure(TSource): TNewValue $elementSelector): ImmutableSortedDictionary<TNewKey, TNewValue>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TNewKey $keySelector, \Closure(TSource): TNewValue $elementSelector, IComparer<TNewKey>|null $keyComparer): ImmutableSortedDictionary<TNewKey, TNewValue>
     * @phpstan-return ImmutableSortedDictionary<mixed, mixed>
     */
    public static function toImmutableSortedDictionary(?iterable $source, \Closure|IComparer|null $keySelector = null, ?\Closure $elementSelector = null, ?IComparer $keyComparer = null): self
    {
        $comparer = $keySelector instanceof IComparer ? $keySelector : $keyComparer;
        $result = [];
        foreach ($source ?? throw new ArgumentNullException('source') as $item) {
            if ($keySelector instanceof \Closure && $elementSelector !== null) {
                $result[] = new KeyValuePair($keySelector($item), $elementSelector($item));
            } elseif ($item instanceof KeyValuePair) {
                $result[] = $item;
            }
        }

        return self::create($comparer)->addRange($result);
    }

    /**
     * A builder of a dictionary: a dictionary that changes, until it is made immutable.
     *
     * @sharp-template TNewKey
     * @sharp-template TNewValue
     * @param IComparer<mixed>|null $keyComparer
     * @sharp-param IComparer<TNewKey>|null $keyComparer
     * @return Builder<mixed, mixed>
     * @sharp-return Builder<TNewKey, TNewValue>
     */
    public static function createBuilder(?IComparer $keyComparer = null): Builder
    {
        return new Builder([], $keyComparer);
    }

    /**
     * A builder with the entries of this dictionary.
     *
     * @return Builder<TKey, TValue>
     */
    public function toBuilder(): Builder
    {
        /** @var Builder<TKey, TValue> */
        return new Builder($this, $this->comparer);
    }

    /**
     * With an entry more; ArgumentException when the key has another value.
     *
     * @param TKey $key
     * @param TValue $value
     * @return ImmutableSortedDictionary<TKey, TValue>
     */
    public function add(mixed $key, mixed $value): self
    {
        return $this->addRange([new KeyValuePair($key, $value)]);
    }

    /**
     * With the entries of a collection; ArgumentException when a key has another value.
     *
     * @param iterable<KeyValuePair<TKey, TValue>>|null $items
     * @return ImmutableSortedDictionary<TKey, TValue>
     */
    public function addRange(?iterable $items): self
    {
        $result = clone $this->items;
        foreach ($items ?? throw new ArgumentNullException('items') as $pair) {
            self::put($result, $pair->Key, $pair->Value);
        }

        return $result->count === $this->items->count ? $this : new self($result, $this->comparer);
    }

    /**
     * Adds an entry; ArgumentException when the key has another value.
     *
     * @internal
     * @template TNewKey
     * @template TNewValue
     * @param SortedItems<TNewKey, TNewValue> $items
     * @param TNewKey $key
     * @param TNewValue $value
     */
    public static function put(SortedItems $items, mixed $key, mixed $value): void
    {
        if (!$items->add($key ?? throw new ArgumentNullException('key'), $value) && !Op::equals($items->get($key)[1] ?? null, $value)) {
            throw new ArgumentException("An element with the same key but a different value already exists. Key: '" . Op::str($key) . "'");
        }
    }

    /**
     * With a value for a key, added or in place of another.
     *
     * @param TKey $key
     * @param TValue $value
     * @return ImmutableSortedDictionary<TKey, TValue>
     */
    public function setItem(mixed $key, mixed $value): self
    {
        $entry = $this->items->get($key ?? throw new ArgumentNullException('key'));
        if ($entry !== null && Op::equals($entry[1], $value)) {
            return $this;
        }
        $items = clone $this->items;
        $items->set($key, $value);

        return new self($items, $this->comparer);
    }

    /**
     * With values for keys, added or in place of others.
     *
     * @param iterable<KeyValuePair<TKey, TValue>>|null $items
     * @return ImmutableSortedDictionary<TKey, TValue>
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
     * @param TKey $value
     * @return ImmutableSortedDictionary<TKey, TValue>
     */
    public function remove(mixed $value): self
    {
        $items = clone $this->items;

        return $items->remove($value ?? throw new ArgumentNullException('value')) ? new self($items, $this->comparer) : $this;
    }

    /**
     * Without the entries of some keys.
     *
     * @param iterable<TKey>|null $keys
     * @return ImmutableSortedDictionary<TKey, TValue>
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
     * @return ImmutableSortedDictionary<TKey, TValue>
     */
    public function clear(): self
    {
        /** @var ImmutableSortedDictionary<TKey, TValue> */
        return self::create($this->comparer);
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

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new NotSupportedException();
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new NotSupportedException();
    }

    /** The .NET type name, System.Collections.Immutable.ImmutableSortedDictionary`2[System.Object,System.Object]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, null);
    }
}
