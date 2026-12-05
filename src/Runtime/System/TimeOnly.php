<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.TimeOnly: a time of day. Immutable.
 *
 * @sharp-struct
 * @implements IComparable<TimeOnly>
 * @implements IEquatable<TimeOnly>
 */
final class TimeOnly implements \JsonSerializable, IComparable, IEquatable
{
    /** The ticks of 100 ns since midnight. */
    public readonly int $Ticks;

    public int $Hour {
        get => intdiv($this->Ticks, TimeSpan::TicksPerHour);
    }

    public int $Minute {
        get => intdiv($this->Ticks, TimeSpan::TicksPerMinute) % 60;
    }

    public int $Second {
        get => intdiv($this->Ticks, TimeSpan::TicksPerSecond) % 60;
    }

    public int $Millisecond {
        get => intdiv($this->Ticks, TimeSpan::TicksPerMillisecond) % 1000;
    }

    /** (hour, minute[, second[, millisecond]]), or the ticks alone. */
    public function __construct(int $hour = 0, int $minute = 0, int $second = 0, int $millisecond = 0)
    {
        if (func_num_args() === 1) {
            if ($hour < 0 || $hour >= TimeSpan::TicksPerDay) {
                throw new ArgumentOutOfRangeException('ticks', 'Ticks must be between 0 and TimeOnly.MaxValue.Ticks.');
            }
            $this->Ticks = $hour;

            return;
        }
        $this->Ticks = (new DateTime(1, 1, 1, $hour, $minute, $second, $millisecond))->Ticks;
    }

    /**
     * Midnight.
     *
     * @sharp-property
     */
    public static function getMinValue(): self
    {
        return new self();
    }

    /**
     * 23:59:59.9999999
     *
     * @sharp-property
     */
    public static function getMaxValue(): self
    {
        return new self(TimeSpan::TicksPerDay - 1);
    }

    /** The time of day of a DateTime. */
    public static function fromDateTime(DateTime $dateTime): self
    {
        return new self($dateTime->TimeOfDay->Ticks);
    }

    /** The time of day a TimeSpan after midnight. */
    public static function fromTimeSpan(TimeSpan $timeSpan): self
    {
        return new self($timeSpan->Ticks);
    }

    /** TimeOnly.Parse("13:30") */
    public static function parse(string $s, mixed $provider = null): self
    {
        return self::read($s) ?? throw new FormatException("String '$s' was not recognized as a valid TimeOnly.");
    }

    /** @param-out TimeOnly $result */
    public static function tryParse(?string $s, ?TimeOnly &$result): bool
    {
        $found = $s === null ? null : self::read($s);
        $result = $found ?? new self();

        return $found !== null;
    }

    /** TimeOnly.ParseExact("13-30", "HH-mm") */
    public static function parseExact(string $s, string $format, mixed $provider = null): self
    {
        return self::fromDateTime(DateTime::parseExact($s, $format));
    }

    /** The time a TimeSpan later, around midnight. */
    public function add(TimeSpan $value): self
    {
        $ticks = ($this->Ticks + $value->Ticks % TimeSpan::TicksPerDay) % TimeSpan::TicksPerDay;

        return new self($ticks < 0 ? $ticks + TimeSpan::TicksPerDay : $ticks);
    }

    /** The time some hours later. */
    public function addHours(float $value): self
    {
        return $this->add(TimeSpan::fromHours($value));
    }

    /** The time some minutes later. */
    public function addMinutes(float $value): self
    {
        return $this->add(TimeSpan::fromMinutes($value));
    }

    /** Whether it is from $start on and before $end, which may be on the next day. */
    public function isBetween(TimeOnly $start, TimeOnly $end): bool
    {
        return $start->Ticks <= $end->Ticks
            ? $this->Ticks >= $start->Ticks && $this->Ticks < $end->Ticks
            : $this->Ticks >= $start->Ticks || $this->Ticks < $end->Ticks;
    }

    /** The time since midnight. */
    public function toTimeSpan(): TimeSpan
    {
        return new TimeSpan($this->Ticks);
    }

    /**
     * a - b: the time from b to a, around midnight.
     *
     * @internal
     * @sharp-operator -
     */
    public static function opSubtraction(TimeOnly $a, TimeOnly $b): TimeSpan
    {
        $ticks = $a->Ticks - $b->Ticks;

        return new TimeSpan($ticks < 0 ? $ticks + TimeSpan::TicksPerDay : $ticks);
    }

    /** "1:30 PM", or in a format: "HH:mm". */
    public function toString(?string $format = null, mixed $provider = null): string
    {
        $format = match ($format) {
            null, '' => 't',
            'O', 'o' => 'HH:mm:ss.fffffff',
            'R', 'r' => 'HH:mm:ss',
            default => $format,
        };

        return DateTime::$MinValue->addTicks($this->Ticks)->toString($format);
    }

    /** "1:30:00 PM" */
    public function toLongTimeString(): string
    {
        return $this->toString('T');
    }

    /** "1:30 PM" */
    public function toShortTimeString(): string
    {
        return $this->toString('t');
    }

    public function jsonSerialize(): string
    {
        return $this->toString('HH:mm:ss') . ($this->Ticks % TimeSpan::TicksPerSecond === 0 ? '' : '.' . sprintf('%07d', $this->Ticks % TimeSpan::TicksPerSecond));
    }

    /**
     * @internal
     * @sharp-operator compare
     */
    public static function compare(TimeOnly $a, TimeOnly $b): int
    {
        return $a->Ticks <=> $b->Ticks;
    }

    /** -1, 0 or 1; 1 for null. */
    public function compareTo(mixed $value): int
    {
        return match (true) {
            $value === null => 1,
            $value instanceof self => $this->Ticks <=> $value->Ticks,
            default => throw new ArgumentException('Object must be of type TimeOnly.'),
        };
    }

    /** Whether the other is the same value. */
    public function equals(mixed $value): bool
    {
        return $value instanceof self && $value->Ticks === $this->Ticks;
    }

    /** A hash code: equal values have equal ones. */
    public function getHashCode(): int
    {
        return \SharpPhp\Runtime\Op::hashCode($this->Ticks);
    }

    private static function read(string $s): ?self
    {
        return str_contains($s, ':') && DateTime::tryParse('2000-01-01 ' . trim($s), $date) ? self::fromDateTime($date) : null;
    }
}
