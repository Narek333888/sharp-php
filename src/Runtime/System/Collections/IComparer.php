<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections;

/**
 * System.Collections' IComparer: the order of two objects (ArrayList.Sort, Array.Sort). Comparer<T>.Default and the
 * StringComparers are ones.
 */
interface IComparer
{
    /** Negative when $x sorts before $y, positive when after it, 0 when they are equal in this order. */
    public function compare(mixed $x, mixed $y): int;
}
