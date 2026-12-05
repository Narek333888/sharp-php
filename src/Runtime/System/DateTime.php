<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.DateTime: a date and a time of day, immutable as in .NET.
 *
 *   var deadline = new DateTime(2025, 12, 31, 18, 0, 0);
 *   TimeSpan left = deadline - DateTime.Now;
 *   Console.WriteLine($"{deadline:dddd, MMMM d} at {deadline:HH:mm}");
 *
 * Kept as .NET keeps it: ticks of 100 ns since 0001-01-01 00:00 on the date's own clock, and a Kind
 * (Local, Utc or Unspecified). Local times are those of PHP's default time zone
 * (date_default_timezone_get()). The calendar is the proleptic Gregorian one, years 1 to 9999.
 * Comparisons, as in .NET, look at the ticks only, not at the Kind.
 *
 * Formatting and parsing follow .NET's invariant/en-US conventions ("M/d/yyyy h:mm:ss tt"), as
 * SharpPHP has no cultures. a + span, a - b, a - span and the comparisons are the @sharp-operator
 * methods below.
 *
 * A struct in .NET, so DateTime? has HasValue, Value and GetValueOrDefault():
 *
 * @sharp-struct
 * @implements IComparable<DateTime>
 * @implements IEquatable<DateTime>
 */
final class DateTime implements \JsonSerializable, IComparable, IEquatable
{
    public static DateTime $MinValue;
    public static DateTime $MaxValue;
    public static DateTime $UnixEpoch;

    private const int MAX_TICKS = 3_155_378_975_999_999_999;

    /** Days from 0001-01-01 to the Unix epoch, 1970-01-01. */
    private const int EPOCH_DAYS = 719_162;

    private const array MONTH_NAMES = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    private const array DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /** Ticks of 100 ns since 0001-01-01 00:00 of the date's own clock. */
    public readonly int $Ticks;

    public readonly DateTimeKind $Kind;

    public int $Year {
        get => $this->civil()[0];
    }

    public int $Month {
        get => $this->civil()[1];
    }

    public int $Day {
        get => $this->civil()[2];
    }

    public int $Hour {
        get => intdiv($this->timeTicks(), TimeSpan::TicksPerHour);
    }

    public int $Minute {
        get => intdiv($this->timeTicks(), TimeSpan::TicksPerMinute) % 60;
    }

    public int $Second {
        get => intdiv($this->timeTicks(), TimeSpan::TicksPerSecond) % 60;
    }

    public int $Millisecond {
        get => intdiv($this->timeTicks(), TimeSpan::TicksPerMillisecond) % 1000;
    }

    public int $Microsecond {
        get => intdiv($this->timeTicks(), 10) % 1000;
    }

    public DayOfWeek $DayOfWeek {
        get => DayOfWeek::from((intdiv($this->Ticks, TimeSpan::TicksPerDay) + 1) % 7); // 0001-01-01 was a Monday
    }

    public int $DayOfYear {
        get => intdiv($this->Ticks, TimeSpan::TicksPerDay) - self::daysFromCivil($this->Year, 1, 1) + 1;
    }

    /** The same day at 00:00. */
    public DateTime $Date {
        get => new self($this->Ticks - $this->timeTicks(), $this->Kind);
    }

    /** The time elapsed since 00:00. */
    public TimeSpan $TimeOfDay {
        get => new TimeSpan($this->timeTicks());
    }

    /** @var array{0: int, 1: int, 2: int}|null year, month and day, worked out once */
    private ?array $civil = null;

    /**
     * As .NET's constructors: (), (ticks), (ticks, kind), (year, month, day),
     * (year, month, day, hour, minute, second[, kind]) and (year, month, day, hour, minute, second, millisecond[, kind]).
     */
    public function __construct(int $year = 1, int|DateTimeKind $month = 1, int $day = 1, int $hour = 0, int $minute = 0, int $second = 0, int|DateTimeKind $millisecond = 0, DateTimeKind $kind = DateTimeKind::Unspecified)
    {
        $count = func_num_args();
        if ($count <= 1 || $month instanceof DateTimeKind) {
            $ticks = $count === 0 ? 0 : $year;
            if ($ticks < 0 || $ticks > self::MAX_TICKS) {
                throw new ArgumentOutOfRangeException('ticks', 'Ticks must be between DateTime.MinValue.Ticks and DateTime.MaxValue.Ticks.');
            }
            $this->Ticks = $ticks;
            $this->Kind = $month instanceof DateTimeKind ? $month : DateTimeKind::Unspecified;

            return;
        }
        if ($millisecond instanceof DateTimeKind) {
            [$kind, $millisecond] = [$millisecond, 0];
        }
        if ($year < 1 || $year > 9999 || $month < 1 || $month > 12 || $day < 1 || $day > self::daysInMonth($year, $month)) {
            throw new ArgumentOutOfRangeException(null, 'Year, Month, and Day parameters describe an un-representable DateTime.');
        }
        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59 || $second < 0 || $second > 59) {
            throw new ArgumentOutOfRangeException(null, 'Hour, Minute, and Second parameters describe an un-representable DateTime.');
        }
        if ($millisecond < 0 || $millisecond > 999) {
            throw new ArgumentOutOfRangeException('millisecond', 'Valid values are between 0 and 999, inclusive.');
        }
        $this->Ticks = self::daysFromCivil($year, $month, $day) * TimeSpan::TicksPerDay + $hour * TimeSpan::TicksPerHour
            + $minute * TimeSpan::TicksPerMinute + $second * TimeSpan::TicksPerSecond + $millisecond * TimeSpan::TicksPerMillisecond;
        $this->Kind = $kind;
    }

    // ---- now ------------------------------------------------------------

    /**
     * DateTime.Now: the local date and time (PHP's default time zone).
     *
     * @sharp-property
     */
    public static function getNow(): self
    {
        return self::fromPhp(new \DateTimeImmutable('now', self::localZone()), DateTimeKind::Local);
    }

    /**
     * DateTime.UtcNow
     *
     * @sharp-property
     */
    public static function getUtcNow(): self
    {
        return self::fromPhp(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), DateTimeKind::Utc);
    }

    /**
     * DateTime.Today: the local date at 00:00.
     *
     * @sharp-property
     */
    public static function getToday(): self
    {
        return self::getNow()->Date;
    }

    // ---- arithmetic -----------------------------------------------------

    public function add(TimeSpan $value): self
    {
        return $this->addTicks($value->Ticks);
    }

    /**
     * date.AddTicks(n): n ticks of 100 ns later (earlier when negative), with the same Kind; ArgumentOutOfRangeException
     * when the result is before MinValue or after MaxValue, as in .NET.
     */
    public function addTicks(int $value): self
    {
        // Checked before adding, so that the sum cannot overflow.
        if ($value > self::MAX_TICKS - $this->Ticks || $value < -$this->Ticks) {
            throw new ArgumentOutOfRangeException('value', 'The added or subtracted value results in an un-representable DateTime.');
        }

        return new self($this->Ticks + $value, $this->Kind);
    }

    /** date.AddMilliseconds(-1.5): cut to whole ticks (100 ns), as in .NET; ArgumentOutOfRangeException out of range. */
    public function addMilliseconds(float $value): self
    {
        return $this->addUnits($value, TimeSpan::TicksPerMillisecond);
    }

    /** date.AddSeconds(-0.25): cut to whole ticks (100 ns), as in .NET; ArgumentOutOfRangeException out of range. */
    public function addSeconds(float $value): self
    {
        return $this->addUnits($value, TimeSpan::TicksPerSecond);
    }

    /** date.AddMinutes(90.5): cut to whole ticks (100 ns), as in .NET; ArgumentOutOfRangeException out of range. */
    public function addMinutes(float $value): self
    {
        return $this->addUnits($value, TimeSpan::TicksPerMinute);
    }

    /** date.AddHours(-1.5): cut to whole ticks (100 ns), as in .NET; ArgumentOutOfRangeException out of range. */
    public function addHours(float $value): self
    {
        return $this->addUnits($value, TimeSpan::TicksPerHour);
    }

    /** date.AddDays(1.5): cut to whole ticks (100 ns), as in .NET; ArgumentOutOfRangeException out of range. */
    public function addDays(float $value): self
    {
        return $this->addUnits($value, TimeSpan::TicksPerDay);
    }

    /** Months later (or earlier); the day is kept when the month has it, else the month's last day is taken. */
    public function addMonths(int $months): self
    {
        if ($months < -120000 || $months > 120000) {
            throw new ArgumentOutOfRangeException('months', 'Months value must be between +/-120000.');
        }
        [$year, $month, $day] = $this->civil();
        $total = $year * 12 + ($month - 1) + $months;
        $newYear = intdiv($total, 12);
        $newMonth = $total % 12 + 1;
        if ($total < 12 || $newYear > 9999) {
            throw new ArgumentOutOfRangeException('months', 'The added or subtracted value results in an un-representable DateTime.');
        }
        $newDay = min($day, self::daysInMonth($newYear, $newMonth));

        return new self(self::daysFromCivil($newYear, $newMonth, $newDay) * TimeSpan::TicksPerDay + $this->timeTicks(), $this->Kind);
    }

    /**
     * date.AddYears(n): AddMonths(12 * n), so Feb 29 becomes Feb 28 in a common year; ArgumentOutOfRangeException
     * outside years 1 to 9999.
     */
    public function addYears(int $value): self
    {
        if ($value < -10000 || $value > 10000) {
            throw new ArgumentOutOfRangeException('value', 'Years value must be between +/-10000.');
        }
        $year = $this->Year + $value;
        if ($year < 1 || $year > 9999) {
            throw new ArgumentOutOfRangeException('value', 'The added or subtracted value results in an un-representable DateTime.');
        }

        return $this->addMonths($value * 12);
    }

    /** date.Subtract(other) is the TimeSpan between them; date.Subtract(span) the date that much earlier. */
    public function subtract(DateTime|TimeSpan $value): DateTime|TimeSpan
    {
        return $value instanceof self ? new TimeSpan($this->Ticks - $value->Ticks) : $this->addTicks(-$value->Ticks);
    }

    /**
     * date + span
     *
     * @internal
     * @sharp-operator +
     */
    public static function opAddition(DateTime $d, TimeSpan $t): DateTime
    {
        return $d->add($t);
    }

    /**
     * later - earlier: the TimeSpan between them
     *
     * @internal
     * @sharp-operator -
     */
    public static function opSubtraction(DateTime $d1, DateTime $d2): TimeSpan
    {
        return new TimeSpan($d1->Ticks - $d2->Ticks);
    }

    /**
     * date - span
     *
     * @internal
     * @sharp-operator -
     */
    public static function opSubtractTimeSpan(DateTime $d, TimeSpan $t): DateTime
    {
        return $d->addTicks(-$t->Ticks);
    }

    // ---- comparison -----------------------------------------------------

    /**
     * DateTime.Compare(t1, t2): negative, zero or positive; also what t1 < t2, t1 == t2, ... compile to.
     *
     * @sharp-operator compare
     */
    public static function compare(DateTime $t1, DateTime $t2): int
    {
        return $t1->Ticks <=> $t2->Ticks;
    }

    /**
     * date.CompareTo(other): -1, 0 or 1 by the ticks, not the Kind; 1 for null, ArgumentException for a value that is not
     * a DateTime, as in .NET.
     */
    public function compareTo(mixed $value): int
    {
        if ($value === null) {
            return 1;
        }
        if (!$value instanceof self) {
            throw new ArgumentException('Object must be of type DateTime.');
        }

        return $this->Ticks <=> $value->Ticks;
    }

    /** date.Equals(other): true for a DateTime with the same ticks; the Kind is not compared, as in .NET. */
    public function equals(mixed $value): bool
    {
        return $value instanceof self && $value->Ticks === $this->Ticks;
    }

    /** From the ticks only, as Equals: equal dates of different Kinds have the same hash code. */
    public function getHashCode(): int
    {
        return $this->Ticks ^ ($this->Ticks >> 32);
    }

    // ---- calendar -------------------------------------------------------

    public static function daysInMonth(int $year, int $month): int
    {
        if ($month < 1 || $month > 12) {
            throw new ArgumentOutOfRangeException('month', 'Month must be between one and twelve.');
        }

        return $month === 2 ? (self::isLeapYear($year) ? 29 : 28) : [31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][$month - 1];
    }

    /** DateTime.IsLeapYear(year): Gregorian (2000 is one, 1900 not); ArgumentOutOfRangeException outside 1 to 9999. */
    public static function isLeapYear(int $year): bool
    {
        if ($year < 1 || $year > 9999) {
            throw new ArgumentOutOfRangeException('year', 'Year must be between 1 and 9999.');
        }

        return $year % 4 === 0 && ($year % 100 !== 0 || $year % 400 === 0);
    }

    /** The same date and time, with another Kind. */
    public static function specifyKind(DateTime $value, DateTimeKind $kind): self
    {
        return new self($value->Ticks, $kind);
    }

    /** The UTC time; a local or unspecified one is taken as local. */
    public function toUniversalTime(): self
    {
        if ($this->Kind === DateTimeKind::Utc) {
            return $this;
        }
        $local = new \DateTimeImmutable($this->wallClock(), self::localZone());

        return self::fromPhp($local->setTimezone(new \DateTimeZone('UTC')), DateTimeKind::Utc);
    }

    /** The local time; a UTC or unspecified one is taken as UTC. */
    public function toLocalTime(): self
    {
        if ($this->Kind === DateTimeKind::Local) {
            return $this;
        }
        $utc = new \DateTimeImmutable($this->wallClock(), new \DateTimeZone('UTC'));

        return self::fromPhp($utc->setTimezone(self::localZone()), DateTimeKind::Local);
    }

    // ---- text -----------------------------------------------------------

    /**
     * "M/d/yyyy h:mm:ss tt" by default; a standard format (d, D, f, F, g, G, M, o, R, s, t, T, u, U, Y)
     * or a custom one (yyyy, MM, MMM, dd, ddd, HH, hh, mm, ss, fff, tt, zzz, K, 'literal', \c).
     */
    public function toString(?string $format = null, mixed $provider = null): string
    {
        if ($format === null || $format === '') {
            $format = 'G';
        }
        if (strlen($format) === 1) {
            [$pattern, $utc] = self::standardFormat($format);

            return ($utc ? $this->toUniversalTime() : $this)->formatCustom($pattern);
        }

        return $this->formatCustom($format);
    }

    /** date.ToShortDateString(): ToString("d"), en-US as all SharpPHP formatting: "1/5/2024". */
    public function toShortDateString(): string
    {
        return $this->toString('d');
    }

    /** date.ToLongDateString(): ToString("D"), en-US: "Friday, January 5, 2024". */
    public function toLongDateString(): string
    {
        return $this->toString('D');
    }

    /** date.ToShortTimeString(): ToString("t"), en-US: "2:03 PM". */
    public function toShortTimeString(): string
    {
        return $this->toString('t');
    }

    /** date.ToLongTimeString(): ToString("T"), en-US: "2:03:09 PM". */
    public function toLongTimeString(): string
    {
        return $this->toString('T');
    }

    /**
     * DateTime.Parse("2024-01-15"), ("2024-01-15T10:30:00"), ("1/15/2024 10:30 AM"), ("January 15, 2024")...
     * A time with an offset or "Z" is converted to local time, as in .NET.
     */
    public static function parse(string $s, mixed $provider = null): self
    {
        return self::tryParseText($s) ?? throw new FormatException("String '$s' was not recognized as a valid DateTime.");
    }

    /** @param-out DateTime $result DateTime.MinValue when the text is not a date */
    public static function tryParse(?string $s, ?DateTime &$result, mixed $styles = null): bool
    {
        $parsed = $s === null ? null : self::tryParseText($s);
        $result = $parsed ?? self::$MinValue;

        return $parsed !== null;
    }

    /** DateTime.ParseExact("15.01.2024", "dd.MM.yyyy", null) */
    public static function parseExact(string $s, string $format, mixed $provider = null): self
    {
        $pattern = self::phpPattern($format);
        $parsed = \DateTimeImmutable::createFromFormat($pattern . '|', self::inEnglish($s), self::localZone());
        $errors = \DateTimeImmutable::getLastErrors();
        if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new FormatException("String '$s' was not recognized as a valid DateTime.");
        }

        return self::fromPhp($parsed, str_contains($pattern, 'P') ? DateTimeKind::Local : DateTimeKind::Unspecified);
    }

    /** As DateTime.ToString("o") without trailing zeros, as System.Text.Json writes dates. */
    public function jsonSerialize(): string
    {
        $fraction = rtrim(sprintf('%07d', $this->Ticks % TimeSpan::TicksPerSecond), '0');

        return $this->formatCustom("yyyy'-'MM'-'dd'T'HH':'mm':'ss") . ($fraction !== '' ? '.' . $fraction : '') . $this->formatToken('K');
    }

    // ---- internals ------------------------------------------------------

    /**
     * A standard format letter as a custom pattern, and whether the date is converted to UTC first.
     *
     * @return array{0: string, 1: bool}
     */
    private static function standardFormat(string $letter): array
    {
        $info = Globalization\CultureInfo::dates();
        if ($info !== null) {
            $pattern = match ($letter) {
                'd' => $info->ShortDatePattern,
                'D' => $info->LongDatePattern,
                'f' => $info->LongDatePattern . ' ' . $info->ShortTimePattern,
                'F', 'U' => $info->FullDateTimePattern,
                'g' => $info->ShortDatePattern . ' ' . $info->ShortTimePattern,
                'G' => $info->ShortDatePattern . ' ' . $info->LongTimePattern,
                'M', 'm' => $info->MonthDayPattern,
                't' => $info->ShortTimePattern,
                'T' => $info->LongTimePattern,
                'Y', 'y' => $info->YearMonthPattern,
                default => null,
            };
            if ($pattern !== null) {
                return [$pattern, $letter === 'U'];
            }
        }

        return match ($letter) {
            'd' => ['M/d/yyyy', false],
            'D' => ['dddd, MMMM d, yyyy', false],
            'f' => ['dddd, MMMM d, yyyy h:mm tt', false],
            'F' => ['dddd, MMMM d, yyyy h:mm:ss tt', false],
            'g' => ['M/d/yyyy h:mm tt', false],
            'G' => ['M/d/yyyy h:mm:ss tt', false],
            'M', 'm' => ['MMMM d', false],
            'O', 'o' => ["yyyy'-'MM'-'dd'T'HH':'mm':'ss'.'fffffffK", false],
            'R', 'r' => ["ddd, dd MMM yyyy HH':'mm':'ss 'GMT'", false],
            's' => ["yyyy'-'MM'-'dd'T'HH':'mm':'ss", false],
            't' => ['h:mm tt', false],
            'T' => ['h:mm:ss tt', false],
            'u' => ["yyyy'-'MM'-'dd HH':'mm':'ss'Z'", false],
            'U' => ['dddd, MMMM d, yyyy h:mm:ss tt', true],
            'Y', 'y' => ['MMMM yyyy', false],
            default => throw new FormatException('Input string was not in a correct format.'),
        };
    }

    /** The names of the culture that a date is being written in; null for English ones. */
    private ?Globalization\DateTimeFormatInfo $names = null;

    /** The format being written has a day, so that a month's name is the one of a date ("5 марта"). */
    private bool $withDay = false;

    private function formatCustom(string $format): string
    {
        $out = '';
        $tokens = self::tokens($format);
        $this->names = Globalization\CultureInfo::dates();
        $this->withDay = in_array('d', $tokens, true) || in_array('dd', $tokens, true);
        foreach ($tokens as $token) {
            $text = $this->formatToken($token);
            // An F fraction that is all zeros is left out, with the "." before it.
            if ($token[0] === 'F' && $text === '' && str_ends_with($out, '.')) {
                $out = substr($out, 0, -1);
            }
            $out .= $text;
        }

        return $out;
    }

    /** @return list<string> the specifiers and literals of a custom format */
    private static function tokens(string $format): array
    {
        preg_match_all("/y{1,5}|M{1,4}|d{1,4}|H{1,2}|h{1,2}|m{1,2}|s{1,2}|f{1,7}|F{1,7}|t{1,2}|z{1,3}|K|g{1,2}|'[^']*'|\"[^\"]*\"|\\\\.|%.|./su", $format, $m);

        return $m[0];
    }

    private function formatToken(string $token): string
    {
        [$year, $month, $day] = $this->civil();
        $hour = $this->Hour;
        $fraction = sprintf('%07d', $this->Ticks % TimeSpan::TicksPerSecond);

        return match (true) {
            $token === 'y' => (string) ($year % 100),
            $token === 'yy' => sprintf('%02d', $year % 100),
            $token[0] === 'y' => str_pad((string) $year, strlen($token), '0', STR_PAD_LEFT),
            $token === 'M' => (string) $month,
            $token === 'MM' => sprintf('%02d', $month),
            $token === 'MMM' => $this->names?->monthIn($month, $this->withDay, true) ?? substr(self::MONTH_NAMES[$month - 1], 0, 3),
            $token === 'MMMM' => $this->names?->monthIn($month, $this->withDay, false) ?? self::MONTH_NAMES[$month - 1],
            $token === 'd' => (string) $day,
            $token === 'dd' => sprintf('%02d', $day),
            $token === 'ddd' => $this->names?->getAbbreviatedDayName($this->DayOfWeek) ?? substr(self::DAY_NAMES[$this->DayOfWeek->value], 0, 3),
            $token === 'dddd' => $this->names?->getDayName($this->DayOfWeek) ?? self::DAY_NAMES[$this->DayOfWeek->value],
            $token === 'h' => (string) ($hour % 12 ?: 12),
            $token === 'hh' => sprintf('%02d', $hour % 12 ?: 12),
            $token === 'H' => (string) $hour,
            $token === 'HH' => sprintf('%02d', $hour),
            $token === 'm' => (string) $this->Minute,
            $token === 'mm' => sprintf('%02d', $this->Minute),
            $token === 's' => (string) $this->Second,
            $token === 'ss' => sprintf('%02d', $this->Second),
            $token[0] === 'f' => substr($fraction, 0, strlen($token)),
            $token[0] === 'F' => rtrim(substr($fraction, 0, strlen($token)), '0'),
            $token === 't' => mb_substr($hour < 12 ? $this->names->AMDesignator ?? 'AM' : $this->names->PMDesignator ?? 'PM', 0, 1),
            $token === 'tt' => $hour < 12 ? $this->names->AMDesignator ?? 'AM' : $this->names->PMDesignator ?? 'PM',
            $token[0] === 'z' => $this->offset(strlen($token)),
            $token === 'K' => match ($this->Kind) {
                DateTimeKind::Utc => 'Z',
                DateTimeKind::Local => $this->offset(3),
                DateTimeKind::Unspecified => '',
            },
            $token[0] === 'g' => 'A.D.',
            $token[0] === "'" || $token[0] === '"' => substr($token, 1, -1),
            $token[0] === '\\' => substr($token, 1),
            $token[0] === '%' => $this->formatToken(substr($token, 1)),
            default => $token,
        };
    }

    /** The UTC offset: "+2" (z), "+02" (zz) or "+02:00" (zzz); UTC dates have none. */
    private function offset(int $width): string
    {
        $seconds = $this->Kind === DateTimeKind::Utc ? 0 : (new \DateTimeImmutable($this->wallClock(), self::localZone()))->getOffset();
        $sign = $seconds < 0 ? '-' : '+';
        $hours = intdiv(abs($seconds), 3600);
        $minutes = intdiv(abs($seconds) % 3600, 60);

        return match ($width) {
            1 => $sign . $hours,
            2 => $sign . sprintf('%02d', $hours),
            default => $sign . sprintf('%02d:%02d', $hours, $minutes),
        };
    }

    /** A .NET format as a pattern for \DateTimeImmutable::createFromFormat(). */
    private static function phpPattern(string $format): string
    {
        if (strlen($format) === 1) {
            $format = self::standardFormat($format)[0];
        }
        $map = [
            'yyyy' => 'Y', 'yy' => 'y', 'MMMM' => 'F', 'MMM' => 'M', 'MM' => 'm', 'M' => 'n', 'dddd' => 'l', 'ddd' => 'D',
            'dd' => 'd', 'd' => 'j', 'HH' => 'H', 'H' => 'G', 'hh' => 'h', 'h' => 'g', 'mm' => 'i', 'm' => 'i',
            'ss' => 's', 's' => 's', 'fff' => 'v', 'ffffff' => 'u', 'tt' => 'A', 'zzz' => 'P', 'K' => 'P',
        ];
        $pattern = '';
        foreach (self::tokens($format) as $token) {
            $literal = match (true) {
                $token[0] === "'" || $token[0] === '"' => substr($token, 1, -1),
                $token[0] === '\\' => substr($token, 1),
                isset($map[$token]) => null,
                preg_match('/^[yMdHhmsfFtzKg]/', $token) === 1 => throw new FormatException("The format specifier '$token' cannot be parsed by ParseExact in SharpPHP."),
                default => $token,
            };
            // A literal goes through escaped, character by character.
            $pattern .= $literal === null ? $map[$token] : (string) preg_replace('/./su', '\\\\$0', $literal);
        }

        return $pattern;
    }

    /** Text of a date with the names of the current culture as English ones, and plain spaces. */
    private static function inEnglish(string $s): string
    {
        $info = Globalization\CultureInfo::dates();
        $s = str_replace(["\u{a0}", "\u{202f}"], ' ', $s);
        if ($info === null || $info->MonthNames->items[0] === 'January') {
            return $s;
        }
        $names = [];
        foreach (range(1, 12) as $month) {
            foreach ([[true, false], [false, false], [true, true], [false, true]] as [$genitive, $short]) {
                $names[mb_strtolower($info->monthIn($month, $genitive, $short))] ??= $short ? substr(self::MONTH_NAMES[$month - 1], 0, 3) : self::MONTH_NAMES[$month - 1];
            }
        }
        foreach (DayOfWeek::cases() as $day) {
            $names[mb_strtolower($info->getDayName($day))] ??= self::DAY_NAMES[$day->value];
            $names[mb_strtolower($info->getAbbreviatedDayName($day))] ??= substr(self::DAY_NAMES[$day->value], 0, 3);
        }
        $names[mb_strtolower($info->AMDesignator)] ??= 'AM';
        $names[mb_strtolower($info->PMDesignator)] ??= 'PM';
        unset($names['']);
        uksort($names, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return (string) preg_replace_callback(
            '/(?<![\p{L}])(' . implode('|', array_map(static fn(string $n): string => preg_quote($n, '/'), array_keys($names))) . ')(?![\p{L}])/iu',
            static fn(array $m): string => $names[mb_strtolower($m[0])] ?? $m[0],
            $s,
        );
    }

    /** A date as the current culture writes it, when that is not as English does: by its patterns. */
    private static function parseInCulture(string $s): ?self
    {
        $info = Globalization\CultureInfo::dates();
        if ($info === null) {
            return null;
        }
        $text = self::inEnglish(trim($s));
        $plain = static fn(string $pattern): string => str_replace(["\u{a0}", "\u{202f}"], ' ', $pattern);
        $patterns = [
            $info->ShortDatePattern . ' ' . $info->LongTimePattern, $info->ShortDatePattern . ' ' . $info->ShortTimePattern, $info->ShortDatePattern,
            $info->FullDateTimePattern, $info->LongDatePattern . ' ' . $info->ShortTimePattern, $info->LongDatePattern,
            (string) preg_replace('/^dddd,?\s*|,?\s*dddd$/u', '', $info->LongDatePattern), $info->MonthDayPattern, $info->YearMonthPattern,
        ];
        foreach ($patterns as $pattern) {
            try {
                // d and dd, M and MM read one or two digits.
                $php = strtr(self::phpPattern($plain($pattern)), ['d' => 'j', 'm' => 'n', 'H' => 'G', 'h' => 'g']);
            } catch (FormatException) {
                continue;
            }
            $parsed = \DateTimeImmutable::createFromFormat($php . '|', $text, self::localZone());
            $errors = \DateTimeImmutable::getLastErrors();
            if ($parsed !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return self::fromPhp($parsed, DateTimeKind::Unspecified);
            }
        }

        return null;
    }

    private static function tryParseText(string $s): ?self
    {
        $s = trim($s);
        $local = self::parseInCulture($s);
        if ($local !== null) {
            return $local;
        }
        // (1/2/2024 is read as English: a culture's own order was tried above.)
        if (Globalization\CultureInfo::dates() !== null && Globalization\CultureInfo::dates()->MonthNames->items[0] !== 'January' && preg_match('/^\d{4}-\d\d-\d\d/', $s) !== 1) {
            return null;
        }
        $info = date_parse($s);
        // PHP also reads relative dates ("tomorrow", "+1 week"), which .NET does not.
        if (preg_match('/\d/', $s) !== 1 || $info['error_count'] > 0 || $info['warning_count'] > 0 || isset($info['relative'])) {
            return null;
        }
        try {
            $parsed = new \DateTimeImmutable($s, self::localZone());

            return $info['is_localtime']
                ? self::fromPhp($parsed->setTimezone(self::localZone()), DateTimeKind::Local)
                : self::fromPhp($parsed, DateTimeKind::Unspecified);
        } catch (\Exception) {
            return null;
        }
    }

    /** The date and time a PHP date shows, with the given Kind. */
    private static function fromPhp(\DateTimeInterface $date, DateTimeKind $kind): self
    {
        [$year, $month, $day, $hour, $minute, $second, $micro] = array_map('intval', explode(' ', $date->format('Y n j G i s u')));
        if ($year < 1 || $year > 9999) {
            throw new ArgumentOutOfRangeException(null, 'Year, Month, and Day parameters describe an un-representable DateTime.');
        }

        return new self(
            self::daysFromCivil($year, $month, $day) * TimeSpan::TicksPerDay + $hour * TimeSpan::TicksPerHour
                + $minute * TimeSpan::TicksPerMinute + $second * TimeSpan::TicksPerSecond + $micro * 10,
            $kind,
        );
    }

    /** "2024-01-15 10:30:00.000000": the date's clock, for PHP's date functions. */
    private function wallClock(): string
    {
        [$year, $month, $day] = $this->civil();

        return sprintf('%04d-%02d-%02d %02d:%02d:%02d.%06d', $year, $month, $day, $this->Hour, $this->Minute, $this->Second, intdiv($this->Ticks % TimeSpan::TicksPerSecond, 10));
    }

    private function addUnits(float $value, int $ticksPerUnit): self
    {
        if (abs($value) > self::MAX_TICKS / $ticksPerUnit) {
            throw new ArgumentOutOfRangeException('value', 'Value to add was out of range.');
        }
        if (is_nan($value)) {
            return $this;
        }
        $whole = (int) $value;

        // The fraction is cut to whole ticks, as in .NET.
        return $this->addTicks($whole * $ticksPerUnit + (int) (($value - $whole) * $ticksPerUnit));
    }

    private function timeTicks(): int
    {
        return $this->Ticks % TimeSpan::TicksPerDay;
    }

    /** @return array{0: int, 1: int, 2: int} year, month and day */
    private function civil(): array
    {
        return $this->civil ??= self::civilFromDays(intdiv($this->Ticks, TimeSpan::TicksPerDay));
    }

    private static function localZone(): \DateTimeZone
    {
        return new \DateTimeZone(date_default_timezone_get());
    }

    /** Days from 0001-01-01 to a date of the proleptic Gregorian calendar (H. Hinnant's days_from_civil). */
    private static function daysFromCivil(int $year, int $month, int $day): int
    {
        $year -= $month <= 2 ? 1 : 0;
        $era = intdiv($year, 400);
        $yearOfEra = $year - $era * 400;
        $dayOfYear = intdiv(153 * ($month + ($month > 2 ? -3 : 9)) + 2, 5) + $day - 1;
        $dayOfEra = $yearOfEra * 365 + intdiv($yearOfEra, 4) - intdiv($yearOfEra, 100) + $dayOfYear;

        return $era * 146097 + $dayOfEra - 719468 + self::EPOCH_DAYS;
    }

    /**
     * The date that many days after 0001-01-01 (H. Hinnant's civil_from_days).
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private static function civilFromDays(int $days): array
    {
        $z = $days - self::EPOCH_DAYS + 719468;
        $era = intdiv($z, 146097);
        $dayOfEra = $z - $era * 146097;
        $yearOfEra = intdiv($dayOfEra - intdiv($dayOfEra, 1460) + intdiv($dayOfEra, 36524) - intdiv($dayOfEra, 146096), 365);
        $dayOfYear = $dayOfEra - (365 * $yearOfEra + intdiv($yearOfEra, 4) - intdiv($yearOfEra, 100));
        $mp = intdiv(5 * $dayOfYear + 2, 153);
        $day = $dayOfYear - intdiv(153 * $mp + 2, 5) + 1;
        $month = $mp < 10 ? $mp + 3 : $mp - 9;

        return [$yearOfEra + $era * 400 + ($month <= 2 ? 1 : 0), $month, $day];
    }
}

DateTime::$MinValue = new DateTime(0);
DateTime::$MaxValue = new DateTime(3_155_378_975_999_999_999);
DateTime::$UnixEpoch = new DateTime(1970, 1, 1, 0, 0, 0, DateTimeKind::Utc);
