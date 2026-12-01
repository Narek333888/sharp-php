<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Enum: the names and values of an enum type, and parsing names.
 *
 *   Enum.GetNames(typeof(Color))          Enum.GetValues<Color>()
 *   Enum.Parse<Color>("Green")            Enum.TryParse<Color>("Blue", out var color)
 *   Enum.IsDefined(typeof(Color), 2)      Enum.GetName(typeof(Color), Color.Red)
 *
 * The generic forms get the enum's class from the compiler (generic arguments are erased in PHP).
 */
final class Enum_
{
    /**
     * Enum.GetNames<Color>() or Enum.GetNames(typeof(Color)).
     *
     * @sharp-template TEnum
     * @sharp-reified TEnum $enumClass
     * @return list<string>
     */
    public static function getNames(?Type $enumType = null, ?string $enumClass = null): array
    {
        $cases = self::cases($enumType, $enumClass);
        $aliases = self::aliases($enumClass ?? $enumType?->phpClass());
        $names = [];
        foreach ($cases as $case) {
            $names[] = $case->name;
            array_push($names, ...array_keys($aliases, $case, true));
        }

        return $names;
    }

    /**
     * @sharp-template TEnum
     * @sharp-reified TEnum $enumClass
     * @sharp-return TEnum[]
     * @return list<\UnitEnum>
     */
    public static function getValues(?Type $enumType = null, ?string $enumClass = null): array
    {
        return self::cases($enumType, $enumClass);
    }

    /** The name of a value of the enum, or null when no member has it. */
    public static function getName(Type $enumType, mixed $value): ?string
    {
        return self::find(self::cases($enumType, null), $value)?->name;
    }

    /** Whether the enum has a member with that value (a number, a member, or a name). */
    public static function isDefined(Type $enumType, mixed $value): bool
    {
        return self::find(self::cases($enumType, null), $value) !== null;
    }

    /**
     * Enum.Parse<Color>("Green") (also "green" with ignoreCase, or "1"); Enum.Parse(typeof(Color), "Green").
     * ArgumentException when no member matches.
     *
     * @sharp-template TEnum
     * @sharp-reified TEnum $enumClass
     * @param Type|string $enumTypeOrValue typeof(TEnum) and then the text, or the text of the generic form
     * @param string|bool $valueOrIgnoreCase
     * @sharp-return TEnum
     */
    public static function parse(Type|string $enumTypeOrValue, string|bool $valueOrIgnoreCase = false, bool $ignoreCase = false, ?string $enumClass = null): \UnitEnum
    {
        if ($enumTypeOrValue instanceof Type) {
            [$type, $text, $ignore] = [$enumTypeOrValue, (string) $valueOrIgnoreCase, $ignoreCase];
        } else {
            [$type, $text, $ignore] = [null, $enumTypeOrValue, (bool) $valueOrIgnoreCase];
        }
        $found = self::match(self::cases($type, $enumClass), $text, $ignore) ?? self::alias($enumClass ?? $type?->phpClass(), $text, $ignore);
        if ($found === null) {
            throw new ArgumentException("Requested value '$text' was not found.");
        }

        return $found;
    }

    /**
     * Enum.TryParse<Color>("Green", out var color): false (and the default member) when no member matches.
     *
     * @sharp-template TEnum
     * @sharp-reified TEnum $enumClass
     * @sharp-param-out TEnum $result
     * @param-out \UnitEnum|null $result
     */
    public static function tryParse(string $value, mixed &$result, ?string $enumClass = null): bool
    {
        $cases = self::cases(null, $enumClass);
        $found = self::match($cases, $value, false) ?? self::alias($enumClass, $value, false);
        $result = $found ?? self::find($cases, 0) ?? ($cases[0] ?? null);

        return $found !== null;
    }

    /** @return list<\UnitEnum> */
    private static function cases(?Type $enumType, ?string $enumClass): array
    {
        $class = $enumClass ?? $enumType?->phpClass();
        if ($class === null || !enum_exists($class)) {
            throw new ArgumentException('Type provided must be an Enum.' . ($enumType !== null ? " ({$enumType->FullName})" : ' (pass the enum type: Enum.GetValues<Color>())'));
        }

        $cases = $class::cases();
        if (is_subclass_of($class, \SharpPhp\Runtime\FlagsEnum::class)) {
            // Not the combinations of a flags enum's flags (StringSplitOptions.RemoveEmptyEntries_TrimEntries).
            $cases = array_values(array_filter($cases, static fn (\UnitEnum $c): bool => !str_contains((string) (new \ReflectionEnumUnitCase($c::class, $c->name))->getDocComment(), '@internal')));
        }

        return $cases;
    }

    /** @param list<\UnitEnum> $cases */
    private static function match(array $cases, string $text, bool $ignoreCase): ?\UnitEnum
    {
        $text = trim($text);
        if (preg_match('/^[+-]?\d+$/', $text) === 1) {
            return self::find($cases, (int) $text);
        }
        foreach ($cases as $case) {
            if ($ignoreCase ? strcasecmp($case->name, $text) === 0 : $case->name === $text) {
                return $case;
            }
        }

        return null;
    }

    /** @param list<\UnitEnum> $cases */
    private static function find(array $cases, mixed $value): ?\UnitEnum
    {
        foreach ($cases as $case) {
            if ($case === $value || (is_string($value) && $case->name === $value)
                || (is_int($value) && $case instanceof \BackedEnum && $case->value === $value)) {
                return $case;
            }
        }

        return null;
    }

    /**
     * Second names of values (A = 1, B = 1), which are constants of the enum.
     *
     * @return array<string, \UnitEnum>
     */
    private static function aliases(?string $class): array
    {
        $aliases = [];
        if ($class !== null && enum_exists($class)) {
            foreach ((new \ReflectionEnum($class))->getReflectionConstants() as $constant) {
                $value = $constant->getValue();
                if (!$constant->isEnumCase() && $value instanceof \UnitEnum) {
                    $aliases[$constant->getName()] = $value;
                }
            }
        }

        return $aliases;
    }

    private static function alias(?string $class, string $text, bool $ignoreCase): ?\UnitEnum
    {
        foreach (self::aliases($class) as $name => $case) {
            if ($ignoreCase ? strcasecmp($name, trim($text)) === 0 : $name === trim($text)) {
                return $case;
            }
        }

        return null;
    }
}
