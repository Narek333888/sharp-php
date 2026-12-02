<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen;

/**
 * Values as PHP source code: string and float literals that PHP reads back as exactly the same value.
 */
final class PhpLiteral
{
    /**
     * A PHP string literal: single-quoted, with \ and ' escaped, unless the value has control characters; then
     * double-quoted, with \n, \r, \t, \v, \f, \e and \xNN escapes and \, " and $ escaped.
     */
    public static function string(string $value): string
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $value) !== 1) {
            return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
        }

        $out = '';
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $c = $value[$i];
            $out .= match ($c) {
                "\n" => '\\n',
                "\r" => '\\r',
                "\t" => '\\t',
                "\v" => '\\v',
                "\f" => '\\f',
                "\x1B" => '\\e',
                '\\' => '\\\\',
                '"' => '\\"',
                '$' => '\\$',
                default => ord($c) < 0x20 || ord($c) === 0x7f ? sprintf('\\x%02X', ord($c)) : $c,
            };
        }

        return '"' . $out . '"';
    }

    /** A PHP float literal: always with a "." or an exponent (1.0, not the int 1), and \NAN, \INF and -\INF. */
    public static function float(float $value): string
    {
        if (is_nan($value)) {
            return '\\NAN';
        }
        if (is_infinite($value)) {
            return $value > 0 ? '\\INF' : '-\\INF';
        }
        $text = var_export($value, true);

        return str_contains($text, '.') || str_contains($text, 'E') || str_contains($text, 'e') ? $text : $text . '.0';
    }
}
