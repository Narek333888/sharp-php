<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\System\Linq\Enumerable;
use SharpPhp\Runtime\System\Linq\IOrderedEnumerable;

/**
 * LINQ methods available on every runtime collection (list.Where(...), set.Any(), ...).
 * T is the element type of the using class, which declares "@use EnumerableMethods<T>".
 *
 * @template T
 */
trait EnumerableMethods
{
    /**
     * What the LINQ methods read: the collection itself, or (List) its array, which is faster to
     * walk than an iterator and needs no copy (PHP copies arrays only when one is changed). The
     * deferred operators (Where, Select, ...) get the collection and read this when they are
     * enumerated, so that a query sees the elements the collection has then, as in LINQ.
     *
     * @internal
     * @return iterable<T>
     */
    public function sequence(): iterable
    {
        return $this;
    }

    /** @return iterable<T> */
    public function where(\Closure $predicate): iterable
    {
        return Enumerable::where($this, $predicate);
    }

    /** @return T|null */
    public function minBy(\Closure $keySelector): mixed
    {
        return Enumerable::minBy($this->sequence(), $keySelector);
    }

    /** @return T|null */
    public function maxBy(\Closure $keySelector): mixed
    {
        return Enumerable::maxBy($this->sequence(), $keySelector);
    }

    /** @return iterable<T> */
    public function distinctBy(\Closure $keySelector): iterable
    {
        return Enumerable::distinctBy($this, $keySelector);
    }

    /** @return iterable<T[]> */
    public function chunk(int $size): iterable
    {
        return Enumerable::chunk($this, $size);
    }

    /** @return iterable<mixed> */
    public function select(\Closure $selector): iterable
    {
        return Enumerable::select($this, $selector);
    }

    /** @return iterable<mixed> */
    public function selectMany(\Closure $selector): iterable
    {
        return Enumerable::selectMany($this, $selector);
    }

    /** source.Any() or source.Any(x => ...): whether there is an element (one that matches); stops at the first. */
    public function any(?\Closure $predicate = null): bool
    {
        return Enumerable::any($this->sequence(), $predicate);
    }

    /** source.All(x => ...): whether every element matches; stops at the first that does not; true for no elements. */
    public function all(\Closure $predicate): bool
    {
        return Enumerable::all($this->sequence(), $predicate);
    }

    // No Count() here: PHP method names ignore case, so it would clash with Countable's count();
    // each collection declares Count(?Closure $predicate = null), which is both.

    /** @return T */
    public function first(?\Closure $predicate = null): mixed
    {
        return Enumerable::first($this->sequence(), $predicate);
    }

    /** @return T|null */
    public function firstOrDefault(?\Closure $predicate = null, mixed $defaultValue = null): mixed
    {
        return Enumerable::firstOrDefault($this->sequence(), $predicate, $defaultValue);
    }

    /** @return T */
    public function last(?\Closure $predicate = null): mixed
    {
        return Enumerable::last($this->sequence(), $predicate);
    }

    /** @return T|null */
    public function lastOrDefault(?\Closure $predicate = null): mixed
    {
        return Enumerable::lastOrDefault($this->sequence(), $predicate);
    }

    /** @return T */
    public function single(?\Closure $predicate = null): mixed
    {
        return Enumerable::single($this->sequence(), $predicate);
    }

    /** @return T */
    public function elementAt(int $index): mixed
    {
        return Enumerable::elementAt($this->sequence(), $index);
    }

    /**
     * Sum() and Sum(x => ...): 0 for no elements; nulls are skipped. A sum of ints or longs is
     * checked, as in .NET: OverflowException past the type's range.
     */
    public function sum(?\Closure $selector = null): int|float
    {
        return Enumerable::sum($this->sequence(), $selector);
    }

    /**
     * Average() and Average(x => ...): the mean as a double, nulls skipped. No values: InvalidOperationException
     * for a non-nullable type (int, double, ...), null for int?, double?, ..., as in .NET.
     */
    public function average(?\Closure $selector = null): ?float
    {
        return Enumerable::average($this->sequence(), $selector);
    }

    /**
     * Min() and Min(x => ...): the smallest value in Comparer<T>.Default's order; nulls are skipped. With no
     * values: InvalidOperationException for a non-nullable value type (int, double, ...), else null, as in .NET.
     */
    public function min(?\Closure $selector = null): mixed
    {
        return Enumerable::min($this->sequence(), $selector);
    }

    /**
     * Max() and Max(x => ...): the largest value in Comparer<T>.Default's order; nulls are skipped. With no
     * values: InvalidOperationException for a non-nullable value type (int, double, ...), else null, as in .NET.
     */
    public function max(?\Closure $selector = null): mixed
    {
        return Enumerable::max($this->sequence(), $selector);
    }

    /** @return IOrderedEnumerable<T> */
    public function orderBy(?\Closure $keySelector = null): IOrderedEnumerable
    {
        return Enumerable::orderBy($this, $keySelector);
    }

    /** @return IOrderedEnumerable<T> */
    public function orderByDescending(?\Closure $keySelector = null): IOrderedEnumerable
    {
        return Enumerable::orderByDescending($this, $keySelector);
    }

    /**
     * @template TSecond
     * @template TResult
     * @param iterable<TSecond> $second
     * @param \Closure(T, TSecond): TResult $resultSelector
     * @return iterable<TResult>
     */
    public function zip(iterable $second, \Closure $resultSelector): iterable
    {
        return Enumerable::zip($this, $second, $resultSelector);
    }

    /** @return iterable<T> */
    public function take(int $count): iterable
    {
        return Enumerable::take($this, $count);
    }

    /** @return iterable<T> */
    public function skip(int $count): iterable
    {
        return Enumerable::skip($this, $count);
    }

    /** @return iterable<T> */
    public function takeWhile(\Closure $predicate): iterable
    {
        return Enumerable::takeWhile($this, $predicate);
    }

    /** @return iterable<T> */
    public function skipWhile(\Closure $predicate): iterable
    {
        return Enumerable::skipWhile($this, $predicate);
    }

    /** @return iterable<T> */
    public function distinct(): iterable
    {
        return Enumerable::distinct($this);
    }

    /**
     * @param iterable<T> $second
     * @return iterable<T>
     */
    public function concat(iterable $second): iterable
    {
        return Enumerable::concat($this, $second);
    }

    /** @return List_<T> */
    public function toList(): List_
    {
        return Enumerable::toList($this->sequence());
    }

    /** @return T[] */
    public function toArray(): array
    {
        return Enumerable::toArray($this->sequence());
    }

    /** @phpstan-return Dictionary<mixed, mixed> */
    public function toDictionary(\Closure $keySelector, ?\Closure $elementSelector = null): Dictionary
    {
        return Enumerable::toDictionary($this->sequence(), $keySelector, $elementSelector);
    }

    /** @return iterable<\SharpPhp\Runtime\System\Linq\Grouping> */
    public function groupBy(\Closure $keySelector): iterable
    {
        return Enumerable::groupBy($this, $keySelector);
    }

    /**
     * Aggregate((acc, x) => ...) folds from the first element (InvalidOperationException for no elements);
     * Aggregate(seed, (acc, x) => ...) from the seed, which an empty sequence returns as it is.
     */
    public function aggregate(mixed $seedOrFunc, ?\Closure $func = null, ?\Closure $resultSelector = null): mixed
    {
        return Enumerable::aggregate($this->sequence(), $seedOrFunc, $func, $resultSelector);
    }

    /** @param iterable<mixed> $other */
    public function sequenceEqual(iterable $other): bool
    {
        return Enumerable::sequenceEqual($this->sequence(), $other);
    }
}
