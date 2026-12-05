<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Op;

/**
 * Comparer<T>: the default order of a type (its CompareTo()), one made of a Comparison<T>, and the base class of
 * comparers.
 *
 * @template T
 * @implements IComparer<T>
 * @sharp-inheritable
 */
abstract class Comparer implements IComparer, \SharpPhp\Runtime\System\Collections\IComparer
{
    /** @var Comparer<mixed>|null */
    private static ?self $default = null;

    /**
     * The order of CompareTo(): numbers by value, strings as string.Compare(), null first.
     *
     * @sharp-property
     * @return Comparer<T>
     */
    public static function getDefault(): self
    {
        /** @var Comparer<T> */
        return self::$default ??= self::create(Op::compare(...));
    }

    /**
     * A comparer that asks $comparison.
     *
     * @param \Closure(T, T): int $comparison
     * @return Comparer<T>
     */
    public static function create(\Closure $comparison): self
    {
        return new class ($comparison) extends Comparer {
            /** @param \Closure(mixed, mixed): int $comparison */
            public function __construct(private readonly \Closure $comparison) {}

            public function compare(mixed $x, mixed $y): int
            {
                return ($this->comparison)($x, $y);
            }

            public function toString(): string
            {
                return 'System.Collections.Generic.ComparisonComparer`1';
            }
        };
    }

    /**
     * Negative when $x sorts before $y, positive when after it, 0 when they are equal in this order.
     *
     * @param T $x
     * @param T $y
     * @sharp-param T|null $x
     * @sharp-param T|null $y
     */
    abstract public function compare(mixed $x, mixed $y): int;
}
