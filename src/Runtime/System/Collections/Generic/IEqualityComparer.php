<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

/**
 * IEqualityComparer<T>: which values are equal, for the keys of a Dictionary, the items of a HashSet and LINQ.
 *
 * @template-contravariant T
 */
interface IEqualityComparer
{
    /**
     * Whether the two values are equal.
     *
     * @param T $x
     * @param T $y
     * @sharp-param T|null $x
     * @sharp-param T|null $y
     */
    public function equals(mixed $x, mixed $y): bool;

    /**
     * A hash code: the same one for equal values.
     *
     * @param T $obj
     */
    public function getHashCode(mixed $obj): int;
}
