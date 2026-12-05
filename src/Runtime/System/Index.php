<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Index: a position from the start, or from the end (^1).
 *
 * @sharp-struct
 * @implements IEquatable<Index>
 */
final class Index implements IEquatable
{
    public private(set) int $Value;

    public private(set) bool $IsFromEnd;

    public function __construct(int $value, bool $fromEnd = false)
    {
        if ($value < 0) {
            throw new ArgumentOutOfRangeException('value', "value ('$value') must be a non-negative value. (Parameter 'value')\nActual value was $value.");
        }
        $this->Value = $value;
        $this->IsFromEnd = $fromEnd;
    }

    /**
     * The first position: 0.
     *
     * @sharp-property
     */
    public static function getStart(): self
    {
        return new self(0);
    }

    /**
     * After the last position: ^0.
     *
     * @sharp-property
     */
    public static function getEnd(): self
    {
        return new self(0, true);
    }

    /** Index.FromStart(2): 2. */
    public static function fromStart(int $value): self
    {
        return new self($value);
    }

    /** Index.FromEnd(1): ^1. */
    public static function fromEnd(int $value): self
    {
        return new self($value, true);
    }

    /** The position in a sequence of that length. */
    public function getOffset(int $length): int
    {
        return $this->IsFromEnd ? $length - $this->Value : $this->Value;
    }

    /** "2" or "^2" */
    public function toString(): string
    {
        return ($this->IsFromEnd ? '^' : '') . $this->Value;
    }

    /** Whether the other is the same position. */
    public function equals(mixed $value): bool
    {
        return $value instanceof self && $value->Value === $this->Value && $value->IsFromEnd === $this->IsFromEnd;
    }

    /** A hash code: equal positions have equal ones. */
    public function getHashCode(): int
    {
        return $this->IsFromEnd ? ~$this->Value : $this->Value;
    }
}
