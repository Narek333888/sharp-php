<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Buffers;

use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\TypeCheck;

/**
 * System.Buffers.ArrayPool<T>: arrays to rent and give back, so that code that needs many short-lived arrays does not
 * make new ones each time. Rent(n) gives an array of at least n elements (a power of two, at least 16), which may hold
 * what it held when it was returned unless Return(array, clearArray: true) cleared it.
 *
 * @template T
 */
class ArrayPool
{
    /** @var self<mixed>|null */
    private static ?self $shared = null;

    /** @var array<string, list<Array_<mixed>>> "type|length" => arrays given back */
    private array $buckets = [];

    final protected function __construct(private readonly int $maxArrayLength = 1048576, private readonly int $maxArraysPerBucket = 50)
    {
    }

    /**
     * The pool the whole program shares.
     *
     * @sharp-property
     * @return self<mixed>
     * @sharp-return ArrayPool<T>
     */
    public static function getShared(): self
    {
        return self::$shared ??= new self();
    }

    /**
     * A pool of its own, for arrays up to $maxArrayLength elements, keeping up to $maxArraysPerBucket of each size.
     *
     * @return self<mixed>
     * @sharp-return ArrayPool<T>
     */
    public static function create(int $maxArrayLength = 1048576, int $maxArraysPerBucket = 50): self
    {
        if ($maxArrayLength <= 0) {
            throw new ArgumentOutOfRangeException('maxArrayLength', $maxArrayLength, "maxArrayLength ('$maxArrayLength') must be a non-negative and non-zero value.");
        }
        if ($maxArraysPerBucket <= 0) {
            throw new ArgumentOutOfRangeException('maxArraysPerBucket', $maxArraysPerBucket, "maxArraysPerBucket ('$maxArraysPerBucket') must be a non-negative and non-zero value.");
        }

        return new self($maxArrayLength, $maxArraysPerBucket);
    }

    /**
     * An array of at least $minimumLength elements.
     *
     * @sharp-type T $type
     * @return Array_<T>
     * @sharp-return T[]
     */
    public function rent(int $minimumLength, ?string $type = null): Array_
    {
        if ($minimumLength < 0) {
            throw new ArgumentOutOfRangeException('minimumLength', $minimumLength, "minimumLength ('$minimumLength') must be a non-negative value.");
        }
        if ($minimumLength === 0) {
            return new Array_([], $type);
        }
        $length = max(16, 1 << (int) ceil(log($minimumLength, 2)));
        if ($length > $this->maxArrayLength) {
            $length = $minimumLength; // too large to pool: a new array of the size asked
        }
        $key = ($type ?? 'mixed') . '|' . $length;
        if (($this->buckets[$key] ?? []) !== []) {
            /** @var Array_<T> $array */
            $array = array_pop($this->buckets[$key]);

            return $array;
        }

        /** @var Array_<T> $array */
        $array = new Array_(array_fill(0, $length, TypeCheck::defaultOf($type)), $type);

        return $array;
    }

    /**
     * Gives an array back; with $clearArray, its elements are set to their default first.
     *
     * @param Array_<T>|null $array
     * @sharp-param T[] $array
     */
    public function return(?Array_ $array, bool $clearArray = false): void
    {
        if ($array === null) {
            throw new ArgumentNullException('array');
        }
        $length = count($array->items);
        if ($length === 0 || ($length & ($length - 1)) !== 0 || $length < 16) {
            if ($length > $this->maxArrayLength) {
                return; // not one of the pool's
            }
            throw new ArgumentException('The buffer is not associated with this pool and may not be returned to it.', 'array');
        }
        if ($clearArray) {
            Array_::clear($array);
        }
        $key = ($array->of ?? 'mixed') . '|' . $length;
        if (count($this->buckets[$key] ?? []) < $this->maxArraysPerBucket) {
            $this->buckets[$key][] = $array;
        }
    }
}
