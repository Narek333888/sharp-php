<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Linq;

use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\Dictionary;
use SharpPhp\Runtime\System\Collections\Generic\EnumerableMethods;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;
use SharpPhp\Runtime\System\NotSupportedException;

/**
 * Lookup<TKey, TElement>: the groups of equal keys, in the order the keys first appear.
 *
 * @template TKey
 * @template TElement
 * @sharp-element IGrouping<TKey, TElement>
 *
 * @implements ILookup<TKey, TElement>
 */
final class Lookup implements ILookup, \JsonSerializable
{
    /** @use EnumerableMethods<Grouping<TKey, TElement>> */
    use EnumerableMethods;

    /** @var list<Grouping<TKey, TElement>> */
    private array $groups = [];

    /** @var Dictionary<TKey, int> the number of each key's group; null has no place in a dictionary */
    private Dictionary $index;

    private ?int $ofNull = null;

    public int $Count {
        get => count($this->groups);
    }

    /**
     * @internal what ToLookup and GroupBy make
     * @param iterable<mixed> $source
     * @param \Closure(mixed): TKey $keySelector
     * @param (\Closure(mixed): TElement)|null $elementSelector
     * @param IEqualityComparer<TKey>|null $comparer
     */
    public function __construct(iterable $source, \Closure $keySelector, ?\Closure $elementSelector = null, ?IEqualityComparer $comparer = null, bool $withoutNullKeys = false)
    {
        /** @var Dictionary<TKey, int> $index */
        $index = new Dictionary($comparer);
        $this->index = $index;
        $keys = [];
        $groups = [];
        foreach ($source as $item) {
            $key = $keySelector($item);
            if ($key === null) {
                if ($withoutNullKeys) {
                    continue;
                }
                $i = $this->ofNull ??= count($keys);
            } elseif (!$this->index->tryGetValue($key, $i)) {
                $i = count($keys);
                $this->index[$key] = $i;
            }
            if (!isset($groups[$i])) {
                $keys[$i] = $key;
                $groups[$i] = [];
            }
            $groups[$i][] = $elementSelector === null ? $item : $elementSelector($item);
        }
        foreach ($keys as $i => $key) {
            /** @var list<TElement> $items */
            $items = $groups[$i];
            $this->groups[] = new Grouping($key, $items);
        }
    }

    /**
     * Whether there are elements of that key.
     *
     * @param TKey $key
     */
    public function contains(mixed $key): bool
    {
        return $key === null ? $this->ofNull !== null : $this->index->containsKey($key);
    }

    /**
     * The group of a key; null when it is not there.
     *
     * @internal
     * @param TKey $key
     * @return Grouping<TKey, TElement>|null
     */
    public function group(mixed $key): ?Grouping
    {
        $i = $key === null ? $this->ofNull : $this->index->getValueOrDefault($key);

        return $i === null ? null : $this->groups[$i];
    }

    /**
     * The elements of the key; none for a key that is not there.
     *
     * @param TKey $offset
     * @return iterable<TElement>
     */
    public function offsetGet(mixed $offset): iterable
    {
        return $this->group($offset) ?? new Array_([]);
    }

    /**
     * The results that $resultSelector makes of each key and its elements.
     *
     * @template TResult
     * @param \Closure(TKey, iterable<TElement>): TResult $resultSelector
     * @return iterable<TResult>
     */
    public function applyResultSelector(\Closure $resultSelector): iterable
    {
        return Enumerable::select($this, static fn (Grouping $g): mixed => $resultSelector($g->Key, $g));
    }

    /** @return \Iterator<int, Grouping<TKey, TElement>> */
    public function getIterator(): \Iterator
    {
        return new \ArrayIterator($this->groups);
    }

    /**
     * LINQ's Count() and Count(x => ...), and Countable's count() (PHP method names ignore case,
     * so the two must be one method).
     */
    public function count(?\Closure $predicate = null): int
    {
        return $predicate === null ? count($this->groups) : Enumerable::count($this, $predicate);
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->contains($offset);
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new NotSupportedException();
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new NotSupportedException();
    }

    /** @return list<Grouping<TKey, TElement>> */
    public function jsonSerialize(): array
    {
        return $this->groups;
    }

    /** lookup.ToString(): the type name "System.Linq.Lookup`2", without .NET's type arguments. */
    public function toString(): string
    {
        return 'System.Linq.Lookup`2';
    }
}
