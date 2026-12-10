<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Text;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\IFormatProvider;
use SharpPhp\Runtime\System\IndexOutOfRangeException;
use SharpPhp\Runtime\System\ReadOnlyMemory;
use SharpPhp\Runtime\System\ReadOnlySpan;
use SharpPhp\Runtime\System\Span;
use SharpPhp\Runtime\System\String_;

/**
 * System.Text.StringBuilder: text built up piece by piece. Append and the other changing methods return
 * the builder itself, so that calls chain:
 *
 *   var sb = new StringBuilder();
 *   sb.Append("Total: ").Append(total).AppendLine();
 *
 * Positions and lengths count characters (not bytes), as everywhere in SharpPHP. Capacity and GetChunks follow .NET's
 * chunks as appending grows them (each new chunk as long as the text so far, at most 8000 chars); after Insert,
 * Remove or Replace in the middle of a long text .NET may arrange its chunks otherwise.
 *
 * @implements \ArrayAccess<int, string>
 */
final class StringBuilder implements \ArrayAccess
{
    private const string INDEX_LESS = 'Index was out of range. Must be non-negative and less than the size of the collection.';

    private const string INDEX_LESS_OR_EQUAL = 'Index was out of range. Must be non-negative and less than or equal to the size of the collection.';

    private const string SMALL_CAPACITY = 'capacity was less than the current size.';

    private string $text = '';

    /** The number of chars of $text. */
    private int $length = 0;

    /** @var non-empty-list<int> the capacities of .NET's chunks, in order */
    private array $chunks = [16];

    /** The sum of $chunks. */
    private int $capacity = 16;

    private int $maxCapacity = 2147483647;

    /** The number of characters; setting it cuts the text, or pads it with "\0" characters. */
    public int $Length {
        get => $this->length;
        set {
            String_::checkNonNegative('value', $value);
            if ($value > $this->maxCapacity) {
                throw new ArgumentOutOfRangeException('value', self::SMALL_CAPACITY);
            }
            if ($value >= $this->length) {
                $this->appendText(str_repeat("\0", $value - $this->length), $value - $this->length);

                return;
            }
            $this->shrinkTo($value);
        }
    }

    /**
     * The room reserved for characters, never less than Length; ArgumentOutOfRangeException for less than Length or
     * more than MaxCapacity. PHP strings grow by themselves, so it is only counted, as .NET counts it.
     */
    public int $Capacity {
        get => $this->capacity;
        set {
            String_::checkNonNegative('value', $value);
            if ($value > $this->maxCapacity) {
                throw new ArgumentOutOfRangeException('value', 'Capacity exceeds maximum capacity.');
            }
            if ($value < $this->length) {
                throw new ArgumentOutOfRangeException('value', self::SMALL_CAPACITY);
            }
            // .NET gives the last chunk the room.
            $last = count($this->chunks) - 1;
            $this->chunks[$last] = $value - ($this->capacity - $this->chunks[$last]);
            $this->capacity = $value;
        }
    }

    /** The most characters it can hold: int.MaxValue unless the constructor said less. */
    public int $MaxCapacity {
        get => $this->maxCapacity;
    }

    /**
     * new StringBuilder(), new StringBuilder("start"), new StringBuilder(capacity), new StringBuilder("start", capacity),
     * new StringBuilder(capacity, maxCapacity) and new StringBuilder(value, startIndex, length, capacity), with .NET's
     * checks of the arguments.
     *
     * @sharp-overload fn()
     * @sharp-overload fn(int $capacity)
     * @sharp-overload fn(string|null $value)
     * @sharp-overload fn(string|null $value, int $capacity)
     * @sharp-overload fn(int $capacity, int $maxCapacity)
     * @sharp-overload fn(string|null $value, int $startIndex, int $length, int $capacity)
     */
    public function __construct(string|int|null $value = null, ?int $capacity = null, ?int $length = null, ?int $total = null)
    {
        if (is_int($value)) {
            if ($capacity !== null) {
                // (capacity, maxCapacity)
                if ($value > $capacity) {
                    throw new ArgumentOutOfRangeException('capacity', 'Capacity exceeds maximum capacity.');
                }
                if ($capacity <= 0) {
                    throw new ArgumentOutOfRangeException('maxCapacity', $capacity, "maxCapacity ('$capacity') must be a non-negative and non-zero value.");
                }
                String_::checkNonNegative('capacity', $value);
                $this->maxCapacity = $capacity;
                $this->reset($value === 0 ? min(16, $capacity) : $value);

                return;
            }
            String_::checkNonNegative('capacity', $value);
            $this->reset($value);

            return;
        }
        $value ??= '';
        if ($length !== null) {
            // (value, startIndex, length, capacity)
            [$startIndex, $capacity] = [(int) $capacity, (int) $total];
            String_::checkNonNegative('capacity', $capacity);
            String_::checkNonNegative('length', $length);
            String_::checkNonNegative('startIndex', $startIndex);
            if ($startIndex > mb_strlen($value) - $length) {
                throw new ArgumentOutOfRangeException('length', 'Index and length must refer to a location within the string.');
            }
            $value = mb_substr($value, $startIndex, $length);
        }
        $capacity ??= 16;
        String_::checkNonNegative('capacity', $capacity);
        $this->text = $value;
        $this->length = mb_strlen($value);
        $this->reset(max($capacity === 0 ? 16 : $capacity, $this->length));
    }

    /** One chunk of that capacity. */
    private function reset(int $capacity): void
    {
        $this->chunks = [$capacity];
        $this->capacity = $capacity;
    }

    /**
     * Appends a value as text: a string, a char, a number, a bool ("True"), the chars of a span, an object's
     * ToString() (an array's type name: sb.Append((object)chars) is System.Char[]); null appends nothing. The overloads
     * are .NET's, in its order (Append(char[]) is AppendChars).
     *
     * @sharp-overload fn(bool $value)
     * @sharp-overload fn(byte $value)
     * @sharp-overload fn(char $value)
     * @sharp-overload fn(decimal $value)
     * @sharp-overload fn(double $value)
     * @sharp-overload fn(short $value)
     * @sharp-overload fn(int32 $value)
     * @sharp-overload fn(long $value)
     * @sharp-overload fn(object|null $value)
     * @sharp-overload fn(ReadOnlySpan<char> $value)
     * @sharp-overload fn(sbyte $value)
     * @sharp-overload fn(single $value)
     * @sharp-overload fn(string|null $value)
     * @sharp-overload fn(StringBuilder|null $value)
     * @sharp-overload fn(ushort $value)
     * @sharp-overload fn(uint $value)
     * @sharp-overload fn(ulong $value)
     * @sharp-typed-numbers $value
     * @sharp-dynamic appendDynamic
     */
    public function append(mixed $value): self
    {
        return $this->appendValueText(Op::str($value));
    }

    /**
     * sb.Append(chars): the chars of the char[]; null appends nothing.
     *
     * @sharp-name Append
     * @param Array_<mixed>|null $value
     * @sharp-param char[]|null $value
     */
    public function appendChars(?Array_ $value): self
    {
        return $this->appendValueText($value === null ? '' : implode('', array_map(Op::str(...), $value->items)));
    }

    /**
     * sb.Append(d) of a dynamic d, which .NET binds at run time: a char[] appends its chars.
     *
     * @internal
     * @sharp-hidden
     */
    public function appendDynamic(mixed $value): self
    {
        return $value instanceof Array_ && $value->of === 'char' ? $this->appendChars($value) : $this->append($value);
    }

    /** Appends a value's text, checking the capacity as .NET's Append does. */
    private function appendValueText(string $text): self
    {
        $count = mb_strlen($text);
        if ($count === 1 && $this->length >= $this->maxCapacity) {
            throw new ArgumentOutOfRangeException('requiredLength', self::SMALL_CAPACITY);
        }
        if ($count > $this->maxCapacity - $this->length) {
            throw new ArgumentOutOfRangeException('valueCount', 'The length cannot be greater than the capacity.');
        }
        $this->appendText($text, $count);

        return $this;
    }

    /**
     * sb.Append(c, repeatCount): the char repeatCount times.
     *
     * @sharp-name Append
     * @sharp-param char $value
     */
    public function appendRepeat(string $value, int $repeatCount): self
    {
        String_::checkNonNegative('repeatCount', $repeatCount);
        if ($repeatCount > $this->maxCapacity - $this->length) {
            throw new ArgumentOutOfRangeException('repeatCount', 'The length cannot be greater than the capacity.');
        }
        $this->appendText(str_repeat($value, $repeatCount), $repeatCount);

        return $this;
    }

    /**
     * sb.Append(value, startIndex, count): count chars of a char[], a string or a StringBuilder from startIndex on.
     *
     * @sharp-name Append
     * @param Array_<mixed>|string|self|null $value
     * @sharp-overload fn(char[]|null $value, int $startIndex, int $charCount)
     * @sharp-overload fn(string|null $value, int $startIndex, int $count)
     * @sharp-overload fn(StringBuilder|null $value, int $startIndex, int $count)
     */
    public function appendRange(Array_|string|self|null $value, int $startIndex, int $count): self
    {
        $countName = $value instanceof Array_ ? 'charCount' : 'count';
        String_::checkNonNegative('startIndex', $startIndex);
        String_::checkNonNegative($countName, $count);
        if ($value === null) {
            if ($startIndex === 0 && $count === 0) {
                return $this;
            }
            throw new ArgumentNullException('value');
        }
        if ($count === 0) {
            return $this;
        }
        $text = match (true) {
            $value instanceof Array_ => implode('', array_map(Op::str(...), $value->items)),
            $value instanceof self => $value->text,
            default => $value,
        };
        if ($count > mb_strlen($text) - $startIndex) {
            throw new ArgumentOutOfRangeException($value instanceof Array_ ? 'charCount' : 'startIndex', self::INDEX_LESS_OR_EQUAL);
        }

        return $this->append(mb_substr($text, $startIndex, $count));
    }

    /**
     * Appends the value, if any, and a line break (Environment.NewLine).
     *
     * @sharp-typed-numbers $value
     */
    public function appendLine(mixed $value = ''): self
    {
        return $this->append(Op::str($value) . PHP_EOL);
    }

    /**
     * sb.AppendFormat(provider, format, args), as string.Format(provider, format, args). (Declared before
     * AppendFormat(format, args): the compiler passes a culture argument to the method then.)
     *
     * @sharp-name AppendFormat
     * @sharp-overload fn(IFormatProvider|null $provider, string $format, object|null $arg0)
     * @sharp-overload fn(IFormatProvider|null $provider, string $format, object|null $arg0, object|null $arg1)
     * @sharp-overload fn(IFormatProvider|null $provider, string $format, object|null $arg0, object|null $arg1, object|null $arg2)
     * @sharp-overload fn(IFormatProvider|null $provider, string $format, list<object|null>|null ...$args)
     * @sharp-typed-numbers $args
     * @sharp-null-params args
     */
    public function appendFormatWithProvider(?IFormatProvider $provider, ?string $format, mixed ...$args): self
    {
        return $this->appendValueText(String_::compose($provider, $format, $args));
    }

    /**
     * sb.AppendFormat("{0} costs {1:F2}", name, price), as string.Format.
     *
     * @sharp-name AppendFormat
     * @sharp-overload fn(string $format, object|null $arg0)
     * @sharp-overload fn(string $format, object|null $arg0, object|null $arg1)
     * @sharp-overload fn(string $format, object|null $arg0, object|null $arg1, object|null $arg2)
     * @sharp-overload fn(string $format, list<object|null>|null ...$args)
     * @sharp-typed-numbers $args
     * @sharp-null-params args
     */
    public function appendFormat(?string $format, mixed ...$args): self
    {
        return $this->appendValueText(String_::compose(null, $format, $args));
    }

    /**
     * sb.AppendJoin(", ", values) of an array or of the arguments, as string.Join.
     *
     * @sharp-overload fn(char $separator, list<object|null>|null ...$values)
     * @sharp-overload fn(char $separator, list<string|null>|null ...$values)
     * @sharp-overload fn(string|null $separator, list<object|null>|null ...$values)
     * @sharp-overload fn(string|null $separator, list<string|null>|null ...$values)
     * @sharp-typed-numbers $values
     * @sharp-null-params values
     * @sharp-dynamic appendJoinDynamic
     */
    public function appendJoin(?string $separator, mixed ...$values): self
    {
        return $this->appendValueText(String_::join($separator, ...$values));
    }

    /**
     * sb.AppendJoin(", ", names) of a sequence, as string.Join.
     *
     * @sharp-name AppendJoin
     * @sharp-template T
     * @param iterable<mixed> $values
     * @sharp-overload fn(char $separator, iterable<T>|null $values)
     * @sharp-overload fn(string|null $separator, iterable<T>|null $values)
     * @sharp-typed-numbers $values elements
     * @sharp-not-null values
     */
    public function appendJoinSequence(?string $separator, iterable $values): self
    {
        return $this->appendValueText(String_::joinSequence($separator, $values));
    }

    /**
     * sb.AppendJoin(separator, d) of a dynamic d, which .NET binds at run time.
     *
     * @internal
     * @sharp-hidden
     */
    public function appendJoinDynamic(?string $separator, mixed ...$values): self
    {
        return $this->appendValueText(String_::joinDynamic($separator, ...$values));
    }

    /**
     * sb.Insert(index, value): the value's text inserted before the char at index (null inserts nothing; an array
     * as an object is its type's name); ArgumentOutOfRangeException for an index outside the text. The overloads are
     * .NET's, in its order (Insert(int, char[]) is InsertChars).
     *
     * @sharp-overload fn(int32 $index, bool $value)
     * @sharp-overload fn(int32 $index, byte $value)
     * @sharp-overload fn(int32 $index, char $value)
     * @sharp-overload fn(int32 $index, decimal $value)
     * @sharp-overload fn(int32 $index, double $value)
     * @sharp-overload fn(int32 $index, short $value)
     * @sharp-overload fn(int32 $index, int32 $value)
     * @sharp-overload fn(int32 $index, long $value)
     * @sharp-overload fn(int32 $index, object|null $value)
     * @sharp-overload fn(int32 $index, ReadOnlySpan<char> $value)
     * @sharp-overload fn(int32 $index, sbyte $value)
     * @sharp-overload fn(int32 $index, single $value)
     * @sharp-overload fn(int32 $index, string|null $value)
     * @sharp-overload fn(int32 $index, ushort $value)
     * @sharp-overload fn(int32 $index, uint $value)
     * @sharp-overload fn(int32 $index, ulong $value)
     * @sharp-typed-numbers $value
     * @sharp-dynamic insertDynamic
     */
    public function insert(int $index, mixed $value): self
    {
        $this->checkInsertIndex($index);

        return $this->insertText($index, Op::str($value));
    }

    /**
     * sb.Insert(index, chars): the chars of the char[] inserted before the char at index (null inserts nothing).
     *
     * @sharp-name Insert
     * @param Array_<mixed>|null $value
     * @sharp-param int32 $index
     * @sharp-param char[]|null $value
     */
    public function insertChars(int $index, ?Array_ $value): self
    {
        $this->checkInsertIndex($index);

        return $this->insertText($index, $value === null ? '' : implode('', array_map(Op::str(...), $value->items)));
    }

    /**
     * sb.Insert(index, d) of a dynamic d, which .NET binds at run time: a char[] inserts its chars.
     *
     * @internal
     * @sharp-hidden
     */
    public function insertDynamic(int $index, mixed $value): self
    {
        return $value instanceof Array_ && $value->of === 'char' ? $this->insertChars($index, $value) : $this->insert($index, $value);
    }

    /**
     * sb.Insert(index, value, count): the string count times.
     *
     * @sharp-name Insert
     */
    public function insertRepeat(int $index, ?string $value, int $count): self
    {
        String_::checkNonNegative('count', $count);
        $this->checkInsertIndex($index);

        return $value === null || $value === '' || $count === 0 ? $this : $this->insertText($index, str_repeat($value, $count));
    }

    /**
     * sb.Insert(index, chars, startIndex, charCount): charCount chars of the array from startIndex on.
     *
     * @sharp-name Insert
     * @param Array_<mixed>|null $value
     * @sharp-param char[]|null $value
     */
    public function insertRange(int $index, ?Array_ $value, int $startIndex, int $charCount): self
    {
        $this->checkInsertIndex($index);
        if ($value === null) {
            if ($startIndex === 0 && $charCount === 0) {
                return $this;
            }
            throw new ArgumentNullException('value');
        }
        String_::checkNonNegative('startIndex', $startIndex);
        String_::checkNonNegative('charCount', $charCount);
        if ($startIndex > count($value->items) - $charCount) {
            throw new ArgumentOutOfRangeException('startIndex', self::INDEX_LESS_OR_EQUAL);
        }

        return $this->insertText($index, implode('', array_map(Op::str(...), array_slice($value->items, $startIndex, $charCount))));
    }

    private function checkInsertIndex(int $index): void
    {
        if ($index < 0 || $index > $this->length) {
            throw new ArgumentOutOfRangeException('index', self::INDEX_LESS_OR_EQUAL);
        }
    }

    private function insertText(int $index, string $text): self
    {
        $count = mb_strlen($text);
        if ($count === 0) {
            return $this;
        }
        if ($count > $this->maxCapacity - $this->length) {
            throw new ArgumentOutOfRangeException('requiredLength', self::SMALL_CAPACITY);
        }
        if ($index === $this->length) {
            $this->appendText($text, $count);

            return $this;
        }
        // .NET makes room in the chunk of the index when it is short and has room, else it adds a chunk before it.
        $last = count($this->chunks) - 1;
        $lastStart = $this->capacity - $this->chunks[$last];
        if (!($this->length - $lastStart <= 32 && $this->capacity - $this->length >= $count && $index >= $lastStart)) {
            $size = max($count, 16);
            array_splice($this->chunks, $last, 0, [$size]);
            $this->capacity += $size;
        }
        $this->text = mb_substr($this->text, 0, $index) . $text . mb_substr($this->text, $index);
        $this->length += $count;

        return $this;
    }

    /**
     * sb.Remove(startIndex, length): removes length characters from startIndex and returns the
     * builder; ArgumentOutOfRangeException when they are not all inside the text.
     */
    public function remove(int $startIndex, int $length): self
    {
        String_::checkNonNegative('length', $length);
        String_::checkNonNegative('startIndex', $startIndex);
        if ($length > $this->length - $startIndex) {
            throw new ArgumentOutOfRangeException('length', self::INDEX_LESS_OR_EQUAL);
        }
        if ($startIndex === 0 && $length === $this->length) {
            $this->shrinkTo(0);

            return $this;
        }
        if ($length > 0) {
            $this->text = mb_substr($this->text, 0, $startIndex) . mb_substr($this->text, $startIndex + $length);
            $this->length -= $length;
        }

        return $this;
    }

    /**
     * sb.Replace(oldValue, newValue) replaces every occurrence of a string (a null newValue removes them),
     * sb.Replace(oldChar, newChar) of a char; with startIndex and count only within those chars.
     * ArgumentException for an empty oldValue, ArgumentOutOfRangeException for a range outside the text.
     *
     * @param string|ReadOnlySpan<mixed>|null $oldValue
     * @param string|ReadOnlySpan<mixed>|null $newValue
     * @sharp-overload fn(char $oldChar, char $newChar)
     * @sharp-overload fn(char $oldChar, char $newChar, int $startIndex, int $count)
     * @sharp-overload fn(string|null $oldValue, string|null $newValue)
     * @sharp-overload fn(string|null $oldValue, string|null $newValue, int $startIndex, int $count)
     * @sharp-overload fn(ReadOnlySpan<char> $oldValue, ReadOnlySpan<char> $newValue)
     * @sharp-overload fn(ReadOnlySpan<char> $oldValue, ReadOnlySpan<char> $newValue, int $startIndex, int $count)
     */
    public function replace(string|ReadOnlySpan|null $oldValue, string|ReadOnlySpan|null $newValue, ?int $startIndex = null, ?int $count = null): self
    {
        $startIndex ??= 0;
        $count ??= $this->length - $startIndex;
        if ($startIndex < 0 || $startIndex > $this->length) {
            throw new ArgumentOutOfRangeException('startIndex', self::INDEX_LESS_OR_EQUAL);
        }
        if ($count < 0 || $startIndex > $this->length - $count) {
            throw new ArgumentOutOfRangeException('count', self::INDEX_LESS_OR_EQUAL);
        }
        $old = $oldValue instanceof ReadOnlySpan ? $oldValue->toString() : $oldValue;
        if ($old === null) {
            throw new ArgumentNullException('oldValue');
        }
        if ($old === '') {
            throw new ArgumentException('The value cannot be an empty string.', 'oldValue');
        }
        $new = $newValue instanceof ReadOnlySpan ? $newValue->toString() : ($newValue ?? '');
        $part = $startIndex === 0 && $count === $this->length ? $this->text : mb_substr($this->text, $startIndex, $count);
        $replaced = str_replace($old, $new, $part);
        if ($replaced !== $part) {
            $this->text = $startIndex === 0 && $count === $this->length ? $replaced : mb_substr($this->text, 0, $startIndex) . $replaced . mb_substr($this->text, $startIndex + $count);
            $length = mb_strlen($this->text);
            if ($length > $this->capacity) {
                $this->grow($length - $this->length);
            }
            $this->length = $length;
        }

        return $this;
    }

    /** sb.Clear(): empties the text (Length 0, the Capacity stays, as in .NET) and returns the builder. */
    public function clear(): self
    {
        $this->shrinkTo(0);

        return $this;
    }

    /**
     * sb.EnsureCapacity(capacity): makes the Capacity at least that, and returns it.
     */
    public function ensureCapacity(int $capacity): int
    {
        String_::checkNonNegative('capacity', $capacity);
        if ($this->capacity < $capacity) {
            $this->Capacity = $capacity;
        }

        return $this->capacity;
    }

    /**
     * sb.CopyTo(sourceIndex, destination, destinationIndex, count): count chars from sourceIndex into the array from
     * destinationIndex on; sb.CopyTo(sourceIndex, span, count) into the span.
     *
     * @param Array_<mixed>|Span<mixed>|null $destination
     * @sharp-overload fn(int $sourceIndex, char[]|null $destination, int $destinationIndex, int $count)
     * @sharp-overload fn(int $sourceIndex, Span<char> $destination, int $count)
     */
    public function copyTo(int $sourceIndex, Array_|Span|null $destination, int $destinationIndex, ?int $count = null): void
    {
        if ($count !== null) {
            // (sourceIndex, char[] destination, destinationIndex, count)
            if ($destination === null) {
                throw new ArgumentNullException('destination');
            }
            String_::checkNonNegative('count', $count);
            String_::checkNonNegative('destinationIndex', $destinationIndex);
            if ($destinationIndex > $destination->Length - $count) {
                throw new ArgumentException('Either offset did not refer to a position in the string, or there is an insufficient length of destination character array.');
            }
            $this->copyTo($sourceIndex, Span::of($destination)->slice($destinationIndex), $count);

            return;
        }
        // (sourceIndex, Span<char> destination, count)
        $count = $destinationIndex;
        String_::checkNonNegative('count', $count);
        if ($sourceIndex < 0 || $sourceIndex > $this->length) {
            throw new ArgumentOutOfRangeException('sourceIndex', self::INDEX_LESS_OR_EQUAL);
        }
        if ($sourceIndex > $this->length - $count) {
            throw new ArgumentException('Source string was not long enough. Check sourceIndex and count.');
        }
        $span = Span::of($destination);
        if ($count > $span->Length) {
            throw new ArgumentException('Destination is too short.', 'destination');
        }
        foreach (mb_str_split(mb_substr($this->text, $sourceIndex, $count)) as $i => $c) {
            $span[$i] = $c;
        }
    }

    /**
     * sb.GetChunks(): the text in .NET's chunks (see the class), as ReadOnlyMemory<char>.
     *
     * @return \Generator<int, ReadOnlyMemory<mixed>>
     * @sharp-return IEnumerable<ReadOnlyMemory<char>>
     */
    public function getChunks(): \Generator
    {
        $memory = ReadOnlyMemory::ofString($this->text);
        $offset = 0;
        foreach ($this->chunks as $i => $size) {
            $last = $i === count($this->chunks) - 1;
            $length = $last ? $this->length - $offset : min($size, $this->length - $offset);
            yield $memory->slice($offset, max(0, $length));
            $offset += $length;
            if ($offset >= $this->length && !$last) {
                // The chunks after the text (after a shorter Length) hold nothing.
                break;
            }
        }
    }

    /**
     * sb.Equals(other): whether the other builder has the same text (null: false); sb.Equals(span) whether the span
     * has its chars. (Equals(object) is the object's: the same builder.)
     *
     * @sharp-name Equals
     * @param self|ReadOnlySpan<mixed>|null $sb
     * @sharp-overload fn(StringBuilder|null $sb)
     * @sharp-overload fn(ReadOnlySpan<char> $span)
     */
    public function equalsText(self|ReadOnlySpan|null $sb): bool
    {
        return match (true) {
            $sb === null => false,
            $sb instanceof self => $sb->text === $this->text,
            default => $sb->toString() === $this->text,
        };
    }

    /**
     * sb.Equals(object): whether it is this builder (object.Equals; Equals(StringBuilder) compares the texts).
     *
     * @sharp-name Equals
     */
    public function equalsObject(mixed $obj): bool
    {
        return $obj === $this;
    }

    /** The text, or the part of it from startIndex with the given length. */
    public function toString(int $startIndex = 0, ?int $length = null): string
    {
        if ($startIndex === 0 && $length === null) {
            return $this->text;
        }
        $length ??= $this->length - $startIndex;
        String_::checkNonNegative('startIndex', $startIndex);
        String_::checkNonNegative('length', $length);
        if ($startIndex > $this->length - $length) {
            throw new ArgumentOutOfRangeException('length', 'Index and length must refer to a location within the string.');
        }

        return mb_substr($this->text, $startIndex, $length);
    }

    /**
     * sb[i]: IndexOutOfRangeException outside the text.
     *
     * @sharp-return char
     */
    public function offsetGet(mixed $offset): string
    {
        $index = (int) $offset;
        if ($index < 0 || $index >= $this->length) {
            throw new IndexOutOfRangeException();
        }

        return mb_substr($this->text, $index, 1);
    }

    /** sb[i] = c: ArgumentOutOfRangeException outside the text. */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $index = (int) $offset;
        if ($index < 0 || $index >= $this->length) {
            throw new ArgumentOutOfRangeException('index', self::INDEX_LESS);
        }
        $this->text = mb_substr($this->text, 0, $index) . Op::str($value) . mb_substr($this->text, $index + 1);
    }

    /** PHP's isset(sb[i]): whether i is an index inside the text. */
    public function offsetExists(mixed $offset): bool
    {
        return $offset >= 0 && $offset < $this->length;
    }

    /** PHP's unset(sb[i]): not supported, a character cannot be unset (PHP's LogicException). */
    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('The characters of a StringBuilder cannot be unset');
    }

    /** Appends $count chars of text, adding a chunk as .NET does when they do not fit. */
    private function appendText(string $text, int $count): void
    {
        if ($count > $this->capacity - $this->length) {
            $this->grow($count);
        }
        $this->text .= $text;
        $this->length += $count;
    }

    /**
     * .NET's ExpandByABlock: the last chunk is filled, a new one holds the rest, at least as long as the text so far (at
     * most 8000 chars).
     */
    private function grow(int $count): void
    {
        $rest = $count - ($this->capacity - $this->length);
        if ($rest <= 0) {
            return;
        }
        $block = max($rest, min($this->capacity, 8000));
        $this->chunks[] = $block;
        $this->capacity += $block;
    }

    /** Length = $value (less than now), as .NET keeps the chunks up to that length and most of the capacity. */
    private function shrinkTo(int $value): void
    {
        $offset = 0;
        foreach ($this->chunks as $i => $size) {
            if ($i === count($this->chunks) - 1 || $offset + $size > $value) {
                if ($i < count($this->chunks) - 1) {
                    // A chunk before the last one: it takes the room that .NET preserves.
                    $preserve = min($this->capacity, max(intdiv($this->length * 6, 5), $this->chunks[count($this->chunks) - 1]));
                    $chunks = array_slice($this->chunks, 0, $i);
                    $chunks[] = max($size, $preserve - $offset);
                    $this->chunks = $chunks;
                    $this->capacity = array_sum($chunks);
                }
                break;
            }
            $offset += $size;
        }
        $this->text = mb_substr($this->text, 0, $value);
        $this->length = $value;
    }
}
