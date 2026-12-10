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
final class CultureInfo implements IFormatProvider, \SharpPhp\Runtime\System\ICloneable
{
    /** "en-US"; empty for the invariant culture. */
    public private(set) string $Name;

    public NumberFormatInfo $NumberFormat;

    public DateTimeFormatInfo $DateTimeFormat;

    public CompareInfo $CompareInfo {
        get => new CompareInfo($this);
    }

    public TextInfo $TextInfo {
        get => new TextInfo();
    }

    public string $EnglishName {
        get => match (true) {
            $this->locale !== null => (string) \Locale::getDisplayName($this->locale, 'en'),
            $this->Name === '' => 'Invariant Language (Invariant Country)',
            default => $this->Name === 'en' ? 'English' : 'English (United States)',
        };
    }

    /** The name in the culture's own language: "Deutsch (Deutschland)". */
    public string $NativeName {
        get => $this->locale !== null ? (string) \Locale::getDisplayName($this->locale, $this->locale) : $this->EnglishName;
    }

    public string $DisplayName {
        get => $this->EnglishName;
    }

    public string $TwoLetterISOLanguageName {
        get => $this->locale !== null ? (string) \Locale::getPrimaryLanguage($this->locale) : ($this->Name === '' ? 'iv' : 'en');
    }

    /** The locale of ICU that the culture's data are of; null for the invariant culture and SharpPHP's own en-US. */
    private ?string $locale = null;

    /**
     * The locale of ICU, for comparing text: null for the invariant culture and en-US, which compare as ICU's root.
     *
     * @internal
     */
    public function icuLocale(): ?string
    {
        return $this->locale;
    }

    private static ?self $invariant = null;

    private static ?self $current = null;

    public function __construct(string $name)
    {
        $known = match (strtolower($name)) {
            '', 'en' => strtolower($name),
            'en-us' => 'en-US',
            default => null,
        };
        if ($known !== null) {
            $this->Name = $known;
            $this->NumberFormat = $name === '' ? new NumberFormatInfo() : NumberFormatInfo::english()->clone();
            $this->DateTimeFormat = clone ($name === '' ? DateTimeFormatInfo::getInvariantInfo() : DateTimeFormatInfo::english());

            return;
        }
        // Every other culture comes from ICU, where .NET has it from too (on Linux and macOS).
        if (!extension_loaded('intl')) {
            throw new CultureNotFoundException("Culture is not supported without PHP's intl extension: SharpPHP itself has the invariant culture and en-US. (Parameter 'name')\n$name is an invalid culture identifier.", 'name');
        }
        // As .NET with ICU: a name that is well formed is a culture, also when ICU does not know it.
        if (preg_match('/^[A-Za-z0-9]{1,8}([-_][A-Za-z0-9]{1,8})*$/', $name) !== 1) {
            throw new CultureNotFoundException("Culture is not supported. (Parameter 'name')\n$name is an invalid culture identifier.", 'name');
        }
        $locale = (string) \Locale::canonicalize(str_replace('-', '_', $name));
        try {
            [$numbers, $dates] = [NumberFormatInfo::ofLocale($locale), DateTimeFormatInfo::ofLocale($locale)];
        } catch (\Throwable) {
            // A culture that ICU has no data of: the invariant culture's.
            $this->Name = $name;
            $this->NumberFormat = new NumberFormatInfo();
            $this->DateTimeFormat = clone DateTimeFormatInfo::getInvariantInfo();

            return;
        }
        $this->locale = $locale;
        $this->Name = str_replace('_', '-', $locale);
        $this->NumberFormat = $numbers;
        $this->DateTimeFormat = $dates;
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
     * The culture of the user interface (of resources); en-US until set. Setting CurrentCulture does not change it.
     *
     * @sharp-property
     */
    public static function getCurrentUICulture(): self
    {
        return self::$currentUI ?? (self::$userUI ??= new self('en-US'));
    }

    /** @sharp-property */
    public static function setCurrentUICulture(self $value): void
    {
        self::$currentUI = $value;
    }

    /**
     * The user interface culture of threads started later whose culture is not set; null until set, as in .NET.
     *
     * @sharp-property
     */
    public static function getDefaultThreadCurrentUICulture(): ?self
    {
        return self::$defaultThreadUI;
    }

    /** @sharp-property */
    public static function setDefaultThreadCurrentUICulture(?self $value): void
    {
        self::$defaultThreadUI = $value;
    }

    private static ?self $currentUI = null;

    private static ?self $defaultThreadUI = null;

    private static ?self $userUI = null;

    private static ?self $defaultThread = null;

    /**
     * The culture of threads started later whose culture is not set; null until set, as in .NET. The program's own
     * CurrentCulture stays as it is.
     *
     * @sharp-property
     */
    public static function getDefaultThreadCurrentCulture(): ?self
    {
        return self::$defaultThread;
    }

    /** @sharp-property */
    public static function setDefaultThreadCurrentCulture(?self $value): void
    {
        self::$defaultThread = $value;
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

    /** Whether the other is the culture of the same name. */
    public function equals(mixed $value): bool
    {
        return $value instanceof self && $value->Name === $this->Name;
    }

    /** A hash code: the same one for cultures of one name. */
    public function getHashCode(): int
    {
        return \SharpPhp\Runtime\Op::hashCode($this->Name);
    }

    /**
     * culture.GetFormat(typeof(NumberFormatInfo)): the culture's NumberFormat, its DateTimeFormat for
     * typeof(DateTimeFormatInfo), null for another type.
     *
     * @sharp-param Type|null $formatType
     * @sharp-return object|null
     */
    public function getFormat(mixed $formatType): mixed
    {
        return match (true) {
            !$formatType instanceof \SharpPhp\Runtime\System\Type => null,
            \SharpPhp\Runtime\System\Type::same($formatType, \SharpPhp\Runtime\System\Type::ofClass(NumberFormatInfo::class)) => $this->NumberFormat,
            \SharpPhp\Runtime\System\Type::same($formatType, \SharpPhp\Runtime\System\Type::ofClass(DateTimeFormatInfo::class)) => $this->DateTimeFormat,
            default => null,
        };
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
            } else {
                // A provider of the program: the formats its GetFormat gives, as .NET's GetInstance asks for them.
                $numbers = $provider->getFormat(\SharpPhp\Runtime\System\Type::ofClass(NumberFormatInfo::class));
                $dates = $provider->getFormat(\SharpPhp\Runtime\System\Type::ofClass(DateTimeFormatInfo::class));
                if ($numbers instanceof NumberFormatInfo) {
                    self::$current->NumberFormat = $numbers;
                }
                if ($dates instanceof DateTimeFormatInfo) {
                    self::$current->DateTimeFormat = $dates;
                }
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
     * The locale of ICU whose order strings are compared in: the current culture's, or ICU's root.
     *
     * @internal
     */
    public static function collationLocale(): string
    {
        return self::$current->locale ?? 'root';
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
