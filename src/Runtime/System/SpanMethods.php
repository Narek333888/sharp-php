<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;

/**
 * What Span<T> and ReadOnlySpan<T> have of .NET's MemoryExtensions: searching, comparing and trimming. A span of
 * chars compares by ordinal, as MemoryExtensions does.
 *
 * @template T
 */
trait SpanMethods
{
    /**
     * Whether it begins with the elements of $value.
     *
     * @sharp-param object $value
     */
    public function startsWith(mixed $value, ?StringComparison $comparisonType = null): bool
    {
        $prefix = $this->itemsOf($value);

        return count($prefix) <= $this->Length && $this->same(array_slice($this->items(), 0, count($prefix)), $prefix, $comparisonType);
    }

    /**
     * Whether it ends with the elements of $value.
     *
     * @sharp-param object $value
     */
    public function endsWith(mixed $value, ?StringComparison $comparisonType = null): bool
    {
        $suffix = $this->itemsOf($value);

        return count($suffix) <= $this->Length && $this->same(array_slice($this->items(), $this->Length - count($suffix)), $suffix, $comparisonType);
    }

    /**
     * The index of the first element equal to $value (or of where the elements of a span or string $value begin),
     * or -1.
     *
     * @sharp-param object $value
     */
    public function indexOf(mixed $value, ?StringComparison $comparisonType = null): int
    {
        $items = $this->items();
        if (!$this->isSequence($value)) {
            foreach ($items as $i => $item) {
                if (Op::equals($item, $value)) {
                    return $i;
                }
            }

            return -1;
        }
        $needle = $this->itemsOf($value);
        for ($i = 0; $i + count($needle) <= count($items); $i++) {
            if ($this->same(array_slice($items, $i, count($needle)), $needle, $comparisonType)) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * The index of the last element equal to $value (or where the last occurrence of a span or string begins), or -1.
     *
     * @sharp-param object $value
     */
    public function lastIndexOf(mixed $value, ?StringComparison $comparisonType = null): int
    {
        $items = $this->items();
        $needle = $this->isSequence($value) ? $this->itemsOf($value) : [$value];
        for ($i = count($items) - count($needle); $i >= 0; $i--) {
            if ($this->same(array_slice($items, $i, count($needle)), $needle, $comparisonType)) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * The index of the first element equal to any of the values, or -1.
     *
     * @sharp-param object $values
     */
    public function indexOfAny(mixed ...$values): int
    {
        $any = count($values) === 1 && $this->isSequence($values[0]) ? $this->itemsOf($values[0]) : $values;
        foreach ($this->items() as $i => $item) {
            foreach ($any as $value) {
                if (Op::equals($item, $value)) {
                    return $i;
                }
            }
        }

        return -1;
    }

    /**
     * The index of the last element equal to any of the values, or -1.
     *
     * @sharp-param object $values
     */
    public function lastIndexOfAny(mixed ...$values): int
    {
        $any = count($values) === 1 && $this->isSequence($values[0]) ? $this->itemsOf($values[0]) : $values;
        $items = $this->items();
        for ($i = count($items) - 1; $i >= 0; $i--) {
            foreach ($any as $value) {
                if (Op::equals($items[$i], $value)) {
                    return $i;
                }
            }
        }

        return -1;
    }

    /**
     * The index of the first element that is none of the values, or -1.
     *
     * @sharp-param object $values
     */
    public function indexOfAnyExcept(mixed ...$values): int
    {
        $except = count($values) === 1 && $this->isSequence($values[0]) ? $this->itemsOf($values[0]) : $values;
        foreach ($this->items() as $i => $item) {
            if (array_filter($except, static fn (mixed $v): bool => Op::equals($item, $v)) === []) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * Whether an element equals any of the values.
     *
     * @sharp-param object $values
     */
    public function containsAny(mixed ...$values): bool
    {
        return $this->indexOfAny(...$values) >= 0;
    }

    /** Whether an element equals $value (or the elements of a span or string $value appear in it). */
    public function contains(mixed $value, ?StringComparison $comparisonType = null): bool
    {
        return $this->indexOf($value, $comparisonType) >= 0;
    }

    /**
     * Compares the elements one by one, then the lengths: negative, zero or positive.
     *
     * @sharp-param object $other
     */
    public function sequenceCompareTo(mixed $other): int
    {
        $mine = $this->items();
        $theirs = $this->itemsOf($other);
        $chars = $this->whole()->of === 'char';
        $n = min(count($mine), count($theirs));
        for ($i = 0; $i < $n; $i++) {
            // (chars compare as char.CompareTo does: by the difference of their codes)
            $order = $chars ? self::code($mine[$i]) - self::code($theirs[$i]) : Op::compare($mine[$i], $theirs[$i]);
            if ($order !== 0) {
                return $order;
            }
        }

        return $chars ? count($mine) - count($theirs) : count($mine) <=> count($theirs);
    }

    /**
     * How many elements both begin with.
     *
     * @sharp-param object $other
     */
    public function commonPrefixLength(mixed $other): int
    {
        $mine = $this->items();
        $theirs = $this->itemsOf($other);
        $n = 0;
        while ($n < count($mine) && $n < count($theirs) && Op::equals($mine[$n], $theirs[$n])) {
            $n++;
        }

        return $n;
    }

    /**
     * The number of elements equal to $value (or of non-overlapping occurrences of a span); with no argument, the
     * length.
     *
     * @sharp-overload fn(T $value)
     */
    public function count(mixed ...$value): int
    {
        if ($value === []) {
            return max(0, $this->Length);
        }
        $items = $this->items();
        $needle = $this->isSequence($value[0]) ? $this->itemsOf($value[0]) : [$value[0]];
        if ($needle === []) {
            return 0;
        }
        $count = 0;
        for ($i = 0; $i + count($needle) <= count($items);) {
            if ($this->same(array_slice($items, $i, count($needle)), $needle, null)) {
                $count++;
                $i += count($needle);
            } else {
                $i++;
            }
        }

        return $count;
    }

    /** The index of $value in this sorted span, or the bitwise complement of where it would go. */
    public function binarySearch(mixed $value): int
    {
        return Array_::binarySearch($this->toArray(), $value);
    }

    /** Whether every element is white space (a span of chars). */
    public function isWhiteSpace(): bool
    {
        return trim(implode('', array_map(Op::str(...), $this->items())), " \t\n\r\x0B\f\u{A0}\u{2028}\u{2029}\u{85}") === '';
    }

    /**
     * Without the white space (or the given elements) at the start and the end.
     *
     * @sharp-param object $trimElements
     * @return static
     */
    public function trim(mixed ...$trimElements): static
    {
        return $this->trimStart(...array_values($trimElements))->trimEnd(...array_values($trimElements));
    }

    /**
     * @sharp-param object $trimElements
     * @return static
     */
    public function trimStart(mixed ...$trimElements): static
    {
        $items = $this->items();
        $i = 0;
        while ($i < count($items) && $this->trimmed($items[$i], array_values($trimElements))) {
            $i++;
        }

        return $this->slice($i);
    }

    /**
     * @sharp-param object $trimElements
     * @return static
     */
    public function trimEnd(mixed ...$trimElements): static
    {
        $items = $this->items();
        $n = count($items);
        while ($n > 0 && $this->trimmed($items[$n - 1], array_values($trimElements))) {
            $n--;
        }

        return $this->slice(0, $n);
    }

    /**
     * Copies the elements to $destination when it is long enough; whether it did.
     *
     * @sharp-param Span<T> $destination
     */
    public function tryCopyTo(mixed $destination): bool
    {
        $target = Span::of($destination);
        if ($target->Length < $this->Length) {
            return false;
        }
        $this->copyTo($target);

        return true;
    }

    /** @return list<mixed> */
    private function items(): array
    {
        return array_slice($this->whole()->items, $this->offset(), $this->Length);
    }

    /** A char's code. */
    private static function code(mixed $char): int
    {
        return is_string($char) && $char !== '' ? mb_ord($char) : 0;
    }

    private function isSequence(mixed $value): bool
    {
        return $value instanceof Span || $value instanceof ReadOnlySpan || $value instanceof Array_ || $value instanceof Memory || $value instanceof ReadOnlyMemory
            || (is_string($value) && ($this->whole()->of !== 'char' || mb_strlen($value) !== 1));
    }

    /** @return list<mixed> */
    private function itemsOf(mixed $value): array
    {
        return match (true) {
            is_string($value) => mb_str_split($value),
            $value instanceof Memory, $value instanceof ReadOnlyMemory => array_values($value->toArray()->items),
            $value instanceof Span, $value instanceof ReadOnlySpan, $value instanceof Array_ => array_values(Span::of($value)->toArray()->items),
            default => [$value],
        };
    }

    /**
     * @param list<mixed> $a
     * @param list<mixed> $b
     */
    private function same(array $a, array $b, ?StringComparison $comparison): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        if ($comparison !== null && $this->whole()->of === 'char') {
            return String_::compare(implode('', array_map(Op::str(...), $a)), implode('', array_map(Op::str(...), $b)), $comparison) === 0;
        }
        foreach ($a as $i => $item) {
            if (!Op::equals($item, $b[$i])) {
                return false;
            }
        }

        return true;
    }

    /** @param list<mixed> $trimElements */
    private function trimmed(mixed $item, array $trimElements): bool
    {
        if ($trimElements === []) {
            return is_string($item) && trim($item, " \t\n\r\x0B\f") === '' || in_array($item, ["\u{A0}", "\u{2028}", "\u{2029}", "\u{85}"], true);
        }
        $all = count($trimElements) === 1 && $this->isSequence($trimElements[0]) ? $this->itemsOf($trimElements[0]) : $trimElements;
        foreach ($all as $element) {
            if (Op::equals($item, $element)) {
                return true;
            }
        }

        return false;
    }
}
