<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

/**
 * A value of an enum of the program that none of its members has, as C# allows: (Color)7, Color.Blue + 1,
 * Enum.Parse<Color>("7"), default(Status) of an enum without a member of value 0. The enum is a PHP enum, which holds
 * only its cases; where the program makes such values, the compiler declares the enum's type as `Color|EnumNumber`.
 * There is one object for each enum and number, so values compare with ===, as the enum's cases do.
 *
 * @internal the compiler emits it
 */
final class EnumNumber extends EnumValue
{
    /** @var array<class-string<\BackedEnum>, array<int, self>> */
    private static array $numbers = [];

    /** @var class-string<\BackedEnum> the enum it is a value of */
    public private(set) string $enum;

    /**
     * The member of $enum of the number, or the number as a value of $enum.
     *
     * @param class-string<\BackedEnum> $enum
     */
    public static function of(string $enum, int $value): \BackedEnum|self
    {
        $member = $enum::tryFrom($value);
        if ($member !== null) {
            return $member;
        }
        if (!isset(self::$numbers[$enum][$value])) {
            $number = new self($value);
            $number->enum = $enum;
            self::$numbers[$enum][$value] = $number;
        }

        return self::$numbers[$enum][$value];
    }

    /** value is Color: a number of the enum, or of a type the enum is (an interface it implements). */
    public static function isOf(mixed $value, string $type): bool
    {
        return $value instanceof self && is_a($value->enum, $type, true);
    }

    /** Whether the values of an enum that no member has are EnumNumbers: an int-backed PHP enum of the program. */
    public static function holds(string $enum): bool
    {
        return enum_exists($enum) && is_subclass_of($enum, \BackedEnum::class) && !str_starts_with($enum, 'SharpPhp\\Runtime\\')
            && (string) (new \ReflectionEnum($enum))->getBackingType() === 'int';
    }

    /** Not of an enum: EnumNumber::of(enum, value). */
    public static function from(int $value): static
    {
        throw new \LogicException('An EnumNumber is of an enum: EnumNumber::of($enum, $value)');
    }

    /** It is no member: no names. */
    public static function members(): array
    {
        return [];
    }

    /** Its number, as .NET writes a value that no member has. */
    public function toString(): string
    {
        return (string) $this->value;
    }
}
