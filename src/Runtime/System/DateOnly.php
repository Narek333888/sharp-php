<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.DateOnly: a date without a time of day. Immutable.
 *
 * @sharp-struct
 * @implements IComparable<DateOnly>
 * @implements IEquatable<DateOnly>
 */
final class DateOnly implements \JsonSerializable, IComparable, IEquatable
{
    /** The days since January 1 of the year 1. */
    public readonly int $DayNumber;

    public int $Year {
        get => $this->date()->Year;
    }

    public int $Month {
        get => $this->date()->Month;
    }

    public int $Day {
        get => $this->date()->Day;
    }

    public int $DayOfYear {
        get => $this->date()->DayOfYear;
    }

    public DayOfWeek $DayOfWeek {
        get => $this->date()->DayOfWeek;
    }

    public function __construct(int $year = 1, int $month = 1, int $day = 1)
    {
        $this->DayNumber = intdiv((new DateTime($year, $month, $day))->Ticks, TimeSpan::TicksPerDay);
    }

    /**
     * The first date: January 1 of the year 1.
     *
     * @sharp-property
     */
    public static function getMinValue(): self
    {
        return new self();
    }

    /**
     * The last date: December 31 of the year 9999.
     *
     * @sharp-property
     */
    public static function getMaxValue(): self
    {
        return new self(9999, 12, 31);
    }

    /** The date of a DateTime. */
    public static function fromDateTime(DateTime $dateTime): self
    {
        return new self($dateTime->Year, $dateTime->Month, $dateTime->Day);
    }

    /** The date of a day number. */
    public static function fromDayNumber(int $dayNumber): self
    {
        return self::fromDateTime(DateTime::$MinValue->addDays($dayNumber));
    }

    /** DateOnly.Parse("2024-01-15") */
    public static function parse(string $s, mixed $provider = null): self
    {
        return self::read($s) ?? throw new FormatException("String '$s' was not recognized as a valid DateOnly.");
    }

    /** @param-out DateOnly $result */
    public static function tryParse(?string $s, ?DateOnly &$result): bool
    {
        $result = ($s === null ? null : self::read($s)) ?? new self();

        return $s !== null && self::read($s) !== null;
    }

    /** DateOnly.ParseExact("15.01.2024", "dd.MM.yyyy") */
    public static function parseExact(string $s, string $format, mixed $provider = null): self
    {
        return self::fromDateTime(DateTime::parseExact($s, $format));
    }

    /** The date some days later. */
    public function addDays(int $value): self
    {
        return self::fromDateTime($this->date()->addDays($value));
    }

    /** The date some months later. */
    public function addMonths(int $value): self
    {
        return self::fromDateTime($this->date()->addMonths($value));
    }

    /** The date some years later. */
    public function addYears(int $value): self
    {
        return self::fromDateTime($this->date()->addYears($value));
    }

    /** The date with a time of day. */
    public function toDateTime(TimeOnly $time): DateTime
    {
        return $this->date()->addTicks($time->Ticks);
    }

    /** "1/15/2024", or in a format: "yyyy-MM-dd". */
    public function toString(?string $format = null, mixed $provider = null): string
    {
        return $this->date()->toString($format === null || $format === '' ? 'd' : ($format === 'O' || $format === 'o' ? 'yyyy-MM-dd' : $format));
    }

    /** "Monday, January 15, 2024" */
    public function toLongDateString(): string
    {
        return $this->toString('D');
    }

    /** "1/15/2024" */
    public function toShortDateString(): string
    {
        return $this->toString('d');
    }

    public function jsonSerialize(): string
    {
        return $this->toString('yyyy-MM-dd');
    }

    /**
     * @internal
     * @sharp-operator compare
     */
    public static function compare(DateOnly $a, DateOnly $b): int
    {
        return $a->DayNumber <=> $b->DayNumber;
    }

    /** -1, 0 or 1; 1 for null. */
    public function compareTo(mixed $value): int
    {
        return match (true) {
            $value === null => 1,
            $value instanceof self => $this->DayNumber <=> $value->DayNumber,
            default => throw new ArgumentException('Object must be of type DateOnly.'),
        };
    }

    /** Whether the other is the same value. */
    public function equals(mixed $value): bool
    {
        return $value instanceof self && $value->DayNumber === $this->DayNumber;
    }

    /** A hash code: equal values have equal ones. */
    public function getHashCode(): int
    {
        return \SharpPhp\Runtime\Op::hashCode($this->DayNumber);
    }

    private static function read(string $s): ?self
    {
        $found = DateTime::tryParse($s, $date);

        return $found && $date->TimeOfDay->Ticks === 0 ? self::fromDateTime($date) : null;
    }

    private function date(): DateTime
    {
        return DateTime::$MinValue->addDays($this->DayNumber);
    }
}
