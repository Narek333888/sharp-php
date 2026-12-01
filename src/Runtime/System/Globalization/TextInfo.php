<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Globalization;

/**
 * System.Globalization.TextInfo: the case of letters.
 */
final class TextInfo
{
    /** "war and peace" is "War And Peace"; words in capitals stay as they are. */
    public function toTitleCase(string $str): string
    {
        return (string) preg_replace_callback('/[\p{L}\p{M}][\p{L}\p{M}\p{N}\'’]*/u', static function (array $m): string {
            $word = $m[0];

            return mb_strlen($word) > 1 && mb_strtoupper($word) === $word ? $word : mb_strtoupper(mb_substr($word, 0, 1)) . mb_strtolower(mb_substr($word, 1));
        }, $str);
    }

    /** The text in lower case. */
    public function toLower(string $str): string
    {
        return mb_strtolower($str);
    }

    /** The text in upper case. */
    public function toUpper(string $str): string
    {
        return mb_strtoupper($str);
    }
}
