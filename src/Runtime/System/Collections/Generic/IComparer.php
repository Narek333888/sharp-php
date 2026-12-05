<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

/**
 * IComparer<T>: the order of values, for sorting and sorted collections.
 *
 * @template-contravariant T
 */
interface IComparer
{
    /**
     * Negative when $x sorts before $y, positive when after it, 0 when they are equal in this order.
     *
     * @param T $x
     * @param T $y
     * @sharp-param T|null $x
     * @sharp-param T|null $y
     */
    public function compare(mixed $x, mixed $y): int;
}
