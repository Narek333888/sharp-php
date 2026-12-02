<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;

/**
 * Keys with their values by hash code, in the order of the hash codes: what the immutable dictionaries and sets store. A
 * copy (clone) shares most of it.
 *
 * @internal
 * @template TKey
 * @template TValue
 */
final class HashItems
{
    public int $count = 0;

    public int $version = 0;

    /** @var SortedItems<int, non-empty-list<array{TKey, TValue}>> */
    private SortedItems $buckets;

    /** @param IEqualityComparer<TKey>|null $comparer */
    public function __construct(public readonly ?IEqualityComparer $comparer = null)
    {
        $this->buckets = new SortedItems(static fn (mixed $a, mixed $b): int => $a <=> $b);
    }

    public function __clone()
    {
        $this->buckets = clone $this->buckets;
    }

    /**
     * The stored key equal to $key, and its value; null when there is none.
     *
     * @param TKey $key
     * @return array{TKey, TValue}|null
     */
    public function get(mixed $key): ?array
    {
        foreach ($this->buckets->get($this->hash($key))[1] ?? [] as $entry) {
            if ($this->same($entry[0], $key)) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Adds a key, or replaces the value of an equal one.
     *
     * @param TKey $key
     * @param TValue $value
     */
    public function set(mixed $key, mixed $value): void
    {
        $hash = $this->hash($key);
        $bucket = $this->buckets->get($hash)[1] ?? [];
        $this->version++;
        foreach ($bucket as $i => $entry) {
            if ($this->same($entry[0], $key)) {
                $bucket[$i] = [$entry[0], $value];
                $this->buckets->set($hash, $bucket);

                return;
            }
        }
        $bucket[] = [$key, $value];
        $this->buckets->set($hash, $bucket);
        $this->count++;
    }

    /**
     * Adds a key; false when an equal one is there with an equal value, ArgumentException when with another.
     *
     * @param TKey $key
     * @param TValue $value
     */
    public function add(mixed $key, mixed $value): bool
    {
        $entry = $this->get($key);
        if ($entry === null) {
            $this->set($key, $value);

            return true;
        }

        return Op::equals($entry[1], $value) ? false : throw new ArgumentException("An element with the same key but a different value already exists. Key: '" . Op::str($key) . "'");
    }

    /** @param TKey $key */
    public function remove(mixed $key): bool
    {
        $hash = $this->hash($key);
        $bucket = $this->buckets->get($hash)[1] ?? [];
        foreach ($bucket as $i => $entry) {
            if ($this->same($entry[0], $key)) {
                unset($bucket[$i]);
                if ($bucket === []) {
                    $this->buckets->remove($hash);
                } else {
                    $this->buckets->set($hash, array_values($bucket));
                }
                $this->count--;
                $this->version++;

                return true;
            }
        }

        return false;
    }

    public function clear(): void
    {
        $this->buckets->clear();
        $this->count = 0;
        $this->version++;
    }

    /** @return list<array{TKey, TValue}> */
    public function entries(): array
    {
        return array_merge(...$this->buckets->values());
    }

    private function hash(mixed $key): int
    {
        return $key === null ? 0 : ($this->comparer === null ? Op::hashCode($key) : $this->comparer->getHashCode($key));
    }

    private function same(mixed $a, mixed $b): bool
    {
        return $this->comparer === null ? Op::equals($a, $b) : $this->comparer->equals($a, $b);
    }
}
