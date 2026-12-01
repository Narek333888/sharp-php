<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\TypeName;

/**
 * System.Type, as returned by typeof(T) and GetType().
 *
 * There is one instance per type name, so typeof(A) == x.GetType() compares by identity.
 * Generic arguments are erased at runtime: typeof(List<int>) is "System.Collections.Generic.List".
 * Values only know their PHP type: 5L.GetType() is System.Int32 (typeof(long) is System.Int64).
 */
final class Type
{
    /** @var array<string, self> */
    private static array $types = [];

    /** "App.Models.Person" */
    public string $Name {
        get => substr((string) strrchr('.' . preg_replace('/(`\d+)\[.*$/', '$1', $this->FullName), '.'), 1);
    }

    /** "App.Models", or null for the global namespace */
    public ?string $Namespace {
        get => str_contains($this->FullName, '.') ? substr($this->FullName, 0, (int) strrpos($this->FullName, '.')) : null;
    }

    /** The PHP class, when the type came from one (typeof(Color)). */
    private ?string $class = null;

    private function __construct(public readonly string $FullName)
    {
    }

    /**
     * typeof(Person): the C# type of a PHP class.
     *
     * @internal
     */
    public static function ofClass(string $class): self
    {
        $type = self::named(TypeName::ofClass($class));
        $type->class ??= ltrim($class, '\\');

        return $type;
    }

    /**
     * The PHP class of typeof(T) / x.GetType() for a class or enum, or null.
     *
     * @internal used by the runtime library (Enum.GetNames(typeof(Color)))
     */
    public function phpClass(): ?string
    {
        return $this->class;
    }

    /**
     * type.GetCustomAttributes(inherit), type.GetCustomAttributes(attributeType, inherit): its attributes.
     *
     * @return Array_<Attribute>
     * @sharp-return Attribute[]
     */
    public function getCustomAttributes(self|bool $attributeType = true, bool $inherit = true): Array_
    {
        return Attribute::getCustomAttributes($this, $attributeType instanceof self ? $attributeType : null);
    }

    /**
     * type.GetCustomAttribute<MyAttribute>(): the attribute of that type, or null.
     *
     * @sharp-template T
     * @sharp-reified T $attributeClass
     * @sharp-return T
     */
    public function getCustomAttribute(self|string|null $attributeType = null, ?string $attributeClass = null): ?Attribute
    {
        $type = $attributeType instanceof self ? $attributeType : self::ofClass((string) ($attributeType ?? $attributeClass));

        return Attribute::getCustomAttribute($this, $type);
    }

    /** Whether the type has the attribute. */
    public function isDefined(self $attributeType, bool $inherit = true): bool
    {
        return Attribute::isDefined($this, $attributeType);
    }

    /**
     * The name PHP code knows the type by: its PHP class (App\\Models\\Comment), else the .NET name.
     *
     * @internal the compiler passes it where PHP code takes a class name (Laravel's hasMany(...))
     */
    public function phpName(): string
    {
        return $this->class ?? $this->FullName;
    }

    /**
     * typeof(long), typeof(int[]): a type without a PHP class, by its .NET name ("System.Int64").
     *
     * @internal
     */
    public static function named(string $fullName): self
    {
        return self::$types[$fullName] ??= new self($fullName);
    }

    /**
     * value.GetType()
     *
     * @internal
     */
    /**
     * typeof(T) of a type parameter, by what it stands for.
     *
     * @internal
     */
    public static function ofArgument(?string $type): self
    {
        if ($type !== null && (class_exists($type) || interface_exists($type))) {
            return self::ofClass($type);
        }

        return self::named(TypeName::ofSpec($type ?? 'mixed'));
    }

    public static function fromValue(mixed $value): self
    {
        if ($value === null) {
            throw new NullReferenceException();
        }

        return is_object($value) && !$value instanceof \Closure && !$value instanceof Array_ && !$value instanceof ValueTuple ? self::ofClass($value::class) : self::named(TypeName::of($value));
    }

    /** type.Equals(other): true for the same type; there is one Type per name, so this compares identity. */
    public function equals(mixed $other): bool
    {
        return $other === $this;
    }

    /** From the full name, as Equals: the same type always has the same hash code. */
    public function getHashCode(): int
    {
        return crc32($this->FullName);
    }

    /** type.ToString(): its FullName ("System.Int32", "App.Models.Person"). */
    public function toString(): string
    {
        return $this->FullName;
    }

    /** The FullName, when PHP code uses a Type as a string (echo, "$type"). */
    public function __toString(): string
    {
        return $this->FullName;
    }
}
