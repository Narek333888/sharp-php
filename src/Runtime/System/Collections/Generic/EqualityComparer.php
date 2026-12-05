<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\NotSupportedException;

/**
 * EqualityComparer<T>: the default equality of a type (its Equals()), one made of a function, and the base class of
 * equality comparers.
 *
 * @template T
 * @implements IEqualityComparer<T>
 * @sharp-inheritable
 */
abstract class EqualityComparer implements IEqualityComparer, \SharpPhp\Runtime\System\Collections\IEqualityComparer
{
    /** @var EqualityComparer<mixed>|null */
    private static ?self $default = null;

    /**
     * The equality of Equals().
     *
     * @sharp-property
     * @return EqualityComparer<T>
     */
    public static function getDefault(): self
    {
        /** @var EqualityComparer<T> */
        return self::$default ??= self::create(Op::equals(...), Op::hashCode(...));
    }

    /**
     * A comparer that asks $equals; without $getHashCode it cannot give hash codes (NotSupportedException).
     *
     * @param \Closure(T, T): bool $equals
     * @param \Closure(T): int|null $getHashCode
     * @sharp-overload fn(\Closure(T, T): bool $equals, \Closure(T): int $getHashCode = null)
     * @return EqualityComparer<T>
     */
    public static function create(\Closure $equals, ?\Closure $getHashCode = null): self
    {
        return new class ($equals, $getHashCode) extends EqualityComparer {
            /**
             * @param \Closure(mixed, mixed): bool $equals
             * @param \Closure(mixed): int|null $getHashCode
             */
            public function __construct(private readonly \Closure $equals, private readonly ?\Closure $getHashCode) {}

            public function equals(mixed $x, mixed $y): bool
            {
                return ($this->equals)($x, $y);
            }

            public function getHashCode(mixed $obj): int
            {
                return $this->getHashCode === null ? throw new NotSupportedException() : ($this->getHashCode)($obj);
            }

            public function toString(): string
            {
                return 'System.Collections.Generic.DelegateEqualityComparer`1';
            }
        };
    }

    /**
     * Whether the two values are equal.
     *
     * @param T $x
     * @param T $y
     * @sharp-param T|null $x
     * @sharp-param T|null $y
     */
    abstract public function equals(mixed $x, mixed $y): bool;

    /**
     * A hash code: the same one for equal values.
     *
     * @param T $obj
     */
    abstract public function getHashCode(mixed $obj): int;
}
