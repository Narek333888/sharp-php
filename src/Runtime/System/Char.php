<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\Globalization\CultureInfo;
use SharpPhp\Runtime\System\Globalization\UnicodeCategory;

/**
 * System.Char. Characters are one-character strings in SharpPHP: a char is one Unicode code point, so text of the
 * Basic Multilingual Plane (U+0000 to U+FFFF) behaves as in .NET. A character above U+FFFF ('😀') is one char in
 * SharpPHP and two in .NET (a surrogate pair): there, string lengths and indexes differ, and no char of SharpPHP is a
 * surrogate (IsSurrogate and the other surrogate checks are false, ConvertToUtf32(high, low) throws).
 *
 * The (string s, int index) overloads ask about the char at that index of the string.
 */
final class Char
{
    /** @sharp-var char '￿', the greatest char (UTF-16's greatest code unit). */
    public const string MaxValue = "\u{FFFF}";

    /** @sharp-var char '\0', the least char. */
    public const string MinValue = "\0";

    /** .NET's UnicodeCategory in its order: the categories as PCRE groups (no group matching is OtherNotAssigned). */
    /** IntlChar::NO_NUMERIC_VALUE, a float (PHP stubs without intl declare an int). */
    private const float NO_NUMERIC_VALUE = -123456789.0;

    private const string CATEGORIES = '/^(?:(\p{Lu})|(\p{Ll})|(\p{Lt})|(\p{Lm})|(\p{Lo})|(\p{Mn})|(\p{Mc})|(\p{Me})|(\p{Nd})|(\p{Nl})|(\p{No})|(\p{Zs})|(\p{Zl})|(\p{Zp})|(\p{Cc})|(\p{Cf})|(\p{Cs})|(\p{Co})|(\p{Pc})|(\p{Pd})|(\p{Ps})|(\p{Pe})|(\p{Pi})|(\p{Pf})|(\p{Po})|(\p{Sm})|(\p{Sc})|(\p{Sk})|(\p{So}))$/Du';

    /**
     * char.IsDigit(c): a Unicode decimal digit (category Nd), so also '٣' (Arabic-Indic three), as in .NET.
     */
    public static function isDigit(string $c): bool
    {
        return preg_match('/^\p{Nd}$/u', $c) === 1;
    }

    /**
     * char.IsDigit(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name IsDigit
     */
    public static function isDigitAt(?string $s, int $index): bool
    {
        return self::isDigit(self::of($s, $index));
    }

    /**
     * char.IsLetter(c): a Unicode letter of any kind (category L: Lu, Ll, Lt, Lm or Lo), as in .NET.
     */
    public static function isLetter(string $c): bool
    {
        return preg_match('/^\p{L}$/u', $c) === 1;
    }

    /**
     * char.IsLetter(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name IsLetter
     */
    public static function isLetterAt(?string $s, int $index): bool
    {
        return self::isLetter(self::of($s, $index));
    }

    /**
     * char.IsLetterOrDigit(c): char.IsLetter(c) or char.IsDigit(c) (Unicode categories L and Nd), as in .NET.
     */
    public static function isLetterOrDigit(string $c): bool
    {
        return preg_match('/^[\p{L}\p{Nd}]$/u', $c) === 1;
    }

    /**
     * char.IsLetterOrDigit(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name IsLetterOrDigit
     */
    public static function isLetterOrDigitAt(?string $s, int $index): bool
    {
        return self::isLetterOrDigit(self::of($s, $index));
    }

    /**
     * char.IsWhiteSpace(c): \t to \r, space, U+0085, U+00A0 and the other Unicode space, line and paragraph separators,
     * as in .NET.
     */
    public static function isWhiteSpace(string $c): bool
    {
        return preg_match('/^' . String_::WHITE_SPACE . '$/Du', $c) === 1;
    }

    /**
     * char.IsWhiteSpace(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name IsWhiteSpace
     */
    public static function isWhiteSpaceAt(?string $s, int $index): bool
    {
        return self::isWhiteSpace(self::of($s, $index));
    }

    /**
     * char.IsUpper(c): an upper-case letter (Unicode category Lu), as in .NET; title-case 'ǅ' is not one.
     */
    public static function isUpper(string $c): bool
    {
        return preg_match('/^\p{Lu}$/u', $c) === 1;
    }

    /**
     * char.IsUpper(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name IsUpper
     */
    public static function isUpperAt(?string $s, int $index): bool
    {
        return self::isUpper(self::of($s, $index));
    }

    /**
     * char.IsLower(c): a lower-case letter (Unicode category Ll), as in .NET; title-case 'ǅ' is not one.
     */
    public static function isLower(string $c): bool
    {
        return preg_match('/^\p{Ll}$/u', $c) === 1;
    }

    /**
     * char.IsLower(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name IsLower
     */
    public static function isLowerAt(?string $s, int $index): bool
    {
        return self::isLower(self::of($s, $index));
    }

    /**
     * char.ToUpper(c): the upper case of the current culture ('i' is 'İ' in Turkish), one char for one char, as in .NET
     * ('ß' stays 'ß').
     *
     * @sharp-return char
     */
    public static function toUpper(string $c): string
    {
        return String_::changeCase($c, true, CultureInfo::getCurrentCulture());
    }

    /**
     * char.ToUpper(c, culture): the upper case of that culture; ArgumentNullException for a null culture.
     *
     * @sharp-name ToUpper
     * @sharp-return char
     * @sharp-param char $c
     */
    public static function toUpperCulture(string $c, ?CultureInfo $culture): string
    {
        return String_::changeCase($c, true, $culture ?? throw new ArgumentNullException('culture'));
    }

    /**
     * char.ToLower(c): the lower case of the current culture ('I' is 'ı' in Turkish), one char for one char, as in .NET.
     *
     * @sharp-return char
     */
    public static function toLower(string $c): string
    {
        return String_::changeCase($c, false, CultureInfo::getCurrentCulture());
    }

    /**
     * char.ToLower(c, culture): the lower case of that culture; ArgumentNullException for a null culture.
     *
     * @sharp-name ToLower
     * @sharp-return char
     * @sharp-param char $c
     */
    public static function toLowerCulture(string $c, ?CultureInfo $culture): string
    {
        return String_::changeCase($c, false, $culture ?? throw new ArgumentNullException('culture'));
    }

    /**
     * char.GetNumericValue(c): the number a numeric character stands for ('5' is 5, '½' 0.5, 'Ⅻ' 12, '²' 2), else -1,
     * as in .NET. Digits (category Nd) are known without PHP's intl extension; the other numbers need it.
     */
    public static function getNumericValue(string $c): float
    {
        $code = self::code($c);
        if (preg_match('/^\p{Nd}$/u', $c) === 1) {
            // The digits of a script are ten characters in a row.
            for ($digit = 0; $digit < 9 && preg_match('/^\p{Nd}$/u', (string) mb_chr($code - $digit - 1)) === 1; $digit++) {
                continue;
            }

            return (float) $digit;
        }
        // .NET's numbers are UnicodeData's: the ideographs' values of Unihan (ICU has them too) are not.
        $ideograph = ($code >= 0x3400 && $code <= 0x4DBF) || ($code >= 0x4E00 && $code <= 0x9FFF) || $code >= 0x20000;
        if ($ideograph || !extension_loaded('intl') || preg_match('/^[\p{N}\p{Lo}]$/u', $c) !== 1) {
            return -1.0;
        }
        $value = \IntlChar::getNumericValue($code);

        return $value === self::NO_NUMERIC_VALUE ? -1.0 : (float) $value;
    }

    /**
     * char.GetNumericValue(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name GetNumericValue
     */
    public static function getNumericValueAt(?string $s, int $index): float
    {
        return self::getNumericValue(self::of($s, $index));
    }

    /**
     * char.GetUnicodeCategory(c): its Unicode general category (UppercaseLetter for 'A', DecimalDigitNumber for '5',
     * OtherNotAssigned for a code point without one), as in .NET.
     */
    public static function getUnicodeCategory(string $c): UnicodeCategory
    {
        return UnicodeCategory::from(self::category($c));
    }

    /**
     * char.GetUnicodeCategory(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name GetUnicodeCategory
     */
    public static function getUnicodeCategoryAt(?string $s, int $index): UnicodeCategory
    {
        return self::getUnicodeCategory(self::of($s, $index));
    }

    /**
     * The value of .NET's UnicodeCategory of a char.
     *
     * @internal
     */
    public static function category(string $c): int
    {
        return preg_match(self::CATEGORIES, $c, $m) === 1 ? count($m) - 2 : 29;
    }

    /**
     * char.IsPunctuation(c): a punctuation mark (Unicode category P: connector, dash, open, close, quotes, other), as in
     * .NET.
     */
    public static function isPunctuation(string $c): bool
    {
        return preg_match('/^\p{P}$/u', $c) === 1;
    }

    /**
     * char.IsPunctuation(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name IsPunctuation
     */
    public static function isPunctuationAt(?string $s, int $index): bool
    {
        return self::isPunctuation(self::of($s, $index));
    }

    /**
     * char.IsSymbol(c): a symbol (Unicode category S: math, currency, modifier, other), as $ + < = > ^ ` | ~ in .NET.
     */
    public static function isSymbol(string $c): bool
    {
        return preg_match('/^\p{S}$/u', $c) === 1;
    }

    /**
     * char.IsSymbol(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name IsSymbol
     */
    public static function isSymbolAt(?string $s, int $index): bool
    {
        return self::isSymbol(self::of($s, $index));
    }

    /**
     * char.IsControl(c): a control character (Unicode category Cc: U+0000 to U+001F and U+007F to U+009F).
     */
    public static function isControl(string $c): bool
    {
        return preg_match('/^\p{Cc}$/u', $c) === 1;
    }

    /**
     * char.IsControl(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name IsControl
     */
    public static function isControlAt(?string $s, int $index): bool
    {
        return self::isControl(self::of($s, $index));
    }

    /**
     * char.IsNumber(c): a number of any script (Unicode category N: digits, letter numbers as 'Ⅻ', others as '½').
     */
    public static function isNumber(string $c): bool
    {
        return preg_match('/^\p{N}$/u', $c) === 1;
    }

    /**
     * char.IsNumber(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name IsNumber
     */
    public static function isNumberAt(?string $s, int $index): bool
    {
        return self::isNumber(self::of($s, $index));
    }

    /**
     * char.IsSeparator(c): a space, line or paragraph separator (Unicode category Z); '\n' and '\t' are not.
     */
    public static function isSeparator(string $c): bool
    {
        return preg_match('/^\p{Z}$/u', $c) === 1;
    }

    /**
     * char.IsSeparator(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name IsSeparator
     */
    public static function isSeparatorAt(?string $s, int $index): bool
    {
        return self::isSeparator(self::of($s, $index));
    }

    /**
     * char.IsHighSurrogate(c): a UTF-16 high surrogate (U+D800 to U+DBFF). A char of SharpPHP is a whole code point,
     * so never one: a character above U+FFFF is one char.
     */
    public static function isHighSurrogate(string $c): bool
    {
        $code = self::code($c);

        return $code >= 0xD800 && $code <= 0xDBFF;
    }

    /**
     * char.IsHighSurrogate(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name IsHighSurrogate
     */
    public static function isHighSurrogateAt(?string $s, int $index): bool
    {
        return self::isHighSurrogate(self::of($s, $index));
    }

    /**
     * char.IsLowSurrogate(c): a UTF-16 low surrogate (U+DC00 to U+DFFF); never one in SharpPHP (see IsHighSurrogate).
     */
    public static function isLowSurrogate(string $c): bool
    {
        $code = self::code($c);

        return $code >= 0xDC00 && $code <= 0xDFFF;
    }

    /**
     * char.IsLowSurrogate(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name IsLowSurrogate
     */
    public static function isLowSurrogateAt(?string $s, int $index): bool
    {
        return self::isLowSurrogate(self::of($s, $index));
    }

    /**
     * char.IsSurrogate(c): a UTF-16 surrogate (U+D800 to U+DFFF); never one in SharpPHP (see IsHighSurrogate).
     */
    public static function isSurrogate(string $c): bool
    {
        $code = self::code($c);

        return $code >= 0xD800 && $code <= 0xDFFF;
    }

    /**
     * char.IsSurrogate(s, index): of the char at index of s (ArgumentNullException for a null s,
     * ArgumentOutOfRangeException for an index outside it).
     *
     * @sharp-name IsSurrogate
     */
    public static function isSurrogateAt(?string $s, int $index): bool
    {
        return self::isSurrogate(self::of($s, $index));
    }

    /**
     * char.IsSurrogatePair(high, low): a high surrogate and a low one; char.IsSurrogatePair(s, index): the char at
     * index and the next one are. Never in SharpPHP, whose chars are whole code points (see IsHighSurrogate).
     *
     * @sharp-overload fn(char $highSurrogate, char $lowSurrogate)
     * @sharp-overload fn(string|null $s, int $index)
     */
    public static function isSurrogatePair(?string $highSurrogate, int|string $lowSurrogate): bool
    {
        if (is_int($lowSurrogate)) {
            $high = self::of($highSurrogate, $lowSurrogate);
            $low = mb_substr((string) $highSurrogate, $lowSurrogate + 1, 1);

            return $low !== '' && self::isSurrogatePair($high, $low);
        }

        return self::isHighSurrogate((string) $highSurrogate) && self::isLowSurrogate($lowSurrogate);
    }

    /**
     * char.ConvertFromUtf32(0x1F600): the text of a code point, "😀" (in .NET two chars, a surrogate pair, in SharpPHP
     * one). ArgumentOutOfRangeException for a surrogate or a number outside 0 to 0x10FFFF, as in .NET.
     */
    public static function convertFromUtf32(int $utf32): string
    {
        if ($utf32 < 0 || $utf32 > 0x10FFFF || ($utf32 >= 0xD800 && $utf32 <= 0xDFFF)) {
            throw new ArgumentOutOfRangeException('utf32', 'A valid UTF32 value is between 0x000000 and 0x10ffff, inclusive, and should not include surrogate codepoint values (0x00d800 ~ 0x00dfff).');
        }

        return (string) mb_chr($utf32, 'UTF-8');
    }

    /**
     * char.ConvertToUtf32(s, index): the code point at index of s ("😀" at 0 is 0x1F600, as in .NET);
     * char.ConvertToUtf32(high, low): the code point of a surrogate pair, which a char of SharpPHP never is
     * (ArgumentOutOfRangeException, as .NET throws for chars that are not a pair).
     *
     * @sharp-overload fn(char $highSurrogate, char $lowSurrogate)
     * @sharp-overload fn(string|null $s, int $index)
     */
    public static function convertToUtf32(?string $highSurrogate, int|string $lowSurrogate): int
    {
        if (is_int($lowSurrogate)) {
            if ($highSurrogate === null) {
                throw new ArgumentNullException('s');
            }
            $c = $lowSurrogate < 0 ? '' : mb_substr($highSurrogate, $lowSurrogate, 1);
            if ($c === '') {
                throw new ArgumentOutOfRangeException('index', 'Index was out of range. Must be non-negative and less than the size of the collection.');
            }
            if (self::isSurrogate($c)) {
                throw new ArgumentException("Found a high surrogate char without a following low surrogate at index: $lowSurrogate. The input may not be in this encoding, or may not contain valid Unicode (UTF-16) characters.", 's');
            }

            return self::code($c);
        }
        if (!self::isHighSurrogate((string) $highSurrogate)) {
            throw new ArgumentOutOfRangeException('highSurrogate', 'A valid high surrogate character is between 0xd800 and 0xdbff, inclusive.');
        }
        if (!self::isLowSurrogate($lowSurrogate)) {
            throw new ArgumentOutOfRangeException('lowSurrogate', 'A valid low surrogate character is between 0xdc00 and 0xdfff, inclusive.');
        }

        return ((self::code((string) $highSurrogate) - 0xD800) << 10) + (self::code($lowSurrogate) - 0xDC00) + 0x10000;
    }

    /** char.IsAscii(c): U+0000 to U+007F. */
    public static function isAscii(string $c): bool
    {
        return strlen($c) === 1 && ord($c) < 128;
    }

    /** char.IsAsciiDigit(c): '0' to '9' (not the digits of other scripts, which char.IsDigit also is). */
    public static function isAsciiDigit(string $c): bool
    {
        return preg_match('/^[0-9]$/D', $c) === 1;
    }

    /** char.IsAsciiLetter(c): 'A' to 'Z' or 'a' to 'z'. */
    public static function isAsciiLetter(string $c): bool
    {
        return preg_match('/^[A-Za-z]$/D', $c) === 1;
    }

    /** char.IsAsciiLetterUpper(c): 'A' to 'Z'. */
    public static function isAsciiLetterUpper(string $c): bool
    {
        return preg_match('/^[A-Z]$/D', $c) === 1;
    }

    /** char.IsAsciiLetterLower(c): 'a' to 'z'. */
    public static function isAsciiLetterLower(string $c): bool
    {
        return preg_match('/^[a-z]$/D', $c) === 1;
    }

    /** char.IsAsciiLetterOrDigit(c): 'A' to 'Z', 'a' to 'z' or '0' to '9'. */
    public static function isAsciiLetterOrDigit(string $c): bool
    {
        return preg_match('/^[A-Za-z0-9]$/D', $c) === 1;
    }

    /** char.IsAsciiHexDigit(c): a digit of a hexadecimal number, '0' to '9', 'A' to 'F' or 'a' to 'f'. */
    public static function isAsciiHexDigit(string $c): bool
    {
        return preg_match('/^[0-9A-Fa-f]$/D', $c) === 1;
    }

    /** char.IsAsciiHexDigitLower(c): '0' to '9' or 'a' to 'f'. */
    public static function isAsciiHexDigitLower(string $c): bool
    {
        return preg_match('/^[0-9a-f]$/D', $c) === 1;
    }

    /** char.IsAsciiHexDigitUpper(c): '0' to '9' or 'A' to 'F'. */
    public static function isAsciiHexDigitUpper(string $c): bool
    {
        return preg_match('/^[0-9A-F]$/D', $c) === 1;
    }

    /** char.IsBetween(c, min, max): whether its code is from min's to max's, both included. */
    public static function isBetween(string $c, string $minInclusive, string $maxInclusive): bool
    {
        return self::code($c) >= self::code($minInclusive) && self::code($c) <= self::code($maxInclusive);
    }

    /**
     * char.ToUpperInvariant(c): the upper case of the invariant culture, one char for one char; as in .NET, 'ı'
     * (dotless i) stays 'ı'.
     *
     * @sharp-return char
     */
    public static function toUpperInvariant(string $c): string
    {
        return String_::changeCase($c, true, CultureInfo::getInvariantCulture());
    }

    /**
     * char.ToLowerInvariant(c): the lower case of the invariant culture, one char for one char; as in .NET, 'İ'
     * (I with a dot) stays 'İ'.
     *
     * @sharp-return char
     */
    public static function toLowerInvariant(string $c): string
    {
        return String_::changeCase($c, false, CultureInfo::getInvariantCulture());
    }

    /** char.ToString(c): the string of the one char. */
    public static function toString(string $c): string
    {
        return $c;
    }

    /**
     * c.CompareTo(value): the difference of the two chars' codes, as .NET (not -1, 0 or 1; 'a'.CompareTo('c') is -2);
     * of an object, 1 for null and ArgumentException for a value that is no char.
     *
     * @internal
     * @sharp-receiver
     * @sharp-overload fn(char $c, char $value): int
     * @sharp-overload fn(char $c, object|null $value): int
     */
    public static function compareTo(string $c, mixed $value): int
    {
        if ($value === null) {
            return 1;
        }
        if (!is_string($value) || mb_strlen($value) !== 1) {
            throw new ArgumentException('Object must be of type Char.');
        }

        return mb_ord($c) - mb_ord($value);
    }

    /**
     * c.Equals(value): the same char; of an object, false for a value that is no char.
     *
     * @internal
     * @sharp-receiver
     * @sharp-overload fn(char $c, char $obj): bool
     * @sharp-overload fn(char $c, object|null $obj): bool
     */
    public static function equals(string $c, mixed $obj): bool
    {
        return $obj === $c;
    }

    /**
     * c.GetHashCode(): the code in both halves of an int, as .NET ('a' is 0x00610061).
     *
     * @internal
     * @sharp-receiver
     * @sharp-overload fn(char $c): int
     */
    public static function getHashCode(string $c): int
    {
        $code = mb_ord($c);

        return Op::narrow($code | ($code << 16), 'int');
    }

    /**
     * char.Parse(s): the char of a string of one; ArgumentNullException for null, FormatException for another length.
     *
     * @sharp-return char
     */
    public static function parse(?string $s): string
    {
        if ($s === null) {
            throw new ArgumentNullException('s');
        }

        return mb_strlen($s) === 1 ? $s : throw new FormatException('String must be exactly one character long.');
    }

    /**
     * char.TryParse(s, out c): whether s is one char long, and that char ('\0' if not).
     *
     * @param-out string $result
     * @sharp-param-out char $result
     */
    public static function tryParse(?string $s, ?string &$result): bool
    {
        $result = $s !== null && mb_strlen($s) === 1 ? $s : "\0";

        return $result === $s;
    }

    /** The char of $c, or the one at $index of the string $c, as .NET's (string s, int index) overloads check them. */
    private static function of(?string $c, ?int $index): string
    {
        if ($index === null) {
            return (string) $c;
        }
        if ($c === null) {
            throw new ArgumentNullException('s');
        }
        $char = $index < 0 ? '' : mb_substr($c, $index, 1);
        if ($char === '') {
            throw new ArgumentOutOfRangeException('index');
        }

        return $char;
    }

    /** The code point of a char ("\0" is 0). */
    private static function code(string $c): int
    {
        return $c === '' ? 0 : (int) mb_ord($c, 'UTF-8');
    }
}
