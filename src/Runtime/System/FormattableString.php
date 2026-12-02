<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;

/**
 * System.FormattableString: an interpolated string kept as its format and its values, $"{a} and {b}".
 */
final class FormattableString implements \Stringable, IFormattable
{
    public int $ArgumentCount {
        get => count($this->arguments);
    }

    /** @param list<mixed> $arguments */
    public function __construct(public readonly string $Format, private readonly array $arguments)
    {
    }

    /** The value of a hole. */
    public function getArgument(int $index): mixed
    {
        return $this->arguments[$index] ?? throw new IndexOutOfRangeException();
    }

    /**
     * The values of the holes.
     *
     * @return Array_<mixed>
     * @sharp-return object[]
     */
    public function getArguments(): Array_
    {
        return new Array_($this->arguments);
    }

    /** The text, in the invariant culture. */
    public static function invariant(FormattableString $formattable): string
    {
        return $formattable->toString(Globalization\CultureInfo::getInvariantCulture());
    }

    /** The text, in the current culture. */
    public static function currentCulture(FormattableString $formattable): string
    {
        return $formattable->toString();
    }

    /** The text, in a culture: ToString(), ToString(provider), ToString(format, provider). */
    public function toString(mixed $format = null, mixed $formatProvider = null): string
    {
        $provider = $format instanceof IFormatProvider ? $format : ($formatProvider instanceof IFormatProvider ? $formatProvider : null);

        return Globalization\CultureInfo::using($provider, fn (): string => String_::format($this->Format, ...$this->arguments));
    }

    public function __toString(): string
    {
        return $this->toString();
    }
}
