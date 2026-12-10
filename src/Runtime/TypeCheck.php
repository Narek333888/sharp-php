<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

/**
 * Runtime checks for generic type arguments (List<int> rejects strings).
 */
final class TypeCheck
{
    /** Interfaces that .NET's strings, numbers and bools implement. */
    public const array PRIMITIVE_INTERFACES = [
        System\IComparable::class, System\IEquatable::class, System\IFormattable::class, System\ICloneable::class,
    ];

    /**
     * default(T) for a type spec ("int", "double", "char", "System\\Guid", "?int"): what a new array's elements are.
     *
     * @internal
     */
    public static function defaultOf(?string $spec): mixed
    {
        if ($spec === null || str_starts_with($spec, '?') || str_ends_with($spec, '[]')) {
            return null;
        }

        return match ($spec) {
            'int', 'long', 'short', 'byte', 'sbyte', 'ushort', 'uint', 'ulong' => 0,
            'double', 'float' => 0.0,
            'bool' => false,
            'char' => "\0",
            'decimal' => System\Decimal::lit('0'),
            'string', 'mixed', 'object' => null,
            default => match (true) {
                enum_exists($spec) && is_subclass_of($spec, \BackedEnum::class) => is_int(($spec::cases()[0] ?? null)?->value) ? EnumNumber::of($spec, 0) : $spec::tryFrom(0),
                is_subclass_of($spec, EnumValue::class) => $spec::from(0),
                is_subclass_of($spec, ValueType::class) => new $spec(),
                default => null,
            },
        };
    }

    /**
     * value is IEnumerable<char>: a sequence, or a string.
     *
     * @internal the compiler emits it
     */
    public static function isChars(mixed $value): bool
    {
        return is_iterable($value) || is_string($value);
    }

    /**
     * value is IComparable, IEquatable<string>, INumber<int>: an object that implements it, or a string, number or
     * bool that does in .NET (strings and bools are not formattable or numbers).
     *
     * @internal the compiler emits it
     * @param class-string $interface
     * @param string|null $argument the type argument (IEquatable<int>: "int")
     */
    public static function isInterface(mixed $value, string $interface, ?string $argument = null): bool
    {
        if (is_object($value)) {
            // An enum is an IComparable and an IFormattable, as in .NET.
            return $value instanceof $interface || (($value instanceof \UnitEnum || $value instanceof EnumValue) && in_array($interface, [System\IComparable::class, System\IFormattable::class], true));
        }
        $number = is_int($value) || is_float($value);
        $fits = match (true) {
            $interface === System\IComparable::class, $interface === System\IEquatable::class => $number || is_string($value) || is_bool($value),
            $interface === System\ICloneable::class => is_string($value),
            default => $number, // IFormattable and the interfaces of generic math
        };
        if (!$fits || $argument === null) {
            return $fits;
        }
        $argument = ltrim($argument, '?');

        return match (true) {
            is_int($value) => in_array($argument, ['int', 'long', 'short', 'byte', 'sbyte', 'uint', 'ulong', 'ushort'], true),
            is_float($value) => in_array($argument, ['double', 'float'], true),
            is_bool($value) => $argument === 'bool',
            default => $argument === 'string' || ($argument === 'char' && is_string($value) && mb_strlen($value) === 1),
        };
    }

    /**
     * "x is IEnumerable" of System.Collections: a collection, or a string.
     *
     * @internal
     */
    public static function isEnumerable(mixed $value): bool
    {
        return is_iterable($value) || is_string($value);
    }

    /** Whether a value is a T, for what T stands for; null is not. */
    public static function isType(mixed $value, ?string $type): bool
    {
        return $value !== null && self::matches($value, match ($type) {
            'long', 'short', 'byte', 'sbyte', 'uint', 'ulong', 'ushort' => 'int',
            'double', 'decimal' => 'float',
            default => $type,
        });
    }

    /**
     * Whether $value is of the type spec of a generic argument ("int", "?string", a class name): "?" allows null, null
     * fits reference types only (not int, float, bool, char or an enum), "float" takes an int too (C#'s implicit int to
     * double), "char" is a one-character string, and a class is an instanceof check. A null or "mixed" spec takes
     * anything.
     */
    public static function matches(mixed $value, ?string $spec): bool
    {
        if ($spec === null || $spec === 'mixed') {
            return true;
        }
        if (str_starts_with($spec, '?')) {
            if ($value === null) {
                return true;
            }
            $spec = substr($spec, 1);
        }
        if ($value === null) {
            // C# reference types (classes, string, arrays, delegates) hold null; value types
            // (numbers, bool, char, enums) do not.
            return !in_array($spec, ['int', 'float', 'bool', 'char'], true) && !enum_exists($spec) && !is_subclass_of($spec, EnumValue::class);
        }

        if (str_ends_with($spec, ']')) {
            $bracket = (int) strrpos($spec, '[');

            return $value instanceof System\Array_ && $value->isOf(substr($spec, 0, $bracket), strlen($spec) - $bracket - 1);
        }

        return match ($spec) {
            'int' => is_int($value),
            'float' => is_float($value) || is_int($value),
            'string' => is_string($value),
            'char' => is_string($value) && mb_strlen($value) === 1,
            'bool' => is_bool($value),
            'array' => is_array($value),
            'Closure' => $value instanceof \Closure,
            // (IComparable)o of a number or a string: the interfaces .NET's strings and numbers implement.
            // System.Enum: a PHP enum or an enum that is a class.
            System\Enum_::class => $value instanceof \UnitEnum || $value instanceof EnumValue,
            // (Color)o of a number of the enum that no member has (EnumNumber) too.
            default => $value instanceof $spec || EnumNumber::isOf($value, $spec) || (!is_object($value) && in_array($spec, self::PRIMITIVE_INTERFACES, true) && self::isInterface($value, $spec)),
        };
    }

    /** Applies implicit conversions C# would apply (int -> double). */
    public static function coerce(mixed $value, ?string $spec): mixed
    {
        if (is_int($value) && ($spec === 'float' || $spec === '?float')) {
            return (float) $value;
        }

        return $value;
    }

    /**
     * The value to store in a generic collection of element type $spec (List<int>.Add(x)): the value itself, an int as
     * a float for a float spec, or an ArgumentException when it is not of the type. Exact scalar matches return before
     * any function call.
     */
    public static function check(mixed $value, ?string $spec, string $collection = ''): mixed
    {
        // The common case first, without function calls: a value of exactly the element type.
        if (match ($spec) {
            'int' => is_int($value),
            'string' => is_string($value),
            'bool' => is_bool($value),
            'float' => is_float($value),
            default => false,
        }) {
            return $value;
        }
        if (!self::matches($value, $spec)) {
            throw new System\ArgumentException(sprintf(
                'The value "%s" is not of type "%s" and cannot be used in this generic collection.',
                Op::str($value),
                TypeName::ofSpec((string) $spec),
            ), 'value');
        }

        return self::coerce($value, $spec);
    }
}
