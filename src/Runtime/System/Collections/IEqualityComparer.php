<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections;

/**
 * System.Collections' IEqualityComparer: which objects are equal (Hashtable). EqualityComparer<T>.Default and the
 * StringComparers are ones.
 */
interface IEqualityComparer
{
    /**
     * Whether the two objects are equal.
     *
     * @sharp-param object|null $x
     * @sharp-param object|null $y
     */
    public function equals(mixed $x, mixed $y): bool;

    /** A hash code: the same one for equal objects. */
    public function getHashCode(mixed $obj): int;
}
