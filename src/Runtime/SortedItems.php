<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

use SharpPhp\Runtime\System\InvalidOperationException;

/**
 * Keys in order, with their values: what the sorted collections store. They sit in chunks of some hundred, so that
 * adding one moves few others; a copy (clone) shares the chunks until one is changed.
 *
 * @internal
 * @template TKey
 * @template TValue
 */
final class SortedItems
{
    private const int CHUNK = 512;

    public int $count = 0;

    public int $version = 0;

    /** @var list<non-empty-list<TKey>> */
    private array $keys = [];

    /** @var list<non-empty-list<TValue>> */
    private array $values = [];

    /** @param \Closure(mixed, mixed): int $compare */
    public function __construct(private readonly \Closure $compare)
    {
    }

    /**
     * Items made of unsorted keys, the first of equal ones.
     *
     * @template TNewKey
     * @param iterable<TNewKey> $keys
     * @param \Closure(mixed, mixed): int $compare
     * @return self<TNewKey, null>
     */
    public static function of(iterable $keys, \Closure $compare): self
    {
        $list = [];
        foreach ($keys as $key) {
            $list[] = $key;
        }
        usort($list, $compare);
        $distinct = [];
        foreach ($list as $key) {
            if ($distinct === [] || $compare($distinct[count($distinct) - 1], $key) !== 0) {
                $distinct[] = $key;
            }
        }

        return self::ofList($distinct, $compare);
    }

    /**
     * Items made of keys in the order in which they are.
     *
     * @template TNewKey
     * @param list<TNewKey> $keys
     * @param \Closure(mixed, mixed): int $compare
     * @return self<TNewKey, null>
     */
    public static function ofList(array $keys, \Closure $compare): self
    {
        /** @var self<TNewKey, null> $items */
        $items = new self($compare);
        foreach (array_chunk($keys, self::CHUNK) as $chunk) {
            $items->keys[] = $chunk;
            $items->values[] = array_fill(0, count($chunk), null);
        }
        $items->count = count($keys);

        return $items;
    }

    /** @param TKey $key */
    public function has(mixed $key): bool
    {
        return $this->locate($key)[2];
    }

    /**
     * The stored key equal to $key, and its value; null when there is none.
     *
     * @param TKey $key
     * @return array{TKey, TValue}|null
     */
    public function get(mixed $key): ?array
    {
        [$chunk, $position, $found] = $this->locate($key);

        return $found ? [$this->keys[$chunk][$position], $this->values[$chunk][$position]] : null;
    }

    /**
     * Adds a key; false when an equal one is there.
     *
     * @param TKey $key
     * @param TValue $value
     */
    public function add(mixed $key, mixed $value): bool
    {
        [$chunk, $position, $found] = $this->locate($key);
        if ($found) {
            return false;
        }
        $this->insert($chunk, $position, $key, $value);

        return true;
    }

    /**
     * Adds a key, or replaces the value of an equal one.
     *
     * @param TKey $key
     * @param TValue $value
     */
    public function set(mixed $key, mixed $value): void
    {
        [$chunk, $position, $found] = $this->locate($key);
        if ($found) {
            $this->values[$chunk][$position] = $value; // @phpstan-ignore assign.propertyType (a list stays one)
            $this->version++;
        } else {
            $this->insert($chunk, $position, $key, $value);
        }
    }

    /** @param TKey $key */
    public function remove(mixed $key): bool
    {
        [$chunk, $position, $found] = $this->locate($key);
        if ($found) {
            $this->cut($chunk, $position);
        }

        return $found;
    }

    /**
     * Inserts a key where the index says, for items in no order of their own.
     *
     * @param TKey $key
     * @param TValue $value
     */
    public function insertAt(int $index, mixed $key, mixed $value): void
    {
        if ($index === $this->count) {
            $chunk = max(0, count($this->keys) - 1);
            $this->insert($chunk, count($this->keys[$chunk] ?? []), $key, $value);
        } else {
            $this->insert(...[...$this->position($index), $key, $value]);
        }
    }

    /**
     * Replaces the key at an index.
     *
     * @param TKey $key
     */
    public function setAt(int $index, mixed $key): void
    {
        [$chunk, $position] = $this->position($index);
        $this->keys[$chunk][$position] = $key; // @phpstan-ignore assign.propertyType (a list stays one)
        $this->version++;
    }

    /** Removes the key at an index. */
    public function removeAt(int $index): void
    {
        [$chunk, $position] = $this->position($index);
        $this->cut($chunk, $position);
    }

    public function clear(): void
    {
        $this->keys = $this->values = [];
        $this->count = 0;
        $this->version++;
    }

    /**
     * How many keys are smaller than $key (or equal to it).
     *
     * @param TKey $key
     */
    public function rank(mixed $key, bool $orEqual = false): int
    {
        [$chunk, $position, $found] = $this->locate($key);
        $rank = $position + ($found && $orEqual ? 1 : 0);
        for ($i = 0; $i < $chunk; $i++) {
            $rank += count($this->keys[$i] ?? []);
        }

        return $rank;
    }

    /**
     * The index of a key, or the complement (~) of where it would be.
     *
     * @param TKey $key
     */
    public function indexOf(mixed $key): int
    {
        return $this->has($key) ? $this->rank($key) : ~$this->rank($key);
    }

    /**
     * The key at an index, and its value.
     *
     * @return array{TKey, TValue}
     */
    public function at(int $index): array
    {
        [$chunk, $position] = $this->position($index);

        return [$this->keys[$chunk][$position], $this->values[$chunk][$position]];
    }

    /**
     * The keys from one index to before another one.
     *
     * @return list<TKey>
     */
    public function keys(int $from = 0, ?int $to = null): array
    {
        return array_slice(array_merge(...$this->keys), $from, $to === null ? null : max(0, $to - $from));
    }

    /** @return list<TValue> */
    public function values(): array
    {
        return array_merge(...$this->values);
    }

    /**
     * Goes through the keys and values from one index to before another one; InvalidOperationException when there was
     * a change meanwhile.
     *
     * @return \Generator<TKey, TValue>
     */
    public function iterate(int $from = 0, ?int $to = null, bool $backwards = false): \Generator
    {
        $version = $this->version;
        $to ??= $this->count;
        $keys = $this->keys($from, $to);
        $values = array_slice($this->values(), $from, max(0, $to - $from));
        foreach ($backwards ? array_reverse($keys, true) : $keys as $i => $key) {
            yield $key => $values[$i];
            if ($version !== $this->version) {
                throw new InvalidOperationException('Collection was modified after the enumerator was instantiated.');
            }
        }
    }

    /**
     * Where a key is, or would be: the chunk, the position in it, and whether it is there.
     *
     * @param TKey $key
     * @return array{int, int, bool}
     */
    private function locate(mixed $key): array
    {
        $compare = $this->compare;
        $low = 0;
        $high = count($this->keys) - 1;
        // The last chunk whose first key is not greater.
        while ($low < $high) {
            $middle = ($low + $high + 1) >> 1;
            if ($compare($this->keys[$middle][0], $key) <= 0) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }
        $chunk = $this->keys[$low] ?? [];
        $left = 0;
        $right = count($chunk) - 1;
        while ($left <= $right) {
            $middle = ($left + $right) >> 1;
            $order = $compare($chunk[$middle], $key);
            if ($order === 0) {
                return [$low, $middle, true];
            }
            if ($order < 0) {
                $left = $middle + 1;
            } else {
                $right = $middle - 1;
            }
        }

        return [$low, $left, false];
    }

    /** @return array{int, int} the chunk and the position in it of an index */
    private function position(int $index): array
    {
        foreach ($this->keys as $i => $chunk) {
            if ($index < count($chunk)) {
                return [$i, $index];
            }
            $index -= count($chunk);
        }

        throw new \LogicException('An index of the items is expected.');
    }

    /**
     * @param TKey $key
     * @param TValue $value
     */
    private function insert(int $chunk, int $position, mixed $key, mixed $value): void
    {
        $this->count++;
        $this->version++;
        if (!isset($this->keys[$chunk])) {
            $this->keys = [[$key]];
            $this->values = [[$value]];

            return;
        }
        array_splice($this->keys[$chunk], $position, 0, [$key]);
        array_splice($this->values[$chunk], $position, 0, [$value]);
        if (count($this->keys[$chunk]) > self::CHUNK) {
            // Split, unless the keys come in order: then the full chunk stays and a new one begins.
            $at = $chunk === count($this->keys) - 1 && $position === self::CHUNK ? self::CHUNK : self::CHUNK >> 1;
            // (Both halves have keys: the chunk has more than CHUNK.)
            array_splice($this->keys, $chunk, 1, [array_slice($this->keys[$chunk], 0, $at), array_slice($this->keys[$chunk], $at)]); // @phpstan-ignore assign.propertyType
            array_splice($this->values, $chunk, 1, [array_slice($this->values[$chunk], 0, $at), array_slice($this->values[$chunk], $at)]); // @phpstan-ignore assign.propertyType
        }
    }

    private function cut(int $chunk, int $position): void
    {
        $this->count--;
        $this->version++;
        if (count($this->keys[$chunk]) === 1) {
            array_splice($this->keys, $chunk, 1);
            array_splice($this->values, $chunk, 1);

            return;
        }
        // A chunk of one is removed above.
        array_splice($this->keys[$chunk], $position, 1); // @phpstan-ignore assign.propertyType
        array_splice($this->values[$chunk], $position, 1); // @phpstan-ignore assign.propertyType
    }
}
