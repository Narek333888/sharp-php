<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\EnumNumber;
use SharpPhp\Runtime\EnumValue;
use SharpPhp\Runtime\Op;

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
        $flags = self::valueClass($enumType, $enumClass);
        if ($flags !== null) {
            $members = $flags::members();
            asort($members);

            return array_keys($members);
        }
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
     * @return list<\UnitEnum|EnumValue>
     */
    public static function getValues(?Type $enumType = null, ?string $enumClass = null): array
    {
        return self::cases($enumType, $enumClass);
    }

    /**
     * The values as numbers: Enum.GetValuesAsUnderlyingType(typeof(Color)).
     *
     * @sharp-template TEnum
     * @sharp-reified TEnum $enumClass
     * @return Array_<int>
     * @sharp-return Array_
     */
    public static function getValuesAsUnderlyingType(?Type $enumType = null, ?string $enumClass = null): Array_
    {
        return new Array_(array_map(static fn(\UnitEnum|EnumValue $case): int => $case instanceof \BackedEnum || $case instanceof EnumValue ? (int) $case->value : 0, self::cases($enumType, $enumClass)), 'int');
    }

    /** An enum's underlying type: System.Int32. */
    public static function getUnderlyingType(Type $enumType): Type
    {
        if (!$enumType->IsEnum) {
            throw new ArgumentException('Type provided must be an Enum.', 'enumType');
        }

        return Type::named('System.Int32');
    }

    /** The member of the enum of that number: Enum.ToObject(typeof(Color), 1). */
    public static function toObject(Type $enumType, mixed $value): object
    {
        if (!$enumType->IsEnum) {
            throw new ArgumentException('Type provided must be an Enum.', 'enumType');
        }
        $number = is_int($value) ? $value : (int) Op::str($value);
        $class = (string) $enumType->phpClass();
        if (is_subclass_of($class, EnumValue::class)) {
            return $class::from($number);
        }
        if (self::holdsNumbers($class)) {
            return EnumNumber::of($class, $number);
        }
        $found = self::find(self::cases($enumType, null), $number);

        return $found ?? throw new ArgumentException("$number is not a valid backing value for enum {$enumType->Name}");
    }

    /**
     * A value of the enum in a format: "G" (its name), "D" (its number), "X" (hex), "F" (flags).
     *
     * @sharp-param object $value
     */
    public static function format(Type $enumType, mixed $value, string $format): string
    {
        $member = $value instanceof \UnitEnum || $value instanceof EnumValue ? $value : self::toObject($enumType, $value);
        $number = $member instanceof \BackedEnum || $member instanceof EnumValue ? (int) $member->value : 0;

        return match (strtoupper($format)) {
            'D' => (string) $number,
            'X' => sprintf('%08X', $number & 0xFFFFFFFF),
            'G', 'F' => $member instanceof EnumValue ? (string) $member->toString() : ($member instanceof \UnitEnum ? $member->name : (string) $number),
            default => throw new FormatException('Format string can be only "G", "g", "X", "x", "F", "f", "D" or "d".'),
        };
    }

    /**
     * Enum.GetName(typeof(Color), 2) or Enum.GetName(color): the name of a value of the enum, or null when no member
     * has it.
     *
     * @sharp-template TEnum
     * @sharp-reified TEnum $enumClass
     * @sharp-overload fn(Type $enumType, object $value): string|null
     * @sharp-overload fn(TEnum $value): string|null
     */
    public static function getName(mixed $enumType, mixed $value = null, ?string $enumClass = null): ?string
    {
        if (!$enumType instanceof Type) {
            [$value, $enumClass] = [$enumType, $enumClass ?? (is_object($enumType) ? $enumType::class : null)];

            return self::find(self::cases(null, $enumClass), $value)?->name;
        }

        return self::find(self::cases($enumType, null), $value)?->name;
    }

    /**
     * Whether the enum has a member with that value (a number, a member, or a name): Enum.IsDefined(typeof(Color), 2),
     * Enum.IsDefined(color).
     *
     * @sharp-template TEnum
     * @sharp-reified TEnum $enumClass
     */
    public static function isDefined(mixed $enumType, mixed $value = null, ?string $enumClass = null): bool
    {
        if (!$enumType instanceof Type) {
            [$value, $enumClass] = [$enumType, $enumClass ?? (is_object($enumType) ? $enumType::class : null)];

            return self::find(self::cases(null, $enumClass), $value) !== null;
        }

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
     * @sharp-overload fn(string $value): TEnum
     * @sharp-overload fn(string $value, bool $ignoreCase): TEnum
     * @sharp-overload fn(Type $enumType, string $value): object
     * @sharp-overload fn(Type $enumType, string $value, bool $ignoreCase): object
     * @sharp-not-null value enumType
     */
    public static function parse(Type|string $enumTypeOrValue, string|bool $valueOrIgnoreCase = false, bool $ignoreCase = false, ?string $enumClass = null): \UnitEnum|EnumValue
    {
        if ($enumTypeOrValue instanceof Type) {
            [$type, $text, $ignore] = [$enumTypeOrValue, (string) $valueOrIgnoreCase, $ignoreCase];
        } else {
            // Enum.Parse<Color>(text, true) and Enum.Parse<Color>(text, ignoreCase: true) (PHP's named $ignoreCase).
            [$type, $text, $ignore] = [null, $enumTypeOrValue, $valueOrIgnoreCase === true || $ignoreCase];
        }
        $found = self::combination(self::valueClass($type, $enumClass), $text, $ignore) ?? self::match(self::cases($type, $enumClass), $text, $ignore) ?? self::alias($enumClass ?? $type?->phpClass(), $text, $ignore)
            ?? self::numbers($enumClass ?? $type?->phpClass(), $text, $ignore);
        if ($found === null) {
            throw new ArgumentException("Requested value '$text' was not found.");
        }

        return $found;
    }

    /**
     * Enum.TryParse<Color>("Green", out var color), Enum.TryParse<Color>("green", true, out var color): false (and
     * the default member) when no member matches. The compiler passes ignoreCase after the result.
     *
     * @sharp-template TEnum
     * @sharp-reified TEnum $enumClass
     * @sharp-param-out TEnum $result
     * @param-out \UnitEnum|EnumValue|null $result
     */
    public static function tryParse(string $value, mixed &$result, ?bool $ignoreCase = null, ?string $enumClass = null): bool
    {
        $ignore = $ignoreCase === true;
        $cases = self::cases(null, $enumClass);
        $found = self::combination(self::valueClass(null, $enumClass), $value, $ignore) ?? self::match($cases, $value, $ignore) ?? self::alias($enumClass, $value, $ignore)
            ?? self::numbers($enumClass, $value, $ignore);
        $result = $found ?? (self::holdsNumbers($enumClass) ? EnumNumber::of((string) $enumClass, 0) : self::find($cases, 0) ?? ($cases[0] ?? null));

        return $found !== null;
    }

    /**
     * An int-backed PHP enum, whose values that no member has are numbers (EnumNumber): an enum of the program.
     *
     * @phpstan-assert-if-true class-string<\BackedEnum> $class
     */
    private static function holdsNumbers(?string $class): bool
    {
        return $class !== null && enum_exists($class) && is_subclass_of($class, \BackedEnum::class) && !str_starts_with($class, 'SharpPhp\\Runtime\\')
            && (string) (new \ReflectionEnum($class))->getBackingType() === 'int';
    }

    /**
     * Enum.Parse<Color>("7") or ("Red, Green"): the number, or the members joined with |, as .NET's Enum.Parse does
     * of an enum of the program, which holds numbers that no member has.
     */
    private static function numbers(?string $class, string $text, bool $ignoreCase): \BackedEnum|EnumNumber|null
    {
        if (!self::holdsNumbers($class)) {
            return null;
        }
        if (preg_match('/^\s*([+-]?\d+)\s*$/', $text, $number) === 1) {
            return EnumNumber::of($class, (int) $number[1]);
        }
        $value = 0;
        foreach (explode(',', $text) as $part) {
            $part = trim($part);
            $member = self::match(self::cases(null, $class), $part, $ignoreCase) ?? self::alias($class, $part, $ignoreCase);
            if (!$member instanceof \BackedEnum || !is_int($member->value)) {
                return null;
            }
            $value |= $member->value;
        }

        return EnumNumber::of($class, $value);
    }

    /** @return class-string<EnumValue>|null the enum's class, when it is one that holds any number */
    private static function valueClass(?Type $enumType, ?string $enumClass): ?string
    {
        $class = $enumClass ?? $enumType?->phpClass();

        return $class !== null && is_subclass_of($class, EnumValue::class) ? $class : null;
    }

    /**
     * "Read, Write", or "499": the members joined with |, or a number, as .NET's Enum.Parse does (of any enum).
     *
     * @param class-string<EnumValue>|null $class
     */
    private static function combination(?string $class, string $text, bool $ignoreCase): ?EnumValue
    {
        if ($class === null) {
            return null;
        }
        $members = $class::members();
        // A number is the whole text (" 6 "), never one of the names ("Read, 4" is no value, as in .NET).
        if (preg_match('/^\s*([+-]?\d+)\s*$/', $text, $number) === 1) {
            return $class::from((int) $number[1]);
        }
        $value = 0;
        foreach (explode(',', $text) as $part) {
            $part = trim($part);
            $found = null;
            foreach ($members as $name => $number) {
                if ($ignoreCase ? strcasecmp($name, $part) === 0 : $name === $part) {
                    $found = $number;
                }
            }
            if ($found === null) {
                return null;
            }
            $value |= $found;
        }

        return $class::from($value);
    }

    /** @return list<\UnitEnum|EnumValue> */
    private static function cases(?Type $enumType, ?string $enumClass): array
    {
        $class = $enumClass ?? $enumType?->phpClass();
        if ($class !== null && is_subclass_of($class, EnumValue::class)) {
            return $class::cases();
        }
        if ($class === null || !enum_exists($class)) {
            throw new ArgumentException('Type provided must be an Enum.' . ($enumType !== null ? " ({$enumType->FullName})" : ' (pass the enum type: Enum.GetValues<Color>())'));
        }

        $cases = $class::cases();
        if (is_subclass_of($class, \SharpPhp\Runtime\FlagsEnum::class)) {
            // Not the combinations of a flags enum's flags (StringSplitOptions.RemoveEmptyEntries_TrimEntries).
            $cases = array_values(array_filter($cases, static fn(\UnitEnum|EnumValue $c): bool => !str_contains((string) (new \ReflectionEnumUnitCase($c::class, $c->name))->getDocComment(), '@internal')));
        }

        return $cases;
    }

    /** @param list<\UnitEnum|EnumValue> $cases */
    private static function match(array $cases, string $text, bool $ignoreCase): \UnitEnum|EnumValue|null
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

    /** @param list<\UnitEnum|EnumValue> $cases */
    private static function find(array $cases, mixed $value): \UnitEnum|EnumValue|null
    {
        foreach ($cases as $case) {
            if ($case === $value || (is_string($value) && $case->name === $value)
                || (is_int($value) && ($case instanceof \BackedEnum || $case instanceof EnumValue) && $case->value === $value)) {
                return $case;
            }
        }

        return null;
    }

    /**
     * Second names of values (A = 1, B = 1), which are constants of the enum.
     *
     * @return array<string, \UnitEnum|EnumValue>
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

    private static function alias(?string $class, string $text, bool $ignoreCase): \UnitEnum|EnumValue|null
    {
        foreach (self::aliases($class) as $name => $case) {
            if ($ignoreCase ? strcasecmp($name, trim($text)) === 0 : $name === trim($text)) {
                return $case;
            }
        }

        return null;
    }
}
