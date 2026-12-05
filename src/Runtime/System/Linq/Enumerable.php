<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Linq;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\Ordering;
use SharpPhp\Runtime\Sequence;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Decimal;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\Dictionary;
use SharpPhp\Runtime\System\Collections\Generic\HashSet;
use SharpPhp\Runtime\System\Collections\Generic\IComparer;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;
use SharpPhp\Runtime\System\Collections\Generic\KeyValuePair;
use SharpPhp\Runtime\System\Collections\Generic\List_;
use SharpPhp\Runtime\System\InvalidCastException;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\TypeCheck;
use SharpPhp\Runtime\TypeName;

/**
 * System.Linq.Enumerable: LINQ to Objects over arrays and any iterable.
 * Arrays use it directly (numbers.Where(...) => Enumerable::Where($numbers, ...)).
 * Methods are generic over the element type TSource, which the compiler infers from the receiver.
 */
final class Enumerable
{
    /**
     * The elements the predicate accepts (it may take the index too: (x, i) => ...). Deferred, as in
     * LINQ: the source is read when the result is enumerated, and again each time.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource, int): mixed $predicate
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource, int): bool $predicate)
     * @return iterable<TSource>
     */
    public static function where(?iterable $source, \Closure $predicate): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source, $predicate): \Generator {
            $i = 0;
            if ($source instanceof List_) {
                $version = $source->version;
                foreach ($source->sequence() as $item) {
                    if ($predicate($item, $i++)) {
                        yield $item;
                        if ($source->version !== $version) {
                            throw self::modified();
                        }
                    }
                }

                return;
            }
            foreach (self::elements($source) as $item) {
                if ($predicate($item, $i++)) {
                    yield $item;
                }
            }
        });
    }

    /**
     * What the selector makes of each element (it may take the index too: (x, i) => ...).
     *
     * @template TSource
     * @template TResult
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource, int): TResult $selector
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TResult $selector)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource, int): TResult $selector)
     * @return iterable<TResult>
     */
    public static function select(?iterable $source, \Closure $selector): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source, $selector): \Generator {
            $i = 0;
            if ($source instanceof List_) {
                $version = $source->version;
                foreach ($source->sequence() as $item) {
                    yield $selector($item, $i++);
                    if ($source->version !== $version) {
                        throw self::modified();
                    }
                }

                return;
            }
            foreach (self::elements($source) as $item) {
                yield $selector($item, $i++);
            }
        });
    }

    /**
     * The elements of the sequences that the selector gives for each element (a string: its chars); with a result
     * selector, what that makes of the element and each of them.
     *
     * @template TSource
     * @sharp-template TCollection
     * @template TResult
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource, int): mixed $selector
     * @param (\Closure(TSource, mixed): TResult)|null $resultSelector
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): iterable<TResult> $selector)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource, int): iterable<TResult> $selector)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): iterable<TCollection> $collectionSelector, \Closure(TSource, TCollection): TResult $resultSelector)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource, int): iterable<TCollection> $collectionSelector, \Closure(TSource, TCollection): TResult $resultSelector)
     * @return iterable<TResult>
     */
    public static function selectMany(?iterable $source, \Closure $selector, ?\Closure $resultSelector = null): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source, $selector, $resultSelector): \Generator {
            $i = 0;
            foreach (self::read($source) as $item) {
                $inner = $selector($item, $i++);
                foreach (is_string($inner) ? mb_str_split($inner) : (is_iterable($inner) ? self::read($inner) : []) as $element) {
                    yield $resultSelector === null ? $element : $resultSelector($item, $element);
                }
            }
        });
    }

    /**
     * Whether there is an element (one that matches); stops at the first.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @sharp-overload fn(iterable<TSource> $source)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate)
     */
    public static function any(?iterable $source, ?\Closure $predicate = null): bool
    {
        foreach (self::elements($source) as $item) {
            if ($predicate === null || $predicate($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every element matches; stops at the first that does not; true for no elements.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource): bool $predicate
     */
    public static function all(?iterable $source, \Closure $predicate): bool
    {
        foreach (self::elements($source) as $item) {
            if (!$predicate($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The number of elements (that match).
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @sharp-overload fn(iterable<TSource> $source)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate)
     * @sharp-return int
     * @return int<0, max>
     */
    public static function count(?iterable $source, ?\Closure $predicate = null): int
    {
        $source ??= throw new ArgumentNullException('source');
        if ($predicate === null && is_array($source)) {
            return count($source);
        }
        if ($predicate === null && $source instanceof \Countable) {
            return max(0, $source->count());
        }
        $count = 0;
        foreach (self::elements($source) as $item) {
            if ($predicate === null || $predicate($item)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The number of elements (that match), as a long.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @sharp-overload fn(iterable<TSource> $source)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate)
     * @sharp-return long
     */
    public static function longCount(?iterable $source, ?\Closure $predicate = null): int
    {
        return self::count($source, $predicate);
    }

    /**
     * Gives the number of elements when it is known without going through them; false when it is not.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param-out int $count
     */
    public static function tryGetNonEnumeratedCount(?iterable $source, mixed &$count): bool
    {
        $source ??= throw new ArgumentNullException('source');
        $known = is_array($source) || ($source instanceof \Countable && !$source instanceof Sequence && !$source instanceof IOrderedEnumerable);
        $count = is_array($source) ? count($source) : ($known && $source instanceof \Countable ? $source->count() : 0);

        return $known;
    }

    /**
     * Whether an element equals $value.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param TSource $value
     * @param IEqualityComparer<TSource>|null $comparer
     */
    public static function contains(?iterable $source, mixed $value, ?IEqualityComparer $comparer = null): bool
    {
        foreach (self::elements($source) as $item) {
            if ($comparer === null ? Op::equals($item, $value) : $comparer->equals($item, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first element (that matches); InvalidOperationException when there is none.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @sharp-overload fn(iterable<TSource> $source)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate)
     * @return TSource
     */
    public static function first(?iterable $source, ?\Closure $predicate = null): mixed
    {
        foreach (self::elements($source) as $item) {
            if ($predicate === null || $predicate($item)) {
                return $item;
            }
        }

        throw self::none($predicate);
    }

    /**
     * The first element (that matches), or a default value.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @sharp-overload fn(iterable<TSource> $source)
     * @sharp-overload fn(iterable<TSource> $source, TSource $defaultValue)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate, TSource $defaultValue)
     * @return TSource|null
     */
    public static function firstOrDefault(?iterable $source, mixed $predicate = null, mixed $defaultValue = null): mixed
    {
        [$predicate, $defaultValue] = self::predicateOrDefault($predicate, $defaultValue);
        foreach (self::elements($source) as $item) {
            if ($predicate === null || $predicate($item)) {
                return $item;
            }
        }

        return $defaultValue;
    }

    /**
     * The last element (that matches); InvalidOperationException when there is none.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @sharp-overload fn(iterable<TSource> $source)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate)
     * @return TSource
     */
    public static function last(?iterable $source, ?\Closure $predicate = null): mixed
    {
        $last = []; // [item] once a match is found (the item itself may be null)
        foreach (self::elements($source) as $item) {
            if ($predicate === null || $predicate($item)) {
                $last = [$item];
            }
        }
        if ($last === []) {
            throw self::none($predicate);
        }

        return $last[0];
    }

    /**
     * The last element (that matches), or a default value.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @sharp-overload fn(iterable<TSource> $source)
     * @sharp-overload fn(iterable<TSource> $source, TSource $defaultValue)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate, TSource $defaultValue)
     * @return TSource|null
     */
    public static function lastOrDefault(?iterable $source, mixed $predicate = null, mixed $defaultValue = null): mixed
    {
        [$predicate, $last] = self::predicateOrDefault($predicate, $defaultValue);
        foreach (self::elements($source) as $item) {
            if ($predicate === null || $predicate($item)) {
                $last = $item;
            }
        }

        return $last;
    }

    /**
     * The only element (that matches); InvalidOperationException when there is none or more than one.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @sharp-overload fn(iterable<TSource> $source)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate)
     * @return TSource
     */
    public static function single(?iterable $source, ?\Closure $predicate = null): mixed
    {
        $match = self::only($source, $predicate);
        if ($match === []) {
            throw self::none($predicate);
        }

        return $match[0];
    }

    /**
     * The only element (that matches), or a default value when there is none; InvalidOperationException when there are
     * more.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @sharp-overload fn(iterable<TSource> $source)
     * @sharp-overload fn(iterable<TSource> $source, TSource $defaultValue)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate, TSource $defaultValue)
     * @return TSource|null
     */
    public static function singleOrDefault(?iterable $source, mixed $predicate = null, mixed $defaultValue = null): mixed
    {
        [$predicate, $defaultValue] = self::predicateOrDefault($predicate, $defaultValue);
        $match = self::only($source, $predicate);

        return $match === [] ? $defaultValue : $match[0];
    }

    /**
     * The element at an index; ArgumentOutOfRangeException when there is none.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return TSource
     */
    public static function elementAt(?iterable $source, int $index, bool $fromEnd = false): mixed
    {
        $found = self::at($source, $index, $fromEnd);

        return $found === []
            ? throw new ArgumentOutOfRangeException('index', 'Index was out of range. Must be non-negative and less than the size of the collection.')
            : $found[0];
    }

    /**
     * The element at an index, or a default value when there is none.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return TSource|null
     */
    public static function elementAtOrDefault(?iterable $source, int $index, bool $fromEnd = false): mixed
    {
        return self::at($source, $index, $fromEnd)[0] ?? null;
    }

    /**
     * The sum of the elements, or of what the selector gives for them; nulls are skipped.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @sharp-overload fn(iterable<TSource> $source)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): mixed $selector)
     */
    public static function sum(?iterable $source, ?\Closure $selector = null): int|float|Decimal
    {
        $sum = 0;
        foreach (self::elements($source) as $item) {
            $value = $selector === null ? $item : $selector($item);
            if ($sum instanceof Decimal) {
                $sum = $value instanceof Decimal ? Decimal::opAddition($sum, $value) : Decimal::opAddition($sum, Decimal::from($value) ?? 0);
                continue;
            }
            if ($value instanceof Decimal) {
                $sum = Decimal::opAddition(Decimal::from($sum) ?? 0, $value); // decimals, exactly
                continue;
            }
            $sum += self::number($value); // a null counts 0, as .NET skips it
        }

        return $sum;
    }

    /**
     * The mean of the elements, or of what the selector gives for them; nulls are skipped.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @sharp-overload fn(iterable<TSource> $source)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): mixed $selector)
     */
    public static function average(?iterable $source, ?\Closure $selector = null): float|Decimal|null
    {
        // As .NET: nulls (of int?, double?, ...) are skipped; no value at all gives null, which the
        // compiler turns into InvalidOperationException for a sequence of a non-nullable type.
        $sum = 0;
        $count = 0;
        foreach (self::elements($source) as $item) {
            $value = $selector === null ? $item : $selector($item);
            if ($value === null) {
                continue;
            }
            $sum = $value instanceof Decimal || $sum instanceof Decimal
                ? Decimal::opAddition(Decimal::from($sum) ?? 0, Decimal::from($value) ?? 0)
                : $sum + self::number($value);
            $count++;
        }
        if ($sum instanceof Decimal) {
            return Decimal::opDivision($sum, $count);
        }

        return $count === 0 ? null : $sum / $count;
    }

    /**
     * Min(), Max() and Average() of a sequence of a non-nullable value type: InvalidOperationException
     * for no elements (their result is null then).
     *
     * @internal the compiler emits it
     * @template T
     * @param T|null $result
     * @return T
     */
    public static function required(mixed $result): mixed
    {
        return $result ?? throw new InvalidOperationException('Sequence contains no elements');
    }

    /**
     * Sum() of ints and longs is checked, as in .NET: OverflowException past the type's range.
     *
     * @internal the compiler emits it
     * @param 'int'|'long' $type
     */
    public static function checkedSum(int|float $sum, string $type): int
    {
        if (is_float($sum) || ($type === 'int' && ($sum > 2147483647 || $sum < -2147483648))) {
            throw new \SharpPhp\Runtime\System\OverflowException('Arithmetic operation resulted in an overflow.');
        }

        return $sum;
    }

    /**
     * The smallest element, or the smallest of what the selector gives for them; nulls are skipped.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param \Closure|IComparer<TSource>|null $selector
     * @param IComparer<mixed>|null $comparer
     * @sharp-overload fn(iterable<TSource> $source)
     * @sharp-overload fn(iterable<TSource> $source, IComparer<TSource>|null $selector)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): mixed $selector)
     */
    public static function min(?iterable $source, \Closure|IComparer|null $selector = null, ?IComparer $comparer = null): mixed
    {
        return self::extreme($source, $selector, -1, $comparer);
    }

    /**
     * The largest element, or the largest of what the selector gives for them; nulls are skipped.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param \Closure|IComparer<TSource>|null $selector
     * @param IComparer<mixed>|null $comparer
     * @sharp-overload fn(iterable<TSource> $source)
     * @sharp-overload fn(iterable<TSource> $source, IComparer<TSource>|null $selector)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): mixed $selector)
     */
    public static function max(?iterable $source, \Closure|IComparer|null $selector = null, ?IComparer $comparer = null): mixed
    {
        return self::extreme($source, $selector, 1, $comparer);
    }

    /**
     * Sorted by a key, ascending and stable; ThenBy() sorts ties further.
     *
     * @template TSource
     * @template TKey
     * @param iterable<TSource>|null $source
     * @param IComparer<TKey>|null $comparer
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, IComparer<TKey>|null $comparer)
     * @sharp-ordinal TKey $comparer
     * @return IOrderedEnumerable<TSource>
     */
    public static function orderBy(?iterable $source, ?\Closure $keySelector = null, ?IComparer $comparer = null): IOrderedEnumerable
    {
        return IOrderedEnumerable::orderedBy($source ?? throw new ArgumentNullException('source'), $keySelector, 1, $comparer);
    }

    /**
     * Sorted by a key, descending and stable; ThenBy() sorts ties further.
     *
     * @template TSource
     * @template TKey
     * @param iterable<TSource>|null $source
     * @param IComparer<TKey>|null $comparer
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, IComparer<TKey>|null $comparer)
     * @sharp-ordinal TKey $comparer
     * @return IOrderedEnumerable<TSource>
     */
    public static function orderByDescending(?iterable $source, ?\Closure $keySelector = null, ?IComparer $comparer = null): IOrderedEnumerable
    {
        return IOrderedEnumerable::orderedBy($source ?? throw new ArgumentNullException('source'), $keySelector, -1, $comparer);
    }

    /**
     * The elements sorted, ascending and stable.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param IComparer<TSource>|null $comparer
     * @sharp-ordinal TSource $comparer
     * @return IOrderedEnumerable<TSource>
     */
    public static function order(?iterable $source, ?IComparer $comparer = null): IOrderedEnumerable
    {
        return self::orderBy($source, null, $comparer);
    }

    /**
     * The elements sorted, descending and stable.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param IComparer<TSource>|null $comparer
     * @sharp-ordinal TSource $comparer
     * @return IOrderedEnumerable<TSource>
     */
    public static function orderDescending(?iterable $source, ?IComparer $comparer = null): IOrderedEnumerable
    {
        return self::orderByDescending($source, null, $comparer);
    }

    /**
     * first.Zip(second, (a, b) => ...): the selector's results for the elements at the same positions,
     * as far as the shorter sequence goes.
     *
     * @template TFirst
     * @template TSecond
     * @template TResult
     * @param iterable<TFirst>|null $first
     * @param iterable<TSecond>|null $second
     * @param (\Closure(TFirst, TSecond): TResult)|null $resultSelector
     * @return iterable<TResult>
     */
    public static function zip(?iterable $first, ?iterable $second, ?\Closure $resultSelector = null): iterable
    {
        $first ??= throw new ArgumentNullException('first');
        $second ??= throw new ArgumentNullException('second');

        return new Sequence(static function () use ($first, $second, $resultSelector): \Generator {
            $other = self::iterator($second);
            $other->rewind();
            foreach (self::read($first) as $item) {
                if (!$other->valid()) {
                    return;
                }
                yield $resultSelector !== null ? $resultSelector($item, $other->current()) : new \SharpPhp\Runtime\System\ValueTuple([$item, $other->current()]);
                $other->next();
            }
        });
    }

    /**
     * The first elements, $count of them at most.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return iterable<TSource>
     */
    public static function take(?iterable $source, int $count): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        if ($source instanceof List_) {
            return self::part($source, 0, $count);
        }

        return new Sequence(static function () use ($source, $count): \Generator {
            if ($count <= 0) {
                return;
            }
            $taken = 0;
            foreach (self::read($source) as $item) {
                yield $item;
                if (++$taken >= $count) {
                    return;
                }
            }
        });
    }

    /**
     * A part of a list, by its indexes: as in LINQ, the list may change meanwhile.
     *
     * @template TSource
     * @param List_<TSource> $list
     * @return iterable<TSource>
     */
    private static function part(List_ $list, int $start, int $count): iterable
    {
        return new Sequence(static function () use ($list, $start, $count): \Generator {
            $items = $list->sequence();
            $version = $list->version;
            $end = $count > PHP_INT_MAX - $start ? PHP_INT_MAX : $start + $count;
            for ($i = $start; $i < $end; $i++) {
                if ($list->version !== $version) {
                    $items = $list->sequence();
                    $version = $list->version;
                }
                if ($i >= count($items)) {
                    return;
                }
                yield $items[$i];
            }
        });
    }

    /**
     * source.Take(1..^1): the elements of a range.
     *
     * @internal the compiler emits it
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return iterable<TSource>
     */
    public static function takeRange(?iterable $source, int $start, bool $startFromEnd, int $end, bool $endFromEnd): iterable
    {
        $source ??= throw new ArgumentNullException('source');
        if (!$startFromEnd && !$endFromEnd) {
            return self::take(self::skip($source, $start), $end - $start);
        }

        return new Sequence(static function () use ($source, $start, $startFromEnd, $end, $endFromEnd): \Generator {
            $items = self::materialize($source);
            $from = max(0, $startFromEnd ? count($items) - $start : $start);
            $to = min(count($items), $endFromEnd ? count($items) - $end : $end);
            yield from $to > $from ? array_slice($items, $from, $to - $from) : [];
        });
    }

    /**
     * The elements after the first $count ones.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return iterable<TSource>
     */
    public static function skip(?iterable $source, int $count): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        if ($source instanceof List_) {
            return self::part($source, max(0, $count), PHP_INT_MAX);
        }

        return new Sequence(static function () use ($source, $count): \Generator {
            $skipped = 0;
            foreach (self::read($source) as $item) {
                if ($skipped < $count) {
                    $skipped++;
                    continue;
                }
                yield $item;
            }
        });
    }

    /**
     * The last elements, $count of them at most.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return iterable<TSource>
     */
    public static function takeLast(?iterable $source, int $count): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source, $count): \Generator {
            yield from $count <= 0 ? [] : array_slice(self::materialize($source), -$count);
        });
    }

    /**
     * The elements before the last $count ones.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return iterable<TSource>
     */
    public static function skipLast(?iterable $source, int $count): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source, $count): \Generator {
            $waiting = [];
            foreach (self::read($source) as $item) {
                $waiting[] = $item;
                if (count($waiting) > max(0, $count)) {
                    yield array_shift($waiting);
                }
            }
        });
    }

    /**
     * The elements before the first that does not match (the predicate may take the index too).
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource, int): mixed $predicate
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource, int): bool $predicate)
     * @return iterable<TSource>
     */
    public static function takeWhile(?iterable $source, \Closure $predicate): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source, $predicate): \Generator {
            $i = 0;
            foreach (self::read($source) as $item) {
                if (!$predicate($item, $i++)) {
                    return;
                }
                yield $item;
            }
        });
    }

    /**
     * The elements from the first that does not match on (the predicate may take the index too).
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource, int): mixed $predicate
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): bool $predicate)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource, int): bool $predicate)
     * @return iterable<TSource>
     */
    public static function skipWhile(?iterable $source, \Closure $predicate): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source, $predicate): \Generator {
            $skipping = true;
            $i = 0;
            foreach (self::read($source) as $item) {
                if ($skipping && $predicate($item, $i++)) {
                    continue;
                }
                $skipping = false;
                yield $item;
            }
        });
    }

    /**
     * The elements without repeats (equal by Equals(), as a HashSet compares them), in order.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param IEqualityComparer<TSource>|null $comparer
     * @return iterable<TSource>
     */
    public static function distinct(?iterable $source, ?IEqualityComparer $comparer = null): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source, $comparer): \Generator {
            /** @var HashSet<TSource> $seen */
            $seen = new HashSet([], $comparer);
            foreach (self::read($source) as $item) {
                if ($seen->add($item)) {
                    yield $item;
                }
            }
        });
    }

    /**
     * The elements whose key was not seen before, in order.
     *
     * @template TSource
     * @template TKey
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource): TKey $keySelector
     * @param IEqualityComparer<TKey>|null $comparer
     * @return iterable<TSource>
     */
    public static function distinctBy(?iterable $source, \Closure $keySelector, ?IEqualityComparer $comparer = null): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source, $keySelector, $comparer): \Generator {
            /** @var HashSet<TKey> $seen */
            $seen = new HashSet([], $comparer);
            foreach (self::read($source) as $item) {
                if ($seen->add($keySelector($item))) {
                    yield $item;
                }
            }
        });
    }

    /**
     * The elements of both sequences without repeats, in order.
     *
     * @template TSource
     * @param iterable<TSource>|null $first
     * @param iterable<TSource>|null $second
     * @param IEqualityComparer<TSource>|null $comparer
     * @return iterable<TSource>
     */
    public static function union(?iterable $first, ?iterable $second, ?IEqualityComparer $comparer = null): iterable
    {
        return self::distinct(self::concat($first, $second), $comparer);
    }

    /**
     * The elements of both sequences whose key was not seen before, in order.
     *
     * @template TSource
     * @template TKey
     * @param iterable<TSource>|null $first
     * @param iterable<TSource>|null $second
     * @param \Closure(TSource): TKey $keySelector
     * @param IEqualityComparer<TKey>|null $comparer
     * @return iterable<TSource>
     */
    public static function unionBy(?iterable $first, ?iterable $second, \Closure $keySelector, ?IEqualityComparer $comparer = null): iterable
    {
        return self::distinctBy(self::concat($first, $second), $keySelector, $comparer);
    }

    /**
     * The elements of the first sequence that are in the second, without repeats.
     *
     * @template TSource
     * @param iterable<TSource>|null $first
     * @param iterable<TSource>|null $second
     * @param IEqualityComparer<TSource>|null $comparer
     * @return iterable<TSource>
     */
    public static function intersect(?iterable $first, ?iterable $second, ?IEqualityComparer $comparer = null): iterable
    {
        return self::intersectBy($first, $second, static fn(mixed $item): mixed => $item, $comparer);
    }

    /**
     * The elements of the first sequence whose key is in the second, one for each key.
     *
     * @template TSource
     * @template TKey
     * @param iterable<TSource>|null $first
     * @param iterable<TKey>|null $second
     * @param \Closure(TSource): TKey $keySelector
     * @param IEqualityComparer<TKey>|null $comparer
     * @return iterable<TSource>
     */
    public static function intersectBy(?iterable $first, ?iterable $second, \Closure $keySelector, ?IEqualityComparer $comparer = null): iterable
    {
        $first ??= throw new ArgumentNullException('first');
        $second ??= throw new ArgumentNullException('second');

        return new Sequence(static function () use ($first, $second, $keySelector, $comparer): \Generator {
            $keys = new HashSet($second, $comparer);
            foreach (self::read($first) as $item) {
                if ($keys->remove($keySelector($item))) {
                    yield $item;
                }
            }
        });
    }

    /**
     * The elements of the first sequence that are not in the second, without repeats.
     *
     * @template TSource
     * @param iterable<TSource>|null $first
     * @param iterable<TSource>|null $second
     * @param IEqualityComparer<TSource>|null $comparer
     * @return iterable<TSource>
     */
    public static function except(?iterable $first, ?iterable $second, ?IEqualityComparer $comparer = null): iterable
    {
        return self::exceptBy($first, $second, static fn(mixed $item): mixed => $item, $comparer);
    }

    /**
     * The elements of the first sequence whose key is not in the second, one for each key.
     *
     * @template TSource
     * @template TKey
     * @param iterable<TSource>|null $first
     * @param iterable<TKey>|null $second
     * @param \Closure(TSource): TKey $keySelector
     * @param IEqualityComparer<TKey>|null $comparer
     * @return iterable<TSource>
     */
    public static function exceptBy(?iterable $first, ?iterable $second, \Closure $keySelector, ?IEqualityComparer $comparer = null): iterable
    {
        $first ??= throw new ArgumentNullException('first');
        $second ??= throw new ArgumentNullException('second');

        return new Sequence(static function () use ($first, $second, $keySelector, $comparer): \Generator {
            $keys = new HashSet($second, $comparer);
            foreach (self::read($first) as $item) {
                if ($keys->add($keySelector($item))) {
                    yield $item;
                }
            }
        });
    }

    /**
     * The elements from the last to the first.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return iterable<TSource>
     */
    public static function reverse(?iterable $source): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source): \Generator {
            yield from array_reverse(self::materialize($source));
        });
    }

    /**
     * The elements of both sequences, one after the other.
     *
     * @template TSource
     * @param iterable<TSource>|null $first
     * @param iterable<TSource>|null $second
     * @return iterable<TSource>
     */
    public static function concat(?iterable $first, ?iterable $second): iterable
    {
        $first ??= throw new ArgumentNullException('first');
        $second ??= throw new ArgumentNullException('second');

        return new Sequence(static function () use ($first, $second): \Generator {
            foreach (self::read($first) as $item) {
                yield $item;
            }
            foreach (self::read($second) as $item) {
                yield $item;
            }
        });
    }

    /**
     * The elements, then one more.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param TSource $element
     * @return iterable<TSource>
     */
    public static function append(?iterable $source, mixed $element): iterable
    {
        return self::concat($source ?? throw new ArgumentNullException('source'), [$element]);
    }

    /**
     * One element, then those of the source.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param TSource $element
     * @return iterable<TSource>
     */
    public static function prepend(?iterable $source, mixed $element): iterable
    {
        return self::concat([$element], $source ?? throw new ArgumentNullException('source'));
    }

    /**
     * The elements; one default value when there are none.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param TSource|null $defaultValue
     * @sharp-overload fn(iterable<TSource> $source)
     * @sharp-overload fn(iterable<TSource> $source, TSource $defaultValue)
     * @sharp-default TSource $defaultValue
     * @return iterable<TSource>
     */
    public static function defaultIfEmpty(?iterable $source, mixed $defaultValue = null): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source, $defaultValue): \Generator {
            $empty = true;
            foreach (self::read($source) as $item) {
                $empty = false;
                yield $item;
            }
            if ($empty) {
                yield $defaultValue;
            }
        });
    }

    /**
     * The elements as an IEnumerable<T>.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return iterable<TSource>
     */
    public static function asEnumerable(?iterable $source): iterable
    {
        return $source ?? throw new ArgumentNullException('source');
    }

    /**
     * The elements cast to a type; InvalidCastException at the first that is of another.
     *
     * @sharp-template TResult
     * @sharp-type TResult $type
     * @param iterable<mixed>|null $source
     * @sharp-param IEnumerable|null $source
     * @return iterable<mixed>
     * @sharp-return iterable<TResult>
     */
    public static function cast(?iterable $source, ?string $type = null): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source, $type): \Generator {
            foreach (self::read($source) as $item) {
                if (!self::isOf($item, $type, true)) {
                    throw new InvalidCastException(sprintf("Unable to cast object of type '%s' to type '%s'.", TypeName::of($item), TypeName::ofSpec((string) $type)));
                }
                yield $item;
            }
        });
    }

    /**
     * The elements that are of a type.
     *
     * @sharp-template TResult
     * @sharp-type TResult $type
     * @param iterable<mixed>|null $source
     * @sharp-param IEnumerable|null $source
     * @return iterable<mixed>
     * @sharp-return iterable<TResult>
     */
    public static function ofType(?iterable $source, ?string $type = null): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source, $type): \Generator {
            foreach (self::read($source) as $item) {
                if (self::isOf($item, $type, false)) {
                    yield $item;
                }
            }
        });
    }

    private static function isOf(mixed $item, ?string $type, bool $orNull): bool
    {
        return $item === null ? $orNull : ($type === 'float' ? is_float($item) : TypeCheck::matches($item, $type));
    }

    /**
     * A list of the elements.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return List_<TSource>
     */
    public static function toList(?iterable $source): List_
    {
        return new List_(self::materialize($source));
    }

    /**
     * An array of the elements.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return TSource[]
     */
    public static function toArray(?iterable $source): array
    {
        return self::materialize($source);
    }

    /**
     * A set of the elements.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param IEqualityComparer<TSource>|null $comparer
     * @return HashSet<TSource>
     */
    public static function toHashSet(?iterable $source, ?IEqualityComparer $comparer = null): HashSet
    {
        return new HashSet(self::elements($source), $comparer);
    }

    /**
     * A dictionary of the elements by key, or of what the second selector makes of them; without selectors, of pairs.
     *
     * @sharp-template TSource
     * @sharp-template TKey
     * @sharp-template TElement
     * @param iterable<mixed>|null $source
     * @param \Closure|IEqualityComparer<mixed>|null $keySelector
     * @param \Closure|IEqualityComparer<mixed>|null $elementSelector
     * @param IEqualityComparer<mixed>|null $comparer
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector): Dictionary<TKey, TSource>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, IEqualityComparer<TKey>|null $comparer): Dictionary<TKey, TSource>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, \Closure(TSource): TElement $elementSelector): Dictionary<TKey, TElement>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, \Closure(TSource): TElement $elementSelector, IEqualityComparer<TKey>|null $comparer): Dictionary<TKey, TElement>
     * @sharp-overload fn(iterable<KeyValuePair<TKey, TElement>> $source): Dictionary<TKey, TElement>
     * @sharp-overload fn(iterable<KeyValuePair<TKey, TElement>> $source, IEqualityComparer<TKey>|null $comparer): Dictionary<TKey, TElement>
     * @phpstan-return Dictionary<mixed, mixed>
     */
    public static function toDictionary(?iterable $source, \Closure|IEqualityComparer|null $keySelector = null, \Closure|IEqualityComparer|null $elementSelector = null, ?IEqualityComparer $comparer = null): Dictionary
    {
        foreach ([$keySelector, $elementSelector] as $argument) {
            $comparer = $argument instanceof IEqualityComparer ? $argument : $comparer;
        }
        /** @var Dictionary<mixed, mixed> $dictionary */
        $dictionary = new Dictionary([], $comparer);
        foreach (self::elements($source) as $item) {
            if ($keySelector instanceof \Closure) {
                $dictionary->add($keySelector($item), $elementSelector instanceof \Closure ? $elementSelector($item) : $item);
            } elseif ($item instanceof KeyValuePair) {
                $dictionary->add($item->Key, $item->Value);
            }
        }

        return $dictionary;
    }

    /**
     * The elements (or what the second selector makes of them) by key, several for a key.
     *
     * @sharp-template TSource
     * @template TKey
     * @sharp-template TElement
     * @param iterable<mixed>|null $source
     * @param \Closure(mixed): TKey $keySelector
     * @param \Closure|IEqualityComparer<TKey>|null $elementSelector
     * @param IEqualityComparer<TKey>|null $comparer
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector): ILookup<TKey, TSource>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, IEqualityComparer<TKey>|null $comparer): ILookup<TKey, TSource>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, \Closure(TSource): TElement $elementSelector): ILookup<TKey, TElement>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, \Closure(TSource): TElement $elementSelector, IEqualityComparer<TKey>|null $comparer): ILookup<TKey, TElement>
     * @return Lookup<TKey, mixed>
     */
    public static function toLookup(?iterable $source, \Closure $keySelector, \Closure|IEqualityComparer|null $elementSelector = null, ?IEqualityComparer $comparer = null): Lookup
    {
        return new Lookup(
            self::elements($source),
            $keySelector,
            $elementSelector instanceof \Closure ? $elementSelector : null,
            $elementSelector instanceof IEqualityComparer ? $elementSelector : $comparer,
        );
    }

    /**
     * The elements in groups of equal keys (by Equals()), in the order the keys first appear.
     *
     * @template TSource
     * @template TKey
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource): TKey $keySelector
     * @param IEqualityComparer<TKey>|null $comparer
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, IEqualityComparer<TKey>|null $comparer)
     * @return iterable<IGrouping<TKey, TSource>>
     */
    public static function groupBy(?iterable $source, \Closure $keySelector, ?IEqualityComparer $comparer = null): iterable
    {
        /** @var iterable<IGrouping<TKey, TSource>> */
        return self::groupByElement($source, $keySelector, null, $comparer); // @phpstan-ignore argument.templateType
    }

    /**
     * What the second selector makes of the elements, in groups of equal keys.
     *
     * @template TSource
     * @template TKey
     * @template TElement
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource): TKey $keySelector
     * @param (\Closure(TSource): TElement)|null $elementSelector
     * @param IEqualityComparer<TKey>|null $comparer
     * @sharp-name GroupBy
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, \Closure(TSource): TElement $elementSelector)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, \Closure(TSource): TElement $elementSelector, IEqualityComparer<TKey>|null $comparer)
     * @return iterable<IGrouping<TKey, TElement>>
     */
    public static function groupByElement(?iterable $source, \Closure $keySelector, ?\Closure $elementSelector, ?IEqualityComparer $comparer = null): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        /** @var iterable<IGrouping<TKey, TElement>> */
        return new Sequence(static function () use ($source, $keySelector, $elementSelector, $comparer): \Generator {
            yield from new Lookup(self::elements($source), $keySelector, $elementSelector, $comparer);
        });
    }

    /**
     * What the result selector makes of each group of equal keys: of its key and its elements.
     *
     * @template TSource
     * @template TKey
     * @template TResult
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource): TKey $keySelector
     * @param \Closure(TKey, iterable<TSource>): TResult $resultSelector
     * @param IEqualityComparer<TKey>|null $comparer
     * @sharp-name GroupBy
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, \Closure(TKey, iterable<TSource>): TResult $resultSelector)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, \Closure(TKey, iterable<TSource>): TResult $resultSelector, IEqualityComparer<TKey>|null $comparer)
     * @return iterable<TResult>
     */
    public static function groupByResult(?iterable $source, \Closure $keySelector, \Closure $resultSelector, ?IEqualityComparer $comparer = null): iterable
    {
        return self::select(self::groupBy($source, $keySelector, $comparer), static fn(IGrouping $g): mixed => $resultSelector($g->Key, $g));
    }

    /**
     * What the result selector makes of each group of equal keys: of its key and what the second selector makes of its
     * elements.
     *
     * @template TSource
     * @template TKey
     * @template TElement
     * @template TResult
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource): TKey $keySelector
     * @param \Closure(TSource): TElement $elementSelector
     * @param \Closure(TKey, iterable<TElement>): TResult $resultSelector
     * @param IEqualityComparer<TKey>|null $comparer
     * @sharp-name GroupBy
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, \Closure(TSource): TElement $elementSelector, \Closure(TKey, iterable<TElement>): TResult $resultSelector)
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, \Closure(TSource): TElement $elementSelector, \Closure(TKey, iterable<TElement>): TResult $resultSelector, IEqualityComparer<TKey>|null $comparer)
     * @return iterable<TResult>
     */
    public static function groupByElementResult(?iterable $source, \Closure $keySelector, \Closure $elementSelector, \Closure $resultSelector, ?IEqualityComparer $comparer = null): iterable
    {
        return self::select(self::groupByElement($source, $keySelector, $elementSelector, $comparer), static fn(IGrouping $g): mixed => $resultSelector($g->Key, $g));
    }

    /**
     * What the result selector makes of each pair of elements whose keys are equal.
     *
     * @template TOuter
     * @template TInner
     * @template TKey
     * @template TResult
     * @param iterable<TOuter>|null $outer
     * @param iterable<TInner>|null $inner
     * @param \Closure(TOuter): TKey $outerKeySelector
     * @param \Closure(TInner): TKey $innerKeySelector
     * @param \Closure(TOuter, TInner): TResult $resultSelector
     * @param IEqualityComparer<TKey>|null $comparer
     * @return iterable<TResult>
     */
    public static function join(?iterable $outer, ?iterable $inner, \Closure $outerKeySelector, \Closure $innerKeySelector, \Closure $resultSelector, ?IEqualityComparer $comparer = null): iterable
    {
        $outer ??= throw new ArgumentNullException('outer');
        $inner ??= throw new ArgumentNullException('inner');

        return new Sequence(static function () use ($outer, $inner, $outerKeySelector, $innerKeySelector, $resultSelector, $comparer): \Generator {
            $lookup = new Lookup(self::elements($inner), $innerKeySelector, null, $comparer, true);
            foreach (self::read($outer) as $item) {
                foreach ($lookup->group($outerKeySelector($item)) ?? [] as $other) {
                    yield $resultSelector($item, $other);
                }
            }
        });
    }

    /**
     * As Join; an element of the first sequence without a match is paired with a default value.
     *
     * @template TOuter
     * @template TInner
     * @template TKey
     * @template TResult
     * @param iterable<TOuter>|null $outer
     * @param iterable<TInner>|null $inner
     * @param \Closure(TOuter): TKey $outerKeySelector
     * @param \Closure(TInner): TKey $innerKeySelector
     * @param \Closure(TOuter, TInner|null): TResult $resultSelector
     * @param IEqualityComparer<TKey>|null $comparer
     * @sharp-overload fn(iterable<TOuter> $outer, iterable<TInner> $inner, \Closure(TOuter): TKey $outerKeySelector, \Closure(TInner): TKey $innerKeySelector, \Closure(TOuter, TInner): TResult $resultSelector, IEqualityComparer<TKey>|null $comparer = null)
     * @sharp-default TInner $default
     * @return iterable<TResult>
     */
    public static function leftJoin(?iterable $outer, ?iterable $inner, \Closure $outerKeySelector, \Closure $innerKeySelector, \Closure $resultSelector, ?IEqualityComparer $comparer = null, mixed $default = null): iterable
    {
        $outer ??= throw new ArgumentNullException('outer');
        $inner ??= throw new ArgumentNullException('inner');

        return new Sequence(static function () use ($outer, $inner, $outerKeySelector, $innerKeySelector, $resultSelector, $comparer, $default): \Generator {
            $lookup = new Lookup(self::elements($inner), $innerKeySelector, null, $comparer, true);
            foreach (self::read($outer) as $item) {
                foreach ($lookup->group($outerKeySelector($item)) ?? [$default] as $other) {
                    yield $resultSelector($item, $other);
                }
            }
        });
    }

    /**
     * As Join; an element of the second sequence without a match is paired with a default value.
     *
     * @template TOuter
     * @template TInner
     * @template TKey
     * @template TResult
     * @param iterable<TOuter>|null $outer
     * @param iterable<TInner>|null $inner
     * @param \Closure(TOuter): TKey $outerKeySelector
     * @param \Closure(TInner): TKey $innerKeySelector
     * @param \Closure(TOuter|null, TInner): TResult $resultSelector
     * @param IEqualityComparer<TKey>|null $comparer
     * @sharp-overload fn(iterable<TOuter> $outer, iterable<TInner> $inner, \Closure(TOuter): TKey $outerKeySelector, \Closure(TInner): TKey $innerKeySelector, \Closure(TOuter, TInner): TResult $resultSelector, IEqualityComparer<TKey>|null $comparer = null)
     * @sharp-default TOuter $default
     * @return iterable<TResult>
     */
    public static function rightJoin(?iterable $outer, ?iterable $inner, \Closure $outerKeySelector, \Closure $innerKeySelector, \Closure $resultSelector, ?IEqualityComparer $comparer = null, mixed $default = null): iterable
    {
        return self::leftJoin(
            $inner ?? throw new ArgumentNullException('inner'),
            $outer ?? throw new ArgumentNullException('outer'),
            $innerKeySelector,
            $outerKeySelector,
            static fn(mixed $item, mixed $other): mixed => $resultSelector($other, $item),
            $comparer,
            $default,
        );
    }

    /**
     * What the result selector makes of each element and the elements of the second sequence with an equal key.
     *
     * @template TOuter
     * @template TInner
     * @template TKey
     * @template TResult
     * @param iterable<TOuter>|null $outer
     * @param iterable<TInner>|null $inner
     * @param \Closure(TOuter): TKey $outerKeySelector
     * @param \Closure(TInner): TKey $innerKeySelector
     * @param \Closure(TOuter, iterable<TInner>): TResult $resultSelector
     * @param IEqualityComparer<TKey>|null $comparer
     * @return iterable<TResult>
     */
    public static function groupJoin(?iterable $outer, ?iterable $inner, \Closure $outerKeySelector, \Closure $innerKeySelector, \Closure $resultSelector, ?IEqualityComparer $comparer = null): iterable
    {
        $outer ??= throw new ArgumentNullException('outer');
        $inner ??= throw new ArgumentNullException('inner');

        return new Sequence(static function () use ($outer, $inner, $outerKeySelector, $innerKeySelector, $resultSelector, $comparer): \Generator {
            $lookup = new Lookup(self::elements($inner), $innerKeySelector, null, $comparer, true);
            foreach (self::read($outer) as $item) {
                yield $resultSelector($item, $lookup->group($outerKeySelector($item)) ?? new Array_([]));
            }
        });
    }

    /**
     * Aggregate((acc, x) => ...) folds from the first element (InvalidOperationException for no elements);
     * Aggregate(seed, (acc, x) => ...) from the seed, which an empty sequence returns as it is.
     *
     * @sharp-template TSource
     * @sharp-template TAccumulate
     * @sharp-template TResult
     * @param iterable<mixed>|null $source
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource, TSource): TSource $func): TSource
     * @sharp-overload fn(iterable<TSource> $source, TAccumulate $seed, \Closure(TAccumulate, TSource): TAccumulate $func): TAccumulate
     * @sharp-overload fn(iterable<TSource> $source, TAccumulate $seed, \Closure(TAccumulate, TSource): TAccumulate $func, \Closure(TAccumulate): TResult $resultSelector): TResult
     */
    public static function aggregate(?iterable $source, mixed $seedOrFunc, ?\Closure $func = null, ?\Closure $resultSelector = null): mixed
    {
        $items = self::elements($source);
        $started = $func !== null;
        $accumulator = $started ? $seedOrFunc : null;
        $func ??= $seedOrFunc instanceof \Closure ? $seedOrFunc : throw new ArgumentException('Aggregate needs an accumulator function.', 'func');
        foreach ($items as $item) {
            $accumulator = $started ? $func($accumulator, $item) : $item;
            $started = true;
        }
        if (!$started) {
            throw self::none(null);
        }

        return $resultSelector === null ? $accumulator : $resultSelector($accumulator);
    }

    /**
     * How many elements each key has, in the order the keys first appear.
     *
     * @template TSource
     * @template TKey
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource): TKey $keySelector
     * @param IEqualityComparer<TKey>|null $keyComparer
     * @return iterable<KeyValuePair<TKey, int>>
     */
    public static function countBy(?iterable $source, \Closure $keySelector, ?IEqualityComparer $keyComparer = null): iterable
    {
        /** @var iterable<KeyValuePair<TKey, int>> */
        return self::aggregateBy($source, $keySelector, 0, static fn(int $count): int => $count + 1, $keyComparer);
    }

    /**
     * What $func folds of the elements of each key, from a seed (or what a function gives for the key), in the order
     * the keys first appear.
     *
     * @template TSource
     * @template TKey
     * @sharp-template TAccumulate
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource): TKey $keySelector
     * @param IEqualityComparer<TKey>|null $keyComparer
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, TAccumulate $seed, \Closure(TAccumulate, TSource): TAccumulate $func, IEqualityComparer<TKey>|null $keyComparer = null): iterable<KeyValuePair<TKey, TAccumulate>>
     * @sharp-overload fn(iterable<TSource> $source, \Closure(TSource): TKey $keySelector, \Closure(TKey): TAccumulate $seedSelector, \Closure(TAccumulate, TSource): TAccumulate $func, IEqualityComparer<TKey>|null $keyComparer = null): iterable<KeyValuePair<TKey, TAccumulate>>
     * @return iterable<KeyValuePair<TKey, mixed>>
     */
    public static function aggregateBy(?iterable $source, \Closure $keySelector, mixed $seed, \Closure $func, ?IEqualityComparer $keyComparer = null): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source, $keySelector, $seed, $func, $keyComparer): \Generator {
            /** @var Dictionary<TKey, mixed> $results */
            $results = new Dictionary([], $keyComparer);
            foreach (self::read($source) as $item) {
                $key = $keySelector($item);
                if (!$results->tryGetValue($key, $value)) {
                    $value = $seed instanceof \Closure ? $seed($key) : $seed;
                }
                $results[$key] = $func($value, $item);
            }
            yield from $results;
        });
    }

    /**
     * array.Contains(value) in C# 14: MemoryExtensions.Contains over the array's span, for which a null array is an
     * empty span (Enumerable.Contains throws ArgumentNullException).
     *
     * @internal compiled code calls it for an array
     * @template TSource
     * @param iterable<TSource>|null $span
     * @param TSource $value
     * @param IEqualityComparer<TSource>|null $comparer
     */
    public static function spanContains(?iterable $span, mixed $value, ?IEqualityComparer $comparer = null): bool
    {
        return self::contains($span ?? [], $value, $comparer);
    }

    /**
     * array.SequenceEqual(otherArray) in C# 14: MemoryExtensions.SequenceEqual of the arrays' spans, for which a null
     * array is an empty span (two null arrays are equal).
     *
     * @internal compiled code calls it for two arrays
     * @template TSource
     * @param iterable<TSource>|null $span
     * @param iterable<TSource>|null $other
     * @param IEqualityComparer<TSource>|null $comparer
     */
    public static function spanSequenceEqual(?iterable $span, ?iterable $other, ?IEqualityComparer $comparer = null): bool
    {
        return self::sequenceEqual($span ?? [], $other ?? [], $comparer);
    }

    /**
     * Whether the sequences have equal elements in the same order.
     *
     * @template TSource
     * @param iterable<TSource>|null $first
     * @param iterable<TSource>|null $second
     * @param IEqualityComparer<TSource>|null $comparer
     */
    public static function sequenceEqual(?iterable $first, ?iterable $second, ?IEqualityComparer $comparer = null): bool
    {
        $first ??= throw new ArgumentNullException('first');
        $second ??= throw new ArgumentNullException('second');
        $other = self::iterator($second);
        $other->rewind();
        foreach (self::read($first) as $item) {
            if (!$other->valid() || !($comparer === null ? Op::equals($item, $other->current()) : $comparer->equals($item, $other->current()))) {
                return false;
            }
            $other->next();
        }

        return !$other->valid();
    }

    /**
     * The element with the smallest key (the first of equal ones); null for an empty sequence.
     *
     * @template TSource
     * @template TKey
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource): TKey $keySelector
     * @param IComparer<TKey>|null $comparer
     * @sharp-ordinal TKey $comparer
     * @return TSource|null
     */
    public static function minBy(?iterable $source, \Closure $keySelector, ?IComparer $comparer = null): mixed
    {
        return self::extremeBy($source, $keySelector, -1, $comparer);
    }

    /**
     * The element with the largest key (the first of equal ones); null for an empty sequence.
     *
     * @template TSource
     * @template TKey
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource): TKey $keySelector
     * @param IComparer<TKey>|null $comparer
     * @sharp-ordinal TKey $comparer
     * @return TSource|null
     */
    public static function maxBy(?iterable $source, \Closure $keySelector, ?IComparer $comparer = null): mixed
    {
        return self::extremeBy($source, $keySelector, 1, $comparer);
    }

    /**
     * The elements in arrays of $size (the last one may be shorter): [1, 2, 3].Chunk(2) is [1, 2], [3].
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return iterable<TSource[]>
     */
    public static function chunk(?iterable $source, int $size): iterable
    {
        $source ??= throw new ArgumentNullException('source');
        if ($size < 1) {
            throw new ArgumentOutOfRangeException('size');
        }

        return new Sequence(static function () use ($source, $size): \Generator {
            $of = $source instanceof Array_ ? $source->of : null;
            $chunk = [];
            foreach (self::read($source) as $item) {
                $chunk[] = $item;
                if (count($chunk) === $size) {
                    yield new Array_($chunk, $of);
                    $chunk = [];
                }
            }
            if ($chunk !== []) {
                yield new Array_($chunk, $of);
            }
        });
    }

    /**
     * The elements in a random order.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return iterable<TSource>
     */
    public static function shuffle(?iterable $source): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source): \Generator {
            $items = self::materialize($source);
            shuffle($items);
            yield from $items;
        });
    }

    /**
     * The elements as a sequence that SharpPHP's other collections do not have: an empty one.
     *
     * @sharp-template TResult
     * @return iterable<never>
     * @sharp-return iterable<TResult>
     */
    public static function Empty(): iterable
    {
        return new Array_([]);
    }

    /**
     * $count consecutive numbers from $start on.
     *
     * @return iterable<int>
     */
    public static function range(int $start, int $count): iterable
    {
        if ($count < 0 || $start + $count - 1 > 2147483647) {
            throw new ArgumentOutOfRangeException('count');
        }

        return new Sequence(static function () use ($start, $count): \Generator {
            for ($i = 0; $i < $count; $i++) {
                yield $start + $i;
            }
        });
    }

    /**
     * The numbers from $start to $endInclusive, $step apart.
     *
     * @template T
     * @param T $start
     * @param T $endInclusive
     * @param T $step
     * @return iterable<T>
     */
    public static function sequence(mixed $start, mixed $endInclusive, mixed $step): iterable
    {
        [$from, $to, $by] = [self::number($start), self::number($endInclusive), self::number($step)];
        if (($by == 0 && $from != $to) || ($by > 0 && $to < $from) || ($by < 0 && $to > $from)) {
            throw new ArgumentOutOfRangeException($by == 0 ? 'step' : 'endInclusive');
        }

        /** @var iterable<T> */
        return new Sequence(static function () use ($from, $to, $by): \Generator {
            $value = $from;
            do {
                yield $value;
                $value += $by;
            } while ($by > 0 ? $value <= $to : ($by < 0 && $value >= $to));
        });
    }

    /**
     * The numbers from $start on, $step apart, without end.
     *
     * @template T
     * @param T $start
     * @param T $step
     * @return iterable<T>
     */
    public static function infiniteSequence(mixed $start, mixed $step): iterable
    {
        [$from, $by] = [self::number($start), self::number($step)];

        /** @var iterable<T> */
        return new Sequence(static function () use ($from, $by): \Generator {
            for ($value = $from; true; $value += $by) {
                yield $value;
            }
        });
    }

    /**
     * An element, $count times.
     *
     * @template TResult
     * @param TResult $element
     * @return iterable<TResult>
     */
    public static function repeat(mixed $element, int $count): iterable
    {
        if ($count < 0) {
            throw new ArgumentOutOfRangeException('count');
        }

        return new Sequence(static function () use ($element, $count): \Generator {
            for ($i = 0; $i < $count; $i++) {
                yield $element;
            }
        });
    }

    /**
     * What a deferred operator reads when it is enumerated: the source itself, which throws when it is changed
     * meanwhile, as in LINQ. (An array does not.)
     *
     * @internal
     * @template TSource
     * @param iterable<TSource> $source
     * @return iterable<TSource>
     */
    public static function read(iterable $source): iterable
    {
        return $source instanceof Array_ ? $source->items : $source;
    }

    /**
     * The elements a source has now: a list's array, faster to walk than the list.
     *
     * @internal
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return iterable<TSource>
     */
    public static function elements(?iterable $source): iterable
    {
        if (is_array($source)) {
            return $source;
        }
        $source ??= throw new ArgumentNullException('source');
        if ($source instanceof Array_) {
            return $source->items;
        }
        if (method_exists($source, 'sequence')) {
            /** @var iterable<TSource> */
            return $source->sequence();
        }

        return $source;
    }

    /**
     * @param iterable<mixed> $source
     * @return \Iterator<mixed, mixed>
     */
    private static function iterator(iterable $source): \Iterator
    {
        $source = self::read($source);
        while ($source instanceof \IteratorAggregate) {
            $source = $source->getIterator();
        }

        return match (true) {
            is_array($source) => new \ArrayIterator($source),
            $source instanceof \Iterator => $source,
            default => new \IteratorIterator($source),
        };
    }

    /**
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return list<TSource>
     */
    private static function materialize(?iterable $source): array
    {
        $source = self::elements($source);
        if (is_array($source)) {
            return array_values($source);
        }
        $result = [];
        foreach ($source as $item) {
            $result[] = $item;
        }

        return $result;
    }

    /**
     * The only element (that matches) in an array, which is empty when there is none.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return array{}|array{TSource}
     */
    private static function only(?iterable $source, ?\Closure $predicate): array
    {
        // Stops at a second match, as LINQ does (so it ends on an endless sequence that has two).
        $match = [];
        foreach (self::elements($source) as $item) {
            if ($predicate === null || $predicate($item)) {
                if ($match !== []) {
                    throw new InvalidOperationException($predicate === null ? 'Sequence contains more than one element' : 'Sequence contains more than one matching element');
                }
                $match = [$item];
            }
        }

        return $match;
    }

    /**
     * The element at an index in an array, which is empty when there is none.
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return array{}|array{TSource}
     */
    private static function at(?iterable $source, int $index, bool $fromEnd): array
    {
        $items = $fromEnd ? self::materialize($source) : self::elements($source);
        if (is_array($items)) {
            $items = array_values($items);
            $index = $fromEnd ? count($items) - $index : $index;

            return $index >= 0 && $index < count($items) ? [$items[$index]] : [];
        }
        $i = 0;
        foreach ($index < 0 ? [] : $items as $item) {
            if ($i++ === $index) {
                return [$item];
            }
        }

        return [];
    }

    /**
     * @template TSource
     * @param iterable<TSource>|null $source
     * @param \Closure|IComparer<mixed>|null $selector
     * @param IComparer<mixed>|null $comparer
     */
    private static function extreme(?iterable $source, \Closure|IComparer|null $selector, int $direction, ?IComparer $comparer): mixed
    {
        // As .NET: nulls are skipped (int?, strings); no value at all gives null (see required()).
        $comparer = $selector instanceof IComparer ? $selector : $comparer;
        $compare = $comparer !== null ? Ordering::by($comparer) : null;
        $best = null;
        $found = false;
        foreach (self::elements($source) as $item) {
            $value = $selector instanceof \Closure ? $selector($item) : $item;
            if ($value === null) {
                continue;
            }
            if (!$found) {
                $best = $value;
                $found = true;
            } elseif ($compare === null && is_int($value) && is_int($best)) {
                $best = $direction > 0 ? max($best, $value) : min($best, $value);
            } elseif (($compare === null ? Op::compare($value, $best) : $compare($value, $best)) * $direction > 0) {
                $best = $value;
            }
        }

        return $best;
    }

    /**
     * @template TSource
     * @template TKey
     * @param iterable<TSource>|null $source
     * @param \Closure(TSource): TKey $keySelector
     * @param IComparer<TKey>|null $comparer
     * @return TSource|null
     */
    private static function extremeBy(?iterable $source, \Closure $keySelector, int $direction, ?IComparer $comparer): mixed
    {
        $compare = Ordering::by($comparer);
        $best = null;
        $bestKey = null;
        $found = false;
        foreach (self::elements($source) as $item) {
            $key = $keySelector($item);
            // As .NET: a null key is the first one only until there is another.
            if (!$found || ($key !== null && ($bestKey === null || $compare($key, $bestKey) * $direction > 0))) {
                [$best, $bestKey, $found] = [$item, $key, true];
            }
        }

        return $best;
    }

    /** @return array{\Closure|null, mixed} a predicate and a default value: FirstOrDefault(x => ...), FirstOrDefault(value) */
    private static function predicateOrDefault(mixed $predicate, mixed $defaultValue): array
    {
        return $predicate === null || $predicate instanceof \Closure ? [$predicate, $defaultValue] : [null, $predicate];
    }

    private static function none(?\Closure $predicate): InvalidOperationException
    {
        return new InvalidOperationException($predicate === null ? 'Sequence contains no elements' : 'Sequence contains no matching element');
    }

    private static function modified(): InvalidOperationException
    {
        return new InvalidOperationException('Collection was modified; enumeration operation may not execute.');
    }

    /** An element (or selected value) that Sum/Average add up: C# only sums numbers. */
    private static function number(mixed $value): int|float
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        if ($value === null) {
            return 0; // Sum over int? skips nulls
        }

        throw new InvalidCastException(sprintf("Unable to cast object of type '%s' to type 'System.Double'.", TypeName::of($value)));
    }

    /**
     * The elements, as an async sequence.
     *
     * @template TSource
     * @param iterable<TSource> $source
     * @return \SharpPhp\Runtime\System\Collections\Generic\IAsyncEnumerable<TSource>
     */
    public static function toAsyncEnumerable(iterable $source): \SharpPhp\Runtime\System\Collections\Generic\IAsyncEnumerable
    {
        return AsyncEnumerable::toAsyncEnumerable($source);
    }

    /**
     * Each element with its index: (0, a), (1, b), ...
     *
     * @template TSource
     * @param iterable<TSource>|null $source
     * @return iterable<mixed>
     * @sharp-return iterable<object{Index: int, Item: TSource}>
     */
    public static function index(?iterable $source): iterable
    {
        $source ??= throw new ArgumentNullException('source');

        return new Sequence(static function () use ($source): \Generator {
            $i = 0;
            foreach (self::read($source) as $item) {
                yield new \SharpPhp\Runtime\System\ValueTuple([$i++, $item]);
            }
        });
    }
}
