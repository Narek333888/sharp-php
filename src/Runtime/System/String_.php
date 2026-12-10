<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\TypedNumber;
use SharpPhp\Runtime\System\Globalization\CompareInfo;
use SharpPhp\Runtime\System\Globalization\CompareOptions;
use SharpPhp\Runtime\System\Globalization\CultureInfo;
use SharpPhp\Runtime\System\Text\NormalizationForm;
use SharpPhp\Runtime\System\Text\Rune;

/**
 * System.String. Static members (string.Join) and, taking the string as the first
 * argument, instance members (text.ToUpper() compiles to String_::ToUpper($text)).
 *
 * A char is one Unicode code point, so lengths and indexes count code points: for text of the Basic Multilingual Plane
 * (U+0000 to U+FFFF) they are .NET's, a character above U+FFFF ("😀") is one char where .NET counts two.
 */
final class String_
{
    /**
     * .NET's white space (char.IsWhiteSpace) as a PCRE class.
     *
     * @internal
     */
    public const string WHITE_SPACE = '[\x09-\x0D\x20\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]';

    public const string Empty = '';

    private const string INDEX_LESS = 'Index was out of range. Must be non-negative and less than the size of the collection.';

    private const string INDEX_LESS_OR_EQUAL = 'Index was out of range. Must be non-negative and less than or equal to the size of the collection.';

    private const string COUNT = 'Count must be positive and count must refer to a location within the string/array/collection.';

    /** @var array<string, true> the strings that string.Intern was given */
    private static array $interned = [];

    // ---- static members ----------------------------------------------

    /**
     * string.Join(separator, values) of an array or of the arguments (params): the values' text with the separator
     * between them; a null separator is "", a null value "". An array passed as one object is one value
     * (string.Join(",", (object)numbers) writes System.Int32[]); a List or a LINQ result is Join(separator, sequence).
     *
     * @sharp-overload fn(char $separator, list<object|null>|null ...$values)
     * @sharp-overload fn(char $separator, list<string|null>|null ...$value)
     * @sharp-overload fn(string|null $separator, list<object|null>|null ...$values)
     * @sharp-overload fn(string|null $separator, list<string|null>|null ...$value)
     * @sharp-typed-numbers $values
     * @sharp-null-params string[] value
     * @sharp-null-params values
     * @sharp-dynamic joinDynamic
     */
    public static function join(?string $separator, mixed ...$values): string
    {
        return implode($separator ?? '', array_map(Op::str(...), $values));
    }

    /**
     * string.Join(separator, values) of a sequence: the elements' text with the separator between them.
     *
     * @sharp-name Join
     * @sharp-template T
     * @param iterable<mixed> $values
     * @sharp-overload fn(string|null $separator, iterable<string|null>|null $values)
     * @sharp-overload fn(char $separator, iterable<T>|null $values)
     * @sharp-overload fn(string|null $separator, iterable<T>|null $values)
     * @sharp-typed-numbers $values elements
     * @sharp-not-null values
     */
    public static function joinSequence(?string $separator, iterable $values): string
    {
        $parts = [];
        foreach ($values as $value) {
            $parts[] = Op::str($value);
        }

        return implode($separator ?? '', $parts);
    }

    /**
     * string.Join(separator, d) of a dynamic d, which .NET binds at run time: a sequence or an object[] gives the
     * elements, anything else is one value.
     *
     * @internal
     * @sharp-hidden
     */
    public static function joinDynamic(?string $separator, mixed ...$values): string
    {
        // A null alone is one null value (string.Join(",", (string)null) is ""), not a null array.
        return count($values) === 1 && is_iterable($values[0]) ? self::joinSequence($separator, $values[0]) : self::join($separator, ...$values);
    }

    /**
     * string.Join(separator, value, startIndex, count): count strings of the array from startIndex on.
     *
     * @sharp-name Join
     * @param Array_<mixed>|null $value
     * @sharp-overload fn(string|null $separator, string[]|null $value, int $startIndex, int $count)
     * @sharp-overload fn(char $separator, string[]|null $value, int $startIndex, int $count)
     */
    public static function joinRange(?string $separator, ?Array_ $value, int $startIndex, int $count): string
    {
        if ($value === null) {
            throw new ArgumentNullException('value');
        }
        self::checkNonNegative('startIndex', $startIndex);
        self::checkNonNegative('count', $count);
        self::checkAtMost('startIndex', $startIndex, count($value->items) - $count);

        return implode($separator ?? '', array_map(Op::str(...), array_slice($value->items, $startIndex, $count)));
    }

    /**
     * new string('-', 5), new string(chars), new string(chars, start, length) and new string(span): C#'s string
     * constructors. A null array is "".
     *
     * @internal the compiler calls it for "new string(...)"
     * @param string|list<mixed>|Array_<mixed>|Span<mixed>|ReadOnlySpan<mixed>|null $value a char, chars or a span
     */
    public static function __new(string|array|Array_|Span|ReadOnlySpan|null $value, ?int $countOrStart = null, ?int $length = null): string
    {
        if (is_string($value)) {
            self::checkNonNegative('count', (int) $countOrStart);

            return str_repeat($value, (int) $countOrStart);
        }
        if ($value instanceof Span || $value instanceof ReadOnlySpan) {
            return implode('', array_map(Op::str(...), $value->toArray()->items));
        }
        $chars = $value instanceof Array_ ? $value->items : $value;
        if ($countOrStart === null) {
            return implode('', array_map(Op::str(...), $chars ?? []));
        }
        if ($chars === null) {
            throw new ArgumentNullException('value');
        }
        self::checkNonNegative('startIndex', $countOrStart);
        self::checkNonNegative('length', (int) $length);
        self::checkAtMost('startIndex', $countOrStart, count($chars) - (int) $length);

        return implode('', array_map(Op::str(...), array_slice($chars, $countOrStart, $length)));
    }

    /**
     * string.Concat(a, b, ...): the arguments' text, null as ""; an array is the arguments themselves when it is an
     * object[] or a string[] (C#'s params), else one value (string.Concat((object)numbers) is System.Int32[]). A List or
     * a LINQ result is Concat(sequence).
     *
     * @sharp-overload fn(object|null $arg0)
     * @sharp-overload fn(object|null $arg0, object|null $arg1)
     * @sharp-overload fn(object|null $arg0, object|null $arg1, object|null $arg2)
     * @sharp-overload fn(list<object|null>|null ...$args)
     * @sharp-overload fn(ReadOnlySpan<char> $str0, ReadOnlySpan<char> $str1)
     * @sharp-overload fn(ReadOnlySpan<char> $str0, ReadOnlySpan<char> $str1, ReadOnlySpan<char> $str2)
     * @sharp-overload fn(ReadOnlySpan<char> $str0, ReadOnlySpan<char> $str1, ReadOnlySpan<char> $str2, ReadOnlySpan<char> $str3)
     * @sharp-overload fn(string|null $str0, string|null $str1)
     * @sharp-overload fn(string|null $str0, string|null $str1, string|null $str2)
     * @sharp-overload fn(string|null $str0, string|null $str1, string|null $str2, string|null $str3)
     * @sharp-overload fn(list<string|null>|null ...$values)
     * @sharp-typed-numbers $values
     * @sharp-null-params string[] values
     * @sharp-null-params args
     * @sharp-dynamic concatDynamic
     */
    public static function concat(mixed ...$values): string
    {
        return implode('', array_map(Op::str(...), $values));
    }

    /**
     * string.Concat(sequence) of a List, an array or a LINQ result: its elements' text (C#'s Concat(IEnumerable<string>)
     * and Concat<T>(IEnumerable<T>)).
     *
     * @sharp-name Concat
     * @sharp-template T
     * @param iterable<mixed> $values
     * @sharp-overload fn(iterable<string|null>|null $values)
     * @sharp-overload fn(iterable<T>|null $values)
     * @sharp-typed-numbers $values elements
     * @sharp-not-null values
     */
    public static function concatSequence(iterable $values): string
    {
        $parts = [];
        foreach ($values as $value) {
            $parts[] = Op::str($value);
        }

        return implode('', $parts);
    }

    /**
     * string.Concat(d) of a dynamic d, which .NET binds at run time: a sequence or an object[] gives the elements.
     *
     * @internal
     * @sharp-hidden
     */
    public static function concatDynamic(mixed ...$values): string
    {
        return count($values) === 1 && is_iterable($values[0]) ? self::concatSequence($values[0]) : self::concat(...$values);
    }

    /** string.Copy(str): a copy of the string (the same text); ArgumentNullException for null. */
    public static function copy(?string $str): string
    {
        return $str ?? throw new ArgumentNullException('str');
    }

    /**
     * string.Create(length, state, (span, state) => ...): a string of length chars, which the action writes into the
     * span it is given.
     *
     * @template TState
     * @param TState $state
     * @param \Closure(Span<string>, TState): void|null $action
     * @sharp-overload fn(int $length, TState $state, \Closure(Span<char>, TState): void $action)
     */
    public static function create(int $length, mixed $state, ?\Closure $action): string
    {
        if ($action === null) {
            throw new ArgumentNullException('action');
        }
        if ($length <= 0) {
            return $length === 0 ? '' : throw new ArgumentOutOfRangeException('length');
        }
        $chars = new Array_(array_fill(0, $length, "\0"), 'char');
        $action(new Span($chars), $state);

        return implode('', array_map(Op::str(...), $chars->items));
    }

    /** string.Intern(str): the string; it is interned from now on (string.IsInterned gives it). */
    public static function intern(?string $str): string
    {
        if ($str === null) {
            throw new ArgumentNullException('str');
        }
        self::$interned[$str] = true;

        return $str;
    }

    /**
     * string.IsInterned(str): the string when string.Intern was given it, else null. (.NET also interns the string
     * literals of a program; SharpPHP only the strings given to Intern.)
     */
    public static function isInterned(?string $str): ?string
    {
        if ($str === null) {
            throw new ArgumentNullException('str');
        }

        return isset(self::$interned[$str]) ? $str : null;
    }

    /** string.IsNullOrEmpty(s): true for null and "" only; a string of spaces is not empty (see IsNullOrWhiteSpace). */
    public static function isNullOrEmpty(?string $value): bool
    {
        return $value === null || $value === '';
    }

    /**
     * string.IsNullOrWhiteSpace(s): true for null, "" and strings of only white space (char.IsWhiteSpace: \t to \r, space
     * and the Unicode spaces).
     */
    public static function isNullOrWhiteSpace(?string $value): bool
    {
        return $value === null || self::trim($value) === '';
    }

    /**
     * string.Format(provider, format, args): composite formatting with the provider's culture (CultureInfo,
     * NumberFormatInfo), or with the ICustomFormatter that its GetFormat gives; IFormattable arguments get the provider.
     * (Declared before Format(format, args): the compiler passes a culture argument to the method then.)
     *
     * @sharp-name Format
     * @sharp-overload fn(IFormatProvider|null $provider, string $format, object|null $arg0)
     * @sharp-overload fn(IFormatProvider|null $provider, string $format, object|null $arg0, object|null $arg1)
     * @sharp-overload fn(IFormatProvider|null $provider, string $format, object|null $arg0, object|null $arg1, object|null $arg2)
     * @sharp-overload fn(IFormatProvider|null $provider, string $format, list<object|null>|null ...$args)
     * @sharp-typed-numbers $args
     * @sharp-null-params args
     */
    public static function formatWithProvider(?IFormatProvider $provider, ?string $format, mixed ...$args): string
    {
        return self::compose($provider, $format, $args);
    }

    /**
     * Composite formatting: string.Format("{0} is {1:F2}", name, value), with "{index[,alignment][:format]}" items and
     * "{{" and "}}" for braces; FormatException for a malformed format, as .NET reports it. An array is the arguments
     * themselves when it is an object[] or a string[] (C#'s params), else one argument (System.Int32[]).
     *
     * @sharp-name Format
     * @sharp-overload fn(string $format, object|null $arg0)
     * @sharp-overload fn(string $format, object|null $arg0, object|null $arg1)
     * @sharp-overload fn(string $format, object|null $arg0, object|null $arg1, object|null $arg2)
     * @sharp-overload fn(string $format, list<object|null>|null ...$args)
     * @sharp-typed-numbers $args
     * @sharp-null-params args
     * @sharp-dynamic formatDynamic
     */
    public static function format(?string $format, mixed ...$args): string
    {
        return self::compose(null, $format, $args);
    }

    /**
     * string.Format(format, d) of a dynamic d, which .NET binds at run time: an object[] or a string[] is the arguments.
     *
     * @internal
     * @sharp-hidden
     */
    public static function formatDynamic(?string $format, mixed ...$args): string
    {
        if (count($args) === 1 && $args[0] instanceof Array_ && ($args[0]->of === null || $args[0]->of === 'object' || $args[0]->of === 'string')) {
            $args = $args[0]->items;
        }

        return self::compose(null, $format, $args);
    }

    /**
     * The composite format with these arguments, as .NET's string.Format(provider, format, args) writes it.
     *
     * @param array<mixed> $args
     * @internal for Console, TextWriter, StringBuilder and FormattableString
     */
    public static function compose(?IFormatProvider $provider, ?string $format, array $args): string
    {
        if ($format === null) {
            throw new ArgumentNullException('format');
        }
        $args = array_values($args);
        if ($provider !== null) {
            return CultureInfo::using($provider, static fn(): string => self::composeText($provider, $format, $args));
        }

        return self::composeText(null, $format, $args);
    }

    /**
     * @param list<mixed> $args
     */
    private static function composeText(?IFormatProvider $provider, string $format, array $args): string
    {
        $custom = $provider?->getFormat(Type::ofClass(ICustomFormatter::class));
        $custom = $custom instanceof ICustomFormatter ? $custom : null;
        $result = '';
        $length = strlen($format);
        $pos = 0;
        while (true) {
            // The text up to the next brace, with "{{" and "}}" as braces.
            while (true) {
                if ($pos >= $length) {
                    return $result;
                }
                $until = strcspn($format, '{}', $pos);
                $result .= substr($format, $pos, $until);
                $pos += $until;
                if ($pos >= $length) {
                    return $result;
                }
                $brace = $format[$pos];
                $ch = self::nextFormatChar($format, $pos);
                if ($ch === $brace) {
                    $result .= $ch;
                    $pos++;
                    continue;
                }
                if ($brace !== '{') {
                    self::formatError($format, $pos, 'Unexpected closing brace without a corresponding opening brace.');
                }
                break;
            }
            // The item: an index, an alignment after a comma, a format after a colon, spaces between them.
            if (!ctype_digit($ch)) {
                self::formatError($format, $pos, 'Expected an ASCII digit.');
            }
            $index = (int) $ch;
            $width = 0;
            $left = false;
            $itemFormat = null;
            $ch = self::nextFormatChar($format, $pos);
            if ($ch !== '}') {
                while (ctype_digit($ch) && $index < 1_000_000) {
                    $index = $index * 10 + (int) $ch;
                    $ch = self::nextFormatChar($format, $pos);
                }
                while ($ch === ' ') {
                    $ch = self::nextFormatChar($format, $pos);
                }
                if ($ch === ',') {
                    do {
                        $ch = self::nextFormatChar($format, $pos);
                    } while ($ch === ' ');
                    if ($ch === '-') {
                        $left = true;
                        $ch = self::nextFormatChar($format, $pos);
                    }
                    if (!ctype_digit($ch)) {
                        self::formatError($format, $pos, 'Expected an ASCII digit.');
                    }
                    $width = (int) $ch;
                    $ch = self::nextFormatChar($format, $pos);
                    while (ctype_digit($ch) && $width < 1_000_000) {
                        $width = $width * 10 + (int) $ch;
                        $ch = self::nextFormatChar($format, $pos);
                    }
                    while ($ch === ' ') {
                        $ch = self::nextFormatChar($format, $pos);
                    }
                }
                if ($ch !== '}') {
                    if ($ch !== ':') {
                        self::formatError($format, $pos, 'Format item ends prematurely.');
                    }
                    $start = $pos + 1;
                    while (true) {
                        $ch = self::nextFormatChar($format, $pos);
                        if ($ch === '}') {
                            break;
                        }
                        if ($ch === '{') {
                            self::formatError($format, $pos, 'Format item ends prematurely.');
                        }
                    }
                    $itemFormat = substr($format, $start, $pos - $start);
                }
            }
            $pos++;
            if (!array_key_exists($index, $args)) {
                throw new FormatException('Index (zero based) must be greater than or equal to zero and less than the size of the argument list.');
            }
            $arg = $args[$index];
            $itemFormat = $itemFormat === '' ? null : $itemFormat;
            // An ICustomFormatter writes the argument, unless it gives null; an IFormattable gets the provider.
            $text = $custom?->format($itemFormat, $arg instanceof TypedNumber ? $arg->value : $arg, $provider);
            $text ??= match (true) {
                $provider !== null && $arg instanceof IFormattable => Op::str($arg->toString($itemFormat, $provider)),
                $itemFormat !== null => Op::format($arg, $itemFormat),
                default => Op::written($arg),
            };
            $result .= $width > 0 ? Op::align($text, $left ? -$width : $width) : $text;
        }
    }

    /**
     * The char after $pos of a composite format, which moves on to it; FormatException at the end of the format.
     *
     * @param-out int $pos
     */
    private static function nextFormatChar(string $format, int &$pos): string
    {
        $pos++;
        if ($pos >= strlen($format)) {
            self::formatError($format, $pos, 'Format item ends prematurely.');
        }

        return $format[$pos];
    }

    /** .NET's FormatException for a malformed composite format, at the char offset of byte $pos. */
    private static function formatError(string $format, int $pos, string $reason): never
    {
        $offset = mb_strlen(substr($format, 0, $pos));
        throw new FormatException("Input string was not in a correct format. Failure to parse near offset $offset. $reason");
    }

    /**
     * string.Compare: negative, zero or positive; null comes first. Of two strings, or of length chars of each from
     * indexA and indexB; by the current culture (or the one given), ignoring case if asked, or by a StringComparison.
     *
     * @sharp-overload fn(string|null $strA, string|null $strB)
     * @sharp-overload fn(string|null $strA, string|null $strB, bool $ignoreCase)
     * @sharp-overload fn(string|null $strA, string|null $strB, StringComparison $comparisonType)
     * @sharp-overload fn(string|null $strA, string|null $strB, CompareOptions $options)
     * @sharp-overload fn(string|null $strA, string|null $strB, bool $ignoreCase, CultureInfo|null $culture)
     * @sharp-overload fn(string|null $strA, string|null $strB, CultureInfo|null $culture, CompareOptions $options)
     * @sharp-overload fn(string|null $strA, int $indexA, string|null $strB, int $indexB, int $length)
     * @sharp-overload fn(string|null $strA, int $indexA, string|null $strB, int $indexB, int $length, bool $ignoreCase)
     * @sharp-overload fn(string|null $strA, int $indexA, string|null $strB, int $indexB, int $length, StringComparison $comparisonType)
     * @sharp-overload fn(string|null $strA, int $indexA, string|null $strB, int $indexB, int $length, CompareOptions $options)
     * @sharp-overload fn(string|null $strA, int $indexA, string|null $strB, int $indexB, int $length, bool $ignoreCase, CultureInfo|null $culture)
     * @sharp-overload fn(string|null $strA, int $indexA, string|null $strB, int $indexB, int $length, CultureInfo|null $culture, CompareOptions $options)
     */
    public static function compare(?string $strA, mixed ...$args): int
    {
        if (!is_int($args[0] ?? null)) {
            // (strA, strB [, ignoreCase | comparisonType | options] [, culture] | [, culture, options])
            [$strB, $how, $culture] = [$args[0] ?? null, array_key_exists(1, $args) ? $args[1] : false, $args[2] ?? null];
            if ($how instanceof CultureInfo || ($how === null && count($args) === 3)) {
                [$how, $culture] = [$culture, $how];
            }

            return CultureInfo::using($culture instanceof CultureInfo ? $culture : null, static fn(): int => self::compared($strA, is_string($strB) ? $strB : null, self::comparison($how)));
        }
        $int = static fn(mixed $value): int => is_int($value) ? $value : 0;
        [$indexA, $strB, $indexB, $length] = [$int($args[0]), $args[1] ?? null, $int($args[2] ?? 0), $int($args[3] ?? 0)];
        $strB = is_string($strB) ? $strB : null;
        [$how, $culture] = [array_key_exists(4, $args) ? $args[4] : false, $args[5] ?? null];
        if ($how instanceof CultureInfo || ($how === null && count($args) === 6)) {
            [$how, $culture] = [$culture, $how];
        }
        $comparison = self::comparison($how);
        if ($how instanceof StringComparison) {
            // .NET checks these overloads' arguments itself, after the nulls.
            if ($strA === null || $strB === null) {
                return $strA === $strB ? 0 : ($strA === null ? -1 : 1);
            }
            self::checkNonNegative('length', $length);
            if ($indexA < 0 || $indexB < 0) {
                throw new ArgumentOutOfRangeException($indexA < 0 ? 'indexA' : 'indexB', self::INDEX_LESS_OR_EQUAL);
            }
            if (mb_strlen($strA) - $indexA < 0 || mb_strlen($strB) - $indexB < 0) {
                throw new ArgumentOutOfRangeException(mb_strlen($strA) - $indexA < 0 ? 'indexA' : 'indexB', self::INDEX_LESS_OR_EQUAL);
            }
            if ($length === 0) {
                return 0;
            }
        }
        // As CompareInfo.Compare(string1, offset1, length1, string2, offset2, length2): lengths cut at the ends.
        $lengthA = $strA === null ? $length : min($length, mb_strlen($strA) - $indexA);
        $lengthB = $strB === null ? $length : min($length, mb_strlen($strB) - $indexB);
        $fits = static fn(?string $s, int $offset, int $count): bool => $s === null
            ? $offset === 0 && $count === 0
            : $offset >= 0 && $count >= 0 && $offset + $count <= mb_strlen($s);
        if (!$fits($strA, $indexA, $lengthA) || !$fits($strB, $indexB, $lengthB)) {
            foreach (['length1' => $lengthA, 'length2' => $lengthB, 'offset1' => $indexA, 'offset2' => $indexB] as $name => $value) {
                self::checkNonNegative($name, $value);
            }
            throw new ArgumentOutOfRangeException($fits($strA, $indexA, $lengthA) ? 'string2' : 'string1', 'Offset and length must refer to a position in the string.');
        }
        if ($strA === null || $strB === null) {
            return $strA === $strB ? 0 : ($strA === null ? -1 : 1);
        }
        $a = mb_substr($strA, $indexA, $lengthA);
        $b = mb_substr($strB, $indexB, $lengthB);
        if ($comparison === StringComparison::Ordinal || $comparison === StringComparison::OrdinalIgnoreCase) {
            return $comparison === StringComparison::Ordinal ? self::sequenceCompare($a, $b) : self::sequenceCompare(self::upper($a), self::upper($b));
        }

        return CultureInfo::using($culture instanceof CultureInfo ? $culture : null, static fn(): int => self::compared($a, $b, $comparison));
    }

    /** The StringComparison of a Compare overload's ignoreCase, comparisonType or options. */
    private static function comparison(mixed $how): StringComparison
    {
        return match (true) {
            $how instanceof StringComparison => $how,
            $how instanceof CompareOptions => CompareInfo::comparison($how),
            default => $how === true ? StringComparison::CurrentCultureIgnoreCase : StringComparison::CurrentCulture,
        };
    }

    /** Two strings (or nulls) compared as string.Compare(a, b, comparisonType) compares them. */
    private static function compared(?string $a, ?string $b, StringComparison $comparisonType): int
    {
        if ($a === null || $b === null) {
            return ($a === null ? 0 : 1) - ($b === null ? 0 : 1);
        }

        return match ($comparisonType) {
            StringComparison::Ordinal => self::ordinal($a, $b, firstCharFirst: true),
            // As .NET: OrdinalIgnoreCase compares the upper-case forms.
            StringComparison::OrdinalIgnoreCase => self::ordinal(self::upper($a), self::upper($b), firstCharFirst: false),
            // The invariant culture's order whatever the current culture is (sv-SE puts "ä" after "z").
            StringComparison::InvariantCulture, StringComparison::InvariantCultureIgnoreCase => CultureInfo::using(CultureInfo::getInvariantCulture(), static fn(): int => Op::compareStrings($a, $b, $comparisonType->ignoresCase())),
            default => Op::compareStrings($a, $b, $comparisonType->ignoresCase()),
        };
    }

    /**
     * string.CompareOrdinal(a, b), or of length characters from indexA and indexB: the difference of the first
     * characters that differ, or of the lengths; null comes first.
     *
     * @sharp-overload fn(string|null $strA, string|null $strB)
     * @sharp-overload fn(string|null $strA, int $indexA, string|null $strB, int $indexB, int $length)
     */
    public static function compareOrdinal(?string $strA, int|string|null $indexAOrStrB, ?string $strB = null, ?int $indexB = null, ?int $length = null): int
    {
        if (!is_int($indexAOrStrB)) {
            $strB = $indexAOrStrB;
            if ($strA === null || $strB === null) {
                return $strA === $strB ? 0 : ($strA === null ? -1 : 1);
            }

            return self::sequenceCompare($strA, $strB);
        }
        [$indexA, $indexB, $length] = [$indexAOrStrB, (int) $indexB, (int) $length];
        if ($strA === null || $strB === null) {
            return $strA === $strB ? 0 : ($strA === null ? -1 : 1);
        }
        self::checkNonNegative('length', $length);
        if ($indexA < 0 || $indexB < 0) {
            throw new ArgumentOutOfRangeException($indexA < 0 ? 'indexA' : 'indexB', 'Non-negative number required.');
        }
        $lengthA = min($length, mb_strlen($strA) - $indexA);
        $lengthB = min($length, mb_strlen($strB) - $indexB);
        if ($lengthA < 0 || $lengthB < 0) {
            throw new ArgumentOutOfRangeException($lengthA < 0 ? 'indexA' : 'indexB', self::INDEX_LESS_OR_EQUAL);
        }

        return $length === 0 ? 0 : self::sequenceCompare(mb_substr($strA, $indexA, $lengthA), mb_substr($strB, $indexB, $lengthB));
    }

    /** The difference of the first chars that differ, else of the lengths (.NET's SequenceCompareTo of chars). */
    private static function sequenceCompare(string $a, string $b): int
    {
        if ($a === $b) {
            return 0;
        }
        $x = mb_str_split($a);
        $y = mb_str_split($b);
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

    /**
     * The text in upper or lower case as a culture has it (.NET with ICU): one char for one char; Turkish and
     * Azerbaijani have 'i' and 'İ', 'ı' and 'I' as pairs, the invariant culture keeps 'İ' and 'ı' as they are.
     *
     * @internal
     */
    public static function changeCase(string $s, bool $upper, CultureInfo $culture): string
    {
        $language = strtolower(strtok($culture->Name, '-_') ?: '');
        if ($language === 'tr' || $language === 'az') {
            $s = $upper ? str_replace('i', 'İ', $s) : str_replace('I', 'ı', $s);
        } elseif ($language === '' && str_contains($s, $upper ? 'ı' : 'İ')) {
            $keep = $upper ? 'ı' : 'İ';

            return implode($keep, array_map(static fn(string $part): string => self::changeCase($part, $upper, $culture), explode($keep, $s)));
        }

        return $upper ? self::upper($s) : self::lower($s);
    }

    /**
     * string.Equals(a, b) and a.Equals(b), optionally with a StringComparison; a value that is no string is not equal.
     *
     * @sharp-overload fn(string|null $a, string|null $b)
     * @sharp-overload fn(string|null $a, object|null $b)
     * @sharp-overload fn(string|null $a, string|null $b, StringComparison $comparisonType)
     */
    public static function equals(?string $a, mixed $b, ?StringComparison $comparisonType = null): bool
    {
        if (!is_string($b)) {
            return $a === null && $b === null;
        }
        if ($a === null || $comparisonType === null || $comparisonType === StringComparison::Ordinal) {
            return $a === $b;
        }
        if ($comparisonType === StringComparison::OrdinalIgnoreCase) {
            return self::upper($a) === self::upper($b);
        }

        // The culture kinds: equal where the culture's comparison finds no difference ("\u00e9" and "e\u0301").
        return self::compared($a, $b, $comparisonType) === 0;
    }

    // ---- instance members (receiver first) ---------------------------

    public static function toString(string $s): string
    {
        return $s;
    }

    /**
     * text.Clone(): the string itself, as an object.
     *
     * @sharp-return object
     */
    public static function clone(string $s): string
    {
        return $s;
    }

    /**
     * text.ToUpper(): the upper case of the current culture (en-US unless it is changed), text.ToUpper(culture) of
     * that culture: one char for one char ("ß" stays "ß"), and "i" is "İ" in Turkish, as in .NET.
     *
     * @sharp-overload fn(string $s)
     * @sharp-overload fn(string $s, CultureInfo|null $culture)
     */
    public static function toUpper(string $s, ?CultureInfo $culture = null): string
    {
        return self::changeCase($s, true, $culture ?? CultureInfo::getCurrentCulture());
    }

    /**
     * text.ToLower(): the lower case of the current culture (en-US unless it is changed), text.ToLower(culture) of
     * that culture: one char for one char ("ΣΑΣ" is "σασ"), and "I" is "ı" in Turkish, as in .NET.
     *
     * @sharp-overload fn(string $s)
     * @sharp-overload fn(string $s, CultureInfo|null $culture)
     */
    public static function toLower(string $s, ?CultureInfo $culture = null): string
    {
        return self::changeCase($s, false, $culture ?? CultureInfo::getCurrentCulture());
    }

    /** text.ToUpperInvariant(): the upper case of the invariant culture ("ß" stays "ß", "ı" stays "ı", as in .NET). */
    public static function toUpperInvariant(string $s): string
    {
        return self::changeCase($s, true, CultureInfo::getInvariantCulture());
    }

    /** text.ToLowerInvariant(): the lower case of the invariant culture ("ΣΑΣ" is "σασ", "İ" stays "İ", as in .NET). */
    public static function toLowerInvariant(string $s): string
    {
        return self::changeCase($s, false, CultureInfo::getInvariantCulture());
    }

    /**
     * text.Trim() removes white space (char.IsWhiteSpace) from both ends; text.Trim('a', 'b') the characters given.
     *
     * @param string ...$chars single characters
     * @sharp-null-params []
     */
    public static function trim(string $s, string ...$chars): string
    {
        return self::trimmedEnd(self::trimmedStart($s, implode('', $chars)), implode('', $chars));
    }

    /**
     * text.TrimStart() / text.TrimStart(c): as Trim(), at the start only.
     *
     * @param string ...$chars single characters
     * @sharp-null-params []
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
     * @sharp-null-params []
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
        return '(?:' . implode('|', array_map(static fn(string $c): string => preg_quote($c, '/'), mb_str_split($chars))) . ')';
    }

    /**
     * text.Contains(value): ordinal (case-sensitive), as in .NET; with an IgnoreCase StringComparison, ignoring case.
     * The value is a string or a char.
     *
     * @sharp-overload fn(string $s, string|null $value)
     * @sharp-overload fn(string $s, string|null $value, StringComparison $comparisonType)
     * @sharp-overload fn(string $s, char $value)
     * @sharp-overload fn(string $s, char $value, StringComparison $comparisonType)
     */
    public static function contains(string $s, ?string $value, ?StringComparison $comparisonType = null): bool
    {
        if ($value === null) {
            throw new ArgumentNullException('value');
        }

        return $comparisonType?->ignoresCase() === true ? str_contains(self::upper($s), self::upper($value)) : str_contains($s, $value);
    }

    /**
     * text.StartsWith(value): ordinal (.NET compares by culture); ignoring case with an IgnoreCase StringComparison or
     * ignoreCase true. The value is a string or a char.
     *
     * @sharp-overload fn(string $s, string|null $value)
     * @sharp-overload fn(string $s, string|null $value, StringComparison $comparisonType)
     * @sharp-overload fn(string $s, string|null $value, bool $ignoreCase)
     * @sharp-overload fn(string $s, string|null $value, bool $ignoreCase, CultureInfo|null $culture)
     * @sharp-overload fn(string $s, char $value)
     */
    public static function startsWith(string $s, ?string $value, StringComparison|bool|null $comparisonType = null, ?CultureInfo $culture = null): bool
    {
        if ($value === null) {
            throw new ArgumentNullException('value');
        }
        if ($comparisonType === true || ($comparisonType instanceof StringComparison && $comparisonType->ignoresCase())) {
            return self::upper(mb_substr($s, 0, mb_strlen($value))) === self::upper($value);
        }

        return str_starts_with($s, $value);
    }

    /**
     * text.EndsWith(value): ordinal (.NET compares by culture); ignoring case with an IgnoreCase StringComparison or
     * ignoreCase true. The value is a string or a char.
     *
     * @sharp-overload fn(string $s, string|null $value)
     * @sharp-overload fn(string $s, string|null $value, StringComparison $comparisonType)
     * @sharp-overload fn(string $s, string|null $value, bool $ignoreCase)
     * @sharp-overload fn(string $s, string|null $value, bool $ignoreCase, CultureInfo|null $culture)
     * @sharp-overload fn(string $s, char $value)
     */
    public static function endsWith(string $s, ?string $value, StringComparison|bool|null $comparisonType = null, ?CultureInfo $culture = null): bool
    {
        if ($value === null) {
            throw new ArgumentNullException('value');
        }
        if ($comparisonType === true || ($comparisonType instanceof StringComparison && $comparisonType->ignoresCase())) {
            $length = mb_strlen($value);

            return $length === 0 || self::upper(mb_substr($s, -$length)) === self::upper($value);
        }

        return str_ends_with($s, $value);
    }

    /**
     * text.IndexOf(value), (value, startIndex), (value, startIndex, count), each with a StringComparison too: the
     * position of the first match from startIndex on (within count chars), or -1; the value is a string or a char.
     * Ordinal unless the comparison ignores case (.NET compares strings by culture); an empty value is found at
     * startIndex. ArgumentOutOfRangeException for a range outside the string, as in .NET.
     *
     * @sharp-overload fn(string $s, char $value)
     * @sharp-overload fn(string $s, char $value, int $startIndex)
     * @sharp-overload fn(string $s, char $value, int $startIndex, int $count)
     * @sharp-overload fn(string $s, char $value, StringComparison $comparisonType)
     * @sharp-overload fn(string $s, string|null $value)
     * @sharp-overload fn(string $s, string|null $value, int $startIndex)
     * @sharp-overload fn(string $s, string|null $value, int $startIndex, int $count)
     * @sharp-overload fn(string $s, string|null $value, StringComparison $comparisonType)
     * @sharp-overload fn(string $s, string|null $value, int $startIndex, StringComparison $comparisonType)
     * @sharp-overload fn(string $s, string|null $value, int $startIndex, int $count, StringComparison $comparisonType)
     */
    public static function indexOf(string $s, ?string $value, int|StringComparison $startIndex = 0, int|StringComparison|null $count = null, ?StringComparison $comparisonType = null): int
    {
        if ($value === null) {
            throw new ArgumentNullException('value');
        }
        if ($startIndex instanceof StringComparison) {
            [$comparisonType, $startIndex] = [$startIndex, 0];
        }
        if ($count instanceof StringComparison) {
            [$comparisonType, $count] = [$count, null];
        }
        $ignoreCase = $comparisonType?->ignoresCase() === true;
        if ($startIndex === 0 && $count === null) {
            $pos = $ignoreCase ? mb_strpos(self::upper($s), self::upper($value)) : mb_strpos($s, $value);

            return $pos === false ? -1 : $pos;
        }
        $length = mb_strlen($s);
        if ($startIndex < 0 || $startIndex > $length) {
            throw new ArgumentOutOfRangeException('startIndex', self::INDEX_LESS_OR_EQUAL);
        }
        if ($count !== null && ($count < 0 || $count > $length - $startIndex)) {
            throw new ArgumentOutOfRangeException('count', self::COUNT);
        }
        $text = $count === null ? $s : mb_substr($s, 0, $startIndex + $count);
        $pos = $ignoreCase ? mb_strpos(self::upper($text), self::upper($value), $startIndex) : mb_strpos($text, $value, $startIndex);

        return $pos === false ? -1 : $pos;
    }

    /**
     * text.IndexOfAny(anyOf[, startIndex[, count]]): the position of the first of the chars, or -1.
     *
     * @param Array_<mixed>|list<string>|null $anyOf
     * @sharp-overload fn(string $s, char[]|null $anyOf)
     * @sharp-overload fn(string $s, char[]|null $anyOf, int $startIndex)
     * @sharp-overload fn(string $s, char[]|null $anyOf, int $startIndex, int $count)
     * @sharp-null-array $anyOf
     */
    public static function indexOfAny(string $s, Array_|array|null $anyOf, int $startIndex = 0, ?int $count = null): int
    {
        $chars = self::charsOf($anyOf, 'anyOf');
        $length = mb_strlen($s);
        if ($startIndex < 0 || $startIndex > $length) {
            throw new ArgumentOutOfRangeException('startIndex', self::INDEX_LESS_OR_EQUAL);
        }
        $count ??= $length - $startIndex;
        if ($count < 0 || $count > $length - $startIndex) {
            throw new ArgumentOutOfRangeException('count', self::COUNT);
        }
        if ($chars === []) {
            return -1;
        }
        $part = mb_substr($s, $startIndex, $count);
        if (preg_match('/' . self::anyOf(implode('', $chars)) . '/u', $part, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return -1;
        }

        return $startIndex + mb_strlen(substr($part, 0, $m[0][1]));
    }

    /**
     * text.LastIndexOfAny(anyOf[, startIndex[, count]]): the position of the last of the chars, searching backward
     * from startIndex (the last char by default) over count chars; -1 if there is none.
     *
     * @param Array_<mixed>|list<string>|null $anyOf
     * @sharp-overload fn(string $s, char[]|null $anyOf)
     * @sharp-overload fn(string $s, char[]|null $anyOf, int $startIndex)
     * @sharp-overload fn(string $s, char[]|null $anyOf, int $startIndex, int $count)
     * @sharp-null-array $anyOf
     */
    public static function lastIndexOfAny(string $s, Array_|array|null $anyOf, ?int $startIndex = null, ?int $count = null): int
    {
        $chars = self::charsOf($anyOf, 'anyOf');
        $length = mb_strlen($s);
        if ($length === 0) {
            return -1;
        }
        $startIndex ??= $length - 1;
        if ($startIndex < 0 || $startIndex >= $length) {
            throw new ArgumentOutOfRangeException('startIndex', self::INDEX_LESS);
        }
        $count ??= $startIndex + 1;
        if ($count < 0 || $count - 1 > $startIndex) {
            throw new ArgumentOutOfRangeException('count', self::COUNT);
        }
        $from = $startIndex - $count + 1;
        $part = mb_str_split(mb_substr($s, $from, $count));
        for ($i = count($part) - 1; $i >= 0; $i--) {
            if (in_array($part[$i], $chars, true)) {
                return $from + $i;
            }
        }

        return -1;
    }

    /**
     * The chars of a char[] argument.
     *
     * @param Array_<mixed>|list<mixed>|null $chars
     * @return list<string>
     */
    private static function charsOf(Array_|array|null $chars, string $paramName): array
    {
        if ($chars === null) {
            throw new ArgumentNullException($paramName);
        }

        return array_values(array_map(Op::str(...), $chars instanceof Array_ ? $chars->items : $chars));
    }

    /**
     * text.LastIndexOf(value), (value, startIndex), (value, startIndex, count), each with a StringComparison too: the
     * position of the last match, searching backward from startIndex (the last char by default) over count chars, or
     * -1; the value is a string or a char. Ordinal unless the comparison ignores case (.NET compares strings by
     * culture); as in .NET, an empty value is found after startIndex, and startIndex may be the length of the string.
     *
     * @sharp-overload fn(string $s, string|null $value)
     * @sharp-overload fn(string $s, string|null $value, int $startIndex)
     * @sharp-overload fn(string $s, string|null $value, int $startIndex, int $count)
     * @sharp-overload fn(string $s, string|null $value, StringComparison $comparisonType)
     * @sharp-overload fn(string $s, string|null $value, int $startIndex, StringComparison $comparisonType)
     * @sharp-overload fn(string $s, string|null $value, int $startIndex, int $count, StringComparison $comparisonType)
     */
    public static function lastIndexOf(string $s, ?string $value, int|StringComparison|null $startIndex = null, int|StringComparison|null $count = null, ?StringComparison $comparisonType = null): int
    {
        if ($value === null) {
            throw new ArgumentNullException('value');
        }
        if ($startIndex instanceof StringComparison) {
            [$comparisonType, $startIndex] = [$startIndex, null];
        }
        if ($count instanceof StringComparison) {
            [$comparisonType, $count] = [$count, null];
        }
        $ignoreCase = $comparisonType?->ignoresCase() === true;
        if ($startIndex === null && $count === null && $value !== '') {
            $pos = $ignoreCase ? mb_strrpos(self::upper($s), self::upper($value)) : mb_strrpos($s, $value);

            return $pos === false ? -1 : $pos;
        }
        $length = mb_strlen($s);
        $startIndex ??= $length - 1;
        $count ??= $startIndex + 1;
        if ($length === 0 && ($startIndex === -1 || $startIndex === 0)) {
            return $value === '' ? 0 : -1;
        }
        if ($startIndex < 0 || $startIndex > $length) {
            throw new ArgumentOutOfRangeException('startIndex', self::INDEX_LESS);
        }
        if ($startIndex === $length) {
            $startIndex--;
            if ($count > 0) {
                $count--;
            }
        }
        if ($count < 0 || $startIndex - $count + 1 < 0) {
            throw new ArgumentOutOfRangeException('count', self::COUNT);
        }
        if ($value === '') {
            return $startIndex + 1;
        }
        $from = $startIndex - $count + 1;
        $part = mb_substr($s, $from, $count);
        $pos = $ignoreCase ? mb_strrpos(self::upper($part), self::upper($value)) : mb_strrpos($part, $value);

        return $pos === false ? -1 : $from + $pos;
    }

    /**
     * text.LastIndexOf(c), (c, startIndex), (c, startIndex, count): the position of the last c, searching backward from
     * startIndex (the last char by default) over count chars, or -1.
     *
     * @sharp-name LastIndexOf
     * @sharp-overload fn(string $s, char $value)
     * @sharp-overload fn(string $s, char $value, int $startIndex)
     * @sharp-overload fn(string $s, char $value, int $startIndex, int $count)
     */
    public static function lastIndexOfChar(string $s, string $value, ?int $startIndex = null, ?int $count = null): int
    {
        if ($startIndex === null) {
            $pos = mb_strrpos($s, $value);

            return $pos === false ? -1 : $pos;
        }
        $length = mb_strlen($s);
        if ($length === 0) {
            return -1;
        }
        if ($startIndex < 0 || $startIndex >= $length) {
            throw new ArgumentOutOfRangeException('startIndex', self::INDEX_LESS);
        }
        $count ??= $startIndex + 1;
        if ($count < 0 || $count > $startIndex + 1) {
            throw new ArgumentOutOfRangeException('count', self::COUNT);
        }
        $from = $startIndex - $count + 1;
        $pos = mb_strrpos(mb_substr($s, $from, $count), $value);

        return $pos === false ? -1 : $from + $pos;
    }

    /** text.Substring(start[, length]): ArgumentOutOfRangeException for a range outside the string, as in .NET. */
    public static function substring(string $s, int $startIndex, ?int $length = null): string
    {
        $total = mb_strlen($s);
        if ($length === null) {
            if ($startIndex < 0) {
                self::checkNonNegative('startIndex', $startIndex);
            }
            if ($startIndex > $total) {
                throw new ArgumentOutOfRangeException('startIndex', 'startIndex cannot be larger than length of string.');
            }

            return mb_substr($s, $startIndex);
        }
        self::checkNonNegative('startIndex', $startIndex);
        if ($startIndex > $total) {
            throw new ArgumentOutOfRangeException('startIndex', 'startIndex cannot be larger than length of string.');
        }
        self::checkNonNegative('length', $length);
        if ($startIndex > $total - $length) {
            throw new ArgumentOutOfRangeException('length', 'Index and length must refer to a location within the string.');
        }

        return mb_substr($s, $startIndex, $length);
    }

    /**
     * text.Replace(oldValue, newValue): every occurrence, ordinal as in .NET (a null newValue removes them);
     * ArgumentException for an empty oldValue. With an IgnoreCase StringComparison (or ignoreCase true) it matches
     * ignoring case. text.Replace(oldChar, newChar) replaces chars.
     *
     * @sharp-overload fn(string $s, char $oldChar, char $newChar)
     * @sharp-overload fn(string $s, string|null $oldValue, string|null $newValue)
     * @sharp-overload fn(string $s, string|null $oldValue, string|null $newValue, StringComparison $comparisonType)
     * @sharp-overload fn(string $s, string|null $oldValue, string|null $newValue, bool $ignoreCase)
     * @sharp-overload fn(string $s, string|null $oldValue, string|null $newValue, bool $ignoreCase, CultureInfo|null $culture)
     */
    public static function replace(string $s, ?string $oldValue, ?string $newValue, StringComparison|bool|null $comparisonType = null, ?CultureInfo $culture = null): string
    {
        if ($oldValue === null) {
            throw new ArgumentNullException('oldValue');
        }
        if ($oldValue === '') {
            throw new ArgumentException('The value cannot be an empty string.', 'oldValue');
        }
        if ($comparisonType === true || ($comparisonType instanceof StringComparison && $comparisonType->ignoresCase())) {
            // The replacement is literal text: "$1" and "\" in it mean themselves.
            return (string) preg_replace('/' . preg_quote($oldValue, '/') . '/iu', addcslashes($newValue ?? '', '\\$'), $s);
        }

        return str_replace($oldValue, $newValue ?? '', $s);
    }

    /**
     * text.ReplaceLineEndings(): every line break ("\r\n", "\r", "\n", "\f", U+0085, U+2028, U+2029) as
     * Environment.NewLine; text.ReplaceLineEndings(replacementText) as that text, as in .NET.
     */
    public static function replaceLineEndings(string $s, ?string $replacementText = PHP_EOL): string
    {
        if ($replacementText === null) {
            throw new ArgumentNullException('replacementText');
        }

        return (string) preg_replace('/\r\n|[\r\n\f\x{85}\x{2028}\x{2029}]/u', addcslashes($replacementText, '\\$'), $s);
    }

    /**
     * text.Split(',') / text.Split(", ") / text.Split(new[] { ',', ';' }) / text.Split() (white space),
     * each with a count (the most parts: the last one is the rest of the string) and options.
     *
     * @param string|list<string>|null $separator
     * @return string[]
     * @sharp-null-array $separator
     */
    public static function split(string $s, string|array|null $separator = null, StringSplitOptions|int $countOrOptions = PHP_INT_MAX, ?StringSplitOptions $options = null): array
    {
        [$count, $options] = $countOrOptions instanceof StringSplitOptions ? [PHP_INT_MAX, $countOrOptions] : [$countOrOptions, $options ?? StringSplitOptions::None];
        self::checkNonNegative('count', $count);
        $trim = ($options->value & StringSplitOptions::TrimEntries->value) !== 0;
        $removeEmpty = ($options->value & StringSplitOptions::RemoveEmptyEntries->value) !== 0;
        $separators = array_values(array_filter((array) ($separator ?? []), static fn(string $p): bool => $p !== ''));
        if ($count === 0 || ($s === '' && $removeEmpty)) {
            return [];
        }
        $pattern = $separator === null || ((array) $separator === [])
            ? '/[\s\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]/u' // char.IsWhiteSpace
            : ($separators === [] ? null : '/' . implode('|', array_map(static fn(string $p): string => preg_quote($p, '/'), $separators)) . '/u');
        $finish = static fn(string $p): string => $trim ? self::trim($p) : $p;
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
     * text.PadLeft(width[, c]): c (a space by default) added on the left up to width chars; ArgumentOutOfRangeException
     * for a negative width, as in .NET.
     */
    public static function padLeft(string $s, int $totalWidth, string $paddingChar = ' '): string
    {
        self::checkNonNegative('totalWidth', $totalWidth);
        $missing = $totalWidth - mb_strlen($s);

        return $missing > 0 ? str_repeat($paddingChar, $missing) . $s : $s;
    }

    /**
     * text.PadRight(width[, c]): c (a space by default) added on the right up to width chars;
     * ArgumentOutOfRangeException for a negative width, as in .NET.
     */
    public static function padRight(string $s, int $totalWidth, string $paddingChar = ' '): string
    {
        self::checkNonNegative('totalWidth', $totalWidth);
        $missing = $totalWidth - mb_strlen($s);

        return $missing > 0 ? $s . str_repeat($paddingChar, $missing) : $s;
    }

    /**
     * text.Insert(index, value): value inserted before the char at index; ArgumentOutOfRangeException for an index
     * outside the string, ArgumentNullException for a null value, as in .NET.
     */
    public static function insert(string $s, int $startIndex, ?string $value): string
    {
        if ($value === null) {
            throw new ArgumentNullException('value');
        }
        $length = mb_strlen($s);
        if ($startIndex < 0 || $startIndex > $length) {
            $index = $startIndex & 0xFFFFFFFF; // .NET compares (and shows) it as a uint
            throw new ArgumentOutOfRangeException('startIndex', $index, "startIndex ('$index') must be less than or equal to '$length'.");
        }

        return mb_substr($s, 0, $startIndex) . $value . mb_substr($s, $startIndex);
    }

    /**
     * text.Remove(start) drops the chars from start on, text.Remove(start, count) count chars;
     * ArgumentOutOfRangeException for a range outside the string, as in .NET.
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
        self::checkNonNegative('startIndex', $startIndex);
        self::checkNonNegative('count', $count);
        self::checkAtMost('count', $count, $length - $startIndex);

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
     * text.ToCharArray(): its chars; text.ToCharArray(startIndex, length) length chars from startIndex.
     *
     * @return list<string> one-character strings
     * @sharp-return char[]
     */
    public static function toCharArray(string $s, ?int $startIndex = null, ?int $length = null): array
    {
        if ($startIndex === null) {
            return mb_str_split($s);
        }
        $total = mb_strlen($s);
        $length ??= 0;
        if ($startIndex < 0 || $startIndex > $total || $startIndex > $total - $length) {
            $index = $startIndex & 0xFFFFFFFF; // .NET compares (and shows) it as a uint
            $most = $startIndex > $total || $startIndex < 0 ? $total : $total - $length;
            throw new ArgumentOutOfRangeException('startIndex', $index, "startIndex ('$index') must be less than or equal to '$most'.");
        }
        self::checkNonNegative('length', $length);

        return mb_str_split(mb_substr($s, $startIndex, $length));
    }

    /**
     * text.CopyTo(sourceIndex, destination, destinationIndex, count): count chars from sourceIndex into the array from
     * destinationIndex on; text.CopyTo(span): all of them into the span (ArgumentException when it is too short).
     *
     * @param Span<mixed>|int $sourceIndex
     * @param Array_<mixed>|null $destination
     * @sharp-overload fn(string $s, int $sourceIndex, char[]|null $destination, int $destinationIndex, int $count)
     * @sharp-overload fn(string $s, Span<char> $destination)
     */
    public static function copyTo(string $s, Span|int $sourceIndex, ?Array_ $destination = null, int $destinationIndex = 0, int $count = 0): void
    {
        if ($sourceIndex instanceof Span) {
            if (!self::tryCopyTo($s, $sourceIndex)) {
                throw new ArgumentException('Destination is too short.', 'destination');
            }

            return;
        }
        if ($destination === null) {
            throw new ArgumentNullException('destination');
        }
        self::checkNonNegative('count', $count);
        self::checkNonNegative('sourceIndex', $sourceIndex);
        self::checkAtMost('sourceIndex', $count, mb_strlen($s) - $sourceIndex);
        self::checkAtMost('destinationIndex', $destinationIndex, count($destination->items) - $count);
        self::checkNonNegative('destinationIndex', $destinationIndex);
        foreach (mb_str_split(mb_substr($s, $sourceIndex, $count)) as $i => $c) {
            $destination->items[$destinationIndex + $i] = $c;
        }
    }

    /**
     * text.TryCopyTo(span): copies the chars into the span when it is long enough.
     *
     * @param Span<mixed> $destination
     * @sharp-param Span<char> $destination
     */
    public static function tryCopyTo(string $s, Span $destination): bool
    {
        $chars = mb_str_split($s);
        if (count($chars) > $destination->Length) {
            return false;
        }
        foreach ($chars as $i => $c) {
            $destination[$i] = $c;
        }

        return true;
    }

    /**
     * text.EnumerateRunes(): its Unicode scalar values, as Runes (a char of SharpPHP is one already).
     *
     * @return \Generator<int, Rune>
     * @sharp-return IEnumerable<Rune>
     */
    public static function enumerateRunes(string $s): \Generator
    {
        foreach (mb_str_split($s) as $c) {
            yield Rune::fromChar($c);
        }
    }

    /**
     * text.Normalize(): its Unicode normalization form C (composed: "é" is "é"), or the form given (FormD
     * decomposed, FormKC and FormKD compatibility: "ﬁ" is "fi"), as .NET; text.IsNormalized(form) whether it is in that
     * form. ASCII text is in every form; other text needs PHP's intl extension (PlatformNotSupportedException without).
     */
    public static function normalize(string $s, NormalizationForm $normalizationForm = NormalizationForm::FormC): string
    {
        if (preg_match('/[\x80-\xFF]/', $s) !== 1) {
            return $s;
        }
        $result = \Normalizer::normalize($s, self::normalizerForm($normalizationForm));

        return is_string($result) ? $result : throw new ArgumentException('Invalid Unicode code point found at index 0.', 'strInput');
    }

    /** text.IsNormalized(): whether it is in normalization form C, or in the form given. See Normalize. */
    public static function isNormalized(string $s, NormalizationForm $normalizationForm = NormalizationForm::FormC): bool
    {
        if (preg_match('/[\x80-\xFF]/', $s) !== 1) {
            return true;
        }

        return \Normalizer::isNormalized($s, self::normalizerForm($normalizationForm)) === true;
    }

    /** The form of PHP's Normalizer; PlatformNotSupportedException without PHP's intl extension. */
    private static function normalizerForm(NormalizationForm $form): int
    {
        if (!extension_loaded('intl')) {
            throw new PlatformNotSupportedException("Unicode normalization of text other than ASCII needs PHP's intl extension.");
        }

        return match ($form) {
            NormalizationForm::FormC => \Normalizer::FORM_C,
            NormalizationForm::FormD => \Normalizer::FORM_D,
            NormalizationForm::FormKC => \Normalizer::FORM_KC,
            NormalizationForm::FormKD => \Normalizer::FORM_KD,
        };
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
     * text.CompareTo(other): as string.Compare(text, other), by the current culture; any string is after null.
     * ArgumentException for a value that is no string, as in .NET.
     *
     * @sharp-overload fn(string $s, string|null $strB)
     * @sharp-overload fn(string $s, object|null $value)
     */
    public static function compareTo(string $s, mixed $other): int
    {
        if ($other !== null && !is_string($other)) {
            throw new ArgumentException('Object must be of type String.');
        }

        return self::compare($s, $other);
    }

    /**
     * text.GetHashCode(): the crc32 of the text, the same in every run (.NET's string hash changes from run to run);
     * text.GetHashCode(comparisonType) the same for strings that are equal by it (ignoring case: "a" and "A").
     * string.GetHashCode(span[, comparisonType]) is the hash of the span's chars.
     *
     * @param string|ReadOnlySpan<mixed> $s
     * @sharp-overload fn(string $s)
     * @sharp-overload fn(string $s, StringComparison $comparisonType)
     * @sharp-overload fn(ReadOnlySpan<char> $value, StringComparison|null $comparisonType = null)
     */
    public static function getHashCode(string|ReadOnlySpan $s, ?StringComparison $comparisonType = null): int
    {
        $text = is_string($s) ? $s : $s->toString();

        // An int, as Op::hashCode() gives for the same string (EqualityComparer<string>.Default).
        return Op::narrow(crc32($comparisonType?->ignoresCase() === true ? self::upper($text) : $text), 'int');
    }

    /** ArgumentOutOfRangeException "name ('-1') must be a non-negative value." for a negative value, as .NET's ThrowIfNegative. @internal */
    public static function checkNonNegative(string $name, int $value): void
    {
        if ($value < 0) {
            throw new ArgumentOutOfRangeException($name, $value, "$name ('$value') must be a non-negative value.");
        }
    }

    /** ArgumentOutOfRangeException "name ('5') must be less than or equal to '4'." as .NET's ThrowIfGreaterThan. @internal */
    public static function checkAtMost(string $name, int $value, int $most): void
    {
        if ($value > $most) {
            throw new ArgumentOutOfRangeException($name, $value, "$name ('$value') must be less than or equal to '$most'.");
        }
    }
}
