<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Attribute: the base class of attributes. They are compiled to PHP's, so PHP code reads them by reflection too.
 */
abstract class Attribute
{
    /** The attribute of that type that a type has, or null. */
    public static function getCustomAttribute(Type $element, Type $attributeType): ?self
    {
        return self::of($element, $attributeType)[0] ?? null;
    }

    /**
     * The attributes that a type has.
     *
     * @return Array_<self>
     * @sharp-return Attribute[]
     */
    public static function getCustomAttributes(Type $element, ?Type $attributeType = null): Array_
    {
        return new Array_(self::of($element, $attributeType), self::class);
    }

    /** Whether a type has the attribute. */
    public static function isDefined(Type $element, Type $attributeType): bool
    {
        return self::of($element, $attributeType) !== [];
    }

    /**
     * @internal
     * @return list<self>
     */
    public static function of(Type $element, ?Type $attributeType): array
    {
        $class = $element->phpClass();
        $wanted = $attributeType?->phpClass() ?? self::class;
        $found = [];
        $seen = [];
        for ($type = $class !== null && (class_exists($class) || interface_exists($class)) ? new \ReflectionClass($class) : null; $type !== null; $type = $type->getParentClass() ?: null) {
            $names = [];
            foreach ($type->getAttributes($wanted, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                $name = $attribute->getName();
                $names[$name] = true;
                // A derived class's attribute replaces the inherited one.
                if (is_subclass_of($name, self::class) && !isset($seen[$name])) {
                    $found[] = self::create($name, $attribute->getArguments());
                }
            }
            $seen += $names;
        }

        return $found;
    }

    /**
     * @param class-string<self> $class
     * @param array<int|string, mixed> $values the constructor's arguments and the properties to set
     * @internal
     */
    public static function create(string $class, array $values): self
    {
        $arguments = [];
        $parameters = [];
        foreach ((new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $parameters[$parameter->getName()] = $parameter;
        }
        $positional = array_values($parameters);
        foreach ($values as $name => $value) {
            $parameter = is_int($name) ? $positional[$name] ?? null : $parameters[$name] ?? null;
            $type = $parameter?->getType();
            if (is_int($name) || $parameter !== null) {
                $arguments[$name] = self::value($value, $type);
                unset($values[$name]);
            }
        }
        $attribute = new $class(...$arguments);
        foreach ($values as $name => $value) {
            $attribute->{$name} = self::value($value, property_exists($class, (string) $name) ? (new \ReflectionProperty($class, (string) $name))->getType() : null);
        }

        return $attribute;
    }

    /** typeof(X) is the name of its class in a PHP attribute. */
    private static function value(mixed $value, ?\ReflectionType $type): mixed
    {
        if (!is_string($value) || !$type instanceof \ReflectionNamedType || $type->getName() !== Type::class) {
            return $value;
        }

        return class_exists($value) || interface_exists($value) || enum_exists($value) ? Type::ofClass($value) : Type::named($value);
    }
}
