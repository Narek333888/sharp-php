<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.DateTimeOffset: a date and time with its offset from UTC. Immutable.
 *
 * @sharp-struct
 * @implements IComparable<DateTimeOffset>
 * @implements IEquatable<DateTimeOffset>
 */
final class DateTimeOffset implements \JsonSerializable, IComparable, IEquatable
{
    /** The date and time at the offset. */
    public readonly DateTime $DateTime;

    public readonly TimeSpan $Offset;

    public DateTime $UtcDateTime {
        get => DateTime::specifyKind(new DateTime($this->UtcTicks), DateTimeKind::Utc);
    }

    public DateTime $LocalDateTime {
        get => $this->UtcDateTime->toLocalTime();
    }

    /** The ticks of the date and time at the offset. */
    public int $Ticks {
        get => $this->DateTime->Ticks;
    }

    public int $UtcTicks {
        get => $this->DateTime->Ticks - $this->Offset->Ticks;
    }

    public DateTime $Date {
        get => $this->DateTime->Date;
    }

    public TimeSpan $TimeOfDay {
        get => $this->DateTime->TimeOfDay;
    }

    public int $Year {
        get => $this->DateTime->Year;
    }

    public int $Month {
        get => $this->DateTime->Month;
    }

    public int $Day {
        get => $this->DateTime->Day;
    }

    public int $Hour {
        get => $this->DateTime->Hour;
    }

    public int $Minute {
        get => $this->DateTime->Minute;
    }

    public int $Second {
        get => $this->DateTime->Second;
    }

    public int $Millisecond {
        get => $this->DateTime->Millisecond;
    }

    public int $DayOfYear {
        get => $this->DateTime->DayOfYear;
    }

    public DayOfWeek $DayOfWeek {
        get => $this->DateTime->DayOfWeek;
    }

    /** (date[, offset]), (year, month, day, hour, minute, second[, millisecond], offset). */
    public function __construct(DateTime|int $year = 1, TimeSpan|int $month = 1, int $day = 1, int $hour = 0, int $minute = 0, int $second = 0, TimeSpan|int $millisecond = 0, ?TimeSpan $offset = null)
    {
        $date = $year instanceof DateTime ? $year : new DateTime($year, is_int($month) ? $month : 1, $day, $hour, $minute, $second, is_int($millisecond) ? $millisecond : 0);
        $given = match (true) {
            $month instanceof TimeSpan => $month,
            $millisecond instanceof TimeSpan => $millisecond,
            default => $offset,
        };
        $this->Offset = $given ?? match ($date->Kind) {
            DateTimeKind::Utc => TimeSpan::$Zero,
            default => func_num_args() === 0 ? TimeSpan::$Zero : new TimeSpan($date->Ticks - DateTime::specifyKind($date, DateTimeKind::Local)->toUniversalTime()->Ticks),
        };
        if ($this->Offset->Ticks % TimeSpan::TicksPerMinute !== 0) {
            throw new ArgumentException("Offset must be specified in whole minutes. (Parameter 'offset')");
        }
        if (abs($this->Offset->TotalHours) > 14) {
            throw new ArgumentOutOfRangeException('offset', 'Offset must be within plus or minus 14 hours.');
        }
        $this->DateTime = DateTime::specifyKind($date, DateTimeKind::Unspecified);
    }

    /**
     * DateTimeOffset.Now
     *
     * @sharp-property
     */
    public static function getNow(): self
    {
        return new self(DateTime::getNow());
    }

    /**
     * DateTimeOffset.UtcNow
     *
     * @sharp-property
     */
    public static function getUtcNow(): self
    {
        return new self(DateTime::getUtcNow());
    }

    /**
     * January 1 of the year 1.
     *
     * @sharp-property
     */
    public static function getMinValue(): self
    {
        return new self(DateTime::$MinValue, TimeSpan::$Zero);
    }

    /**
     * The end of the year 9999.
     *
     * @sharp-property
     */
    public static function getMaxValue(): self
    {
        return new self(DateTime::$MaxValue, TimeSpan::$Zero);
    }

    /**
     * January 1 1970.
     *
     * @sharp-property
     */
    public static function getUnixEpoch(): self
    {
        return self::fromUnixTimeSeconds(0);
    }

    /** The time of a Unix timestamp. */
    public static function fromUnixTimeSeconds(int $seconds): self
    {
        return new self((new DateTime(1970, 1, 1))->addTicks($seconds * TimeSpan::TicksPerSecond), TimeSpan::$Zero);
    }

    /** The time of a Unix timestamp in milliseconds. */
    public static function fromUnixTimeMilliseconds(int $milliseconds): self
    {
        return new self((new DateTime(1970, 1, 1))->addTicks($milliseconds * TimeSpan::TicksPerMillisecond), TimeSpan::$Zero);
    }

    /** DateTimeOffset.Parse("2024-01-15T10:30:00+02:00"); without an offset, the local one. */
    public static function parse(string $input, mixed $provider = null): self
    {
        return self::read($input) ?? throw new FormatException("String '$input' was not recognized as a valid DateTime.");
    }

    /** @param-out DateTimeOffset $result */
    public static function tryParse(?string $input, ?DateTimeOffset &$result): bool
    {
        $found = $input === null ? null : self::read($input);
        $result = $found ?? self::getMinValue();

        return $found !== null;
    }

    /** The Unix timestamp. */
    public function toUnixTimeSeconds(): int
    {
        return intdiv($this->UtcTicks, TimeSpan::TicksPerSecond) - 62135596800;
    }

    /** The Unix timestamp in milliseconds. */
    public function toUnixTimeMilliseconds(): int
    {
        return intdiv($this->UtcTicks, TimeSpan::TicksPerMillisecond) - 62135596800000;
    }

    /** The same moment at another offset. */
    public function toOffset(TimeSpan $offset): self
    {
        return new self(new DateTime($this->UtcTicks + $offset->Ticks), $offset);
    }

    /** The same moment in UTC. */
    public function toUniversalTime(): self
    {
        return $this->toOffset(TimeSpan::$Zero);
    }

    /** The same moment in local time. */
    public function toLocalTime(): self
    {
        return new self($this->LocalDateTime);
    }

    /** The time a TimeSpan later. */
    public function add(TimeSpan $timeSpan): self
    {
        return new self($this->DateTime->add($timeSpan), $this->Offset);
    }

    /** The time some ticks later. */
    public function addTicks(int $ticks): self
    {
        return new self($this->DateTime->addTicks($ticks), $this->Offset);
    }

    /** The time some milliseconds later. */
    public function addMilliseconds(float $milliseconds): self
    {
        return new self($this->DateTime->addMilliseconds($milliseconds), $this->Offset);
    }

    /** The time some seconds later. */
    public function addSeconds(float $seconds): self
    {
        return new self($this->DateTime->addSeconds($seconds), $this->Offset);
    }

    /** The time some minutes later. */
    public function addMinutes(float $minutes): self
    {
        return new self($this->DateTime->addMinutes($minutes), $this->Offset);
    }

    /** The time some hours later. */
    public function addHours(float $hours): self
    {
        return new self($this->DateTime->addHours($hours), $this->Offset);
    }

    /** The time some days later. */
    public function addDays(float $days): self
    {
        return new self($this->DateTime->addDays($days), $this->Offset);
    }

    /** The time some months later. */
    public function addMonths(int $months): self
    {
        return new self($this->DateTime->addMonths($months), $this->Offset);
    }

    /** The time some years later. */
    public function addYears(int $years): self
    {
        return new self($this->DateTime->addYears($years), $this->Offset);
    }

    /** The time between two, or the time a TimeSpan before. */
    public function subtract(DateTimeOffset|TimeSpan $value): DateTimeOffset|TimeSpan
    {
        return $value instanceof self ? new TimeSpan($this->UtcTicks - $value->UtcTicks) : $this->addTicks(-$value->Ticks);
    }

    /**
     * @internal
     * @sharp-operator +
     */
    public static function opAddition(DateTimeOffset $d, TimeSpan $t): DateTimeOffset
    {
        return $d->add($t);
    }

    /**
     * @internal
     * @sharp-operator -
     */
    public static function opSubtraction(DateTimeOffset $a, DateTimeOffset $b): TimeSpan
    {
        return new TimeSpan($a->UtcTicks - $b->UtcTicks);
    }

    /**
     * @internal
     * @sharp-operator -
     */
    public static function opSubtractTimeSpan(DateTimeOffset $d, TimeSpan $t): DateTimeOffset
    {
        return $d->addTicks(-$t->Ticks);
    }

    /** Whether the moment and the offset are the same. */
    public function equalsExact(DateTimeOffset $other): bool
    {
        return $this->equals($other) && $this->Offset->Ticks === $other->Offset->Ticks;
    }

    /** "1/15/2024 10:30:00 AM +02:00", or in a format: "o". */
    public function toString(?string $format = null, mixed $provider = null): string
    {
        $offset = ($this->Offset->Ticks < 0 ? '-' : '+') . sprintf('%02d:%02d', abs($this->Offset->Hours + 24 * $this->Offset->Days), abs($this->Offset->Minutes));

        return match ($format) {
            null, '' => $this->DateTime->toString('G') . " $offset",
            'O', 'o' => $this->DateTime->toString("yyyy'-'MM'-'dd'T'HH':'mm':'ss'.'fffffff") . $offset,
            'R', 'r' => $this->UtcDateTime->toString('R'),
            'u' => $this->UtcDateTime->toString('u'),
            default => strlen($format) === 1 ? $this->DateTime->toString($format) : $this->DateTime->toString(str_replace(['zzz', 'K'], ["'$offset'", "'$offset'"], $format)),
        };
    }

    public function jsonSerialize(): string
    {
        $fraction = rtrim(sprintf('%07d', $this->Ticks % TimeSpan::TicksPerSecond), '0');

        return $this->DateTime->toString("yyyy'-'MM'-'dd'T'HH':'mm':'ss") . ($fraction !== '' ? ".$fraction" : '') . substr($this->toString('o'), -6);
    }

    /**
     * @internal
     * @sharp-operator compare
     */
    public static function compare(DateTimeOffset $a, DateTimeOffset $b): int
    {
        return $a->UtcTicks <=> $b->UtcTicks;
    }

    /** -1, 0 or 1; 1 for null. */
    public function compareTo(mixed $value): int
    {
        return match (true) {
            $value === null => 1,
            $value instanceof self => $this->UtcTicks <=> $value->UtcTicks,
            default => throw new ArgumentException('Object must be of type DateTimeOffset.'),
        };
    }

    /** Whether the other is the same value. */
    public function equals(mixed $value): bool
    {
        return $value instanceof self && $value->UtcTicks === $this->UtcTicks;
    }

    /** A hash code: equal values have equal ones. */
    public function getHashCode(): int
    {
        return \SharpPhp\Runtime\Op::hashCode($this->UtcTicks);
    }

    private static function read(string $input): ?self
    {
        if (preg_match('/^(.*?)\s*(Z|[+-]\d{2}:?\d{2})$/', trim($input), $m) === 1 && str_contains($m[1], ':') && DateTime::tryParse($m[1], $date)) {
            $digits = str_replace(':', '', substr($m[2], 1));
            $minutes = $m[2] === 'Z' ? 0 : ((int) substr($digits, 0, 2) * 60 + (int) substr($digits, 2)) * ($m[2][0] === '-' ? -1 : 1);

            return new self($date, TimeSpan::fromMinutes($minutes));
        }

        return DateTime::tryParse($input, $local) ? new self(DateTime::specifyKind($local, DateTimeKind::Local)) : null;
    }
}
