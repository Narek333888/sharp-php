<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;

/**
 * System.ArgumentOutOfRangeException. Note the C# argument order: (paramName, message).
 */
class ArgumentOutOfRangeException extends ArgumentException
{
    protected const ?string DEFAULT_MESSAGE = 'Specified argument was out of the range of valid values.';

    /** The value that was out of range, when it was given. */
    public readonly mixed $ActualValue;

    /** (paramName), (paramName, message), (paramName, actualValue, message) or (message, innerException). */
    /** @sharp-caller-argument-expression $paramName value */
    public static function throwIfNegative(int|float $value, ?string $paramName = null): void
    {
        if ($value < 0) {
            throw self::of($paramName, $value, 'must be a non-negative value.');
        }
    }

    /** @sharp-caller-argument-expression $paramName value */
    public static function throwIfNegativeOrZero(int|float $value, ?string $paramName = null): void
    {
        if ($value <= 0) {
            throw self::of($paramName, $value, 'must be a non-negative and non-zero value.');
        }
    }

    /** @sharp-caller-argument-expression $paramName value */
    public static function throwIfZero(int|float $value, ?string $paramName = null): void
    {
        if ($value == 0) {
            throw self::of($paramName, $value, 'must be a non-zero value.');
        }
    }

    /** @sharp-caller-argument-expression $paramName value */
    public static function throwIfEqual(mixed $value, mixed $other, ?string $paramName = null): void
    {
        if (Op::equals($value, $other)) {
            throw self::of($paramName, $value, "must not be equal to '" . Op::str($other) . "'.");
        }
    }

    /** @sharp-caller-argument-expression $paramName value */
    public static function throwIfNotEqual(mixed $value, mixed $other, ?string $paramName = null): void
    {
        if (!Op::equals($value, $other)) {
            throw self::of($paramName, $value, "must be equal to '" . Op::str($other) . "'.");
        }
    }

    /** @sharp-caller-argument-expression $paramName value */
    public static function throwIfGreaterThan(mixed $value, mixed $other, ?string $paramName = null): void
    {
        if (Op::compare($value, $other) > 0) {
            throw self::of($paramName, $value, "must be less than or equal to '" . Op::str($other) . "'.");
        }
    }

    /** @sharp-caller-argument-expression $paramName value */
    public static function throwIfGreaterThanOrEqual(mixed $value, mixed $other, ?string $paramName = null): void
    {
        if (Op::compare($value, $other) >= 0) {
            throw self::of($paramName, $value, "must be less than '" . Op::str($other) . "'.");
        }
    }

    /** @sharp-caller-argument-expression $paramName value */
    public static function throwIfLessThan(mixed $value, mixed $other, ?string $paramName = null): void
    {
        if (Op::compare($value, $other) < 0) {
            throw self::of($paramName, $value, "must be greater than or equal to '" . Op::str($other) . "'.");
        }
    }

    /** @sharp-caller-argument-expression $paramName value */
    public static function throwIfLessThanOrEqual(mixed $value, mixed $other, ?string $paramName = null): void
    {
        if (Op::compare($value, $other) <= 0) {
            throw self::of($paramName, $value, "must be greater than '" . Op::str($other) . "'.");
        }
    }

    /** "x ('-1') must be a non-negative value.", with the actual value, as .NET's ThrowIf methods write it. */
    private static function of(?string $paramName, mixed $value, string $rule): self
    {
        return new self($paramName, $value, ($paramName ?? 'value') . " ('" . Op::str($value) . "') $rule");
    }

    public function __construct(?string $paramName = null, mixed $actualValue = null, ?string $message = null)
    {
        $withValue = func_num_args() > 2;
        $this->ActualValue = $withValue ? $actualValue : null;
        if ($actualValue instanceof \Throwable && !$withValue) {
            parent::__construct($paramName, null, $actualValue);

            return;
        }
        parent::__construct($withValue ? $message : ($actualValue === null ? null : Op::str($actualValue)), $paramName);
        if ($withValue && $actualValue !== null) {
            $this->message .= PHP_EOL . 'Actual value was ' . Op::str($actualValue) . '.';
        }
    }
}
