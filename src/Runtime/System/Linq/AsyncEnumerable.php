<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Linq;

use SharpPhp\Runtime\AsyncSequence;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Collections\Generic\IAsyncEnumerable;
use SharpPhp\Runtime\System\Collections\Generic\List_;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\System\Threading\Tasks\Task;

/**
 * System.Linq.AsyncEnumerable: LINQ of async sequences, as in .NET 10.
 *
 *   await foreach (var x in ReadAsync().Where(x => x > 0).Take(3)) ...
 *   var all = await ReadAsync().ToListAsync();
 */
final class AsyncEnumerable
{
    /**
     * The elements the predicate accepts.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @param \Closure(TSource, int): bool $predicate
     * @return IAsyncEnumerable<TSource>
     */
    public static function where(IAsyncEnumerable $source, \Closure $predicate): IAsyncEnumerable
    {
        return new AsyncSequence(static function () use ($source, $predicate): \Generator {
            $i = 0;
            foreach (AsyncSequence::iterate($source) as $item) {
                if ($predicate($item, $i++)) {
                    yield $item;
                }
            }
        });
    }

    /**
     * Each element changed by the selector.
     *
     * @template TSource
     * @template TResult
     * @param IAsyncEnumerable<TSource> $source
     * @param \Closure(TSource, int): TResult $selector
     * @return IAsyncEnumerable<TResult>
     */
    public static function select(IAsyncEnumerable $source, \Closure $selector): IAsyncEnumerable
    {
        return new AsyncSequence(static function () use ($source, $selector): \Generator {
            $i = 0;
            foreach (AsyncSequence::iterate($source) as $item) {
                yield $selector($item, $i++);
            }
        });
    }

    /**
     * The elements of the sequences that the selector gives.
     *
     * @template TSource
     * @template TResult
     * @param IAsyncEnumerable<TSource> $source
     * @param \Closure(TSource): iterable<TResult> $selector
     * @return IAsyncEnumerable<TResult>
     */
    public static function selectMany(IAsyncEnumerable $source, \Closure $selector): IAsyncEnumerable
    {
        return new AsyncSequence(static function () use ($source, $selector): \Generator {
            foreach (AsyncSequence::iterate($source) as $item) {
                $inner = $selector($item);
                foreach ($inner instanceof IAsyncEnumerable ? AsyncSequence::iterate($inner) : $inner as $element) {
                    yield $element;
                }
            }
        });
    }

    /**
     * The first $count elements.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @return IAsyncEnumerable<TSource>
     */
    public static function take(IAsyncEnumerable $source, int $count): IAsyncEnumerable
    {
        return new AsyncSequence(static function () use ($source, $count): \Generator {
            if ($count <= 0) {
                return;
            }
            foreach (AsyncSequence::iterate($source) as $item) {
                yield $item;
                if (--$count === 0) {
                    return;
                }
            }
        });
    }

    /**
     * The elements after the first $count.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @return IAsyncEnumerable<TSource>
     */
    public static function skip(IAsyncEnumerable $source, int $count): IAsyncEnumerable
    {
        return new AsyncSequence(static function () use ($source, $count): \Generator {
            foreach (AsyncSequence::iterate($source) as $item) {
                if ($count-- <= 0) {
                    yield $item;
                }
            }
        });
    }

    /**
     * The elements while the predicate accepts them.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @param \Closure(TSource): bool $predicate
     * @return IAsyncEnumerable<TSource>
     */
    public static function takeWhile(IAsyncEnumerable $source, \Closure $predicate): IAsyncEnumerable
    {
        return new AsyncSequence(static function () use ($source, $predicate): \Generator {
            foreach (AsyncSequence::iterate($source) as $item) {
                if (!$predicate($item)) {
                    return;
                }
                yield $item;
            }
        });
    }

    /**
     * Each element once.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @return IAsyncEnumerable<TSource>
     */
    public static function distinct(IAsyncEnumerable $source): IAsyncEnumerable
    {
        return new AsyncSequence(static function () use ($source): \Generator {
            $seen = [];
            foreach (AsyncSequence::iterate($source) as $item) {
                $key = serialize(\SharpPhp\Runtime\Op::hashCode($item)) . \SharpPhp\Runtime\Op::str($item);
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    yield $item;
                }
            }
        });
    }

    /**
     * The elements of a sequence, as an async one.
     *
     * @template TSource
     * @param iterable<TSource> $source
     * @return IAsyncEnumerable<TSource>
     */
    public static function toAsyncEnumerable(iterable $source): IAsyncEnumerable
    {
        return new AsyncSequence(static function () use ($source): \Generator {
            yield from (static fn(): \Generator => yield from $source)();
        });
    }

    /**
     * All the elements, in a list.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @return Task<mixed>
     * @sharp-return ValueTask<List_<TSource>>
     */
    public static function toListAsync(IAsyncEnumerable $source, mixed $cancellationToken = null): Task
    {
        return Task::async(static fn(): List_ => new List_(self::all($source)));
    }

    /**
     * All the elements, in an array.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @return Task<mixed>
     * @sharp-return ValueTask<TSource[]>
     */
    public static function toArrayAsync(IAsyncEnumerable $source, mixed $cancellationToken = null): Task
    {
        return Task::async(static fn(): Array_ => new Array_(self::all($source)));
    }

    /**
     * The number of elements, or of those the predicate accepts.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @param (\Closure(TSource): bool)|null $predicate
     * @return Task<mixed>
     * @sharp-return ValueTask<int>
     */
    public static function countAsync(IAsyncEnumerable $source, ?\Closure $predicate = null): Task
    {
        return Task::async(static fn(): int => count(array_filter(self::all($source), $predicate ?? static fn(): bool => true)));
    }

    /**
     * Whether there is an element, or one the predicate accepts.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @param (\Closure(TSource): bool)|null $predicate
     * @return Task<mixed>
     * @sharp-return ValueTask<bool>
     */
    public static function anyAsync(IAsyncEnumerable $source, ?\Closure $predicate = null): Task
    {
        return Task::async(static function () use ($source, $predicate): bool {
            foreach (AsyncSequence::iterate($source) as $item) {
                if ($predicate === null || $predicate($item)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * Whether the predicate accepts every element.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @param \Closure(TSource): bool $predicate
     * @return Task<mixed>
     * @sharp-return ValueTask<bool>
     */
    public static function allAsync(IAsyncEnumerable $source, \Closure $predicate): Task
    {
        return Task::async(static function () use ($source, $predicate): bool {
            foreach (AsyncSequence::iterate($source) as $item) {
                if (!$predicate($item)) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * The first element, or the first the predicate accepts; InvalidOperationException when there is none.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @param (\Closure(TSource): bool)|null $predicate
     * @return Task<mixed>
     * @sharp-return ValueTask<TSource>
     */
    public static function firstAsync(IAsyncEnumerable $source, ?\Closure $predicate = null): Task
    {
        return Task::async(static function () use ($source, $predicate): mixed {
            foreach (AsyncSequence::iterate($source) as $item) {
                if ($predicate === null || $predicate($item)) {
                    return $item;
                }
            }

            throw new InvalidOperationException($predicate === null ? 'Sequence contains no elements' : 'Sequence contains no matching element');
        });
    }

    /**
     * The first element, or the first the predicate accepts; the default when there is none.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @param (\Closure(TSource): bool)|null $predicate
     * @return Task<mixed>
     * @sharp-return ValueTask<TSource>
     */
    public static function firstOrDefaultAsync(IAsyncEnumerable $source, ?\Closure $predicate = null): Task
    {
        return Task::async(static function () use ($source, $predicate): mixed {
            foreach (AsyncSequence::iterate($source) as $item) {
                if ($predicate === null || $predicate($item)) {
                    return $item;
                }
            }

            return null;
        });
    }

    /**
     * The last element; InvalidOperationException when there is none.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @return Task<mixed>
     * @sharp-return ValueTask<TSource>
     */
    public static function lastAsync(IAsyncEnumerable $source): Task
    {
        return Task::async(static function () use ($source): mixed {
            $all = self::all($source);

            return $all !== [] ? $all[count($all) - 1] : throw new InvalidOperationException('Sequence contains no elements');
        });
    }

    /**
     * The sum of the elements, or of what the selector gives.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @param (\Closure(TSource): (int|float))|null $selector
     * @return Task<mixed>
     * @sharp-return ValueTask<TSource>
     */
    public static function sumAsync(IAsyncEnumerable $source, ?\Closure $selector = null): Task
    {
        return Task::async(static fn(): int|float => array_sum(array_map($selector ?? static fn(mixed $x): mixed => $x, self::all($source))));
    }

    /**
     * Whether an element equals the value.
     *
     * @template TSource
     * @param IAsyncEnumerable<TSource> $source
     * @return Task<mixed>
     * @sharp-return ValueTask<bool>
     */
    public static function containsAsync(IAsyncEnumerable $source, mixed $value): Task
    {
        return Task::async(static function () use ($source, $value): bool {
            foreach (AsyncSequence::iterate($source) as $item) {
                if (\SharpPhp\Runtime\Op::equals($item, $value)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * The elements combined, from the seed.
     *
     * @template TSource
     * @template TAccumulate
     * @param IAsyncEnumerable<TSource> $source
     * @param TAccumulate $seed
     * @param \Closure(TAccumulate, TSource): TAccumulate $func
     * @return Task<mixed>
     * @sharp-return ValueTask<TAccumulate>
     */
    public static function aggregateAsync(IAsyncEnumerable $source, mixed $seed, \Closure $func): Task
    {
        return Task::async(static function () use ($source, $seed, $func): mixed {
            foreach (AsyncSequence::iterate($source) as $item) {
                $seed = $func($seed, $item);
            }

            return $seed;
        });
    }

    /**
     * @param IAsyncEnumerable<mixed> $source
     * @return list<mixed>
     */
    private static function all(IAsyncEnumerable $source): array
    {
        $items = [];
        foreach (AsyncSequence::iterate($source) as $item) {
            $items[] = $item;
        }

        return $items;
    }
}
