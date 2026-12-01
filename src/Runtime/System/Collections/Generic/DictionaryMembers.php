<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\Linq\Enumerable;

/**
 * What every dictionary of the runtime library is for PHP code: an array by its keys, countable, and JSON.
 *
 * @internal
 * @template TKey
 * @template TValue
 */
trait DictionaryMembers
{
    /** @use EnumerableMethods<KeyValuePair<TKey, TValue>> */
    use EnumerableMethods;

    /**
     * LINQ's Count() and Count(x => ...), and Countable's count() (PHP method names ignore case,
     * so the two must be one method).
     *
     * @sharp-return int
     * @return int<0, max>
     */
    public function count(?\Closure $predicate = null): int
    {
        return $predicate === null ? max(0, $this->Count) : Enumerable::count($this, $predicate);
    }

    /** PHP's isset(dict[key]): whether the key is there, as dict.ContainsKey(key). */
    public function offsetExists(mixed $offset): bool
    {
        return $this->containsKey($offset);
    }

    /** PHP's unset(dict[key]): removes the entry, as dict.Remove(key). */
    public function offsetUnset(mixed $offset): void
    {
        $this->remove($offset);
    }

    /** json_encode() (and Laravel's JSON responses) write a JSON object: {"key": value, ...}. */
    public function jsonSerialize(): \stdClass
    {
        $object = new \stdClass();
        foreach ($this as $pair) {
            $object->{Op::str($pair->Key)} = $pair->Value;
        }

        return $object;
    }
}
