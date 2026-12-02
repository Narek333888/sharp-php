<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

use SharpPhp\Runtime\System\FormatException;
use SharpPhp\Runtime\System\Globalization\CultureInfo;
use SharpPhp\Runtime\System\Globalization\NumberFormatInfo;
use SharpPhp\Runtime\System\Globalization\NumberStyles;
use SharpPhp\Runtime\System\OverflowException;

/**
 * Parse and TryParse of numbers with a NumberStyles and a culture.
 *
 * @internal
 */
final class NumberReader
{
    private const array BITS = ['byte' => 8, 'sbyte' => 8, 'short' => 16, 'ushort' => 16, 'int' => 32, 'uint' => 32, 'long' => 64, 'ulong' => 64];

    private const array RANGES = [
        'byte' => [0, 255], 'sbyte' => [-128, 127], 'short' => [-32768, 32767], 'ushort' => [0, 65535],
        'int' => [-2147483648, 2147483647], 'uint' => [0, 4294967295], 'long' => [PHP_INT_MIN, PHP_INT_MAX], 'ulong' => [0, PHP_INT_MAX],
    ];

    /** The number, or null when the text is not one; OverflowException when it does not fit. */
    public static function read(string $text, string $type, ?NumberStyles $styles = null): int|float|System\Decimal|null
    {
        $integer = isset(self::BITS[$type]);
        $allowed = $styles->value ?? match (true) {
            $integer => NumberStyles::Integer,
            $type === 'decimal' => NumberStyles::Number,
            default => NumberStyles::Float | NumberStyles::AllowThousands,
        };
        $has = static fn (int $flag): bool => ($allowed & $flag) === $flag;
        if (($has(NumberStyles::AllowLeadingWhite))) {
            $text = ltrim($text, " \t\n\r\v\f");
        }
        if ($has(NumberStyles::AllowTrailingWhite)) {
            $text = rtrim($text, " \t\n\r\v\f\0");
        }
        foreach ([[NumberStyles::AllowHexSpecifier, '/^[0-9a-f]+$/i', 16], [NumberStyles::AllowBinarySpecifier, '/^[01]+$/', 2]] as [$flag, $pattern, $base]) {
            if ($has($flag)) {
                return preg_match($pattern, $text) === 1 ? self::bits(ltrim($text, '0'), $base, $type) : null;
            }
        }
        $info = CultureInfo::numbers() ?? NumberFormatInfo::english();
        $special = [$info->NaNSymbol => NAN, $info->PositiveInfinitySymbol => INF, $info->NegativeInfinitySymbol => -INF];
        foreach ($integer || $type === 'decimal' ? [] : $special as $symbol => $value) {
            if (strcasecmp($text, $symbol) === 0) {
                return $value;
            }
        }
        $negative = false;
        if ($has(NumberStyles::AllowParentheses) && str_starts_with($text, '(') && str_ends_with($text, ')')) {
            [$text, $negative] = [substr($text, 1, -1), true];
        }
        $currency = $has(NumberStyles::AllowCurrencySymbol) && str_contains($text, $info->CurrencySymbol);
        $text = $currency ? str_replace([$info->CurrencySymbol . ' ', ' ' . $info->CurrencySymbol, $info->CurrencySymbol], '', $text) : $text;
        $sign = '';
        foreach ([$info->NegativeSign => true, $info->PositiveSign => false] as $symbol => $minus) {
            if ($has(NumberStyles::AllowLeadingSign) && $sign === '' && str_starts_with($text, (string) $symbol)) {
                [$text, $sign, $negative] = [substr($text, strlen((string) $symbol)), (string) $symbol, $negative || $minus];
            }
            if ($has(NumberStyles::AllowTrailingSign) && $sign === '' && str_ends_with($text, (string) $symbol)) {
                [$text, $sign, $negative] = [rtrim(substr($text, 0, -strlen((string) $symbol))), (string) $symbol, $negative || $minus];
            }
        }
        $exponent = '';
        if ($has(NumberStyles::AllowExponent) && preg_match('/^(.*)(e[+-]?\d+)$/is', $text, $m) === 1) {
            [$text, $exponent] = [$m[1], $m[2]];
        }
        $point = $currency ? $info->CurrencyDecimalSeparator : $info->NumberDecimalSeparator;
        [$whole, $fraction] = $has(NumberStyles::AllowDecimalPoint) && $point !== '' ? [...explode($point, $text, 2), ''] : [$text, ''];
        $separator = $currency ? $info->CurrencyGroupSeparator : $info->NumberGroupSeparator;
        if ($has(NumberStyles::AllowThousands) && $whole !== '' && !str_starts_with($whole, $separator)) {
            // A space is as good as the no-break spaces that many cultures group with.
            $whole = str_replace(in_array($separator, ["\u{a0}", "\u{202f}"], true) ? ["\u{a0}", "\u{202f}", ' '] : [$separator], '', $whole);
        }
        if (preg_match('/^\d*$/', $whole) !== 1 || preg_match('/^\d*$/', $fraction) !== 1 || $whole . $fraction === '') {
            return null;
        }
        if ($type === 'decimal') {
            // Exactly: the digits, with the exponent's shift.
            $shift = $exponent === '' ? 0 : (int) substr($exponent, 1);
            $digits = ($whole === '' ? '0' : $whole) . $fraction;
            $scale = strlen($fraction) - $shift;
            $text = $scale <= 0 ? $digits . str_repeat('0', -$scale) : substr(str_pad($digits, $scale + 1, '0', STR_PAD_LEFT), 0, -$scale) . '.' . substr(str_pad($digits, $scale + 1, '0', STR_PAD_LEFT), -$scale);

            return new System\Decimal(($negative ? '-' : '') . $text);
        }
        if (!$integer) {
            $value = (float) (($whole === '' ? '0' : $whole) . '.' . ($fraction === '' ? '0' : $fraction) . $exponent);

            return $negative ? -$value : $value;
        }
        if (trim($fraction, '0') !== '') {
            throw self::overflow();
        }
        $digits = ltrim($whole, '0') . ($exponent !== '' ? str_repeat('0', max(0, (int) substr($exponent, 1))) : '');
        $value = filter_var(($negative && $digits !== '' ? '-' : '') . ($digits === '' ? '0' : $digits), FILTER_VALIDATE_INT);
        [$min, $max] = self::RANGES[$type];
        if ($value === false || $value < $min || $value > $max) {
            throw self::overflow();
        }

        return $value;
    }

    public static function parse(string $text, string $type, ?NumberStyles $styles = null): int|float
    {
        $value = self::read($text, $type, $styles);

        return is_int($value) || is_float($value) ? $value : throw new FormatException("The input string '$text' was not in a correct format.");
    }

    /** @param-out int|float $result */
    public static function tryParse(?string $text, int|float|null &$result, string $type, ?NumberStyles $styles = null): bool
    {
        $result = isset(self::BITS[$type]) ? 0 : 0.0;
        try {
            $value = $text === null ? null : self::read($text, $type, $styles);
        } catch (OverflowException) {
            $value = null;
        }
        if (!is_int($value) && !is_float($value)) {
            return false;
        }
        $result = $value;

        return true;
    }

    private static function bits(string $digits, int $base, string $type): int
    {
        $bits = self::BITS[$type] ?? 64;
        if (strlen($digits) * ($base === 16 ? 4 : 1) > $bits) {
            throw self::overflow();
        }
        $value = 0;
        foreach ($digits === '' ? [] : str_split($digits) as $digit) {
            $value = ($value << ($base === 16 ? 4 : 1)) | (int) hexdec($digit);
        }
        [$min, $max] = self::RANGES[$type] ?? self::RANGES['long'];

        return $min < 0 && $bits < 64 && $value > $max ? $value - (1 << $bits) : $value;
    }

    private static function overflow(): OverflowException
    {
        return new OverflowException('Value was either too large or too small for the type.');
    }
}
