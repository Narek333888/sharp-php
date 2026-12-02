<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Globalization;

use SharpPhp\Runtime\System\IFormatProvider;

/**
 * System.Globalization.CultureInfo: how numbers and dates are written and read. There are the invariant culture and
 * en-US, which is the current one; NumberFormat and DateTimeFormat of a copy can be changed.
 *
 *   price.ToString("F2", CultureInfo.InvariantCulture)
 */
final class CultureInfo implements IFormatProvider
{
    /** "en-US"; empty for the invariant culture. */
    public private(set) string $Name;

    public NumberFormatInfo $NumberFormat;

    public DateTimeFormatInfo $DateTimeFormat;

    public TextInfo $TextInfo {
        get => new TextInfo();
    }

    public string $EnglishName {
        get => $this->Name === '' ? 'Invariant Language (Invariant Country)' : ($this->Name === 'en' ? 'English' : 'English (United States)');
    }

    public string $DisplayName {
        get => $this->EnglishName;
    }

    public string $TwoLetterISOLanguageName {
        get => $this->Name === '' ? 'iv' : 'en';
    }

    private static ?self $invariant = null;

    private static ?self $current = null;

    public function __construct(string $name)
    {
        $this->Name = match (strtolower($name)) {
            '', 'en' => strtolower($name),
            'en-us' => 'en-US',
            default => throw new CultureNotFoundException("Culture is not supported: SharpPHP has the data of the invariant culture and of en-US. (Parameter 'name')\n$name is an invalid culture identifier.", 'name'),
        };
        $this->NumberFormat = $name === '' ? new NumberFormatInfo() : NumberFormatInfo::english()->clone();
        $this->DateTimeFormat = clone ($name === '' ? DateTimeFormatInfo::getInvariantInfo() : DateTimeFormatInfo::english());
    }

    /**
     * The culture of no country: 1,234.5 and 01/31/2024.
     *
     * @sharp-property
     */
    public static function getInvariantCulture(): self
    {
        return self::$invariant ??= new self('');
    }

    /**
     * The culture that is used when none is given.
     *
     * @sharp-property
     */
    public static function getCurrentCulture(): self
    {
        return self::$current ??= new self('en-US');
    }

    /** @sharp-property */
    public static function setCurrentCulture(self $value): void
    {
        self::$current = $value;
    }

    /**
     * The same as CurrentCulture.
     *
     * @sharp-property
     */
    public static function getCurrentUICulture(): self
    {
        return self::getCurrentCulture();
    }

    /** @sharp-property */
    public static function setCurrentUICulture(self $value): void
    {
    }

    /**
     * The culture of new threads: the same as CurrentCulture.
     *
     * @sharp-property
     */
    public static function getDefaultThreadCurrentCulture(): self
    {
        return self::getCurrentCulture();
    }

    /** @sharp-property */
    public static function setDefaultThreadCurrentCulture(?self $value): void
    {
        self::$current = $value;
    }

    /** The culture of that name. */
    public static function getCultureInfo(string $name): self
    {
        return new self($name);
    }

    /** The culture of that name. */
    public static function createSpecificCulture(string $name): self
    {
        return new self($name === 'en' ? 'en-US' : $name);
    }

    /** A copy, which can be changed. */
    public function clone(): self
    {
        $copy = clone $this;
        $copy->NumberFormat = clone $this->NumberFormat;
        $copy->DateTimeFormat = clone $this->DateTimeFormat;

        return $copy;
    }

    /** "en-US" */
    public function toString(): string
    {
        return $this->Name;
    }

    /**
     * Writes or reads something with a culture.
     *
     * @internal
     * @template R
     * @param \Closure(): R $action
     * @return R
     */
    public static function using(?IFormatProvider $provider, \Closure $action): mixed
    {
        if ($provider === null) {
            return $action();
        }
        $outer = self::$current;
        if ($provider instanceof self) {
            self::$current = $provider;
        } else {
            self::$current = self::getCurrentCulture()->clone();
            if ($provider instanceof NumberFormatInfo) {
                self::$current->NumberFormat = $provider;
            } elseif ($provider instanceof DateTimeFormatInfo) {
                self::$current->DateTimeFormat = $provider;
            }
        }
        try {
            return $action();
        } finally {
            self::$current = $outer;
        }
    }

    /** @var list<self|null> */
    private static array $outer = [];

    /**
     * The culture for the call after it: CultureInfo::scoped(CultureInfo::enter($culture), int.TryParse(...)).
     *
     * @internal
     */
    public static function enter(?IFormatProvider $provider): bool
    {
        self::$outer[] = self::$current;
        self::using($provider, static function () use (&$entered): void {
            $entered = self::$current;
        });
        self::$current = $entered;

        return true;
    }

    /**
     * @internal
     * @template R
     * @param R $result
     * @return R
     */
    public static function scoped(bool $entered, mixed $result): mixed
    {
        self::$current = array_pop(self::$outer);

        return $result;
    }

    /**
     * The numbers of the current culture, when it is not en-US.
     *
     * @internal
     */
    public static function numbers(): ?NumberFormatInfo
    {
        return self::$current?->NumberFormat;
    }

    /**
     * The numbers of the current culture when they are not written as en-US writes them, else null: what formatting
     * asks on every number.
     *
     * @internal
     */
    public static function otherNumbers(): ?NumberFormatInfo
    {
        return self::$current === null || self::$current->NumberFormat == NumberFormatInfo::english() ? null : self::$current->NumberFormat;
    }

    /** @internal */
    public static function dates(): ?DateTimeFormatInfo
    {
        return self::$current?->DateTimeFormat;
    }
}
