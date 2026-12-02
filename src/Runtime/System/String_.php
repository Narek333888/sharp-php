<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;

/**
 * System.String. Static members (string.Join) and, taking the string as the first
 * argument, instance members (text.ToUpper() compiles to String_::ToUpper($text)).
 */
final class String_
{
    /** .NET's white space (char.IsWhiteSpace) as a PCRE class. */
    public const string WHITE_SPACE = '[\x09-\x0D\x20\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]';

    public const string Empty = '';

    // ---- static members ----------------------------------------------

    /** @sharp-typed-numbers $values elements */
    public static function join(string $separator, mixed ...$values): string
    {
        if (count($values) === 1 && is_iterable($values[0])) {
            $values = $values[0];
        }
        $parts = [];
        foreach ($values as $value) {
            $parts[] = Op::str($value);
        }

        return implode($separator, $parts);
    }

    /**
     * new string('-', 5) and new string(chars[, start, length]): C#'s string constructors.
     *
     * @internal the compiler calls it for "new string(...)"
     * @param string|list<mixed> $value a char, or an array of chars
     */
    public static function __new(string|array $value, int $countOrStart = 0, ?int $length = null): string
    {
        if (is_string($value)) {
            if ($countOrStart < 0) {
                throw new ArgumentOutOfRangeException('count', 'Non-negative number required.');
            }

            return str_repeat($value, $countOrStart);
        }
        $chars = $value;
        if ($length === null) {
            return implode('', array_map(Op::str(...), $chars));
        }
        if ($countOrStart < 0 || $length < 0 || $countOrStart + $length > count($chars)) {
            throw new ArgumentOutOfRangeException('startIndex', 'Index and length must refer to a location within the string.');
        }

        return implode('', array_map(Op::str(...), array_slice($chars, $countOrStart, $length)));
    }

    /**
     * string.Concat(a, b, ...), and string.Concat(sequence) of a List, an array or a LINQ result, whose
     * elements are concatenated (C#'s Concat(IEnumerable<string>) and Concat<T>(IEnumerable<T>)).
     *
     * @sharp-typed-numbers $values elements
     */
    public static function concat(mixed ...$values): string
    {
        if (count($values) === 1 && is_iterable($values[0])) {
            $values = is_array($values[0]) ? $values[0] : ($values[0] instanceof Array_ ? $values[0]->items : iterator_to_array($values[0], false));
        }

        return implode('', array_map(Op::str(...), $values));
    }

    /** string.IsNullOrEmpty(s): true for null and "" only; a string of spaces is not empty (see IsNullOrWhiteSpace). */
    public static function isNullOrEmpty(?string $value): bool
    {
        return $value === null || $value === '';
    }

    /**
     * string.IsNullOrWhiteSpace(s): true for null, "" and strings of only spaces, tabs, line breaks, \v or \0 (PHP's
     * .NET's set: \t to \r, space and the Unicode spaces).
     */
    public static function isNullOrWhiteSpace(?string $value): bool
    {
        return $value === null || self::trim($value) === '';
    }

    /**
     * Composite formatting: string.Format("{0} is {1:F2}", name, value)
     *
     * @sharp-typed-numbers $args
     */
    public static function format(string $format, mixed ...$args): string
    {
        $result = preg_replace_callback('/\{\{|\}\}|\{(\d+)(?:,(-?\d+))?(?::([^}]*))?\}/', static function (array $m) use ($args): string {
            if ($m[0] === '{{') {
                return '{';
            }
            if ($m[0] === '}}') {
                return '}';
            }
            $index = (int) ($m[1] ?? 0);
            if (!array_key_exists($index, $args)) {
                throw new FormatException('Index (zero based) must be greater than or equal to zero and less than the size of the argument list.');
            }
            $text = isset($m[3]) && $m[3] !== '' ? Op::format($args[$index], $m[3]) : Op::str($args[$index]);
            if (isset($m[2]) && $m[2] !== '') {
                $text = Op::align($text, (int) $m[2]); // counts characters, not bytes
            }

            return $text;
        }, $format);

        return $result ?? $format;
    }

    /**
     * string.Compare(a, b), string.Compare(a, b, ignoreCase) and string.Compare(a, b, StringComparison):
     * negative, zero or positive; null comes first.
     */
    public static function compare(?string $a, ?string $b, bool|StringComparison|Globalization\CompareOptions $ignoreCase = false): int
    {
        if ($ignoreCase instanceof Globalization\CompareOptions) {
            $ignoreCase = Globalization\CompareInfo::comparison($ignoreCase);
        }
        if ($a === null || $b === null) {
            return ($a === null ? 0 : 1) - ($b === null ? 0 : 1);
        }

        return match (true) {
            $ignoreCase === StringComparison::Ordinal => self::ordinal($a, $b, firstCharFirst: true),
            // As .NET: OrdinalIgnoreCase compares the upper-case forms.
            $ignoreCase === StringComparison::OrdinalIgnoreCase => self::ordinal(self::upper($a), self::upper($b), firstCharFirst: false),
            $ignoreCase === true || ($ignoreCase instanceof StringComparison && $ignoreCase->ignoresCase()) => Op::compareStrings($a, $b, true),
            default => Op::compareStrings($a, $b),
        };
    }

    /**
     * string.CompareOrdinal(a, b), or of $length characters from $indexA and $indexB: the difference of the first
     * characters that differ, or of the lengths; null comes first.
     */
    public static function compareOrdinal(?string $strA, int|string|null $indexAOrStrB, ?string $strB = null, ?int $indexB = null, ?int $length = null): int
    {
        if (is_int($indexAOrStrB)) {
            $strA = $strA === null ? null : mb_substr($strA, $indexAOrStrB, $length);
            $strB = $strB === null ? null : mb_substr($strB, $indexB ?? 0, $length);
        } else {
            $strB = $indexAOrStrB;
        }
        if ($strA === null || $strB === null) {
            return $strA === $strB ? 0 : ($strA === null ? -1 : 1);
        }
        $x = mb_str_split($strA);
        $y = mb_str_split($strB);
        for ($i = 0, $n = min(count($x), count($y)); $i < $n; $i++) {
            if ($x[$i] !== $y[$i]) {
                return mb_ord($x[$i]) - mb_ord($y[$i]);
            }
        }

        return count($x) - count($y);
    }

    /**
     * .NET's ordinal comparison: the difference of the first chars when they differ (an empty string's
     * is 0: "" against "a" is -97), else of the first chars that differ, else of the lengths.
     */
    private static function ordinal(string $a, string $b, bool $firstCharFirst): int
    {
        if ($a === $b) {
            return 0;
        }
        $x = mb_str_split($a);
        $y = mb_str_split($b);
        if ($firstCharFirst && ($x[0] ?? '') !== ($y[0] ?? '')) {
            return (isset($x[0]) ? mb_ord($x[0]) : 0) - (isset($y[0]) ? mb_ord($y[0]) : 0);
        }
        for ($i = 0, $n = min(count($x), count($y)); $i < $n; $i++) {
            if ($x[$i] !== $y[$i]) {
                return mb_ord($x[$i]) - mb_ord($y[$i]);
            }
        }
        // .NET compares two chars at a time: after an odd number of them, one with the end of the shorter string.
        if ($firstCharFirst && $n % 2 === 1 && count($x) !== count($y)) {
            return isset($x[$n]) ? mb_ord($x[$n]) : -mb_ord($y[$n]);
        }

        return count($x) - count($y);
    }

    /**
     * Upper case as .NET's ToUpper: one char for one char ("ß" stays "ß", "ǆ" is "Ǆ"), never PHP's
     * full mapping ("ß" to "SS", "ﬁ" to "FI").
     *
     * @internal
     */
    public static function upper(string $s): string
    {
        return mb_convert_case($s, MB_CASE_UPPER_SIMPLE, 'UTF-8');
    }

    /** Lower case as .NET's ToLower: one char for one char, and no final sigma ("ΣΑΣ" is "σασ"). @internal */
    public static function lower(string $s): string
    {
        return mb_convert_case($s, MB_CASE_LOWER_SIMPLE, 'UTF-8');
    }

    /** string.Equals(a, b) and a.Equals(b), optionally with a StringComparison. */
    public static function equals(?string $a, ?string $b, ?StringComparison $comparisonType = null): bool
    {
        if ($a === null || $b === null || $comparisonType?->ignoresCase() !== true) {
            return $a === $b;
        }

        return self::upper($a) === self::upper($b);
    }

    // ---- instance members (receiver first) ---------------------------

    public static function toString(string $s): string
    {
        return $s;
    }

    /**
     * text.ToUpper(): the simple Unicode mapping, one char for one char ("ß" stays "ß"). Culture-independent, as
     * ToUpperInvariant: "i" is always "I", never the Turkish "İ".
     */
    public static function toUpper(string $s): string
    {
        return self::upper($s);
    }

    /**
     * text.ToLower(): the simple Unicode mapping, one char for one char ("ΣΑΣ" is "σασ"). Culture-independent, as
     * ToLowerInvariant: "I" is always "i", never the Turkish "ı".
     */
    public static function toLower(string $s): string
    {
        return self::lower($s);
    }

    /** text.ToUpperInvariant(): as ToUpper(), which does not depend on a culture in SharpPHP ("ß" stays "ß"). */
    public static function toUpperInvariant(string $s): string
    {
        return self::upper($s);
    }

    /** text.ToLowerInvariant(): as ToLower(), which does not depend on a culture in SharpPHP ("ΣΑΣ" is "σασ"). */
    public static function toLowerInvariant(string $s): string
    {
        return self::lower($s);
    }

    /**
     * text.Trim() removes white space (char.IsWhiteSpace) from both ends; text.Trim('a', 'b') the characters given.
     *
     * @param string ...$chars single characters
     */
    public static function trim(string $s, string ...$chars): string
    {
        return self::trimmedEnd(self::trimmedStart($s, implode('', $chars)), implode('', $chars));
    }

    /**
     * text.TrimStart() / text.TrimStart(c): as Trim(), at the start only.
     *
     * @param string ...$chars single characters
     */
    public static function trimStart(string $s, string ...$chars): string
    {
        return self::trimmedStart($s, implode('', $chars));
    }

    private static function trimmedStart(string $s, string $chars): string
    {
        if ($chars === '') {
            $s = ltrim($s, " \t\n\r\v\f");

            return $s === '' || ord($s[0]) < 0x80 ? $s : (preg_replace('/^' . self::WHITE_SPACE . '+/u', '', $s) ?? $s);
        }

        return strlen($chars) === 1 ? ltrim($s, $chars) : (preg_replace('/^' . self::anyOf($chars) . '+/u', '', $s) ?? $s);
    }

    /**
     * text.TrimEnd() / text.TrimEnd(c): as Trim(), at the end only.
     *
     * @param string ...$chars single characters
     */
    public static function trimEnd(string $s, string ...$chars): string
    {
        return self::trimmedEnd($s, implode('', $chars));
    }

    private static function trimmedEnd(string $s, string $chars): string
    {
        if ($chars === '') {
            $s = rtrim($s, " \t\n\r\v\f");

            return $s === '' || ord($s[strlen($s) - 1]) < 0x80 ? $s : (preg_replace('/' . self::WHITE_SPACE . '+$/Du', '', $s) ?? $s);
        }

        return strlen($chars) === 1 ? rtrim($s, $chars) : (preg_replace('/' . self::anyOf($chars) . '+$/Du', '', $s) ?? $s);
    }

    /** A PCRE group that matches any of the characters of $chars. */
    private static function anyOf(string $chars): string
    {
        return '(?:' . implode('|', array_map(static fn (string $c): string => preg_quote($c, '/'), mb_str_split($chars))) . ')';
    }

    /** text.Contains(value): ordinal (case-sensitive), as in .NET; with an IgnoreCase StringComparison, ignoring case. */
    public static function contains(string $s, string $value, ?StringComparison $comparisonType = null): bool
    {
        return $comparisonType?->ignoresCase() === true ? mb_stripos($s, $value) !== false : str_contains($s, $value);
    }

    /** text.StartsWith(value): ordinal (.NET compares by culture); ignoring case with an IgnoreCase StringComparison. */
    public static function startsWith(string $s, string $value, ?StringComparison $comparisonType = null): bool
    {
        if ($comparisonType?->ignoresCase() === true) {
            return self::upper(mb_substr($s, 0, mb_strlen($value))) === self::upper($value);
        }

        return str_starts_with($s, $value);
    }

    /** text.EndsWith(value): ordinal (.NET compares by culture); ignoring case with an IgnoreCase StringComparison. */
    public static function endsWith(string $s, string $value, ?StringComparison $comparisonType = null): bool
    {
        if ($comparisonType?->ignoresCase() === true) {
            $length = mb_strlen($value);

            return $length === 0 || self::upper(mb_substr($s, -$length)) === self::upper($value);
        }

        return str_ends_with($s, $value);
    }

    /**
     * text.IndexOf(value), (value, startIndex), (value, StringComparison) and
     * (value, startIndex, StringComparison): the position of the first match, or -1.
     */
    public static function indexOf(string $s, string $value, int|StringComparison $startIndex = 0, ?StringComparison $comparisonType = null): int
    {
        if ($startIndex instanceof StringComparison) {
            [$comparisonType, $startIndex] = [$startIndex, 0];
        }
        $pos = $comparisonType?->ignoresCase() === true ? mb_stripos($s, $value, $startIndex) : mb_strpos($s, $value, $startIndex);

        return $pos === false ? -1 : $pos;
    }

    /**
     * text.LastIndexOf(value): the position of the last match, or -1. Ordinal (.NET's LastIndexOf(string) compares by
     * culture); ignoring case with an IgnoreCase StringComparison.
     */
    public static function lastIndexOf(string $s, string $value, ?StringComparison $comparisonType = null): int
    {
        $pos = $comparisonType?->ignoresCase() === true ? mb_strripos($s, $value) : mb_strrpos($s, $value);

        return $pos === false ? -1 : $pos;
    }

    /** text.Substring(start[, length]): ArgumentOutOfRangeException for a range outside the string, as in .NET. */
    public static function substring(string $s, int $startIndex, ?int $length = null): string
    {
        $total = mb_strlen($s);
        if ($startIndex < 0 || $startIndex > $total) {
            throw new ArgumentOutOfRangeException('startIndex', 'startIndex cannot be larger than length of string.');
        }
        if ($length !== null && ($length < 0 || $startIndex + $length > $total)) {
            throw new ArgumentOutOfRangeException('length', 'Index and length must refer to a location within the string.');
        }

        return mb_substr($s, $startIndex, $length);
    }

    /**
     * text.Replace(oldValue, newValue): every occurrence, ordinal as in .NET (a null newValue removes them);
     * ArgumentException for an empty oldValue. With an IgnoreCase StringComparison it matches ignoring case.
     */
    public static function replace(string $s, string $oldValue, ?string $newValue, ?StringComparison $comparisonType = null): string
    {
        if ($oldValue === '') {
            throw new ArgumentException('String cannot be of zero length.', 'oldValue');
        }
        if ($comparisonType?->ignoresCase() === true) {
            // The replacement is literal text: "$1" and "\" in it mean themselves.
            return (string) preg_replace('/' . preg_quote($oldValue, '/') . '/iu', addcslashes($newValue ?? '', '\\$'), $s);
        }

        return str_replace($oldValue, $newValue ?? '', $s);
    }

    /**
     * text.Split(',') / text.Split(", ") / text.Split(new[] { ',', ';' }) / text.Split() (white space),
     * each with a count (the most parts: the last one is the rest of the string) and options.
     *
     * @param string|list<string>|null $separator
     * @return string[]
     */
    public static function split(string $s, string|array|null $separator = null, StringSplitOptions|int $countOrOptions = PHP_INT_MAX, ?StringSplitOptions $options = null): array
    {
        [$count, $options] = $countOrOptions instanceof StringSplitOptions ? [PHP_INT_MAX, $countOrOptions] : [$countOrOptions, $options ?? StringSplitOptions::None];
        if ($count < 0) {
            throw new ArgumentOutOfRangeException('count', 'Count cannot be less than zero.');
        }
        $trim = ($options->value & StringSplitOptions::TrimEntries->value) !== 0;
        $removeEmpty = ($options->value & StringSplitOptions::RemoveEmptyEntries->value) !== 0;
        $separators = array_values(array_filter((array) ($separator ?? []), static fn (string $p): bool => $p !== ''));
        if ($count === 0 || ($s === '' && $removeEmpty)) {
            return [];
        }
        $pattern = $separator === null || ((array) $separator === [] )
            ? '/[\s\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]/u' // char.IsWhiteSpace
            : ($separators === [] ? null : '/' . implode('|', array_map(static fn (string $p): string => preg_quote($p, '/'), $separators)) . '/u');
        $finish = static fn (string $p): string => $trim ? self::trim($p) : $p;
        if ($pattern === null || $count === 1) {
            $only = $finish($s);

            return $removeEmpty && $only === '' ? [] : [$only];
        }
        // The parts, each with the offset where the rest of the string after it starts.
        $pieces = preg_split($pattern, $s, -1, PREG_SPLIT_OFFSET_CAPTURE) ?: [[$s, 0]];
        $parts = [];
        foreach ($pieces as $i => [$piece, $offset]) {
            $last = $i === count($pieces) - 1;
            if (count($parts) === $count - 1 && !$last) {
                if ($removeEmpty && $finish($piece) === '') {
                    continue; // empty parts before the rest are skipped
                }
                // The rest of the string, from this part on.
                $rest = $finish(substr($s, $offset));
                if (!($removeEmpty && $rest === '')) {
                    $parts[] = $rest;
                }

                return $parts;
            }
            $piece = $finish($piece);
            if (!($removeEmpty && $piece === '')) {
                $parts[] = $piece;
            }
        }

        return $parts;
    }

    /**
     * text.PadLeft(width[, c]): c (a space by default) added on the left up to width chars; unlike .NET, a
     * negative width is no ArgumentOutOfRangeException.
     */
    public static function padLeft(string $s, int $totalWidth, string $paddingChar = ' '): string
    {
        if ($totalWidth < 0) {
            throw new ArgumentOutOfRangeException('totalWidth', $totalWidth, "totalWidth ('$totalWidth') must be a non-negative value.");
        }
        $missing = $totalWidth - mb_strlen($s);

        return $missing > 0 ? str_repeat($paddingChar, $missing) . $s : $s;
    }

    /**
     * text.PadRight(width[, c]): c (a space by default) added on the right up to width chars; unlike .NET, a
     * negative width is no ArgumentOutOfRangeException.
     */
    public static function padRight(string $s, int $totalWidth, string $paddingChar = ' '): string
    {
        if ($totalWidth < 0) {
            throw new ArgumentOutOfRangeException('totalWidth', $totalWidth, "totalWidth ('$totalWidth') must be a non-negative value.");
        }
        $missing = $totalWidth - mb_strlen($s);

        return $missing > 0 ? $s . str_repeat($paddingChar, $missing) : $s;
    }

    /**
     * text.Insert(index, value): value inserted before the char at index. Not checked as in .NET (no
     * ArgumentOutOfRangeException): an index past the end appends, a negative one counts from the end.
     */
    public static function insert(string $s, int $startIndex, string $value): string
    {
        $length = mb_strlen($s);
        if ($startIndex < 0 || $startIndex > $length) {
            $index = $startIndex & 0xFFFFFFFF; // .NET compares (and shows) it as a uint
            throw new ArgumentOutOfRangeException('startIndex', $index, "startIndex ('$index') must be less than or equal to '$length'.");
        }

        return mb_substr($s, 0, $startIndex) . $value . mb_substr($s, $startIndex);
    }

    /**
     * text.Remove(start) drops the chars from start on, text.Remove(start, count) count chars. Not checked as in .NET (no
     * ArgumentOutOfRangeException): a negative start counts from the end, and a count past the end stops there.
     */
    public static function remove(string $s, int $startIndex, ?int $count = null): string
    {
        $length = mb_strlen($s);
        if ($count === null) {
            if ($startIndex < 0) {
                throw new ArgumentOutOfRangeException('startIndex', 'StartIndex cannot be less than zero.');
            }
            if ($startIndex > $length) {
                throw new ArgumentOutOfRangeException('startIndex', 'startIndex cannot be larger than length of string.');
            }

            return mb_substr($s, 0, $startIndex);
        }
        foreach (['startIndex' => $startIndex, 'count' => $count] as $name => $value) {
            if ($value < 0) {
                throw new ArgumentOutOfRangeException($name, $value, "$name ('$value') must be a non-negative value.");
            }
        }
        if ($count > $length - $startIndex) {
            $rest = $length - $startIndex;
            throw new ArgumentOutOfRangeException('count', $count, "count ('$count') must be less than or equal to '$rest'.");
        }

        return mb_substr($s, 0, $startIndex) . mb_substr($s, $startIndex + $count);
    }

    /**
     * text[i]: the character at $index; IndexOutOfRangeException outside the string.
     *
     * @internal the compiler calls it for an indexer of a string
     */
    public static function at(string $s, int $index): string
    {
        $c = $index < 0 ? '' : mb_substr($s, $index, 1);
        if ($c === '') {
            throw new IndexOutOfRangeException();
        }

        return $c;
    }

    /**
     * text.AsSpan(1, 2): some of its characters.
     *
     * @return ReadOnlySpan<mixed>
     * @sharp-return ReadOnlySpan<char>
     */
    public static function asSpan(string $s, int $start = 0, ?int $length = null): ReadOnlySpan
    {
        return ReadOnlySpan::of($s)->slice($start, $length);
    }

    /**
     * @return list<string> one-character strings
     * @sharp-return char[]
     */
    public static function toCharArray(string $s): array
    {
        return mb_str_split($s);
    }

    /**
     * The chars of a string used as an IEnumerable<char> ("text".Reverse()); null stays null for ?.
     *
     * @internal
     * @return list<string>|null
     */
    public static function chars(?string $s): ?array
    {
        return $s === null ? null : mb_str_split($s);
    }

    /**
     * text.CompareTo(other): as string.Compare(text, other): by the lower-case forms, then lowercase before
     * uppercase ("a" < "A" < "b"); any string is after null.
     */
    public static function compareTo(string $s, ?string $other): int
    {
        return self::compare($s, $other);
    }

    /** text.GetHashCode(): the crc32 of the text, the same in every run (.NET's string hash changes from run to run). */
    public static function getHashCode(string $s): int
    {
        return crc32($s);
    }
}
