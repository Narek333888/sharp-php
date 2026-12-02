<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Span<T>: part of an array, which it reads and writes in place.
 *
 * @template T
 * @sharp-element T
 * @sharp-struct
 * @sharp-collection IReadOnlyCollection
 * @implements \ArrayAccess<int, T>
 * @implements \IteratorAggregate<int, T>
 */
final class Span implements \ArrayAccess, \IteratorAggregate, \Countable
{
    /** @use SpanMethods<T> */
    use SpanMethods;

    /**
     * An empty span.
     *
     * @sharp-property
     * @return self<mixed>
     * @sharp-return self<T>
     */
    public static function getEmpty(): self
    {
        return new self();
    }

    /**
     * Replaces every element equal to $oldValue with $newValue.
     *
     * @param T $oldValue
     * @param T $newValue
     */
    public function replace(mixed $oldValue, mixed $newValue): void
    {
        foreach ($this->items() as $i => $item) {
            if (\SharpPhp\Runtime\Op::equals($item, $oldValue)) {
                $this->array->items[$this->start + $i] = $newValue;
            }
        }
    }

    /** The number of elements. */
    public private(set) int $Length;

    /** Whether it has no elements. */
    public bool $IsEmpty {
        get => $this->Length === 0;
    }

    /** @var Array_<T> */
    private Array_ $array;

    private int $start;

    /**
     * @param Array_<T>|null $array
     * @sharp-param T[] $array
     */
    public function __construct(?Array_ $array = null, int $start = 0, ?int $length = null)
    {
        $count = $array === null ? 0 : count($array->items);
        $length ??= $count - $start;
        if ($start < 0 || $length < 0 || $start + $length > $count) {
            throw new ArgumentOutOfRangeException();
        }
        /** @var Array_<T> $empty */
        $empty = new Array_();
        $this->array = $array ?? $empty;
        $this->start = $start;
        $this->Length = $length;
    }

    /**
     * A span of what converts to one: an array, a span, the characters of a string.
     *
     * @internal
     * @return self<mixed>
     */
    public static function of(mixed $source): self
    {
        return match (true) {
            $source === null => new self(),
            is_string($source) => new self(new Array_(mb_str_split($source), 'char')),
            $source instanceof Array_ => new self($source),
            $source instanceof Span, $source instanceof ReadOnlySpan => new self($source->whole(), $source->offset(), $source->Length),
            default => throw new InvalidCastException(),
        };
    }

    /**
     * @internal
     * @return Array_<T>
     */
    public function whole(): Array_
    {
        return $this->array;
    }

    /** @internal */
    public function offset(): int
    {
        return $this->start;
    }

    /**
     * A part of it, from $start on.
     *
     * @return self<T>
     */
    public function slice(int $start, ?int $length = null): self
    {
        $length ??= $this->Length - $start;
        if ($start < 0 || $length < 0 || $start + $length > $this->Length) {
            throw new ArgumentOutOfRangeException();
        }

        return new self($this->array, $this->start + $start, $length);
    }

    /**
     * A new array of its elements.
     *
     * @return Array_<T>
     * @sharp-return T[]
     */
    public function toArray(): Array_
    {
        return new Array_(array_slice($this->array->items, $this->start, $this->Length), $this->array->of);
    }

    /**
     * Copies the elements to another span or array.
     *
     * @param Span<mixed>|Array_<mixed> $destination
     * @sharp-param object $destination
     */
    public function copyTo(Span|Array_ $destination): void
    {
        $target = Span::of($destination);
        if ($target->Length < $this->Length) {
            throw new ArgumentException("Destination is too short. (Parameter 'destination')");
        }
        foreach ($this->toArray()->items as $i => $item) {
            $target[$i] = $item;
        }
    }

    /** Whether both have equal elements. */
    /** @param Collections\Generic\IEqualityComparer<mixed>|null $comparer */
    public function sequenceEqual(mixed $other, ?Collections\Generic\IEqualityComparer $comparer = null): bool
    {
        $other = ReadOnlySpan::of($other);
        if ($other->Length !== $this->Length) {
            return false;
        }
        foreach ($this->toArray()->items as $i => $item) {
            if (!($comparer !== null ? $comparer->equals($item, $other[$i]) : \SharpPhp\Runtime\Op::equals($item, $other[$i]))) {
                return false;
            }
        }

        return true;
    }



    /** Sets every element. */
    public function fill(mixed $value): void
    {
        for ($i = 0; $i < $this->Length; $i++) {
            $this->array->items[$this->start + $i] = $value;
        }
    }

    /** Sets every element to its type's default. */
    public function clear(): void
    {
        Array_::clear($this->array, $this->start, $this->Length);
    }

    /** Reverses the elements in place. */
    public function reverse(): void
    {
        Array_::reverse($this->array, $this->start, $this->Length);
    }

    /**
     * Replaces every element equal to any of the values with $newValue.
     *
     * @sharp-param Buffers.SearchValues<T> $values
     * @param T $newValue
     */
    public function replaceAny(mixed $values, mixed $newValue): void
    {
        $any = $this->itemsOf($values);
        foreach ($this->items() as $i => $item) {
            if (array_filter($any, static fn (mixed $v): bool => \SharpPhp\Runtime\Op::equals($item, $v)) !== []) {
                $this->array->items[$this->start + $i] = $newValue;
            }
        }
    }

    /**
     * Replaces every element that is none of the values with $newValue.
     *
     * @sharp-param Buffers.SearchValues<T> $values
     * @param T $newValue
     */
    public function replaceAnyExcept(mixed $values, mixed $newValue): void
    {
        $except = $this->itemsOf($values);
        foreach ($this->items() as $i => $item) {
            if (array_filter($except, static fn (mixed $v): bool => \SharpPhp\Runtime\Op::equals($item, $v)) === []) {
                $this->array->items[$this->start + $i] = $newValue;
            }
        }
    }

    /**
     * Sorts the elements in place (by a comparison or comparer); with a span of items, sorts them by these keys.
     *
     * @sharp-template TOther
     * @sharp-overload fn()
     * @sharp-overload fn(\Closure(T, T): int $comparison)
     * @sharp-overload fn(IComparer<T>|null $comparer)
     * @sharp-overload fn(Span<TOther> $items)
     * @sharp-overload fn(Span<TOther> $items, IComparer<T>|null $comparer)
     */
    public function sort(mixed $comparison = null, mixed $comparer = null): void
    {
        if ($comparison instanceof self) {
            $keys = $this->toArray();
            $items = $comparison->toArray();
            Array_::sort($keys, $items, $comparer instanceof \Closure ? Collections\Generic\Comparer::create($comparer) : ($comparer instanceof Collections\Generic\IComparer ? $comparer : null));
            array_splice($this->array->items, $this->start, $this->Length, $keys->items);
            array_splice($comparison->array->items, $comparison->start, $comparison->Length, $items->items);

            return;
        }
        $part = $this->toArray();
        Array_::sort($part, $comparison instanceof \Closure || $comparison instanceof Collections\Generic\IComparer ? $comparison : null);
        array_splice($this->array->items, $this->start, $this->Length, $part->items);
    }

    /** The characters as a string; the type's name for other elements. */
    public function toString(): string
    {
        return $this->array->of === 'char' ? implode('', array_map(\SharpPhp\Runtime\Op::str(...), $this->toArray()->items)) : 'System.Span<' . self::shortName($this->array->of) . ">[$this->Length]";
    }


    /** @return \Iterator<int, T> */
    public function getIterator(): \Iterator
    {
        return new \ArrayIterator($this->toArray()->items);
    }

    public function offsetExists(mixed $offset): bool
    {
        return $offset >= 0 && $offset < $this->Length;
    }

    /** @return T */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->array->items[$this->at($offset)];
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->array->items[$this->at($offset)] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new NotSupportedException();
    }

    private function at(?int $index): int
    {
        if ($index === null || $index < 0 || $index >= $this->Length) {
            throw new IndexOutOfRangeException();
        }

        return $this->start + $index;
    }

    /** "Int32" for int: the element's type as .NET writes it in ToString(). */
    private static function shortName(?string $of): string
    {
        $name = \SharpPhp\Runtime\TypeName::ofSpec($of ?? 'mixed');

        return substr((string) strrchr('.' . $name, '.'), 1);
    }

}
