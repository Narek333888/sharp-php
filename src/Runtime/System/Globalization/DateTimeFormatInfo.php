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

    public string $DateSeparator = '/';

    public string $TimeSeparator = ':';

    public \SharpPhp\Runtime\System\DayOfWeek $FirstDayOfWeek = \SharpPhp\Runtime\System\DayOfWeek::Sunday;

    /** @var list<string> January to December */
    private array $months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    /** @var list<string> as a date with a day has them: "5 марта" */
    private array $genitiveMonths = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    /** @var list<string> */
    private array $shortMonths = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /** @var list<string> */
    private array $shortGenitiveMonths = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /** @var list<string> Sunday to Saturday */
    private array $days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /** @var list<string> */
    private array $shortDays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

    /**
     * @var \SharpPhp\Runtime\System\Array_<string>
     * @sharp-var string[]
     */
    public \SharpPhp\Runtime\System\Array_ $MonthNames {
        get => new \SharpPhp\Runtime\System\Array_([...$this->months, ''], 'string');
    }

    /**
     * @var \SharpPhp\Runtime\System\Array_<string>
     * @sharp-var string[]
     */
    public \SharpPhp\Runtime\System\Array_ $MonthGenitiveNames {
        get => new \SharpPhp\Runtime\System\Array_([...$this->genitiveMonths, ''], 'string');
    }

    /**
     * @var \SharpPhp\Runtime\System\Array_<string>
     * @sharp-var string[]
     */
    public \SharpPhp\Runtime\System\Array_ $AbbreviatedMonthNames {
        get => new \SharpPhp\Runtime\System\Array_([...$this->shortMonths, ''], 'string');
    }

    /**
     * @var \SharpPhp\Runtime\System\Array_<string>
     * @sharp-var string[]
     */
    public \SharpPhp\Runtime\System\Array_ $DayNames {
        get => new \SharpPhp\Runtime\System\Array_($this->days, 'string');
    }

    /**
     * @var \SharpPhp\Runtime\System\Array_<string>
     * @sharp-var string[]
     */
    public \SharpPhp\Runtime\System\Array_ $AbbreviatedDayNames {
        get => new \SharpPhp\Runtime\System\Array_($this->shortDays, 'string');
    }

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

    /**
     * info.GetFormat(typeof(DateTimeFormatInfo)): the DateTimeFormatInfo itself; null for another type.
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

    /**
     * The dates of a locale of ICU (PHP's intl extension), as .NET reads them there.
     *
     * @internal
     */
    public static function ofLocale(string $locale): self
    {
        $info = new self();
        $pattern = static fn(int $date, int $time): string => self::fromIcu((string) (new \IntlDateFormatter($locale, $date, $time, 'UTC'))->getPattern());
        $best = static fn(string $skeleton): string => self::fromIcu((string) (new \IntlDatePatternGenerator($locale))->getBestPattern($skeleton));
        $info->ShortDatePattern = (string) preg_replace('/y+/', 'yyyy', $pattern(\IntlDateFormatter::SHORT, \IntlDateFormatter::NONE));
        $info->LongDatePattern = $pattern(\IntlDateFormatter::FULL, \IntlDateFormatter::NONE);
        $info->ShortTimePattern = $pattern(\IntlDateFormatter::NONE, \IntlDateFormatter::SHORT);
        $info->LongTimePattern = $pattern(\IntlDateFormatter::NONE, \IntlDateFormatter::MEDIUM);
        $info->FullDateTimePattern = $info->LongDatePattern . ' ' . $info->LongTimePattern;
        $info->MonthDayPattern = $best('MMMMd');
        $info->YearMonthPattern = $best('yMMMM');
        $info->DateSeparator = preg_match('/[^\w\s\']/u', $info->ShortDatePattern, $m) === 1 ? $m[0] : '/';
        $names = static function (string $letters, string $step, int $count, string $start) use ($locale): array {
            $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', null, $letters);
            $date = new \DateTimeImmutable($start . ' 12:00:00 UTC');
            $result = [];
            for ($i = 0; $i < $count; $i++) {
                $result[] = (string) $formatter->format($date->modify("+$i $step"));
            }

            return $result;
        };
        $info->months = $names('LLLL', 'month', 12, '2023-01-15');
        $info->genitiveMonths = $names('MMMM', 'month', 12, '2023-01-15');
        $info->shortMonths = $names('LLL', 'month', 12, '2023-01-15');
        $info->shortGenitiveMonths = $names('MMM', 'month', 12, '2023-01-15');
        $info->days = $names('EEEE', 'day', 7, '2023-01-01'); // a Sunday
        $info->shortDays = $names('ccc', 'day', 7, '2023-01-01');
        $half = new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', null, 'a');
        $info->AMDesignator = (string) $half->format(new \DateTimeImmutable('2023-01-01 03:00:00 UTC'));
        $info->PMDesignator = (string) $half->format(new \DateTimeImmutable('2023-01-01 15:00:00 UTC'));
        $first = (int) \IntlCalendar::createInstance('UTC', $locale)->getFirstDayOfWeek();
        $info->FirstDayOfWeek = \SharpPhp\Runtime\System\DayOfWeek::from(($first + 6) % 7);

        return $info;
    }

    /** A pattern of ICU as .NET writes it: EEEE is dddd, y is yyyy, a is tt, LLLL is MMMM. */
    private static function fromIcu(string $pattern): string
    {
        return (string) preg_replace_callback("/'[^']*'|E+|c+|y+|a+|L+/u", static fn(array $m): string => match (true) {
            $m[0][0] === "'" => $m[0],
            $m[0][0] === 'E', $m[0][0] === 'c' => strlen($m[0]) >= 4 ? 'dddd' : 'ddd',
            $m[0][0] === 'y' => strlen($m[0]) === 2 ? 'yy' : 'yyyy',
            $m[0][0] === 'a' => 'tt',
            default => str_repeat('M', strlen($m[0])),
        }, $pattern);
    }

    /** "January" for 1. */
    public function getMonthName(int $month): string
    {
        return $this->months[$month - 1] ?? '';
    }

    /** "Jan" for 1. */
    public function getAbbreviatedMonthName(int $month): string
    {
        return $this->shortMonths[$month - 1] ?? '';
    }

    /** "Monday" */
    public function getDayName(\SharpPhp\Runtime\System\DayOfWeek $dayofweek): string
    {
        return $this->days[$dayofweek->value];
    }

    /** "Mon" */
    public function getAbbreviatedDayName(\SharpPhp\Runtime\System\DayOfWeek $dayofweek): string
    {
        return $this->shortDays[$dayofweek->value];
    }

    /**
     * The name of a month in a date: with a day ($genitive) "марта", alone "март".
     *
     * @internal
     */
    public function monthIn(int $month, bool $genitive, bool $short): string
    {
        return match (true) {
            $short && $genitive => $this->shortGenitiveMonths[$month - 1],
            $short => $this->shortMonths[$month - 1],
            $genitive => $this->genitiveMonths[$month - 1],
            default => $this->months[$month - 1],
        };
    }
}
