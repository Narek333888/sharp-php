<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;

/**
 * System.HashCode: the hash code of several values. As in .NET, only equal values' codes can be relied on.
 *
 * @sharp-struct
 */
final class HashCode
{
    private int $hash = 17;

    /** The hash code of the values together. */
    public static function combine(mixed ...$values): int
    {
        $hash = new self();
        foreach ($values as $value) {
            $hash->add($value);
        }

        return $hash->toHashCode();
    }

    /** Adds a value. */
    public function add(mixed $value): void
    {
        $this->hash = Op::narrow((($this->hash * 31) & 0xFFFFFFFF) + (Op::hashCode($value) & 0xFFFFFFFF), 'int');
    }

    /** The hash code of what was added. */
    public function toHashCode(): int
    {
        return $this->hash;
    }
}
