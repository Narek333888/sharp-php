<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Globalization;

use SharpPhp\Runtime\System\IFormatProvider;

/**
 * System.Globalization.NumberFormatInfo: how numbers are written.
 *
 *   price.ToString("N", new NumberFormatInfo { NumberGroupSeparator = " ", NumberDecimalSeparator = "," })
 */
final class NumberFormatInfo implements IFormatProvider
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
            default => self::getCurrentInfo(),
        };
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

    /** A copy, which can be changed. */
    public function clone(): self
    {
        return clone $this;
    }
}
