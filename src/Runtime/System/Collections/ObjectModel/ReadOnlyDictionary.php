<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\ObjectModel;

use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Collections\Generic\Dictionary;
use SharpPhp\Runtime\System\Collections\Generic\DictionaryMembers;
use SharpPhp\Runtime\System\Collections\Generic\IDictionary;
use SharpPhp\Runtime\System\Collections\Generic\IReadOnlyDictionary;
use SharpPhp\Runtime\System\Collections\Generic\KeyValuePair;
use SharpPhp\Runtime\System\Collections\Generic\KeyView;
use SharpPhp\Runtime\System\Collections\Generic\ValueView;
use SharpPhp\Runtime\System\NotSupportedException;
use SharpPhp\Runtime\TypeName;

/**
 * System.Collections.ObjectModel.ReadOnlyDictionary<TKey, TValue>: a read-only view of a dictionary.
 *
 * @template TKey
 * @template TValue
 * @sharp-element KeyValuePair<TKey, TValue>
 * @sharp-inheritable
 *
 * @implements IDictionary<TKey, TValue>
 * @implements IReadOnlyDictionary<TKey, TValue>
 *
 * @sharp-nongeneric ICollection, IDictionary
 */
class ReadOnlyDictionary implements IDictionary, IReadOnlyDictionary, \JsonSerializable
{
    /** @use DictionaryMembers<TKey, TValue> */
    use DictionaryMembers;

    /** The number of entries. */
    public int $Count {
        get => $this->dictionary->Count;
    }

    /** @internal */
    public bool $IsReadOnly {
        get => true;
    }

    /**
     * The keys.
     *
     * @var KeyView<TKey>
     */
    public iterable $Keys {
        get {
            /** @var KeyView<TKey> */
            return new KeyView($this);
        }
    }

    /**
     * The values.
     *
     * @var ValueView<TValue>
     */
    public iterable $Values {
        get {
            /** @var ValueView<TValue> */
            return new ValueView($this);
        }
    }

    /**
     * The dictionary it shows.
     *
     * @var IDictionary<TKey, TValue>
     */
    protected IDictionary $Dictionary {
        get => $this->dictionary;
    }

    /** @var IDictionary<TKey, TValue> */
    private readonly IDictionary $dictionary;

    /**
     * @param IDictionary<TKey, TValue>|null $dictionary
     * @param array{0: string, 1: string}|null $of
     */
    public function __construct(?IDictionary $dictionary, private readonly ?array $of = null)
    {
        $this->dictionary = $dictionary ?? throw new ArgumentNullException('dictionary');
    }

    /**
     * A dictionary without entries.
     *
     * @sharp-property
     * @return ReadOnlyDictionary<TKey, TValue>
     */
    public static function getEmpty(): self
    {
        /** @var Dictionary<TKey, TValue> $none */
        $none = new Dictionary();

        return new self($none);
    }

    /**
     * Whether a key is there.
     *
     * @param TKey $key
     */
    public function containsKey(mixed $key): bool
    {
        return $this->dictionary->containsKey($key);
    }

    /**
     * Gives the value of a key; false when it is not there.
     *
     * @param TKey $key
     * @param-out TValue|null $value
     */
    public function tryGetValue(mixed $key, mixed &$value): bool
    {
        return $this->dictionary->tryGetValue($key, $value);
    }

    /** @return \Iterator<int, KeyValuePair<TKey, TValue>> */
    public function getIterator(): \Iterator
    {
        yield from $this->dictionary;
    }

    /**
     * The value of a key; KeyNotFoundException when it is not there.
     *
     * @param TKey $offset
     * @return TValue
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->dictionary[$offset];
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new NotSupportedException('Collection is read-only.');
    }

    /** @internal what IDictionary<TKey, TValue> asks for */
    public function add(mixed $key, mixed $value): never
    {
        throw new NotSupportedException('Collection is read-only.');
    }

    /** @internal what IDictionary<TKey, TValue> asks for */
    public function remove(mixed $key): never
    {
        throw new NotSupportedException('Collection is read-only.');
    }

    /** @internal what IDictionary<TKey, TValue> asks for */
    public function clear(): never
    {
        throw new NotSupportedException('Collection is read-only.');
    }

    /** The .NET type name, System.Collections.ObjectModel.ReadOnlyDictionary`2[System.String,System.Int32]. */
    public function toString(): string
    {
        return TypeName::generic(static::class, $this->of);
    }
}
