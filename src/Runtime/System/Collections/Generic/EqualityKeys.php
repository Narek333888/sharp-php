<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\StringComparer;

/**
 * How HashSet and Dictionary find a value, as .NET's EqualityComparer<T>.Default does: numbers, strings,
 * bools and enums by value; objects with their own GetHashCode() (records, structs, DateTime, Guid,
 * TimeSpan, classes that override it) by Equals() among those with the same hash code; other objects
 * by identity. A comparer may say it otherwise.
 *
 * Each value has a string key (Op::key()); an object compared by Equals() gets the key of an equal
 * stored one, or a new key "h:<hash code>:<object id>", listed under its hash code.
 *
 * @internal
 */
trait EqualityKeys
{
    /** @var array<int, list<string>> hash code => the keys stored under it */
    private array $hashBuckets = [];

    /** @var IEqualityComparer<mixed>|null the comparer, when it compares otherwise than the default one */
    private ?IEqualityComparer $comparer = null;

    /** @var IEqualityComparer<mixed>|null the comparer the collection was made with */
    private ?IEqualityComparer $givenComparer = null;

    /** The values that a comparer found in no bucket so far: each gets a key of its own. */
    private int $unequal = 0;

    /** The stored value a key stands for (HashSet: the item; Dictionary: the key). */
    abstract private function storedAt(string $key): mixed;

    /** The key of $value: the one of an equal stored value, else a key it could be stored under. */
    private function keyOf(mixed $value): string
    {
        if ($this->comparer !== null) {
            return $this->comparerKeyOf($value, $this->comparer);
        }
        // The common keys first, without a call.
        if (is_int($value)) {
            return 'i:' . $value;
        }
        if (is_string($value)) {
            return 's:' . $value;
        }
        $key = Op::key($value);
        if ($key !== null) {
            return $key;
        }
        $hash = Op::hashCode($value);
        foreach ($this->hashBuckets[$hash] ?? [] as $candidate) {
            if (Op::equals($this->storedAt($candidate), $value)) {
                return $candidate;
            }
        }

        return 'h:' . $hash . ':' . (is_object($value) ? spl_object_id($value) : 0);
    }

    /** @param IEqualityComparer<mixed> $comparer */
    private function comparerKeyOf(mixed $value, IEqualityComparer $comparer): string
    {
        if ($comparer instanceof StringComparer) {
            return (string) Op::key($comparer->keyOf($value));
        }
        $hash = $value === null ? 0 : $comparer->getHashCode($value);
        foreach ($this->hashBuckets[$hash] ?? [] as $candidate) {
            if ($comparer->equals($this->storedAt($candidate), $value)) {
                return $candidate;
            }
        }

        return 'h:' . $hash . ':' . ++$this->unequal;
    }

    /** @param IEqualityComparer<mixed>|null $comparer */
    private function compareWith(?IEqualityComparer $comparer): void
    {
        $this->givenComparer = $comparer;
        $default = $comparer === null || $comparer === EqualityComparer::getDefault() || ($comparer instanceof StringComparer && $comparer->isExact());
        $this->comparer = $default ? null : $comparer;
    }

    /** After a value was stored under a new key. */
    private function keyAdded(string $key): void
    {
        if (str_starts_with($key, 'h:')) {
            $this->hashBuckets[(int) explode(':', $key, 3)[1]][] = $key;
        }
    }

    /** After the value of a key was removed. */
    private function keyRemoved(string $key): void
    {
        if (!str_starts_with($key, 'h:')) {
            return;
        }
        $hash = (int) explode(':', $key, 3)[1];
        $bucket = array_values(array_filter($this->hashBuckets[$hash] ?? [], static fn (string $k): bool => $k !== $key));
        if ($bucket === []) {
            unset($this->hashBuckets[$hash]);
        } else {
            $this->hashBuckets[$hash] = $bucket;
        }
    }
}
