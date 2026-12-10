<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Bounds;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\Ordering;
use SharpPhp\Runtime\System\Collections\Generic\IComparer;
use SharpPhp\Runtime\System\Collections\IComparer as NonGenericComparer;
use SharpPhp\Runtime\System\Collections\Generic\List_;
use SharpPhp\Runtime\System\Collections\ObjectModel\ReadOnlyCollection;

/**
 * An array (int[], string[,]), as .NET's System.Array: an object of fixed length that variables share. Its elements
 * are in $items, in row-major order for an array of several dimensions; compiled code reads and writes them there.
 *
 * PHP code can use one like an array ($a[0], count($a), foreach) and gets the PHP array with toPhp().
 *
 * @template T
 * @implements \ArrayAccess<int, T>
 * @implements \IteratorAggregate<int, T>
 *
 * @sharp-nongeneric ICollection, IList
 */
final class Array_ implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable, ICloneable
{
    /** The longest array .NET allows. */
    public const int MaxLength = 0x7FFFFFC7;

    /** The number of elements, in all dimensions. */
    public int $Length {
        get => count($this->items);
    }

    /** The number of elements, as a long. */
    public int $LongLength {
        get => count($this->items);
    }

    /** The number of dimensions: 1 for int[], 2 for int[,]. */
    public int $Rank {
        get => $this->lengths === null ? 1 : count($this->lengths);
    }

    /** Always true: an array has a fixed length. */
    public bool $IsFixedSize {
        get => true;
    }

    public bool $IsReadOnly {
        get => false;
    }

    public bool $IsSynchronized {
        get => false;
    }

    /**
     * @internal compiled code makes arrays
     * @param array<int, T> $items
     * @param string|null $of the C# type of the elements ("int", "App\Person", "int[]"); null when it is not known
     * @param non-empty-list<int>|null $lengths the length of each dimension, when there are several
     */
    public function __construct(
        /**
         * @internal
         * @var array<int, T>
         */
        public array $items = [],
        /** @internal */
        public readonly ?string $of = null,
        /**
         * @internal
         * @var non-empty-list<int>|null
         */
        public readonly ?array $lengths = null,
    ) {}

    /**
     * new int[2, 3]: an array of several dimensions.
     *
     * @internal
     * @param non-empty-list<int> $lengths
     * @param \Closure(): mixed|null $make makes each element, for one that is an object of its own (a struct)
     * @return self<mixed>
     */
    public static function multi(array $lengths, mixed $default, ?string $of, ?\Closure $make = null): self
    {
        $count = 1;
        foreach ($lengths as $length) {
            $count *= Op::arraySize($length);
        }
        $items = array_fill(0, $count, $default);

        return new self($make === null ? $items : array_map(static fn(): mixed => $make(), $items), $of, $lengths);
    }

    /**
     * The array of a PHP array; null stays null.
     *
     * @internal
     * @param array<mixed>|null $items
     * @return self<mixed>|null
     */
    public static function of(?array $items, ?string $of = null): ?self
    {
        if ($items === null) {
            return null;
        }
        $items = array_values($items);
        if ($of !== null && str_ends_with($of, '[]')) {
            $inner = substr($of, 0, -2);
            $items = array_map(static fn(mixed $item): mixed => is_array($item) ? self::of($item, $inner) : $item, $items);
        } elseif ($of === 'string') {
            $items = array_map(static fn(mixed $item): mixed => is_int($item) ? (string) $item : $item, $items);
        }

        return new self($items, $of);
    }

    /**
     * The array a call of compiled code passed to params as it is (Sum(numbers), Sum(null)), for the method's
     * params(); see spread().
     *
     * @var self<mixed>|null
     */
    private static ?self $spread = null;

    private static bool $spreading = false;

    /**
     * Sum(numbers) of Sum(params int[] xs): the elements, which PHP passes to the variadic parameter, and the
     * array itself (or null) kept for the method's params(), which takes it back: the method gets the caller's
     * array, as in C#. A method of PHP code gets the elements.
     *
     * @internal compiled code passes params arrays
     * @param self<mixed>|null $array
     * @return array<int, mixed>
     */
    public static function spread(?self $array): array
    {
        self::$spread = $array;
        self::$spreading = true;

        return $array === null ? [] : $array->items;
    }

    /**
     * The params array of a method compiled from C#, its first statement: the array the call passed as it is
     * (spread()), when the elements are its elements, or a new array of the elements.
     *
     * @internal compiled code takes params arrays
     * @param array<int, mixed> $elements
     * @param string|null $of the C# type of the elements
     * @return self<mixed>|null
     */
    public static function params(array $elements, ?string $of = null): ?self
    {
        if (self::$spreading) {
            $array = self::$spread;
            self::$spreading = false;
            self::$spread = null;
            if ($array === null ? $elements === [] : $elements === $array->items) {
                return $array;
            }
        }

        return new self($elements, $of);
    }

    /**
     * Func<int[], int> f = Sum of Sum(params int[] xs): the method as a delegate that passes its last argument, the
     * params array, as it is (spread()), or, for a method of the runtime library, as its elements (elements()).
     *
     * @internal compiled code makes delegates
     * @param string|array<int, mixed>|null $ifNull see elements(); null for a method compiled from C#
     */
    public static function delegate(\Closure $method, string|array|null $ifNull = null): \Closure
    {
        return static function (mixed ...$args) use ($method, $ifNull): mixed {
            $array = array_pop($args);
            if ($array !== null && !$array instanceof self) {
                throw new InvalidCastException('Unable to cast object of type \'' . get_debug_type($array) . '\' to an array.');
            }

            return $method(...$args, ...($ifNull === null ? self::spread($array) : self::elements($array, $ifNull)));
        };
    }

    /**
     * string.Join(",", values) of a values array, which a method of the runtime library takes as its variadic
     * elements: what .NET's method does with a null array, an ArgumentNullException of the parameter named
     * $ifNull or the elements $ifNull ([] where null is no elements, as text.Trim(null) has it).
     *
     * @internal compiled code passes params arrays
     * @param self<mixed>|null $array
     * @param string|array<int, mixed> $ifNull
     * @return array<int, mixed>
     */
    public static function elements(?self $array, string|array $ifNull): array
    {
        if ($array !== null) {
            return $array->items;
        }
        if (is_string($ifNull)) {
            throw new ArgumentNullException($ifNull);
        }

        return $ifNull;
    }

    /**
     * A byte[] of the bytes of a PHP string.
     *
     * @internal
     * @return self<int>
     */
    public static function bytes(string $bytes): self
    {
        /** @var list<int> $items */
        $items = array_values(unpack('C*', $bytes) ?: []);

        return new self($items, 'byte');
    }

    /**
     * The PHP array, with the arrays in it as PHP arrays too.
     *
     * @return array<mixed>
     */
    public function toPhp(): array
    {
        $items = array_map(static fn(mixed $item): mixed => $item instanceof self ? $item->toPhp() : $item, $this->items);
        foreach (array_reverse(array_slice($this->lengths ?? [], 1)) as $length) {
            $items = $length > 0 ? array_chunk($items, $length) : [];
        }

        return $items;
    }

    /**
     * Whether it is an array of $of ("int", "App\Person"), as "is" asks: the same value type, or a class that converts.
     *
     * @internal
     */
    public function isOf(string $of, int $rank = 1): bool
    {
        if ($rank !== $this->Rank) {
            return false;
        }
        if ($this->of === null || $of === 'mixed' || $of === $this->of) {
            return true;
        }

        return (class_exists($of) || interface_exists($of)) && is_a($this->of, $of, true);
    }

    /**
     * Where the element of several dimensions is in $items; IndexOutOfRangeException outside them.
     *
     * @internal
     */
    public function at(int ...$indexes): int
    {
        $position = 0;
        foreach ($this->lengths ?? [count($this->items)] as $dimension => $length) {
            $index = $indexes[$dimension] ?? -1;
            if ($index < 0 || $index >= $length) {
                throw new IndexOutOfRangeException();
            }
            $position = $position * $length + $index;
        }

        return $position;
    }

    /** The length of a dimension: 0 is the first one. */
    public function getLength(int $dimension): int
    {
        return ($this->lengths ?? [count($this->items)])[$dimension] ?? throw new IndexOutOfRangeException('Array does not have that many dimensions.');
    }

    /** The length of a dimension, as a long. */
    public function getLongLength(int $dimension): int
    {
        return $this->getLength($dimension);
    }

    /** The last index of a dimension. */
    public function getUpperBound(int $dimension): int
    {
        return $this->getLength($dimension) - 1;
    }

    /** The first index of a dimension: 0. */
    public function getLowerBound(int $dimension): int
    {
        $this->getLength($dimension);

        return 0;
    }

    /**
     * The element at an index (one for each dimension).
     *
     * @sharp-null-params indices
     */
    public function getValue(int ...$indices): mixed
    {
        return $this->items[$this->at(...$indices)];
    }

    /**
     * Sets the element at an index (one for each dimension).
     *
     * @sharp-null-params indices
     */
    public function setValue(mixed $value, int ...$indices): void
    {
        $this->items[$this->at(...$indices)] = $value;
    }

    /**
     * array[index] = value of an array of a reference type: ArrayTypeMismatchException for a value that an array of a
     * more derived type does not hold (object[] o = new string[1]; o[0] = 5;), as in .NET.
     *
     * @internal
     */
    public function store(int $index, mixed $value): mixed
    {
        if ($index < 0 || $index >= count($this->items)) {
            throw new IndexOutOfRangeException();
        }
        if ($value !== null && $this->of !== null && $this->of !== 'mixed' && !\SharpPhp\Runtime\TypeCheck::matches($value, $this->of)) {
            throw new ArrayTypeMismatchException('Attempted to access an element as a type incompatible with the array.');
        }
        $this->items[$index] = $value;

        return $value;
    }

    /**
     * The elements as TResult, for an Array of unknown element type (System.Array): InvalidCastException at the first
     * that is of another type.
     *
     * @sharp-template TResult
     * @sharp-type TResult $type
     * @return iterable<mixed>
     * @sharp-return iterable<TResult>
     */
    public function cast(?string $type = null): iterable
    {
        return Linq\Enumerable::cast($this, $type);
    }

    /**
     * The elements that are of type TResult.
     *
     * @sharp-template TResult
     * @sharp-type TResult $type
     * @return iterable<mixed>
     * @sharp-return iterable<TResult>
     */
    public function ofType(?string $type = null): iterable
    {
        return Linq\Enumerable::ofType($this, $type);
    }

    /**
     * The elements (or $length of them from $start on) as a Memory<T>, which can be kept and passed around.
     *
     * @return Memory<T>
     */
    public function asMemory(int $start = 0, ?int $length = null): Memory
    {
        return new Memory($this, $start, $length);
    }

    /**
     * A span of the array, or of a part of it.
     *
     * @return Span<T>
     */
    public function asSpan(int $start = 0, ?int $length = null): Span
    {
        return new Span($this, $start, $length);
    }

    /** A new array with the same elements. */
    public function clone(): object
    {
        return clone $this;
    }

    /**
     * Copies the elements to another array, from its index on.
     *
     * @param self<T> $array
     * @sharp-param Array_<mixed> $array
     */
    public function copyTo(self $array, int $index): void
    {
        self::copyRange($this, 0, $array, $index, count($this->items));
    }

    public function __clone()
    {
        $this->items = Op::copyElements($this->items);
    }

    public function count(): int
    {
        return count($this->items);
    }

    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        return new \ArrayIterator($this->items);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->items[$offset]);
    }

    /** An element, for PHP code and for an IList<T> that is an array: ArgumentOutOfRangeException outside it. */
    public function offsetGet(mixed $offset): mixed
    {
        Bounds::index($offset, count($this->items));

        return $this->items[$offset];
    }

    /** Sets an element, for PHP code and for an IList<T> that is an array. */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        Bounds::index($offset, count($this->items));
        /** @var int $offset (an index) */
        $this->items[$offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new NotSupportedException('Collection was of a fixed size.');
    }

    /** @return array<mixed> */
    public function jsonSerialize(): array
    {
        return $this->toPhp();
    }

    // ------------------------------------------------------------------
    // Array.Sort(numbers), Array.IndexOf(names, "x"), ...
    // ------------------------------------------------------------------

    /**
     * Sorts an array in place, by a comparison or a comparer; with $items, an array of keys and the items that go with
     * them. Array.Sort(array, index, length) sorts a part.
     *
     * @template TItem
     * @sharp-template TOther
     * @param self<TItem>|null $array
     * @param self<mixed>|\Closure|IComparer<TItem>|int|null $comparison
     * @param IComparer<TItem>|int|null $length
     * @param IComparer<TItem>|int|null $comparer
     * @param IComparer<TItem>|null $last
     * @sharp-overload fn(Array_ $array)
     * @sharp-overload fn(TItem[] $array)
     * @sharp-overload fn(TItem[] $array, \Closure(TItem, TItem): int $comparison)
     * @sharp-overload fn(TItem[] $array, IComparer<TItem>|null $comparer)
     * @sharp-overload fn(TItem[] $array, int $index, int $length)
     * @sharp-overload fn(TItem[] $array, int $index, int $length, IComparer<TItem>|null $comparer)
     * @sharp-overload fn(TItem[] $keys, TOther[] $items)
     * @sharp-overload fn(TItem[] $keys, TOther[] $items, IComparer<TItem>|null $comparer)
     * @sharp-overload fn(TItem[] $keys, TOther[] $items, int $index, int $length)
     * @sharp-overload fn(TItem[] $keys, TOther[] $items, int $index, int $length, IComparer<TItem>|null $comparer)
     * @sharp-overload fn(Array_ $array, \SharpPhp\Runtime\System\Collections\IComparer|null $comparer)
     * @sharp-overload fn(Array_ $array, int $index, int $length, \SharpPhp\Runtime\System\Collections\IComparer|null $comparer)
     * @sharp-overload fn(Array_ $keys, Array_|null $items, \SharpPhp\Runtime\System\Collections\IComparer|null $comparer)
     * @sharp-overload fn(Array_ $keys, Array_|null $items, int $index, int $length, \SharpPhp\Runtime\System\Collections\IComparer|null $comparer)
     */
    public static function sort(?self $array, self|\Closure|IComparer|NonGenericComparer|int|null $comparison = null, IComparer|NonGenericComparer|int|null $length = null, IComparer|NonGenericComparer|int|null $comparer = null, IComparer|NonGenericComparer|null $last = null): void
    {
        $array ??= throw new ArgumentNullException('array');
        self::oneDimension($array);
        $default = Ordering::of($array->of);
        if ($comparison instanceof self) {
            $index = is_int($length) ? $length : 0;
            $count = is_int($comparer) ? $comparer : count($array->items);
            Bounds::range($index, $count, count($array->items));
            $order = Ordering::order(array_slice($array->items, $index, $count), $last ?? ($length instanceof IComparer || $length instanceof NonGenericComparer ? $length : $default));
            foreach ([$array, $comparison] as $sorted) {
                array_splice($sorted->items, $index, $count, array_map(static fn(int $i): mixed => $sorted->items[$index + $i], $order));
            }
        } elseif (is_int($comparison)) {
            $count = is_int($length) ? $length : 0;
            Bounds::range($comparison, $count, count($array->items));
            array_splice($array->items, $comparison, $count, Ordering::sort(array_slice($array->items, $comparison, $count), is_int($comparer) ? $default : $comparer ?? $default));
        } else {
            $array->items = Ordering::sort(array_values($array->items), $comparison ?? $default);
        }
    }

    /**
     * Reverses the elements, or $length of them from $index on.
     *
     * @param self<mixed>|null $array
     * @sharp-param Array_ $array
     */
    public static function reverse(?self $array, int $index = 0, ?int $length = null): void
    {
        $array ??= throw new ArgumentNullException('array');
        self::oneDimension($array);
        $length ??= count($array->items) - $index;
        self::checkRange($array, $index, $length);
        array_splice($array->items, $index, $length, array_reverse(array_slice($array->items, $index, $length)));
    }

    /**
     * The index of the first element equal to $value, or -1.
     *
     * @template TItem
     * @param self<TItem>|null $array
     * @sharp-param TItem[] $array
     * @param TItem $value
     * @sharp-overload fn(TItem[] $array, TItem $value)
     * @sharp-overload fn(TItem[] $array, TItem $value, int $startIndex)
     * @sharp-overload fn(TItem[] $array, TItem $value, int $startIndex, int $count)
     * @sharp-overload fn(Array_ $array, mixed $value)
     */
    public static function indexOf(?self $array, mixed $value, int $startIndex = 0, ?int $count = null): int
    {
        $array ??= throw new ArgumentNullException('array');
        self::oneDimension($array);
        $end = $count === null ? count($array->items) : $startIndex + $count;
        self::checkRange($array, $startIndex, $end - $startIndex);
        for ($i = $startIndex; $i < $end; $i++) {
            if (Op::equals($array->items[$i], $value)) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * The index of the last element equal to $value (of $count ones up to $startIndex), or -1.
     *
     * @template TItem
     * @param self<TItem>|null $array
     * @sharp-param TItem[] $array
     * @param TItem $value
     */
    public static function lastIndexOf(?self $array, mixed $value, ?int $startIndex = null, ?int $count = null): int
    {
        $array ??= throw new ArgumentNullException('array');
        $size = count($array->items);
        $startIndex ??= $size - 1;
        if ($size > 0) {
            Bounds::index($startIndex, $size, 'startIndex');
        }
        if ($count !== null && ($count < 0 || $count > $startIndex + 1)) {
            Bounds::count(0, -1, 0);
        }
        for ($i = $startIndex, $end = $startIndex - ($count ?? $startIndex + 1); $i > $end; $i--) {
            if (Op::equals($array->items[$i], $value)) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * Copies elements from one array to another: all of them, or none.
     *
     * @param self<mixed>|null $sourceArray
     * @sharp-param Array_<mixed> $sourceArray
     * @param self<mixed>|null $destinationArray
     * @sharp-param Array_<mixed> $destinationArray
     */
    public static function constrainedCopy(?self $sourceArray, int $sourceIndex, ?self $destinationArray, int $destinationIndex, int $length): void
    {
        self::copy($sourceArray, $sourceIndex, $destinationArray, $destinationIndex, $length);
    }

    /**
     * Whether an element matches.
     *
     * @template TItem
     * @param self<TItem>|null $array
     * @sharp-param TItem[] $array
     * @param \Closure(TItem): bool $match
     */
    public static function exists(?self $array, \Closure $match): bool
    {
        return self::findIndex($array, $match) >= 0;
    }

    /**
     * Whether every element matches.
     *
     * @template TItem
     * @param self<TItem>|null $array
     * @sharp-param TItem[] $array
     * @param \Closure(TItem): bool $match
     */
    public static function trueForAll(?self $array, \Closure $match): bool
    {
        $array ??= throw new ArgumentNullException('array');

        return array_all($array->items, static fn(mixed $item): bool => (bool) $match($item));
    }

    /**
     * The first element that matches, or the default.
     *
     * @template TItem
     * @param self<TItem>|null $array
     * @sharp-param TItem[] $array
     * @param \Closure(TItem): bool $match
     * @return TItem|null
     */
    public static function find(?self $array, \Closure $match): mixed
    {
        $index = self::findIndex($array, $match);

        return $index >= 0 ? $array?->items[$index] : null;
    }

    /**
     * The last element that matches, or the default.
     *
     * @template TItem
     * @param self<TItem>|null $array
     * @sharp-param TItem[] $array
     * @param \Closure(TItem): bool $match
     * @return TItem|null
     */
    public static function findLast(?self $array, \Closure $match): mixed
    {
        $index = self::findLastIndex($array, $match);

        return $index >= 0 ? $array?->items[$index] : null;
    }

    /**
     * The elements that match.
     *
     * @template TItem
     * @param self<TItem>|null $array
     * @sharp-param TItem[] $array
     * @param \Closure(TItem): bool $match
     * @return self<TItem>
     * @sharp-return TItem[]
     */
    public static function findAll(?self $array, \Closure $match): self
    {
        $array ??= throw new ArgumentNullException('array');

        return new self(array_values(array_filter($array->items, $match)), $array->of);
    }

    /**
     * The index of the first element that matches (of $count ones from $startIndex on), or -1.
     *
     * @template TItem
     * @param self<TItem>|null $array
     * @sharp-overload fn(TItem[] $array, \Closure(TItem): bool $match)
     * @sharp-overload fn(TItem[] $array, int $startIndex, \Closure(TItem): bool $match)
     * @sharp-overload fn(TItem[] $array, int $startIndex, int $count, \Closure(TItem): bool $match)
     */
    public static function findIndex(?self $array, \Closure|int|null $match, \Closure|int|null $count = null, ?\Closure $predicate = null): int
    {
        $array ??= throw new ArgumentNullException('array');

        return new List_($array->items)->findIndex($match, $count, $predicate);
    }

    /**
     * The index of the last element that matches (of $count ones up to $startIndex), or -1.
     *
     * @template TItem
     * @param self<TItem>|null $array
     * @sharp-overload fn(TItem[] $array, \Closure(TItem): bool $match)
     * @sharp-overload fn(TItem[] $array, int $startIndex, \Closure(TItem): bool $match)
     * @sharp-overload fn(TItem[] $array, int $startIndex, int $count, \Closure(TItem): bool $match)
     */
    public static function findLastIndex(?self $array, \Closure|int|null $match, \Closure|int|null $count = null, ?\Closure $predicate = null): int
    {
        $array ??= throw new ArgumentNullException('array');

        return new List_($array->items)->findLastIndex($match, $count, $predicate);
    }

    /**
     * Calls $action with each element.
     *
     * @template TItem
     * @param self<TItem>|null $array
     * @sharp-param TItem[] $array
     * @param \Closure(TItem): void $action
     */
    public static function forEach(?self $array, \Closure $action): void
    {
        $array ??= throw new ArgumentNullException('array');
        foreach ($array->items as $item) {
            $action($item);
        }
    }

    /**
     * An array of what $converter makes of each element.
     *
     * @template TItem
     * @template TOutput
     * @param self<TItem>|null $array
     * @sharp-param TItem[] $array
     * @param \Closure(TItem): TOutput $converter
     * @return self<TOutput>
     * @sharp-return TOutput[]
     */
    public static function convertAll(?self $array, \Closure $converter): self
    {
        $array ??= throw new ArgumentNullException('array');

        return new self(array_map($converter, $array->items));
    }

    /**
     * The index of $value in a sorted array (or in $length elements of it from $index on), or the complement (~) of where
     * it would be.
     *
     * @template TItem
     * @param self<TItem>|null $array
     * @param IComparer<TItem>|null $comparer
     * @sharp-overload fn(TItem[] $array, TItem $value)
     * @sharp-overload fn(TItem[] $array, TItem $value, IComparer<TItem>|null $comparer)
     * @sharp-overload fn(TItem[] $array, int $index, int $length, TItem $value)
     * @sharp-overload fn(TItem[] $array, int $index, int $length, TItem $value, IComparer<TItem>|null $comparer)
     * @sharp-overload fn(Array_ $array, mixed $value, \SharpPhp\Runtime\System\Collections\IComparer|null $comparer)
     * @sharp-overload fn(Array_ $array, int $index, int $length, mixed $value, \SharpPhp\Runtime\System\Collections\IComparer|null $comparer)
     */
    public static function binarySearch(?self $array, mixed $value, mixed $length = null, mixed $searched = null, IComparer|NonGenericComparer|null $comparer = null): int
    {
        $array ??= throw new ArgumentNullException('array');
        $default = Ordering::of($array->of);
        if (func_num_args() < 4) {
            return Ordering::search($array->items, 0, count($array->items) - 1, $value, $length ?? $default);
        }
        $index = is_int($value) ? $value : 0;
        $count = is_int($length) ? $length : 0;
        Bounds::range($index, $count, count($array->items));

        return Ordering::search($array->items, $index, $index + $count - 1, $searched, $comparer ?? $default);
    }

    /**
     * Sets every element, or $count of them from $startIndex on.
     *
     * @template TItem
     * @param self<TItem>|null $array
     * @sharp-param TItem[] $array
     * @param TItem $value
     */
    public static function fill(?self $array, mixed $value, int $startIndex = 0, ?int $count = null): void
    {
        $array ??= throw new ArgumentNullException('array');
        $count ??= count($array->items) - $startIndex;
        self::checkRange($array, $startIndex, $count);
        for ($i = $startIndex; $i < $startIndex + $count; $i++) {
            $array->items[$i] = $value instanceof \SharpPhp\Runtime\ValueType ? clone $value : $value;
        }
    }

    /**
     * RankException for an array of several dimensions, as .NET's methods for one dimension throw.
     *
     * @param self<mixed> $array
     */
    private static function oneDimension(self $array): void
    {
        if ($array->lengths !== null && count($array->lengths) > 1) {
            throw new RankException('Only single dimension arrays are supported here.');
        }
    }

    /**
     * Sets every element (or $length of them from $index on) to its type's default.
     *
     * @param self<mixed>|null $array
     * @sharp-param Array_ $array
     */
    public static function clear(?self $array, int $index = 0, ?int $length = null): void
    {
        $array ??= throw new ArgumentNullException('array');
        $length ??= count($array->items) - $index;
        self::checkRange($array, $index, $length);
        for ($i = $index; $i < $index + $length; $i++) {
            $array->items[$i] = match (true) {
                is_int($array->items[$i]) => 0,
                is_float($array->items[$i]) => 0.0,
                is_bool($array->items[$i]) => false,
                $array->of === 'char' => "\0",
                $array->items[$i] instanceof \SharpPhp\Runtime\EnumNumber => \SharpPhp\Runtime\TypeCheck::defaultOf($array->items[$i]->enum),
                $array->items[$i] instanceof \SharpPhp\Runtime\EnumValue => $array->items[$i]::from(0),
                $array->items[$i] instanceof \BackedEnum => \SharpPhp\Runtime\TypeCheck::defaultOf($array->items[$i]::class) ?? $array->items[$i],
                $array->items[$i] instanceof \SharpPhp\Runtime\ValueType => new ($array->items[$i]::class)(),
                default => null,
            };
        }
    }

    /**
     * Array.Copy(source, target, length), and Array.Copy(source, index, target, index, length).
     *
     * @param self<covariant mixed>|null $sourceArray
     * @sharp-param Array_ $sourceArray
     */
    public static function copy(?self $sourceArray, mixed $sourceIndexOrTarget, mixed $targetOrLength, ?int $destinationIndex = null, ?int $length = null): void
    {
        $sourceArray ??= throw new ArgumentNullException('sourceArray');
        $target = $sourceIndexOrTarget instanceof self ? $sourceIndexOrTarget : $targetOrLength;
        if ($target instanceof self && count($sourceArray->lengths ?? [0]) !== count($target->lengths ?? [0])) {
            throw new RankException('The specified arrays must have the same number of dimensions.');
        }
        if ($sourceIndexOrTarget instanceof self) {
            self::copyRange($sourceArray, 0, $sourceIndexOrTarget, 0, is_int($targetOrLength) ? $targetOrLength : 0);

            return;
        }
        if (!$targetOrLength instanceof self) {
            throw new ArgumentNullException('destinationArray');
        }
        self::copyRange($sourceArray, is_int($sourceIndexOrTarget) ? $sourceIndexOrTarget : 0, $targetOrLength, (int) $destinationIndex, (int) $length);
    }

    /**
     * Makes the variable hold an array of another length, with the elements that fit.
     *
     * @template TItem
     * @param self<TItem>|null $array
     * @param-out self<mixed> $array
     * @sharp-param-out TItem[] $array
     * @param mixed $fill the elements' default value: the compiler passes 0 for an int[], ... (C#'s default(T))
     */
    public static function resize(?self &$array, int $newSize, mixed $fill = null): void
    {
        $items = $array === null ? [] : $array->items;
        if (count($items) === $newSize && $array !== null) {
            return;
        }
        $array = new self(count($items) >= $newSize ? array_slice($items, 0, $newSize) : array_pad($items, $newSize, $fill), $array?->of);
    }

    /**
     * An empty array.
     *
     * @sharp-template TItem
     * @return self<never>
     * @sharp-return TItem[]
     */
    public static function Empty(): self
    {
        return new self([]);
    }

    /**
     * A read-only list over the array.
     *
     * @template TItem
     * @param self<TItem>|null $array
     * @sharp-param TItem[] $array
     * @return ReadOnlyCollection<TItem>
     */
    public static function asReadOnly(?self $array): ReadOnlyCollection
    {
        return new ReadOnlyCollection($array ?? throw new ArgumentNullException('array'));
    }

    /**
     * An array of a type given at run time: Array.CreateInstance(typeof(int), 3).
     *
     * @return self<mixed>
     * @sharp-null-params lengths
     */
    public static function createInstance(Type $elementType, int ...$lengths): self
    {
        $name = $elementType->FullName;
        [$of, $default] = match ($name) {
            'System.Int32', 'System.Int64', 'System.Int16', 'System.Byte' => [['System.Int32' => 'int', 'System.Int64' => 'long', 'System.Int16' => 'short', 'System.Byte' => 'byte'][$name], 0],
            'System.Double', 'System.Single', 'System.Decimal' => [['System.Double' => 'double', 'System.Single' => 'float', 'System.Decimal' => 'decimal'][$name], 0.0],
            'System.Boolean' => ['bool', false],
            'System.String' => ['string', null],
            'System.Char' => ['char', "\0"],
            default => [null, null],
        };
        if ($lengths === []) {
            throw new ArgumentException('Must provide at least one rank.');
        }

        $lengths = array_values($lengths);

        return count($lengths) === 1 ? new self(array_fill(0, Op::arraySize($lengths[0]), $default), $of) : self::multi($lengths, $default, $of);
    }

    /**
     * @param self<covariant mixed> $source
     * @param self<mixed> $target
     */
    private static function copyRange(self $source, int $from, self $target, int $to, int $length): void
    {
        foreach (['sourceIndex' => $from, 'destinationIndex' => $to] as $name => $index) {
            if ($index < 0) {
                throw new ArgumentOutOfRangeException($name, $index, "$name ('$index') must be greater than or equal to '0'.");
            }
        }
        Bounds::zeroOrMore($length, 'length');
        if ($from + $length > count($source->items)) {
            throw new ArgumentException("Source array was not long enough. Check the source index, length, and the array's lower bounds.", 'sourceArray');
        }
        if ($to + $length > count($target->items)) {
            throw new ArgumentException("Destination array was not long enough. Check the destination index, length, and the array's lower bounds.", 'destinationArray');
        }
        $part = Op::copyElements(array_slice($source->items, $from, $length));
        foreach ($part as $i => $item) {
            $target->items[$to + $i] = $item;
        }
    }

    /** @param self<mixed> $array */
    private static function checkRange(self $array, int $index, int $length): void
    {
        if ($index < 0 || $index > count($array->items)) {
            throw new ArgumentOutOfRangeException('startIndex', 'Index was out of range. Must be non-negative and less than or equal to the size of the collection.');
        }
        if ($length < 0 || $index + $length > count($array->items)) {
            throw new ArgumentOutOfRangeException('count', 'Count must be positive and count must refer to a location within the string/array/collection.');
        }
    }
}
