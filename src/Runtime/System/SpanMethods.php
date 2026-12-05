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
     * @sharp-null-params []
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
     * @sharp-null-params []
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
     * @sharp-null-params []
     */
    public function indexOfAnyExcept(mixed ...$values): int
    {
        $except = count($values) === 1 && $this->isSequence($values[0]) ? $this->itemsOf($values[0]) : $values;
        foreach ($this->items() as $i => $item) {
            if (array_filter($except, static fn(mixed $v): bool => Op::equals($item, $v)) === []) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * Whether an element equals any of the values.
     *
     * @sharp-param object $values
     * @sharp-null-params []
     */
    public function containsAny(mixed ...$values): bool
    {
        return $this->indexOfAny(...$values) >= 0;
    }

    /**
     * The index of the last element that is none of the values, or -1.
     *
     * @sharp-param object $values
     * @sharp-null-params []
     */
    public function lastIndexOfAnyExcept(mixed ...$values): int
    {
        $except = count($values) === 1 && $this->isSequence($values[0]) ? $this->itemsOf($values[0]) : $values;
        $items = $this->items();
        for ($i = count($items) - 1; $i >= 0; $i--) {
            $item = $items[$i];
            if (array_filter($except, static fn(mixed $v): bool => Op::equals($item, $v)) === []) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * Whether an element is none of the values.
     *
     * @sharp-param object $values
     * @sharp-null-params []
     */
    public function containsAnyExcept(mixed ...$values): bool
    {
        return $this->indexOfAnyExcept(...$values) >= 0;
    }

    /**
     * The index of the first element from $lowInclusive to $highInclusive, or -1.
     *
     * @param T $lowInclusive
     * @param T $highInclusive
     */
    public function indexOfAnyInRange(mixed $lowInclusive, mixed $highInclusive): int
    {
        return $this->findInRange($lowInclusive, $highInclusive, true, false);
    }

    /**
     * The index of the first element outside $lowInclusive..$highInclusive, or -1.
     *
     * @param T $lowInclusive
     * @param T $highInclusive
     */
    public function indexOfAnyExceptInRange(mixed $lowInclusive, mixed $highInclusive): int
    {
        return $this->findInRange($lowInclusive, $highInclusive, false, false);
    }

    /**
     * The index of the last element from $lowInclusive to $highInclusive, or -1.
     *
     * @param T $lowInclusive
     * @param T $highInclusive
     */
    public function lastIndexOfAnyInRange(mixed $lowInclusive, mixed $highInclusive): int
    {
        return $this->findInRange($lowInclusive, $highInclusive, true, true);
    }

    /**
     * The index of the last element outside $lowInclusive..$highInclusive, or -1.
     *
     * @param T $lowInclusive
     * @param T $highInclusive
     */
    public function lastIndexOfAnyExceptInRange(mixed $lowInclusive, mixed $highInclusive): int
    {
        return $this->findInRange($lowInclusive, $highInclusive, false, true);
    }

    /**
     * @param T $lowInclusive
     * @param T $highInclusive
     */
    public function containsAnyInRange(mixed $lowInclusive, mixed $highInclusive): bool
    {
        return $this->findInRange($lowInclusive, $highInclusive, true, false) >= 0;
    }

    /**
     * @param T $lowInclusive
     * @param T $highInclusive
     */
    public function containsAnyExceptInRange(mixed $lowInclusive, mixed $highInclusive): bool
    {
        return $this->findInRange($lowInclusive, $highInclusive, false, false) >= 0;
    }

    /**
     * The number of elements equal to any of the values.
     *
     * @sharp-param object $values
     * @sharp-null-params []
     */
    public function countAny(mixed ...$values): int
    {
        $any = count($values) === 1 && $this->isSequence($values[0]) ? $this->itemsOf($values[0]) : $values;

        return count(array_filter($this->items(), static fn(mixed $item): bool => array_filter($any, static fn(mixed $v): bool => Op::equals($item, $v)) !== []));
    }

    /**
     * Whether it and $other share elements of the same array; $elementOffset is where $other begins, counted from
     * its start.
     *
     * @sharp-param object $other
     * @sharp-overload fn(ReadOnlySpan<T> $other)
     * @sharp-overload fn(ReadOnlySpan<T> $other, out int $elementOffset)
     * @param-out int $elementOffset
     */
    public function overlaps(mixed $other, mixed &$elementOffset = 0): bool
    {
        $elementOffset = 0;
        $theirs = $other instanceof Span || $other instanceof ReadOnlySpan ? $other : Span::of($other);
        if ($this->Length === 0 || $theirs->Length === 0 || $this->whole() !== $theirs->whole()) {
            return false;
        }
        $mine = $this->offset();
        $start = $theirs->offset();
        if ($start < $mine + $this->Length && $mine < $start + $theirs->Length) {
            $elementOffset = $start - $mine;

            return true;
        }

        return false;
    }

    /**
     * Compares a span of chars with another by a StringComparison.
     *
     * @sharp-param ReadOnlySpan<char> $other
     */
    public function compareTo(mixed $other, StringComparison $comparisonType): int
    {
        $theirs = $this->itemsOf($other);
        if ($comparisonType === StringComparison::Ordinal || $comparisonType === StringComparison::OrdinalIgnoreCase) {
            // By the chars' codes (upper-cased for OrdinalIgnoreCase), then the lengths, as .NET's ordinal compare.
            $mine = $this->items();
            $fold = $comparisonType === StringComparison::OrdinalIgnoreCase;
            $n = min(count($mine), count($theirs));
            for ($i = 0; $i < $n; $i++) {
                $a = self::code($fold ? mb_strtoupper(Op::str($mine[$i])) : $mine[$i]);
                $b = self::code($fold ? mb_strtoupper(Op::str($theirs[$i])) : $theirs[$i]);
                if ($a !== $b) {
                    return $a - $b;
                }
            }

            return count($mine) - count($theirs);
        }

        return String_::compare($this->text(), implode('', array_map(Op::str(...), $theirs)), $comparisonType);
    }

    /**
     * The lines of a span of chars: split at \r\n, \n, \r, \f, \u0085, \u2028 and \u2029; a line break at the end
     * gives an empty last line.
     *
     * @return iterable<ReadOnlySpan<mixed>>
     * @sharp-return IEnumerable<ReadOnlySpan<char>>
     */
    public function enumerateLines(): iterable
    {
        $items = $this->items();
        $start = 0;
        $n = count($items);
        for ($i = 0; $i < $n; $i++) {
            $char = $items[$i];
            if (in_array($char, ["\r", "\n", "\f", "\u{85}", "\u{2028}", "\u{2029}"], true)) {
                yield $this->readOnly($start, $i - $start);
                if ($char === "\r" && ($items[$i + 1] ?? null) === "\n") {
                    $i++;
                }
                $start = $i + 1;
            }
        }
        yield $this->readOnly($start, $n - $start);
    }

    /**
     * Writes the ranges of the parts between separators to $destination: the last range holds the rest when it is
     * short; the number of ranges written.
     *
     * @param Span<Range> $destination
     * @sharp-param object $separator
     */
    public function split(Span $destination, mixed $separator, StringSplitOptions|int $options = 0): int
    {
        $separator = Op::str($separator);

        return $this->splitAt($destination, $separator === '' ? [] : [$separator], $options, false);
    }

    /**
     * Writes the ranges of the parts between any of the separators to $destination; white space when there are
     * none.
     *
     * @param Span<Range> $destination
     * @sharp-param object $separators
     */
    public function splitAny(Span $destination, mixed $separators, StringSplitOptions|int $options = 0): int
    {
        $list = $separators instanceof Array_ || $separators instanceof Span || $separators instanceof ReadOnlySpan
            ? array_map(Op::str(...), $this->itemsOf($separators))
            : mb_str_split(Op::str($separators));

        return $this->splitAt($destination, array_values(array_filter($list, static fn(string $s): bool => $s !== '')), $options, true);
    }

    /**
     * Writes its chars in lower case to $destination; their number, or -1 when it is too short.
     *
     * @param Span<mixed> $destination
     */
    public function toLower(Span $destination, ?Globalization\CultureInfo $culture): int
    {
        return $this->writeCased($destination, ($culture !== null ? $culture->TextInfo->toLower($this->text()) : String_::toLower($this->text())));
    }

    /**
     * Writes its chars in upper case to $destination; their number, or -1 when it is too short.
     *
     * @param Span<mixed> $destination
     */
    public function toUpper(Span $destination, ?Globalization\CultureInfo $culture): int
    {
        return $this->writeCased($destination, ($culture !== null ? $culture->TextInfo->toUpper($this->text()) : String_::toUpper($this->text())));
    }

    /** @param Span<mixed> $destination */
    public function toLowerInvariant(Span $destination): int
    {
        return $this->writeCased($destination, String_::toLowerInvariant($this->text()));
    }

    /** @param Span<mixed> $destination */
    public function toUpperInvariant(Span $destination): int
    {
        return $this->writeCased($destination, String_::toUpperInvariant($this->text()));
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

    /**
     * The index of $value in this sorted span, or the bitwise complement of where it would go.
     *
     * @param Collections\Generic\IComparer<mixed>|null $comparer
     */
    public function binarySearch(mixed $value, ?Collections\Generic\IComparer $comparer = null): int
    {
        return Array_::binarySearch($this->toArray(), $value, $comparer);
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
     * @sharp-null-params []
     */
    public function trim(mixed ...$trimElements): static
    {
        return $this->trimStart(...array_values($trimElements))->trimEnd(...array_values($trimElements));
    }

    /**
     * @sharp-param object $trimElements
     * @return static
     * @sharp-null-params []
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
     * @sharp-null-params []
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

    /** Its chars as a string. */
    private function text(): string
    {
        return implode('', array_map(Op::str(...), $this->items()));
    }

    /**
     * A read-only span of part of it.
     *
     * @return ReadOnlySpan<mixed>
     */
    private function readOnly(int $start, int $length): ReadOnlySpan
    {
        return new ReadOnlySpan($this->whole(), $this->offset() + $start, $length);
    }

    private function findInRange(mixed $low, mixed $high, bool $inside, bool $last): int
    {
        $items = $this->items();
        $order = $last ? array_reverse(array_keys($items)) : array_keys($items);
        foreach ($order as $i) {
            // (chars by their codes, as char's comparison)
            $within = $this->whole()->of === 'char'
                ? self::code($items[$i]) >= self::code($low) && self::code($items[$i]) <= self::code($high)
                : Op::compare($items[$i], $low) >= 0 && Op::compare($items[$i], $high) <= 0;
            if ($within === $inside) {
                return $i;
            }
        }

        return -1;
    }

    /** @param Span<mixed> $destination */
    private function writeCased(Span $destination, string $text): int
    {
        $chars = mb_str_split($text);
        if ($destination->Length < count($chars)) {
            return -1;
        }
        foreach ($chars as $i => $char) {
            $destination[$i] = $char;
        }

        return count($chars);
    }

    /**
     * .NET's MemoryExtensions.Split: ranges of the parts, the last one the rest when $destination is full.
     *
     * @param Span<Range> $destination
     * @param list<string> $separators
     */
    private function splitAt(Span $destination, array $separators, StringSplitOptions|int $options, bool $any): int
    {
        $flags = $options instanceof StringSplitOptions ? $options->value : $options;
        $keepEmpty = ($flags & 1) === 0;
        $trim = ($flags & 2) !== 0;
        $items = $this->items();
        $n = count($items);
        if ($destination->Length === 0) {
            return 0;
        }
        $write = function (int $index, int $from, int $to) use ($destination, $items, $trim): void {
            if ($trim) {
                [$from, $to] = self::trimmedRange($items, $from, $to);
            }
            $destination[$index] = new Range(new Index($from), new Index($to));
        };
        if ($n === 0) {
            if ($keepEmpty) {
                $destination[0] = new Range(new Index(0), new Index(0));

                return 1;
            }

            return 0;
        }
        // The separators' places: a white space char when SplitAny has none.
        $places = [];
        for ($i = 0; $i < $n;) {
            $length = 0;
            if ($any && $separators === []) {
                $length = String_::isNullOrWhiteSpace(Op::str($items[$i])) ? 1 : 0;
            } else {
                foreach ($separators as $separator) {
                    $chars = mb_str_split($separator);
                    if (array_slice($items, $i, count($chars)) === $chars) {
                        $length = count($chars);
                        break;
                    }
                }
            }
            if ($length > 0) {
                $places[] = [$i, $length];
                $i += $length;
            } else {
                $i++;
            }
        }
        $count = 0;
        $start = 0;
        foreach ($places as [$at, $length]) {
            if ($count === $destination->Length - 1) {
                break;
            }
            [$from, $to] = $trim ? self::trimmedRange($items, $start, $at) : [$start, $at];
            if ($keepEmpty || $from !== $to) {
                $write($count++, $start, $at);
            }
            $start = $at + $length;
        }
        [$from, $to] = $trim ? self::trimmedRange($items, $start, $n) : [$start, $n];
        if ($keepEmpty || $from !== $to) {
            $write($count++, $start, $n);
        }

        return $count;
    }

    /**
     * @param list<mixed> $items
     * @return array{0: int, 1: int}
     */
    private static function trimmedRange(array $items, int $from, int $to): array
    {
        while ($from < $to && String_::isNullOrWhiteSpace(Op::str($items[$from]))) {
            $from++;
        }
        while ($to > $from && String_::isNullOrWhiteSpace(Op::str($items[$to - 1]))) {
            $to--;
        }

        return [$from, $to];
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
            || $value instanceof Buffers\SearchValues
            || (is_string($value) && ($this->whole()->of !== 'char' || mb_strlen($value) !== 1));
    }

    /** @return list<mixed> */
    private function itemsOf(mixed $value): array
    {
        return match (true) {
            is_string($value) => mb_str_split($value),
            $value instanceof Buffers\SearchValues => $value->values(),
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
