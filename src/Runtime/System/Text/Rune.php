<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Text;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Buffers\OperationStatus;
use SharpPhp\Runtime\System\Char;
use SharpPhp\Runtime\System\Globalization\CultureInfo;
use SharpPhp\Runtime\System\Globalization\UnicodeCategory;
use SharpPhp\Runtime\System\ReadOnlySpan;
use SharpPhp\Runtime\System\Span;
use SharpPhp\Runtime\System\String_;

/**
 * System.Text.Rune: a Unicode scalar value, U+0000 to U+10FFFF without the surrogates (U+D800 to U+DFFF).
 *
 *   foreach (Rune r in text.EnumerateRunes()) Console.WriteLine(r.Value);
 *
 * A char of SharpPHP is a whole code point, so every char is a Rune: text.EnumerateRunes() gives one Rune per char,
 * and the UTF-16 methods (EncodeToUtf16, DecodeFromUtf16) read and write one char per Rune, where .NET writes two
 * (a surrogate pair) for a Rune above U+FFFF. Utf16SequenceLength is .NET's (2 above U+FFFF).
 *
 * @sharp-struct
 * @implements \SharpPhp\Runtime\System\IComparable<Rune>
 * @implements \SharpPhp\Runtime\System\IEquatable<Rune>
 */
final class Rune implements \SharpPhp\Runtime\System\IComparable, \SharpPhp\Runtime\System\IEquatable
{
    /** The code point: 0x1F600 for '😀'. */
    public private(set) int $Value;

    /** Whether it is ASCII (U+0000 to U+007F). */
    public bool $IsAscii {
        get => $this->Value < 0x80;
    }

    /** Whether it is in the Basic Multilingual Plane (U+0000 to U+FFFF). */
    public bool $IsBmp {
        get => $this->Value <= 0xFFFF;
    }

    /** Its Unicode plane, 0 to 16. */
    public int $Plane {
        get => $this->Value >> 16;
    }

    /** How many UTF-16 code units it takes: 1, or 2 above U+FFFF. */
    public int $Utf16SequenceLength {
        get => $this->Value <= 0xFFFF ? 1 : 2;
    }

    /** How many UTF-8 bytes it takes: 1 to 4. */
    public int $Utf8SequenceLength {
        get => match (true) {
            $this->Value < 0x80 => 1,
            $this->Value < 0x800 => 2,
            $this->Value < 0x10000 => 3,
            default => 4,
        };
    }

    /**
     * new Rune(ch), new Rune(value) and new Rune(highSurrogate, lowSurrogate): ArgumentOutOfRangeException for a
     * surrogate or a value outside U+0000 to U+10FFFF, as in .NET.
     *
     * @sharp-overload fn(char $ch)
     * @sharp-overload fn(int $value)
     * @sharp-overload fn(char $highSurrogate, char $lowSurrogate)
     */
    public function __construct(int|string $value = 0, ?string $lowSurrogate = null)
    {
        if ($lowSurrogate !== null) {
            $value = Char::convertToUtf32((string) $value, $lowSurrogate);
        } elseif (is_string($value)) {
            if (Char::isSurrogate($value)) {
                throw new ArgumentOutOfRangeException('ch');
            }
            $value = $value === '' ? 0 : (int) mb_ord($value, 'UTF-8');
        } elseif (!self::isValid($value)) {
            throw new ArgumentOutOfRangeException('value');
        }
        $this->Value = $value;
    }

    /**
     * The Rune of a char.
     *
     * @internal
     */
    public static function fromChar(string $c): self
    {
        return new self($c);
    }

    /**
     * U+FFFD, the replacement character '�'.
     *
     * @sharp-property
     */
    public static function getReplacementChar(): self
    {
        return new self(0xFFFD);
    }

    /**
     * (Rune)'a'
     *
     * @internal
     * @sharp-explicit
     * @sharp-param char $ch
     */
    public static function explicitFromChar(string $ch): self
    {
        return new self($ch);
    }

    /**
     * (Rune)0x1F600
     *
     * @internal
     * @sharp-explicit
     */
    public static function explicitFromInt(int $value): self
    {
        return new self($value);
    }

    /** Rune.IsValid(value): whether the value is a Unicode scalar value (not a surrogate, at most 0x10FFFF). */
    public static function isValid(int $value): bool
    {
        return $value >= 0 && $value <= 0x10FFFF && ($value < 0xD800 || $value > 0xDFFF);
    }

    /**
     * Rune.TryCreate(value, out rune) and (ch, out rune): whether the value makes a Rune, and that Rune (else the
     * Rune of U+0000).
     *
     * @param-out self $result
     * @sharp-overload fn(int $value, out Rune $result)
     * @sharp-overload fn(char $ch, out Rune $result)
     */
    public static function tryCreate(int|string $value, mixed &$result): bool
    {
        $code = is_string($value) ? ($value === '' ? 0 : (int) mb_ord($value, 'UTF-8')) : $value;
        $ok = self::isValid($code) && !(is_string($value) && Char::isSurrogate($value));
        $result = new self($ok ? $code : 0);

        return $ok;
    }

    /**
     * Rune.TryCreate(highSurrogate, lowSurrogate, out rune): whether the chars are a surrogate pair, which chars of
     * SharpPHP never are (see the class).
     *
     * @sharp-name TryCreate
     * @sharp-param char $highSurrogate
     * @sharp-param char $lowSurrogate
     * @param-out self $result
     */
    public static function tryCreatePair(string $highSurrogate, string $lowSurrogate, mixed &$result): bool
    {
        $ok = Char::isSurrogatePair($highSurrogate, $lowSurrogate);
        $result = new self($ok ? Char::convertToUtf32($highSurrogate, $lowSurrogate) : 0);

        return $ok;
    }

    /**
     * Rune.GetRuneAt(s, index): the Rune of the char at index (a char of SharpPHP is a whole code point).
     * ArgumentNullException for null, ArgumentOutOfRangeException for an index outside the string.
     */
    public static function getRuneAt(?string $input, int $index): self
    {
        if ($input === null) {
            throw new ArgumentNullException('input');
        }
        $c = $index < 0 ? '' : mb_substr($input, $index, 1);
        if ($c === '') {
            throw new ArgumentOutOfRangeException('index', 'Index was out of range. Must be non-negative and less than the size of the collection.');
        }

        return new self($c);
    }

    /**
     * Rune.TryGetRuneAt(s, index, out rune): whether there is a Rune at index, and that Rune.
     *
     * @param-out self $value
     */
    public static function tryGetRuneAt(?string $input, int $index, mixed &$value): bool
    {
        if ($input === null) {
            throw new ArgumentNullException('input');
        }
        if ($index < 0 || $index >= mb_strlen($input)) {
            throw new ArgumentOutOfRangeException('index', 'Index was out of range. Must be non-negative and less than the size of the collection.');
        }
        $value = new self(mb_substr($input, $index, 1));

        return true;
    }

    /**
     * Rune.DecodeFromUtf8(bytes, out rune, out bytesConsumed): the Rune that the bytes start with. InvalidData (with
     * U+FFFD) for an invalid sequence, NeedMoreData for an incomplete one, as in .NET.
     *
     * @param ReadOnlySpan<mixed>|Array_<mixed> $source
     * @sharp-param ReadOnlySpan<byte> $source
     * @param-out self $result
     * @param-out int $bytesConsumed
     */
    public static function decodeFromUtf8(ReadOnlySpan|Array_ $source, mixed &$result, mixed &$bytesConsumed): OperationStatus
    {
        $bytes = self::bytesOf($source);
        [$status, $value, $consumed] = self::decodeUtf8($bytes, 0);
        $result = new self($value);
        $bytesConsumed = $consumed;

        return $status;
    }

    /**
     * Rune.DecodeLastFromUtf8(bytes, out rune, out bytesConsumed): the Rune that the bytes end with.
     *
     * @param ReadOnlySpan<mixed>|Array_<mixed> $source
     * @sharp-param ReadOnlySpan<byte> $source
     * @param-out self $result
     * @param-out int $bytesConsumed
     */
    public static function decodeLastFromUtf8(ReadOnlySpan|Array_ $source, mixed &$result, mixed &$bytesConsumed): OperationStatus
    {
        $bytes = self::bytesOf($source);
        $count = count($bytes);
        if ($count === 0) {
            [$result, $bytesConsumed] = [new self(0xFFFD), 0];

            return OperationStatus::NeedMoreData;
        }
        // The last sequence starts at most 3 bytes before the last byte, at a byte that is no continuation byte.
        $start = $count - 1;
        while ($start > 0 && $start > $count - 4 && ($bytes[$start] & 0xC0) === 0x80) {
            $start--;
        }
        [$status, $value, $consumed] = self::decodeUtf8($bytes, $start);
        if ($start + $consumed !== $count) {
            // The bytes after the sequence found are invalid on their own: the last of them is the invalid one.
            [$status, $value, $consumed] = [OperationStatus::InvalidData, 0xFFFD, 1];
        }
        $result = new self($value);
        $bytesConsumed = $consumed;

        return $status;
    }

    /**
     * Rune.DecodeFromUtf16(chars, out rune, out charsConsumed): the Rune of the first char (one char of SharpPHP is a
     * whole code point); NeedMoreData for no chars.
     *
     * @param ReadOnlySpan<mixed>|Array_<mixed>|string $source
     * @sharp-param ReadOnlySpan<char> $source
     * @param-out self $result
     * @param-out int $charsConsumed
     */
    public static function decodeFromUtf16(ReadOnlySpan|Array_|string $source, mixed &$result, mixed &$charsConsumed): OperationStatus
    {
        $chars = ReadOnlySpan::of($source)->toArray()->items;
        if ($chars === []) {
            [$result, $charsConsumed] = [new self(0xFFFD), 0];

            return OperationStatus::NeedMoreData;
        }
        [$result, $charsConsumed] = [new self(Op::str($chars[0])), 1];

        return OperationStatus::Done;
    }

    /**
     * Rune.DecodeLastFromUtf16(chars, out rune, out charsConsumed): the Rune of the last char.
     *
     * @param ReadOnlySpan<mixed>|Array_<mixed>|string $source
     * @sharp-param ReadOnlySpan<char> $source
     * @param-out self $result
     * @param-out int $charsConsumed
     */
    public static function decodeLastFromUtf16(ReadOnlySpan|Array_|string $source, mixed &$result, mixed &$charsConsumed): OperationStatus
    {
        $chars = ReadOnlySpan::of($source)->toArray()->items;
        if ($chars === []) {
            [$result, $charsConsumed] = [new self(0xFFFD), 0];

            return OperationStatus::NeedMoreData;
        }
        [$result, $charsConsumed] = [new self(Op::str($chars[count($chars) - 1])), 1];

        return OperationStatus::Done;
    }

    /**
     * rune.EncodeToUtf8(bytes): writes its UTF-8 bytes and returns how many; ArgumentException when the span is too
     * short.
     *
     * @param Span<mixed>|Array_<mixed> $destination
     * @sharp-param Span<byte> $destination
     */
    public function encodeToUtf8(Span|Array_ $destination): int
    {
        if (!$this->tryEncodeToUtf8($destination, $written)) {
            throw new ArgumentException('Destination is too short.', 'destination');
        }

        return $written;
    }

    /**
     * rune.TryEncodeToUtf8(bytes, out bytesWritten): writes its UTF-8 bytes when the span is long enough.
     *
     * @param Span<mixed>|Array_<mixed> $destination
     * @sharp-param Span<byte> $destination
     * @param-out int $bytesWritten
     */
    public function tryEncodeToUtf8(Span|Array_ $destination, mixed &$bytesWritten): bool
    {
        $span = Span::of($destination);
        $bytes = array_values(unpack('C*', $this->toString()) ?: []);
        if (count($bytes) > $span->Length) {
            $bytesWritten = 0;

            return false;
        }
        foreach ($bytes as $i => $byte) {
            $span[$i] = $byte;
        }
        $bytesWritten = count($bytes);

        return true;
    }

    /**
     * rune.EncodeToUtf16(chars): writes it as one char (a char of SharpPHP is a whole code point) and returns 1;
     * ArgumentException for an empty span.
     *
     * @param Span<mixed>|Array_<mixed> $destination
     * @sharp-param Span<char> $destination
     */
    public function encodeToUtf16(Span|Array_ $destination): int
    {
        if (!$this->tryEncodeToUtf16($destination, $written)) {
            throw new ArgumentException('Destination is too short.', 'destination');
        }

        return $written;
    }

    /**
     * rune.TryEncodeToUtf16(chars, out charsWritten): writes it as one char when the span is not empty.
     *
     * @param Span<mixed>|Array_<mixed> $destination
     * @sharp-param Span<char> $destination
     * @param-out int $charsWritten
     */
    public function tryEncodeToUtf16(Span|Array_ $destination, mixed &$charsWritten): bool
    {
        $span = Span::of($destination);
        if ($span->Length < 1) {
            $charsWritten = 0;

            return false;
        }
        $span[0] = $this->toString();
        $charsWritten = 1;

        return true;
    }

    /** Rune.GetNumericValue(r): as char.GetNumericValue. */
    public static function getNumericValue(self $value): float
    {
        return Char::getNumericValue($value->toString());
    }

    /** Rune.GetUnicodeCategory(r): as char.GetUnicodeCategory. */
    public static function getUnicodeCategory(self $value): UnicodeCategory
    {
        return Char::getUnicodeCategory($value->toString());
    }

    /** Rune.IsControl(r): as char.IsControl. */
    public static function isControl(self $value): bool
    {
        return Char::isControl($value->toString());
    }

    /** Rune.IsDigit(r): as char.IsDigit. */
    public static function isDigit(self $value): bool
    {
        return Char::isDigit($value->toString());
    }

    /** Rune.IsLetter(r): as char.IsLetter. */
    public static function isLetter(self $value): bool
    {
        return Char::isLetter($value->toString());
    }

    /** Rune.IsLetterOrDigit(r): as char.IsLetterOrDigit. */
    public static function isLetterOrDigit(self $value): bool
    {
        return Char::isLetterOrDigit($value->toString());
    }

    /** Rune.IsLower(r): as char.IsLower. */
    public static function isLower(self $value): bool
    {
        return Char::isLower($value->toString());
    }

    /** Rune.IsNumber(r): as char.IsNumber. */
    public static function isNumber(self $value): bool
    {
        return Char::isNumber($value->toString());
    }

    /** Rune.IsPunctuation(r): as char.IsPunctuation. */
    public static function isPunctuation(self $value): bool
    {
        return Char::isPunctuation($value->toString());
    }

    /** Rune.IsSeparator(r): as char.IsSeparator. */
    public static function isSeparator(self $value): bool
    {
        return Char::isSeparator($value->toString());
    }

    /** Rune.IsSymbol(r): as char.IsSymbol. */
    public static function isSymbol(self $value): bool
    {
        return Char::isSymbol($value->toString());
    }

    /** Rune.IsUpper(r): as char.IsUpper. */
    public static function isUpper(self $value): bool
    {
        return Char::isUpper($value->toString());
    }

    /** Rune.IsWhiteSpace(r): as char.IsWhiteSpace. */
    public static function isWhiteSpace(self $value): bool
    {
        return Char::isWhiteSpace($value->toString());
    }

    /** Rune.ToLower(r, culture): the lower case of that culture; ArgumentNullException for a null culture. */
    public static function toLower(self $value, ?CultureInfo $culture): self
    {
        return new self(String_::changeCase($value->toString(), false, $culture ?? throw new ArgumentNullException('culture')));
    }

    /** Rune.ToUpper(r, culture): the upper case of that culture; ArgumentNullException for a null culture. */
    public static function toUpper(self $value, ?CultureInfo $culture): self
    {
        return new self(String_::changeCase($value->toString(), true, $culture ?? throw new ArgumentNullException('culture')));
    }

    /** Rune.ToLowerInvariant(r): the lower case of the invariant culture. */
    public static function toLowerInvariant(self $value): self
    {
        return new self(String_::changeCase($value->toString(), false, CultureInfo::getInvariantCulture()));
    }

    /** Rune.ToUpperInvariant(r): the upper case of the invariant culture. */
    public static function toUpperInvariant(self $value): self
    {
        return new self(String_::changeCase($value->toString(), true, CultureInfo::getInvariantCulture()));
    }

    /**
     * rune.CompareTo(other): the difference of the values, as .NET. C# sees only CompareTo(Rune) (IComparable's
     * CompareTo(object) is implemented explicitly); sorting calls it with any value.
     *
     * @sharp-overload fn(Rune $other): int
     */
    public function compareTo(mixed $other): int
    {
        if ($other === null) {
            return 1;
        }
        if (!$other instanceof self) {
            throw new ArgumentException('Object must be of type Rune.');
        }

        return $this->Value - $other->Value;
    }

    /**
     * a < b, a <= b, a > b, a >= b: by value.
     *
     * @internal
     * @sharp-operator compare
     */
    public static function compare(self $a, self $b): int
    {
        return $a->Value <=> $b->Value;
    }

    /** Whether the other is a Rune of the same value. */
    public function equals(mixed $other): bool
    {
        return $other instanceof self && $other->Value === $this->Value;
    }

    /** The value. */
    public function getHashCode(): int
    {
        return $this->Value;
    }

    /** Its text: the one char of its code point. */
    public function toString(): string
    {
        return (string) mb_chr($this->Value, 'UTF-8');
    }

    /** As ToString(). */
    public function __toString(): string
    {
        return $this->toString();
    }

    /**
     * The bytes of a span or an array of bytes.
     *
     * @param ReadOnlySpan<mixed>|Array_<mixed> $source
     * @return list<int>
     */
    private static function bytesOf(ReadOnlySpan|Array_ $source): array
    {
        return array_values(array_map(static fn(mixed $b): int => is_int($b) ? $b : 0, ReadOnlySpan::of($source)->toArray()->items));
    }

    /**
     * The UTF-8 sequence at $offset of the bytes: [status, code point, bytes consumed], as .NET's
     * Rune.DecodeFromUtf8 reads one (the maximal invalid subpart is consumed for invalid data).
     *
     * @param list<int> $bytes
     * @return array{OperationStatus, int, int}
     */
    private static function decodeUtf8(array $bytes, int $offset): array
    {
        $count = count($bytes) - $offset;
        if ($count <= 0) {
            return [OperationStatus::NeedMoreData, 0xFFFD, 0];
        }
        $first = $bytes[$offset];
        if ($first < 0x80) {
            return [OperationStatus::Done, $first, 1];
        }
        [$length, $min, $low, $high] = match (true) {
            $first >= 0xC2 && $first <= 0xDF => [2, 0x80, 0x80, 0xBF],
            $first === 0xE0 => [3, 0x800, 0xA0, 0xBF],
            $first === 0xED => [3, 0x800, 0x80, 0x9F],
            $first >= 0xE1 && $first <= 0xEF => [3, 0x800, 0x80, 0xBF],
            $first === 0xF0 => [4, 0x10000, 0x90, 0xBF],
            $first === 0xF4 => [4, 0x10000, 0x80, 0x8F],
            $first >= 0xF1 && $first <= 0xF3 => [4, 0x10000, 0x80, 0xBF],
            default => [0, 0, 0, 0],
        };
        if ($length === 0) {
            return [OperationStatus::InvalidData, 0xFFFD, 1];
        }
        $value = $first & (0xFF >> ($length + 1));
        for ($i = 1; $i < $length; $i++) {
            if ($i >= $count) {
                return [OperationStatus::NeedMoreData, 0xFFFD, $i];
            }
            $byte = $bytes[$offset + $i];
            [$lo, $hi] = $i === 1 ? [$low, $high] : [0x80, 0xBF];
            if ($byte < $lo || $byte > $hi) {
                return [OperationStatus::InvalidData, 0xFFFD, $i];
            }
            $value = ($value << 6) | ($byte & 0x3F);
        }

        return $value >= $min ? [OperationStatus::Done, $value, $length] : [OperationStatus::InvalidData, 0xFFFD, $length];
    }
}
