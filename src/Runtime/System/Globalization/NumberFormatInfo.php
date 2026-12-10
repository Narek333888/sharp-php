<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Globalization;

use SharpPhp\Runtime\System\IFormatProvider;

/**
 * System.Globalization.NumberFormatInfo: how numbers are written.
 *
 *   price.ToString("N", new NumberFormatInfo { NumberGroupSeparator = " ", NumberDecimalSeparator = "," })
 */
final class NumberFormatInfo implements IFormatProvider, \SharpPhp\Runtime\System\ICloneable
{
    public string $NumberDecimalSeparator = '.';

    public string $NumberGroupSeparator = ',';

    public int $NumberDecimalDigits = 2;

    public string $CurrencySymbol = '¤';

    public string $CurrencyDecimalSeparator = '.';

    public string $CurrencyGroupSeparator = ',';

    public int $CurrencyDecimalDigits = 2;

    /** 0 is $n, 1 is n$, 2 is $ n, 3 is n $. */
    public int $CurrencyPositivePattern = 0;

    /** 0 is ($n), 1 is -$n, ... as in .NET. */
    public int $CurrencyNegativePattern = 0;

    public string $PercentSymbol = '%';

    public string $PercentDecimalSeparator = '.';

    public string $PercentGroupSeparator = ',';

    public int $PercentDecimalDigits = 2;

    /** 0 is "n %", 1 is "n%", 2 is "%n", 3 is "% n". */
    public int $PercentPositivePattern = 0;

    /** 0 is -n %, 1 is -n%, 2 is -%n, 3 is %-n, ... as in .NET. */
    public int $PercentNegativePattern = 0;

    /** 1 is -n. */
    public int $NumberNegativePattern = 1;

    public string $NegativeSign = '-';

    public string $PositiveSign = '+';

    public string $NaNSymbol = 'NaN';

    public string $PositiveInfinitySymbol = 'Infinity';

    public string $NegativeInfinitySymbol = '-Infinity';

    private static ?self $invariant = null;

    private static ?self $english = null;

    /**
     * The numbers of the invariant culture.
     *
     * @sharp-property
     */
    public static function getInvariantInfo(): self
    {
        return self::$invariant ??= new self();
    }

    /**
     * The numbers of the current culture.
     *
     * @sharp-property
     */
    public static function getCurrentInfo(): self
    {
        return CultureInfo::getCurrentCulture()->NumberFormat;
    }

    /** The NumberFormatInfo of a provider. */
    public static function getInstance(?IFormatProvider $formatProvider): self
    {
        return match (true) {
            $formatProvider instanceof self => $formatProvider,
            $formatProvider instanceof CultureInfo => $formatProvider->NumberFormat,
            $formatProvider !== null && ($info = $formatProvider->getFormat(\SharpPhp\Runtime\System\Type::ofClass(self::class))) instanceof self => $info,
            default => self::getCurrentInfo(),
        };
    }

    /**
     * info.GetFormat(typeof(NumberFormatInfo)): the NumberFormatInfo itself; null for another type.
     *
     * @sharp-param Type|null $formatType
     * @sharp-return object|null
     */
    public function getFormat(mixed $formatType): mixed
    {
        return $formatType instanceof \SharpPhp\Runtime\System\Type && \SharpPhp\Runtime\System\Type::same($formatType, \SharpPhp\Runtime\System\Type::ofClass(self::class)) ? $this : null;
    }

    /** @internal */
    public static function english(): self
    {
        if (self::$english === null) {
            self::$english = new self();
            self::$english->CurrencySymbol = '$';
            self::$english->CurrencyNegativePattern = 1;
            self::$english->PercentPositivePattern = 1;
            self::$english->PositiveInfinitySymbol = '∞';
            self::$english->NegativeInfinitySymbol = '-∞';
        }

        return self::$english;
    }

    /**
     * The numbers of a locale of ICU (PHP's intl extension), as .NET reads them there.
     *
     * @internal
     */
    public static function ofLocale(string $locale): self
    {
        $info = new self();
        $decimal = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
        $currency = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);
        $percent = new \NumberFormatter($locale, \NumberFormatter::PERCENT);
        $info->NumberDecimalSeparator = $decimal->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);
        $info->NumberGroupSeparator = $decimal->getSymbol(\NumberFormatter::GROUPING_SEPARATOR_SYMBOL);
        $info->NumberDecimalDigits = 3;
        $info->NegativeSign = $decimal->getSymbol(\NumberFormatter::MINUS_SIGN_SYMBOL);
        $info->PositiveSign = $decimal->getSymbol(\NumberFormatter::PLUS_SIGN_SYMBOL);
        $info->NaNSymbol = $decimal->getSymbol(\NumberFormatter::NAN_SYMBOL);
        $info->PositiveInfinitySymbol = $decimal->getSymbol(\NumberFormatter::INFINITY_SYMBOL);
        $info->NegativeInfinitySymbol = $info->NegativeSign . $info->PositiveInfinitySymbol;
        $info->CurrencySymbol = $currency->getSymbol(\NumberFormatter::CURRENCY_SYMBOL);
        $info->CurrencyDecimalSeparator = $currency->getSymbol(\NumberFormatter::MONETARY_SEPARATOR_SYMBOL);
        $info->CurrencyGroupSeparator = $currency->getSymbol(\NumberFormatter::MONETARY_GROUPING_SEPARATOR_SYMBOL);
        $info->CurrencyDecimalDigits = (int) $currency->getAttribute(\NumberFormatter::MAX_FRACTION_DIGITS);
        // "#,##0.00 ¤", "¤#,##0.00", "¤ #,##0.00": where the symbol is, and whether a space is between.
        $pattern = explode(';', $currency->getPattern())[0];
        $spaced = preg_match('/¤[\s\x{a0}\x{202f}]|[\s\x{a0}\x{202f}]¤/u', $pattern) === 1;
        $first = str_starts_with($pattern, '¤');
        $info->CurrencyPositivePattern = $first ? ($spaced ? 2 : 0) : ($spaced ? 3 : 1);
        $info->CurrencyNegativePattern = $first ? ($spaced ? 9 : 1) : ($spaced ? 8 : 5);
        $info->PercentSymbol = $percent->getSymbol(\NumberFormatter::PERCENT_SYMBOL);
        $info->PercentDecimalSeparator = $info->NumberDecimalSeparator;
        $info->PercentGroupSeparator = $info->NumberGroupSeparator;
        $info->PercentDecimalDigits = 3;
        $pattern = explode(';', $percent->getPattern())[0];
        $spaced = preg_match('/[\s\x{a0}\x{202f}]%|%[\s\x{a0}\x{202f}]/u', $pattern) === 1;
        $first = str_starts_with($pattern, '%');
        $info->PercentPositivePattern = $first ? ($spaced ? 3 : 2) : ($spaced ? 0 : 1);
        $info->PercentNegativePattern = $first ? ($spaced ? 3 : 2) : ($spaced ? 0 : 1);

        return $info;
    }

    /** A copy, which can be changed. */
    public function clone(): self
    {
        return clone $this;
    }
}
