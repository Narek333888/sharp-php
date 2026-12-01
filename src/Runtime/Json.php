<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

/**
 * JSON support for compiled objects: records and anonymous objects implement \JsonSerializable with
 * their public properties, so json_encode() and frameworks (Laravel turns a JsonSerializable controller
 * result into a JSON response) write them as JSON objects.
 */
final class Json
{
    /**
     * Public instance properties and their values: properties with get accessors too (json_encode()
     * alone skips them). In System.Text.Json's order: the class's own properties before inherited
     * ones, a record's positional properties (constructor parameters) first. An object, so that one
     * without properties is written {}.
     */
    public static function properties(object $value, bool $named = true): \stdClass
    {
        $names = $named ? self::names($value) : [];
        $properties = new \stdClass();
        foreach (self::ordered((new \ReflectionObject($value))->getProperties(\ReflectionProperty::IS_PUBLIC)) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            // A set-only property has nothing to read; an unset typed property has no value yet.
            if ($property->isVirtual() ? !$property->hasHook(\PropertyHookType::Get) : !$property->isInitialized($value)) {
                continue;
            }
            $properties->{$names[$property->getName()] ?? $property->getName()} = $property->getValue($value);
        }

        return $properties;
    }

    /**
     * The names that [JsonPropertyName] gives.
     *
     * @return array<string, string>
     */
    public static function names(object $value): array
    {
        $const = $value::class . '::SHARP_JSON_NAMES';
        /** @var array<string, string> $names */
        $names = defined($const) ? constant($const) : [];

        return $names;
    }

    /**
     * The fields, and what [JsonIgnore] leaves out.
     *
     * @return list<string>
     */
    public static function ignored(object $value): array
    {
        $const = $value::class . '::SHARP_JSON_IGNORED';
        /** @var list<string> $names */
        $names = defined($const) ? constant($const) : [];

        return $names;
    }

    /** Whether the compiler says something about how its members are written. */
    public static function isDescribed(object $value): bool
    {
        return self::names($value) !== [] || self::ignored($value) !== [];
    }

    /**
     * @param list<\ReflectionProperty> $properties as reflection lists them, class by class
     * @return list<\ReflectionProperty> promoted (constructor) properties first within each class
     */
    private static function ordered(array $properties): array
    {
        $byClass = [];
        foreach ($properties as $property) {
            $byClass[$property->getDeclaringClass()->getName()][$property->isPromoted() ? 0 : 1][] = $property;
        }
        $result = [];
        foreach ($byClass as $groups) {
            array_push($result, ...($groups[0] ?? []), ...($groups[1] ?? []));
        }

        return $result;
    }
}
