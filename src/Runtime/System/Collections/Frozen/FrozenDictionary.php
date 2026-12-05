<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Frozen;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\Dictionary;
use SharpPhp\Runtime\System\Collections\Generic\DictionaryMembers;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;
use SharpPhp\Runtime\System\Collections\Generic\IReadOnlyDictionary;
use SharpPhp\Runtime\System\Collections\Generic\KeyValuePair;
use SharpPhp\Runtime\System\Collections\Immutable\ImmutableArray;
use SharpPhp\Runtime\System\Linq\Enumerable;
use SharpPhp\Runtime\System\NotSupportedException;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.Frozen.FrozenDictionary<TKey, TValue>: a dictionary that never changes.
 *
 * @template TKey
 * @template TValue
 * @sharp-element KeyValuePair<TKey, TValue>
 * @sharp-collection ICollection
 * @sharp-nongeneric ICollection, IDictionary
 *
 * @implements IReadOnlyDictionary<TKey, TValue>
 */
final class FrozenDictionary implements IReadOnlyDictionary, \JsonSerializable
{
    /** @use DictionaryMembers<TKey, TValue> */
    use DictionaryMembers;

    /** The number of entries. */
    public int $Count {
        get => $this->entries->Count;
    }

    /** @internal */
    public bool $IsReadOnly {
        get => true;
    }

    /**
     * The keys.
     *
     * @var ImmutableArray<TKey>
     */
    public iterable $Keys {
        get => new ImmutableArray(array_column($this->entries->entries(), 0));
    }

    /**
     * The values.
     *
     * @var ImmutableArray<TValue>
     */
    public iterable $Values {
        get => new ImmutableArray(array_column($this->entries->entries(), 1));
    }

    /**
     * What decides which keys are equal.
     *
     * @var IEqualityComparer<TKey>
     */
    public IEqualityComparer $Comparer {
        get => $this->entries->Comparer;
    }

    /** @param Dictionary<TKey, TValue> $entries */
    private function __construct(private readonly Dictionary $entries) {}

    /**
     * The dictionary without entries.
     *
     * @sharp-property
     * @return FrozenDictionary<TKey, TValue>
     */
    public static function getEmpty(): self
    {
        /** @var Dictionary<TKey, TValue> $none */
        $none = new Dictionary();

        return new self($none);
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
     * @param IEqualityComparer<TNewKey>|null $comparer
     * @sharp-extension
     * @sharp-overload fn(iterable<KeyValuePair<TNewKey, TNewValue>> $source): FrozenDictionary<TNewKey, TNewValue>
     * @sharp-overload fn(iterable<KeyValuePair<TNewKey, TNewValue>> $source, IEqualityComparer<TNewKey>|null $comparer): FrozenDictionary<TNewKey, TNewValue>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TNewKey $keySelector): FrozenDictionary<TNewKey, TSource>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TNewKey $keySelector, IEqualityComparer<TNewKey>|null $comparer): FrozenDictionary<TNewKey, TSource>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TNewKey $keySelector, \Closure(TSource): TNewValue $elementSelector): FrozenDictionary<TNewKey, TNewValue>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TNewKey $keySelector, \Closure(TSource): TNewValue $elementSelector, IEqualityComparer<TNewKey>|null $comparer): FrozenDictionary<TNewKey, TNewValue>
     * @phpstan-return FrozenDictionary<mixed, mixed>
     */
    public static function toFrozenDictionary(?iterable $source, \Closure|IEqualityComparer|null $keySelector = null, \Closure|IEqualityComparer|null $elementSelector = null, ?IEqualityComparer $comparer = null): self
    {
        if ($source instanceof self && $keySelector === null) {
            return $source;
        }
        if ($keySelector instanceof \Closure) {
            return new self(Enumerable::toDictionary($source, $keySelector, $elementSelector, $comparer));
        }
        // Of pairs: the last one of a key counts.
        /** @var Dictionary<mixed, mixed> $entries */
        $entries = new Dictionary($keySelector);
        foreach ($source ?? throw new ArgumentNullException('source') as $pair) {
            if ($pair instanceof KeyValuePair) {
                $entries[$pair->Key] = $pair->Value;
            }
        }

        return new self($entries);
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

    /**
     * Gives the value of a key; false when it is not there.
     *
     * @param TKey $key
     * @param-out TValue|null $value
     */
    public function tryGetValue(mixed $key, mixed &$value): bool
    {
        return $this->entries->tryGetValue($key, $value);
    }

    /**
     * Copies the entries into an array, at an index of it.
     *
     * @param Array_<mixed>|null $destination
     * @sharp-overload fn(KeyValuePair<TKey, TValue>[] $destination, int $destinationIndex)
     */
    public function copyTo(?Array_ $destination, int $destinationIndex): void
    {
        Bounds::copyTo($this->toArray(), $destination, $destinationIndex, 'destinationIndex');
    }

    /** @return \Iterator<int, KeyValuePair<TKey, TValue>> */
    public function getIterator(): \Iterator
    {
        yield from $this->entries;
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

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new NotSupportedException();
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new NotSupportedException();
    }

    /** The .NET type name, System.Collections.Frozen.FrozenDictionary`2[System.Object,System.Object]. */
    public function toString(): string
    {
        return TypeName::generic(self::class, null);
    }
}
