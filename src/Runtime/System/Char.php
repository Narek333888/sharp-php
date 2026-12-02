<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Char. Characters are one-character strings in SharpPHP.
 */
final class Char
{
    /** char.IsDigit(c): a Unicode decimal digit (category Nd), so also '٣' (Arabic-Indic three), as in .NET. */
    public static function isDigit(string $c): bool
    {
        return preg_match('/^\p{Nd}$/u', $c) === 1;
    }

    /** char.IsLetter(c): a Unicode letter of any kind (category L: Lu, Ll, Lt, Lm or Lo), as in .NET. */
    public static function isLetter(string $c): bool
    {
        return preg_match('/^\p{L}$/u', $c) === 1;
    }

    /** char.IsLetterOrDigit(c): char.IsLetter(c) or char.IsDigit(c) (Unicode categories L and Nd), as in .NET. */
    public static function isLetterOrDigit(string $c): bool
    {
        return preg_match('/^[\p{L}\p{Nd}]$/u', $c) === 1;
    }

    /**
     * char.IsWhiteSpace(c): \t to \r, space, U+0085, U+00A0 and the other Unicode space, line and paragraph separators,
     * as in .NET.
     */
    public static function isWhiteSpace(string $c): bool
    {
        return preg_match('/^' . String_::WHITE_SPACE . '$/Du', $c) === 1;
    }

    /** char.IsUpper(c): an upper-case letter (Unicode category Lu), as in .NET; title-case 'ǅ' is not one. */
    public static function isUpper(string $c): bool
    {
        return preg_match('/^\p{Lu}$/u', $c) === 1;
    }

    /** char.IsLower(c): a lower-case letter (Unicode category Ll), as in .NET; title-case 'ǅ' is not one. */
    public static function isLower(string $c): bool
    {
        return preg_match('/^\p{Ll}$/u', $c) === 1;
    }

    /** @sharp-return char */
    public static function toUpper(string $c): string
    {
        return String_::upper($c);
    }

    /** @sharp-return char */
    public static function toLower(string $c): string
    {
        return String_::lower($c);
    }

    /** The number that a digit stands for, or -1. */
    public static function getNumericValue(string $c): float
    {
        if (preg_match('/^\p{Nd}$/u', $c) !== 1) {
            return -1.0;
        }
        // The digits of a script are ten characters in a row.
        $code = mb_ord($c);
        for ($digit = 0; $digit < 9 && preg_match('/^\p{Nd}$/u', (string) mb_chr($code - $digit - 1)) === 1; $digit++) {
            continue;
        }

        return (float) $digit;
    }

    /** Whether it is a punctuation mark. */
    public static function isPunctuation(string $c): bool
    {
        return preg_match('/^\p{P}$/u', $c) === 1;
    }

    /** Whether it is a symbol: $ + < = > ^ ` | ~ */
    public static function isSymbol(string $c): bool
    {
        return preg_match('/^\p{S}$/u', $c) === 1;
    }

    /** Whether it is a control character. */
    public static function isControl(string $c): bool
    {
        return preg_match('/^\p{Cc}$/u', $c) === 1;
    }

    /** Whether it is a number of any script. */
    public static function isNumber(string $c): bool
    {
        return preg_match('/^\p{N}$/u', $c) === 1;
    }

    /** Whether it is a separator: a space, a line or a paragraph one. */
    public static function isSeparator(string $c): bool
    {
        return preg_match('/^\p{Z}$/u', $c) === 1;
    }

    /** Whether it is an ASCII character. */
    public static function isAscii(string $c): bool
    {
        return mb_ord($c) < 128;
    }

    /** Whether it is 0 to 9. */
    public static function isAsciiDigit(string $c): bool
    {
        return preg_match('/^[0-9]$/D', $c) === 1;
    }

    /** Whether it is A to Z or a to z. */
    public static function isAsciiLetter(string $c): bool
    {
        return preg_match('/^[A-Za-z]$/D', $c) === 1;
    }

    /** Whether it is A to Z. */
    public static function isAsciiLetterUpper(string $c): bool
    {
        return preg_match('/^[A-Z]$/D', $c) === 1;
    }

    /** Whether it is a to z. */
    public static function isAsciiLetterLower(string $c): bool
    {
        return preg_match('/^[a-z]$/D', $c) === 1;
    }

    /** Whether it is a letter or a digit of ASCII. */
    public static function isAsciiLetterOrDigit(string $c): bool
    {
        return preg_match('/^[A-Za-z0-9]$/D', $c) === 1;
    }

    /** Whether it is a digit of a hexadecimal number. */
    public static function isAsciiHexDigit(string $c): bool
    {
        return preg_match('/^[0-9A-Fa-f]$/D', $c) === 1;
    }

    /** Whether it is from one character to another. */
    public static function isBetween(string $c, string $minInclusive, string $maxInclusive): bool
    {
        return mb_ord($c) >= mb_ord($minInclusive) && mb_ord($c) <= mb_ord($maxInclusive);
    }

    /** The character in upper case. */
    public static function toUpperInvariant(string $c): string
    {
        return self::toUpper($c);
    }

    /** The character in lower case. */
    public static function toLowerInvariant(string $c): string
    {
        return self::toLower($c);
    }

    /** The character of a string of one. */
    public static function parse(string $s): string
    {
        return mb_strlen($s) === 1 ? $s : throw new FormatException('String must be exactly one character long.');
    }

    /** @param-out string $result */
    public static function tryParse(?string $s, ?string &$result): bool
    {
        $result = $s !== null && mb_strlen($s) === 1 ? $s : "\0";

        return $result === $s;
    }
}
