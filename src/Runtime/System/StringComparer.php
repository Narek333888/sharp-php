<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\Collections\Generic\IComparer;
use SharpPhp\Runtime\System\Collections\Generic\IEqualityComparer;

/**
 * System.StringComparer: the comparisons of StringComparison as comparers, for dictionaries, sets and sorting.
 *
 *   new Dictionary<string, int>(StringComparer.OrdinalIgnoreCase)
 *
 * @implements IComparer<string>
 * @implements IEqualityComparer<string>
 */
final class StringComparer implements IComparer, IEqualityComparer, \SharpPhp\Runtime\System\Collections\IComparer, \SharpPhp\Runtime\System\Collections\IEqualityComparer
{
    /** @var array<int, self> */
    private static array $all = [];

    private function __construct(private readonly StringComparison $comparison, private readonly ?Globalization\CultureInfo $culture = null) {}

    /** StringComparer.Create(culture, ignoreCase): the order of a culture. */
    public static function create(Globalization\CultureInfo $culture, bool|Globalization\CompareOptions $ignoreCase = false): self
    {
        $comparison = $ignoreCase instanceof Globalization\CompareOptions
            ? Globalization\CompareInfo::comparison($ignoreCase)
            : ($ignoreCase ? StringComparison::CurrentCultureIgnoreCase : StringComparison::CurrentCulture);

        return new self($comparison, $culture);
    }

    /**
     * The comparer of a StringComparison.
     */
    public static function fromComparison(StringComparison $comparisonType): self
    {
        return self::$all[$comparisonType->value] ??= new self($comparisonType);
    }

    /**
     * By the codes of the characters.
     *
     * @sharp-property
     */
    public static function getOrdinal(): self
    {
        return self::fromComparison(StringComparison::Ordinal);
    }

    /**
     * By the codes of the characters, upper and lower case being the same.
     *
     * @sharp-property
     */
    public static function getOrdinalIgnoreCase(): self
    {
        return self::fromComparison(StringComparison::OrdinalIgnoreCase);
    }

    /**
     * As string.Compare(): alphabetically, lower case before upper case.
     *
     * @sharp-property
     */
    public static function getCurrentCulture(): self
    {
        return self::fromComparison(StringComparison::CurrentCulture);
    }

    /**
     * Alphabetically, upper and lower case being the same.
     *
     * @sharp-property
     */
    public static function getCurrentCultureIgnoreCase(): self
    {
        return self::fromComparison(StringComparison::CurrentCultureIgnoreCase);
    }

    /**
     * As CurrentCulture: SharpPHP has no cultures.
     *
     * @sharp-property
     */
    public static function getInvariantCulture(): self
    {
        return self::fromComparison(StringComparison::InvariantCulture);
    }

    /**
     * As CurrentCultureIgnoreCase: SharpPHP has no cultures.
     *
     * @sharp-property
     */
    public static function getInvariantCultureIgnoreCase(): self
    {
        return self::fromComparison(StringComparison::InvariantCultureIgnoreCase);
    }

    /**
     * Negative when $x sorts before $y, positive when after it, 0 when they are equal in this order.
     *
     * @param mixed $x a string or null (PHP code may pass other values)
     * @param mixed $y
     * @sharp-overload fn(string|null $x, string|null $y)
     */
    public function compare(mixed $x, mixed $y): int
    {
        if (($x === null || is_string($x)) && ($y === null || is_string($y))) {
            return $this->culture === null
                ? String_::compare($x, $y, $this->comparison)
                : Globalization\CultureInfo::using($this->culture, fn(): int => String_::compare($x, $y, $this->comparison));
        }

        return Op::compare($x, $y);
    }

    /**
     * Whether the two strings are equal.
     *
     * @param mixed $x
     * @param mixed $y
     * @sharp-overload fn(string|null $x, string|null $y)
     */
    public function equals(mixed $x, mixed $y): bool
    {
        return $x === null || $y === null ? $x === $y : self::keyOf($x) === self::keyOf($y);
    }

    /**
     * A hash code: the same one for equal strings.
     *
     * @param mixed $obj
     * @sharp-overload fn(string $obj)
     */
    public function getHashCode(mixed $obj): int
    {
        return Op::hashCode($obj === null ? throw new ArgumentNullException('obj') : $this->keyOf($obj));
    }

    /**
     * What equal strings have in common: the key under which a dictionary files a string.
     *
     * @internal
     */
    public function keyOf(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        return match ($this->comparison) {
            StringComparison::Ordinal => $value,
            StringComparison::OrdinalIgnoreCase => String_::upper($value),
            // A culture's: strings it finds equal ("\u00e9" and "e\u0301", "a" and "a\u0000") have one key.
            default => Globalization\CultureInfo::using(
                $this->culture ?? (in_array($this->comparison, [StringComparison::InvariantCulture, StringComparison::InvariantCultureIgnoreCase], true) ? Globalization\CultureInfo::getInvariantCulture() : null),
                fn(): string => Op::collationKey($value, $this->comparison->ignoresCase()),
            ),
        };
    }

    /**
     * The order as a function; the ordinal ones compare bytes, which is the order of the characters.
     *
     * @internal
     * @return \Closure(string, string): int
     */
    public function order(): \Closure
    {
        return match ($this->comparison) {
            StringComparison::Ordinal => static fn(mixed $x, mixed $y): int => is_string($x) && is_string($y) ? strcmp($x, $y) : Op::compare($x, $y),
            StringComparison::OrdinalIgnoreCase => static fn(mixed $x, mixed $y): int => is_string($x) && is_string($y) ? strcmp(String_::upper($x), String_::upper($y)) : Op::compare($x, $y),
            default => $this->compare(...),
        };
    }

    /**
     * Whether strings that differ are different to it, as they are by default.
     *
     * @internal
     */
    public function isExact(): bool
    {
        return $this->comparison === StringComparison::Ordinal;
    }

    /** The .NET class: System.OrdinalIgnoreCaseComparer, System.CultureAwareComparer, ... */
    public function toString(): string
    {
        return match ($this->comparison) {
            StringComparison::Ordinal => 'System.OrdinalCaseSensitiveComparer',
            StringComparison::OrdinalIgnoreCase => 'System.OrdinalIgnoreCaseComparer',
            default => 'System.CultureAwareComparer',
        };
    }
}
