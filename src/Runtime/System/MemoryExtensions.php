<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;

/**
 * System.MemoryExtensions: "text".AsSpan(), array.AsMemory(), and the methods of spans called on the class
 * (MemoryExtensions.IndexOf(span, 'x') is span.IndexOf('x')).
 */
final class MemoryExtensions
{
    /**
     * The characters of a string (or $length of them from $start on) as a ReadOnlyMemory<char>.
     *
     * @sharp-extension
     * @return ReadOnlyMemory<mixed>
     * @sharp-return ReadOnlyMemory<char>
     */
    public static function asMemory(?string $text, int $start = 0, ?int $length = null): ReadOnlyMemory
    {
        return ReadOnlyMemory::ofString($text ?? '', $start, $length);
    }

    /**
     * MemoryExtensions.AsSpan(text) or AsSpan(array, start, length).
     *
     * @param Array_<mixed>|string|null $source
     * @return ReadOnlySpan<mixed>|Span<mixed>
     * @sharp-return ReadOnlySpan<char>
     */
    public static function asSpan(Array_|string|null $source, int $start = 0, ?int $length = null): ReadOnlySpan|Span
    {
        if ($source instanceof Array_) {
            return $source->asSpan($start, $length);
        }

        return String_::asSpan($source ?? '', $start, $length);
    }

    /**
     * Copies an array's elements to a span.
     *
     * @param Array_<mixed>|null $source
     * @sharp-param Span<T> $destination
     */
    public static function copyTo(?Array_ $source, mixed $destination): void
    {
        Span::of($source ?? new Array_([]))->copyTo(Span::of($destination));
    }

    /**
     * Whether two spans of chars are equal by a StringComparison.
     *
     * @sharp-param ReadOnlySpan<char> $span
     * @sharp-param ReadOnlySpan<char> $other
     */
    public static function equals(mixed $span, mixed $other, StringComparison $comparisonType): bool
    {
        return String_::equals(self::text($span), self::text($other), $comparisonType);
    }

    /**
     * Whether two spans share elements of the same array.
     *
     * @sharp-overload fn(ReadOnlySpan<T> $span, ReadOnlySpan<T> $other)
     * @sharp-overload fn(ReadOnlySpan<T> $span, ReadOnlySpan<T> $other, out int $elementOffset)
     * @param-out int $elementOffset
     */
    public static function overlaps(mixed $span, mixed $other, mixed &$elementOffset = 0): bool
    {
        return self::span($span)->overlaps($other, $elementOffset);
    }

    /**
     * Replaces in place (span, oldValue, newValue), or copies with the replacement (source, destination, oldValue,
     * newValue).
     */
    public static function replace(mixed $span, mixed $a, mixed $b, mixed ...$c): void
    {
        if ($c === []) {
            Span::of($span)->replace($a, $b);

            return;
        }
        self::copyInto($span, $a)->replace($b, $c[0]);
    }

    /** Replaces in place every element equal to any of the values, or copies with the replacement. */
    public static function replaceAny(mixed $span, mixed $a, mixed $b, mixed ...$c): void
    {
        if ($c === []) {
            Span::of($span)->replaceAny($a, $b);

            return;
        }
        self::copyInto($span, $a)->replaceAny($b, $c[0]);
    }

    /** Replaces in place every element that is none of the values, or copies with the replacement. */
    public static function replaceAnyExcept(mixed $span, mixed $a, mixed $b, mixed ...$c): void
    {
        if ($c === []) {
            Span::of($span)->replaceAnyExcept($a, $b);

            return;
        }
        self::copyInto($span, $a)->replaceAnyExcept($b, $c[0]);
    }

    /** Reverses the elements in place. */
    public static function reverse(mixed $span): void
    {
        Span::of($span)->reverse();
    }

    /** Sorts the elements in place; with a second span, sorts its items by these keys. */
    public static function sort(mixed $span, mixed $comparisonOrItems = null, mixed $comparer = null): void
    {
        Span::of($span)->sort($comparisonOrItems, $comparer);
    }

    /**
     * The index of the value in a sorted span, or the complement of where it would go.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function binarySearch(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->binarySearch(...array_slice(func_get_args(), 1));
    }

    /**
     * How many elements both spans begin with.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function commonPrefixLength(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->commonPrefixLength(...array_slice(func_get_args(), 1));
    }

    /**
     * Compares two spans of chars by a StringComparison.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function compareTo(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->compareTo(...array_slice(func_get_args(), 1));
    }

    /**
     * Whether the span has the value (or the span of chars has the other).
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function contains(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): bool
    {
        return self::span($span)->contains(...array_slice(func_get_args(), 1));
    }

    /**
     * Whether an element equals any of the values.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function containsAny(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): bool
    {
        return self::span($span)->containsAny(...array_slice(func_get_args(), 1));
    }

    /**
     * Whether an element is none of the values.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function containsAnyExcept(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): bool
    {
        return self::span($span)->containsAnyExcept(...array_slice(func_get_args(), 1));
    }

    /**
     * Whether an element lies in the range.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function containsAnyInRange(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): bool
    {
        return self::span($span)->containsAnyInRange(...array_slice(func_get_args(), 1));
    }

    /**
     * Whether an element lies outside the range.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function containsAnyExceptInRange(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): bool
    {
        return self::span($span)->containsAnyExceptInRange(...array_slice(func_get_args(), 1));
    }

    /**
     * The number of elements equal to the value (or occurrences of a span).
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function count(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->count(...array_slice(func_get_args(), 1));
    }

    /**
     * The number of elements equal to any of the values.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function countAny(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->countAny(...array_slice(func_get_args(), 1));
    }

    /**
     * Whether the span ends with the value.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function endsWith(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): bool
    {
        return self::span($span)->endsWith(...array_slice(func_get_args(), 1));
    }

    /**
     * The lines of a span of chars.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     * @sharp-return IEnumerable<ReadOnlySpan<char>>
     * @return iterable<mixed>
     */
    public static function enumerateLines(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): iterable
    {
        return self::span($span)->enumerateLines(...array_slice(func_get_args(), 1));
    }

    /**
     * The index of the first occurrence, or -1.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function indexOf(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->indexOf(...array_slice(func_get_args(), 1));
    }

    /**
     * The index of the first element equal to any of the values, or -1.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function indexOfAny(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->indexOfAny(...array_slice(func_get_args(), 1));
    }

    /**
     * The index of the first element that is none of the values, or -1.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function indexOfAnyExcept(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->indexOfAnyExcept(...array_slice(func_get_args(), 1));
    }

    /**
     * The index of the first element in the range, or -1.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function indexOfAnyInRange(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->indexOfAnyInRange(...array_slice(func_get_args(), 1));
    }

    /**
     * The index of the first element outside the range, or -1.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function indexOfAnyExceptInRange(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->indexOfAnyExceptInRange(...array_slice(func_get_args(), 1));
    }

    /**
     * Whether every char is white space.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function isWhiteSpace(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): bool
    {
        return self::span($span)->isWhiteSpace(...array_slice(func_get_args(), 1));
    }

    /**
     * The index of the last occurrence, or -1.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function lastIndexOf(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->lastIndexOf(...array_slice(func_get_args(), 1));
    }

    /**
     * The index of the last element equal to any of the values, or -1.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function lastIndexOfAny(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->lastIndexOfAny(...array_slice(func_get_args(), 1));
    }

    /**
     * The index of the last element that is none of the values, or -1.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function lastIndexOfAnyExcept(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->lastIndexOfAnyExcept(...array_slice(func_get_args(), 1));
    }

    /**
     * The index of the last element in the range, or -1.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function lastIndexOfAnyInRange(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->lastIndexOfAnyInRange(...array_slice(func_get_args(), 1));
    }

    /**
     * The index of the last element outside the range, or -1.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function lastIndexOfAnyExceptInRange(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->lastIndexOfAnyExceptInRange(...array_slice(func_get_args(), 1));
    }

    /**
     * Compares the elements one by one, then the lengths.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function sequenceCompareTo(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): int
    {
        return self::span($span)->sequenceCompareTo(...array_slice(func_get_args(), 1));
    }

    /**
     * Whether both spans have equal elements.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function sequenceEqual(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): bool
    {
        return self::span($span)->sequenceEqual(...array_slice(func_get_args(), 1));
    }

    /**
     * Writes the ranges of the parts of a span of chars to the destination; their number.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function split(mixed $span, mixed $destination, mixed $separator, StringSplitOptions|int $options = 0): int
    {
        /** @var Span<Range> $ranges */
        $ranges = Span::of($destination);

        return self::span($span)->split($ranges, $separator, $options);
    }

    /**
     * Writes the ranges of the parts between any of the separators; their number.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function splitAny(mixed $span, mixed $destination, mixed $separators, StringSplitOptions|int $options = 0): int
    {
        /** @var Span<Range> $ranges */
        $ranges = Span::of($destination);

        return self::span($span)->splitAny($ranges, $separators, $options);
    }

    /**
     * Whether the span begins with the value.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function startsWith(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): bool
    {
        return self::span($span)->startsWith(...array_slice(func_get_args(), 1));
    }

    /**
     * Writes the chars in lower case to the destination; their number, or -1.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function toLower(mixed $span, mixed $destination, ?Globalization\CultureInfo $culture): int
    {
        return self::span($span)->toLower(Span::of($destination), $culture);
    }

    /**
     * Writes the chars in lower case (invariant) to the destination; their number, or -1.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function toLowerInvariant(mixed $span, mixed $destination): int
    {
        return self::span($span)->toLowerInvariant(Span::of($destination));
    }

    /**
     * Writes the chars in upper case to the destination; their number, or -1.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function toUpper(mixed $span, mixed $destination, ?Globalization\CultureInfo $culture): int
    {
        return self::span($span)->toUpper(Span::of($destination), $culture);
    }

    /**
     * Writes the chars in upper case (invariant) to the destination; their number, or -1.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     */
    public static function toUpperInvariant(mixed $span, mixed $destination): int
    {
        return self::span($span)->toUpperInvariant(Span::of($destination));
    }

    /**
     * Without the white space (or the elements) at both ends.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     * @sharp-return ReadOnlySpan<T>
     */
    public static function trim(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): mixed
    {
        return self::span($span)->trim(...array_slice(func_get_args(), 1));
    }

    /**
     * Without the white space (or the elements) at the start.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     * @sharp-return ReadOnlySpan<T>
     */
    public static function trimStart(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): mixed
    {
        return self::span($span)->trimStart(...array_slice(func_get_args(), 1));
    }

    /**
     * Without the white space (or the elements) at the end.
     *
     * @sharp-template T
     * @sharp-param ReadOnlySpan<T> $span
     * @sharp-return ReadOnlySpan<T>
     */
    public static function trimEnd(mixed $span, mixed $a = null, mixed $b = null, mixed $c = null, mixed $d = null): mixed
    {
        return self::span($span)->trimEnd(...array_slice(func_get_args(), 1));
    }

    /**
     * A span of a span, a memory, an array or a string.
     *
     * @return Span<mixed>|ReadOnlySpan<mixed>
     */
    private static function span(mixed $value): Span|ReadOnlySpan
    {
        return match (true) {
            $value instanceof Span, $value instanceof ReadOnlySpan => $value,
            $value instanceof Memory, $value instanceof ReadOnlyMemory => $value->Span,
            is_string($value) => String_::asSpan($value),
            $value instanceof Array_ => Span::of($value),
            default => throw new ArgumentNullException('span'),
        };
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : implode('', array_map(Op::str(...), self::span($value)->toArray()->items));
    }

    /**
     * Copies $source to $destination (InvalidOperationException-free when it is long enough) and gives the copy.
     *
     * @return Span<mixed>
     */
    private static function copyInto(mixed $source, mixed $destination): Span
    {
        $from = self::span($source);
        $target = Span::of($destination);
        if ($target->Length < $from->Length) {
            throw new ArgumentException('Destination is too short.', 'destination');
        }
        $from->copyTo($target);

        return $target->slice(0, $from->Length);
    }
}
