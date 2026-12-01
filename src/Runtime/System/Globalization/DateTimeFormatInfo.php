<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Globalization;

use SharpPhp\Runtime\System\IFormatProvider;

/**
 * System.Globalization.DateTimeFormatInfo: how dates are written.
 */
final class DateTimeFormatInfo implements IFormatProvider
{
    public string $ShortDatePattern = 'MM/dd/yyyy';

    public string $LongDatePattern = 'dddd, dd MMMM yyyy';

    public string $ShortTimePattern = 'HH:mm';

    public string $LongTimePattern = 'HH:mm:ss';

    public string $FullDateTimePattern = 'dddd, dd MMMM yyyy HH:mm:ss';

    public string $MonthDayPattern = 'MMMM dd';

    public string $YearMonthPattern = 'yyyy MMMM';

    public string $AMDesignator = 'AM';

    public string $PMDesignator = 'PM';

    private static ?self $invariant = null;

    private static ?self $english = null;

    /**
     * The dates of the invariant culture.
     *
     * @sharp-property
     */
    public static function getInvariantInfo(): self
    {
        return self::$invariant ??= new self();
    }

    /**
     * The dates of the current culture.
     *
     * @sharp-property
     */
    public static function getCurrentInfo(): self
    {
        return CultureInfo::getCurrentCulture()->DateTimeFormat;
    }

    /** @internal */
    public static function english(): self
    {
        if (self::$english === null) {
            $info = new self();
            $info->ShortDatePattern = 'M/d/yyyy';
            $info->LongDatePattern = 'dddd, MMMM d, yyyy';
            $info->ShortTimePattern = 'h:mm tt';
            $info->LongTimePattern = 'h:mm:ss tt';
            $info->FullDateTimePattern = 'dddd, MMMM d, yyyy h:mm:ss tt';
            $info->MonthDayPattern = 'MMMM d';
            $info->YearMonthPattern = 'MMMM yyyy';
            self::$english = $info;
        }

        return self::$english;
    }

    /** "January" for 1. */
    public function getMonthName(int $month): string
    {
        return ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'][$month - 1] ?? '';
    }

    /** "Jan" for 1. */
    public function getAbbreviatedMonthName(int $month): string
    {
        return substr($this->getMonthName($month), 0, 3);
    }

    /** "Monday" */
    public function getDayName(\SharpPhp\Runtime\System\DayOfWeek $dayofweek): string
    {
        return $dayofweek->name;
    }

    /** "Mon" */
    public function getAbbreviatedDayName(\SharpPhp\Runtime\System\DayOfWeek $dayofweek): string
    {
        return substr($dayofweek->name, 0, 3);
    }
}
