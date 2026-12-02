<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Linq;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\Ordering;
use SharpPhp\Runtime\System\Collections\Generic\IComparer;
use SharpPhp\Runtime\System\InvalidOperationException;

/**
 * System.Linq.IOrderedEnumerable<T>: what OrderBy and OrderByDescending return. It remembers how it
 * sorts, so that ThenBy and ThenByDescending sort the elements whose keys tie by further keys:
 *
 *   people.OrderBy(p => p.LastName).ThenBy(p => p.FirstName)
 *
 * Sorting is stable, as in LINQ: elements with equal keys keep their order. Deferred, as in LINQ: the
 * source is read and sorted when the result is enumerated, each time.
 *
 * @template T
 * @sharp-element T
 * @implements \IteratorAggregate<int, T>
 */
final class IOrderedEnumerable implements \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @use \SharpPhp\Runtime\System\Collections\Generic\EnumerableMethods<T> */
    use \SharpPhp\Runtime\System\Collections\Generic\EnumerableMethods;

    /**
     * @internal use OrderBy() or OrderByDescending()
     * @param iterable<T> $source
     * @param list<array{0: ?\Closure, 1: int, 2: IComparer<mixed>|null}> $keys key selectors (null: the element itself), directions (1 or -1) and comparers, the first one deciding first
     */
    public function __construct(private readonly iterable $source, private readonly array $keys)
    {
    }

    /**
     * @internal what OrderBy (direction 1) and OrderByDescending (direction -1) return
     * @template TSource
     * @param iterable<TSource> $source
     * @param IComparer<mixed>|null $comparer
     * @return IOrderedEnumerable<TSource>
     */
    public static function orderedBy(iterable $source, ?\Closure $keySelector, int $direction, ?IComparer $comparer = null): self
    {
        return new self($source, [[$keySelector, $direction, $comparer]]);
    }

    /**
     * Sorts the elements whose earlier keys are equal by one more key, ascending.
     *
     * @template TKey
     * @param (\Closure(T): TKey)|null $keySelector
     * @param IComparer<TKey>|null $comparer
     * @sharp-overload fn(\Closure(T): TKey $keySelector)
     * @sharp-overload fn(\Closure(T): TKey $keySelector, IComparer<TKey>|null $comparer)
     * @sharp-ordinal TKey $comparer
     * @return IOrderedEnumerable<T>
     */
    public function thenBy(?\Closure $keySelector = null, ?IComparer $comparer = null): self
    {
        return new self($this->source, [...$this->keys, [$keySelector, 1, $comparer]]);
    }

    /**
     * Sorts the elements whose earlier keys are equal by one more key, descending.
     *
     * @template TKey
     * @param (\Closure(T): TKey)|null $keySelector
     * @param IComparer<TKey>|null $comparer
     * @sharp-overload fn(\Closure(T): TKey $keySelector)
     * @sharp-overload fn(\Closure(T): TKey $keySelector, IComparer<TKey>|null $comparer)
     * @sharp-ordinal TKey $comparer
     * @return IOrderedEnumerable<T>
     */
    public function thenByDescending(?\Closure $keySelector = null, ?IComparer $comparer = null): self
    {
        return new self($this->source, [...$this->keys, [$keySelector, -1, $comparer]]);
    }

    /**
     * The elements, sorted now.
     *
     * @internal
     * @return list<T>
     */
    public function sequence(): array
    {
        $items = array_values(Enumerable::toArray($this->source));
        // Each key is computed once per element (a column per key), and the positions are sorted: less
        // memory than an array per element, and numbers and strings compare without Op::compare().
        $columns = [];
        $directions = [];
        $lowered = [];
        $compare = [];
        /** @var array<int, array<int, string>|null> $keys ICU's sort keys of a column of strings */
        $keys = [];
        foreach ($this->keys as $k => [$selector, $direction, $comparer]) {
            $column = $selector === null ? $items : array_map($selector, $items);
            // (Decimals: by numbers that order as they do.)
            if ($comparer === null && $column !== [] && reset($column) instanceof \SharpPhp\Runtime\System\Decimal) {
                $column = \SharpPhp\Runtime\System\Decimal::sortKeys($column) ?? $column;
            }
            $columns[$k] = $column;
            $directions[$k] = $direction;
            $compare[$k] = Ordering::by($comparer);
            $kind = $comparer === null ? self::kindOf($column) : 'mixed';
            if ($kind === 'string') {
                $keys[$k] = Op::sortKeys($column);
                $lowered[$k] = $keys[$k] !== null ? [] : array_map(static fn (mixed $s): string => mb_strtolower((string) (is_string($s) ? $s : '')), $column);
            } elseif ($kind === 'mixed') {
                $lowered[$k] = null;
            }
        }
        $order = array_keys($items);
        try {
            usort($order, static function (int $a, int $b) use ($columns, $directions, $lowered, $compare, $keys): int {
                foreach ($columns as $k => $column) {
                    if (!array_key_exists($k, $lowered)) {
                        $c = $column[$a] <=> $column[$b];                                   // numbers
                    } elseif (isset($keys[$k])) {
                        $c = strcmp($keys[$k][$a], $keys[$k][$b]) <=> 0;                    // strings, in ICU's order
                    } elseif ($lowered[$k] !== null) {
                        // As Op::compareStrings (strcmp, not <=>, which compares numeric strings as numbers).
                        $c = (strcmp($lowered[$k][$a], $lowered[$k][$b]) <=> 0)
                            ?: (strcmp(is_string($x = $column[$b]) ? $x : '', is_string($y = $column[$a]) ? $y : '') <=> 0);
                    } else {
                        $c = $compare[$k]($column[$a], $column[$b]) <=> 0;
                    }
                    if ($c !== 0) {
                        return $c * $directions[$k];
                    }
                }

                return $a <=> $b; // stable
            });
        } catch (\Throwable $e) {
            throw new InvalidOperationException('Failed to compare two elements in the array.', $e);
        }

        return array_map(static fn (int $i): mixed => $items[$i], $order);
    }

    /**
     * "number" when every key is an int or a float, "string" when every key is a string, else "mixed".
     *
     * @param array<mixed> $column
     */
    private static function kindOf(array $column): string
    {
        $numbers = true;
        $strings = true;
        foreach ($column as $value) {
            $numbers = $numbers && (is_int($value) || (is_float($value) && !is_nan($value)));
            $strings = $strings && is_string($value);
            if (!$numbers && !$strings) {
                return 'mixed';
            }
        }

        return $numbers ? 'number' : 'string';
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        return new \ArrayIterator($this->sequence());
    }

    /** LINQ's Count() and Count(x => ...), and PHP's count() (Countable). */
    public function count(?\Closure $predicate = null): int
    {
        return $predicate === null ? count(Enumerable::toArray($this->source)) : Enumerable::count($this->sequence(), $predicate);
    }

    /** @return list<T> */
    public function jsonSerialize(): array
    {
        return $this->sequence();
    }

    /** ordered.ToString(): the type name "System.Linq.OrderedEnumerable`2", without .NET's type arguments. */
    public function toString(): string
    {
        return 'System.Linq.OrderedEnumerable`2';
    }
}
