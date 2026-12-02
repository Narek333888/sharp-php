<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.ReadOnlyMemory<T>: part of an array (or, for ReadOnlyMemory<char>, of a string) that can be kept in a field and passed
 * around, unlike a span; .Span gives the ReadOnlySpan<T> to read it.
 *
 * @template T
 * @sharp-element T
 * @sharp-struct
 */
final class ReadOnlyMemory
{
    /** The number of elements. */
    public private(set) int $Length;

    /** Whether it has no elements. */
    public bool $IsEmpty {
        get => $this->Length === 0;
    }

    /**
     * The elements as a span (of the same array).
     *
     * @var ReadOnlySpan<T>
     */
    public ReadOnlySpan $Span {
        get => new ReadOnlySpan($this->array, $this->start, $this->Length);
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
     * An empty one.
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
     * Memory<int> m = array;
     *
     * @internal
     * @sharp-implicit
     * @template TItem
     * @param Array_<TItem>|null $array
     * @sharp-param TItem[] $array
     * @return self<TItem>
     * @sharp-return ReadOnlyMemory<TItem>
     */
    public static function fromArray(?Array_ $array): self
    {
        return new self($array);
    }

    /**
     * ReadOnlyMemory<int> r = memory;
     *
     * @internal
     * @sharp-implicit
     * @template TItem
     * @param Memory<TItem> $memory
     * @return self<TItem>
     * @sharp-return ReadOnlyMemory<TItem>
     */
    public static function fromMemory(Memory $memory): self
    {
        return new self($memory->Span->whole(), $memory->Span->offset(), $memory->Length);
    }

    /**
     * The characters of a string: "text".AsMemory().
     *
     * @internal
     * @return self<mixed>
     */
    public static function ofString(string $text, int $start = 0, ?int $length = null): self
    {
        /** @var self<mixed> $memory */
        $memory = new self(new Array_(mb_str_split($text), 'char'), $start, $length);

        return $memory;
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
        return $this->Span->toArray();
    }

    /**
     * Copies the elements to another memory, span or array.
     *
     * @sharp-param object $destination
     */
    public function copyTo(mixed $destination): void
    {
        $this->Span->copyTo(Span::of($destination instanceof Memory ? $destination->Span : $destination));
    }

    /**
     * Copies the elements when $destination is long enough; whether it did.
     *
     * @sharp-param object $destination
     */
    public function tryCopyTo(mixed $destination): bool
    {
        return $this->Span->tryCopyTo($destination instanceof Memory ? $destination->Span : $destination);
    }

    /** Whether the other is the same part of the same array. */
    public function equals(mixed $other): bool
    {
        return $other instanceof self && $other->array === $this->array && $other->start === $this->start && $other->Length === $this->Length;
    }

    public function getHashCode(): int
    {
        return spl_object_id($this->array) * 31 + $this->start * 7 + $this->Length;
    }

    /** The characters as a string; "System.ReadOnlyMemory<Int32>[3]" for other elements, as .NET writes it. */
    public function toString(): string
    {
        return $this->array->of === 'char' ? $this->Span->toString() : 'System.ReadOnlyMemory<' . self::shortName($this->array->of) . ">[$this->Length]";
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    /** "Int32" for int: the element's type as .NET writes it in ToString(). */
    private static function shortName(?string $of): string
    {
        $name = \SharpPhp\Runtime\TypeName::ofSpec($of ?? 'mixed');

        return substr((string) strrchr('.' . $name, '.'), 1);
    }

}
