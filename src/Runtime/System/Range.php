<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Range: 1..^1.
 *
 * @sharp-struct
 * @implements IEquatable<Range>
 */
final class Range implements IEquatable
{
    public private(set) Index $Start;

    public private(set) Index $End;

    /** start..end; new Range() is 0..0. */
    public function __construct(?Index $start = null, ?Index $end = null)
    {
        $this->Start = $start ?? new Index(0);
        $this->End = $end ?? new Index(0);
    }

    /**
     * All elements: ..
     *
     * @sharp-property
     */
    public static function getAll(): self
    {
        return new self(new Index(0), new Index(0, true));
    }

    /** Range.StartAt(2): 2.. */
    public static function startAt(Index $start): self
    {
        return new self($start, new Index(0, true));
    }

    /** Range.EndAt(2): ..2 */
    public static function endAt(Index $end): self
    {
        return new self(new Index(0), $end);
    }

    /**
     * Where the part of a sequence of that length starts, and its length.
     *
     * @sharp-return object{Offset: int, Length: int}
     */
    public function getOffsetAndLength(int $length): ValueTuple
    {
        $start = $this->Start->getOffset($length);
        $end = $this->End->getOffset($length);
        if ($end > $length || $start > $end || $start < 0) {
            throw new ArgumentOutOfRangeException('length');
        }

        return new ValueTuple([$start, $end - $start]);
    }

    /** "1..^1" */
    public function toString(): string
    {
        return $this->Start->toString() . '..' . $this->End->toString();
    }

    /** Whether the other is the same range. */
    public function equals(mixed $value): bool
    {
        return $value instanceof self && $value->Start->equals($this->Start) && $value->End->equals($this->End);
    }

    /** A hash code: equal ranges have equal ones. */
    public function getHashCode(): int
    {
        return $this->Start->getHashCode() * 31 + $this->End->getHashCode();
    }
}
