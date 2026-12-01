<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Op;

/**
 * System.Collections.Generic.KeyValuePair<TKey, TValue>
 * Supports deconstruction: foreach (var (key, value) in dictionary)
 *
 * @template TKey
 * @template TValue
 * @sharp-struct
 * @implements \ArrayAccess<int, mixed> kv[0] is the key, kv[1] the value
 */
final class KeyValuePair implements \ArrayAccess
{
    /**
     * @param TKey $key
     * @param TValue $value
     */
    public function __construct(
        /** @var TKey */
        public readonly mixed $Key,
        /** @var TValue */
        public readonly mixed $Value,
    ) {
    }

    /**
     * A pair of a key and a value.
     *
     * @template TNewKey
     * @template TNewValue
     * @param TNewKey $key
     * @param TNewValue $value
     * @return KeyValuePair<TNewKey, TNewValue>
     */
    public static function create(mixed $key, mixed $value): self
    {
        return new self($key, $value);
    }

    /**
     * Gives the key and the value.
     *
     * @param-out TKey $key
     * @param-out TValue $value
     */
    public function deconstruct(mixed &$key, mixed &$value): void
    {
        $key = $this->Key;
        $value = $this->Value;
    }

    /** Whether the other is a pair of an equal key and an equal value. */
    public function equals(mixed $other): bool
    {
        return $other instanceof self && Op::equals($this->Key, $other->Key) && Op::equals($this->Value, $other->Value);
    }

    /** A hash code: the same one for equal pairs. */
    public function getHashCode(): int
    {
        return Op::hashCode([$this->Key, $this->Value]);
    }

    /** pair.ToString(): "[key, value]", as in .NET. */
    public function toString(): string
    {
        return '[' . Op::str($this->Key) . ', ' . Op::str($this->Value) . ']';
    }

    /** PHP's isset(pair[i]): true for 0 (the Key) and 1 (the Value), the positions deconstruction reads. */
    public function offsetExists(mixed $offset): bool
    {
        return $offset === 0 || $offset === 1;
    }

    /** pair[0] is the Key, pair[1] (or any other offset) the Value: what foreach (var (key, value) in dict) reads. */
    public function offsetGet(mixed $offset): mixed
    {
        return $offset === 0 ? $this->Key : $this->Value;
    }

    /** pair[i] = value: not allowed (PHP's LogicException), a KeyValuePair is immutable as in .NET. */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('KeyValuePair is immutable.');
    }

    /** PHP's unset(pair[i]): not allowed (PHP's LogicException), a KeyValuePair is immutable as in .NET. */
    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('KeyValuePair is immutable.');
    }
}
