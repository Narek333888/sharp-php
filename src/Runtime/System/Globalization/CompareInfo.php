<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Globalization;

use SharpPhp\Runtime\System\String_;
use SharpPhp\Runtime\System\StringComparison;

/**
 * System.Globalization.CompareInfo: comparing strings as a culture does.
 */
final class CompareInfo
{
    /** @internal */
    public function __construct(private readonly CultureInfo $culture)
    {
    }

    public string $Name {
        get => $this->culture->Name;
    }

    /** Negative, zero or positive, in the order of the culture. */
    public function compare(?string $string1, ?string $string2, ?CompareOptions $options = null): int
    {
        return CultureInfo::using($this->culture, static fn (): int => String_::compare($string1, $string2, self::comparison($options)));
    }

    /** Whether the text starts with the prefix. */
    public function isPrefix(string $source, string $prefix, ?CompareOptions $options = null): bool
    {
        return $prefix === '' || $this->compare(mb_substr($source, 0, mb_strlen($prefix)), $prefix, $options) === 0;
    }

    /** Whether the text ends with the suffix. */
    public function isSuffix(string $source, string $suffix, ?CompareOptions $options = null): bool
    {
        return $suffix === '' || $this->compare(mb_substr($source, -mb_strlen($suffix)), $suffix, $options) === 0;
    }

    /** Where the value is in the text, or -1. */
    public function indexOf(string $source, string $value, ?CompareOptions $options = null): int
    {
        $length = mb_strlen($value);
        for ($i = 0, $n = mb_strlen($source) - $length; $i <= $n; $i++) {
            if ($this->compare(mb_substr($source, $i, $length), $value, $options) === 0) {
                return $i;
            }
        }

        return -1;
    }

    /** @internal */
    public static function comparison(?CompareOptions $options): StringComparison
    {
        $value = $options->value ?? 0;

        return match (true) {
            ($value & CompareOptions::Ordinal) !== 0 => StringComparison::Ordinal,
            ($value & CompareOptions::OrdinalIgnoreCase) !== 0 => StringComparison::OrdinalIgnoreCase,
            ($value & CompareOptions::IgnoreCase) !== 0 => StringComparison::CurrentCultureIgnoreCase,
            default => StringComparison::CurrentCulture,
        };
    }
}
