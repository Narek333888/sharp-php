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
}
