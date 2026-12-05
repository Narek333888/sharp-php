<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Linq\Enumerable;

/**
 * The keys or the values of a dictionary: they follow its changes.
 *
 * @template T
 * @sharp-element T
 * @sharp-collection ICollection, IReadOnlyCollection
 * @sharp-nongeneric ICollection
 *
 * @implements \IteratorAggregate<int, T>
 */
abstract class DictionaryView implements \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @use EnumerableMethods<T> */
    use EnumerableMethods;

    public int $Count {
        get => count($this->dictionary);
    }

    /** @internal */
    public bool $IsReadOnly {
        get => true;
    }

    /**
     * @internal
     * @param IDictionary<mixed, mixed>|IReadOnlyDictionary<mixed, mixed> $dictionary
     */
    public function __construct(protected readonly IDictionary|IReadOnlyDictionary $dictionary) {}

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        foreach ($this->dictionary as $pair) {
            /** @var T $item */
            $item = $this instanceof KeyView ? $pair->Key : $pair->Value;
            yield $item;
        }
    }

    /**
     * Copies the items into an array, at an index of it.
     *
     * @param Array_<T>|null $array
     * @sharp-overload fn(T[] $array, int $index)
     */
    public function copyTo(?Array_ $array, int $index): void
    {
        if ($array !== null && $index > count($array->items)) {
            Bounds::notNegative(-1, 'index');
        }
        Bounds::copyTo($this->toArray(), $array, $index, 'index');
    }

    /**
     * Whether an item is there.
     *
     * @param T $item
     */
    public function contains(mixed $item): bool
    {
        if ($this instanceof KeyView) {
            return $this->dictionary->containsKey($item);
        }
        foreach ($this as $value) {
            if (Op::equals($value, $item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * LINQ's Count() and Count(x => ...), and Countable's count() (PHP method names ignore case,
     * so the two must be one method).
     */
    public function count(?\Closure $predicate = null): int
    {
        return $predicate === null ? count($this->dictionary) : Enumerable::count($this, $predicate);
    }

    /**
     * json_encode() (and Laravel's JSON responses) write the items as a JSON array.
     *
     * @return list<T>
     */
    public function jsonSerialize(): array
    {
        return array_values($this->toArray());
    }

    /** The .NET type name, System.Collections.Generic.Dictionary`2+KeyCollection[System.String,System.Int32]. */
    public function toString(): string
    {
        $name = explode('[', Op::str($this->dictionary), 2);

        return $name[0] . ($this instanceof KeyView ? '+KeyCollection' : '+ValueCollection') . (isset($name[1]) ? '[' . $name[1] : '');
    }
}
