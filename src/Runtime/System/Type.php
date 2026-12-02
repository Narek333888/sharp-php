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
        get => substr((string) strrchr('+' . substr((string) strrchr('.' . preg_replace('/(`\d+)\[.*$/', '$1', $this->FullName), '.'), 1), '+'), 1);
    }

    /** "App.Models", or null for the global namespace */
    public ?string $Namespace {
        get => str_contains($this->FullName, '.') ? substr($this->FullName, 0, (int) strrpos($this->FullName, '.')) : null;
    }

    /**
     * The PHP class, when the type came from one (typeof(Color)).
     *
     * @var class-string|null
     */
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
        $name = ltrim($class, '\\');
        if (class_exists($name) || interface_exists($name)) {
            $type->class ??= $name;
        }

        return $type;
    }

    /**
     * The PHP class of typeof(T) / x.GetType() for a class or enum, or null.
     *
     * @internal used by the runtime library (Enum.GetNames(typeof(Color)))
     * @return class-string|null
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

    /**
     * value.GetType()
     *
     * @internal
     */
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

    public bool $IsClass {
        get => $this->class !== null && class_exists($this->class) && !enum_exists($this->class) && !is_subclass_of($this->class, \SharpPhp\Runtime\ValueType::class) && !$this->isFlags();
    }

    public bool $IsInterface {
        get => $this->class !== null && interface_exists($this->class);
    }

    public bool $IsEnum {
        get => $this->class !== null && (enum_exists($this->class) || $this->isFlags());
    }

    public bool $IsValueType {
        get => in_array($this->FullName, ['System.Int32', 'System.Int64', 'System.Int16', 'System.Byte', 'System.SByte', 'System.UInt16', 'System.UInt32', 'System.UInt64', 'System.Double', 'System.Single', 'System.Decimal', 'System.Boolean', 'System.Char'], true)
            || $this->IsEnum || ($this->class !== null && (is_subclass_of($this->class, \SharpPhp\Runtime\ValueType::class) || str_contains((string) (new \ReflectionClass($this->class))->getDocComment(), '@sharp-struct')));
    }

    public bool $IsPrimitive {
        get => in_array($this->FullName, ['System.Int32', 'System.Int64', 'System.Int16', 'System.Byte', 'System.SByte', 'System.UInt16', 'System.UInt32', 'System.UInt64', 'System.Double', 'System.Single', 'System.Boolean', 'System.Char'], true);
    }

    public bool $IsAbstract {
        get => $this->class !== null && (new \ReflectionClass($this->class))->isAbstract();
    }

    public bool $IsSealed {
        get => $this->class !== null && (new \ReflectionClass($this->class))->isFinal();
    }

    public bool $IsArray {
        get => str_ends_with($this->FullName, ']');
    }

    /** Whether it is an array of one dimension indexed from 0 (int[], not int[,]). */
    public bool $IsSZArray {
        get => str_ends_with($this->FullName, '[]');
    }

    /** Whether it is an array of several dimensions (int[,]). */
    public bool $IsVariableBoundArray {
        get => $this->IsArray && !$this->IsSZArray;
    }

    /** Whether it has an element type: an array's. */
    public bool $HasElementType {
        get => $this->IsArray;
    }

    /** The number of dimensions of an array type: 2 of int[,]; ArgumentException for another type. */
    public function getArrayRank(): int
    {
        if (!$this->IsArray) {
            throw new ArgumentException('Must be an array type.');
        }

        return substr_count((string) strrchr($this->FullName, '['), ',') + 1;
    }

    /** The type of an array's elements (int of int[], int[] of int[][]); null for another type. */
    public function getElementType(): ?self
    {
        if (!$this->IsArray) {
            return null;
        }
        $element = substr($this->FullName, 0, (int) strrpos($this->FullName, '['));
        if (in_array(strtolower($element), ['int32', 'system.int32'], true)) {
            return self::named('System.Int32');
        }

        return self::named($element);
    }

    /** The type of arrays of this type: int[] of int, int[,] for MakeArrayType(2). */
    public function makeArrayType(?int $rank = null): self
    {
        if ($rank !== null && $rank < 1) {
            throw new IndexOutOfRangeException();
        }

        return self::named($this->FullName . ($rank === null ? '[]' : '[' . str_repeat(',', $rank - 1) . ']'));
    }

    public bool $IsGenericType {
        get => str_contains($this->FullName, '`');
    }

    public bool $IsPublic {
        get => true;
    }

    public ?Type $BaseType {
        get {
            if ($this->class === null || $this->IsInterface) {
                return $this->IsInterface ? null : ($this->FullName === 'System.Object' ? null : ($this->IsValueType ? self::named('System.ValueType') : self::named('System.Object')));
            }
            if ($this->IsEnum) {
                return self::named('System.Enum');
            }
            $parent = get_parent_class($this->class);

            return $parent !== false ? self::ofClass($parent) : ($this->IsValueType ? self::named('System.ValueType') : self::named('System.Object'));
        }
    }

    /** Whether a value of the other type can be stored in a variable of this one. */
    public function isAssignableFrom(?Type $c): bool
    {
        return $c !== null && ($c === $this || $this->FullName === 'System.Object' || ($this->class !== null && $c->class !== null && is_a($c->class, $this->class, true)));
    }

    /** Whether this type derives from (or implements) the other. */
    public function isAssignableTo(?Type $targetType): bool
    {
        return $targetType !== null && $targetType->isAssignableFrom($this);
    }

    /** Whether this type derives from the other class. */
    public function isSubclassOf(Type $c): bool
    {
        return $this->class !== null && $c->class !== null && $this->class !== $c->class && is_subclass_of($this->class, $c->class);
    }

    /** Whether the value is of this type. */
    public function isInstanceOfType(mixed $o): bool
    {
        return $o !== null && $this->isAssignableFrom(self::fromValue($o));
    }

    /**
     * The interfaces it implements.
     *
     * @return Array_<Type>
     * @sharp-return Type[]
     */
    public function getInterfaces(): Array_
    {
        $interfaces = $this->class !== null ? array_values(array_filter(class_implements($this->class) ?: [], static fn (string $i): bool => !str_starts_with($i, 'Stringable') && !in_array($i, ['JsonSerializable', 'ArrayAccess', 'IteratorAggregate', 'Traversable', 'Countable', \SharpPhp\Runtime\ValueType::class, \SharpPhp\Runtime\FlagsEnum::class, 'UnitEnum', 'BackedEnum'], true))) : [];

        return new Array_(array_map(self::ofClass(...), $interfaces), self::class);
    }

    /**
     * The public properties.
     *
     * @return Array_<Reflection\PropertyInfo>
     * @sharp-return Reflection.PropertyInfo[]
     */
    public function getProperties(mixed $bindingAttr = null): Array_
    {
        return new Array_(array_values(array_filter($this->members(), static fn (Reflection\MemberInfo $m): bool => $m instanceof Reflection\PropertyInfo)), Reflection\PropertyInfo::class);
    }

    /** The public property of that name, or null. */
    public function getProperty(string $name, mixed $bindingAttr = null): ?Reflection\PropertyInfo
    {
        $member = $this->members()[$name] ?? null;

        return $member instanceof Reflection\PropertyInfo ? $member : null;
    }

    /**
     * The public fields.
     *
     * @return Array_<Reflection\FieldInfo>
     * @sharp-return Reflection.FieldInfo[]
     */
    public function getFields(mixed $bindingAttr = null): Array_
    {
        return new Array_(array_values(array_filter($this->members(), static fn (Reflection\MemberInfo $m): bool => $m instanceof Reflection\FieldInfo)), Reflection\FieldInfo::class);
    }

    /** The public field of that name, or null. */
    public function getField(string $name, mixed $bindingAttr = null): ?Reflection\FieldInfo
    {
        $member = $this->members()[$name] ?? null;

        return $member instanceof Reflection\FieldInfo ? $member : null;
    }

    /**
     * The public methods.
     *
     * @return Array_<Reflection\MethodInfo>
     * @sharp-return Reflection.MethodInfo[]
     */
    public function getMethods(mixed $bindingAttr = null): Array_
    {
        $methods = [];
        foreach ($this->class !== null ? (new \ReflectionClass($this->class))->getMethods(\ReflectionMethod::IS_PUBLIC) : [] as $method) {
            if (!$method->isConstructor() && !str_starts_with($method->getName(), '__') && !str_contains((string) $method->getDocComment(), '@internal')) {
                $methods[] = new Reflection\MethodInfo(ucfirst($method->getName()), self::ofClass($method->getDeclaringClass()->getName()), $method->getName(), $method->isStatic());
            }
        }

        return new Array_($methods, Reflection\MethodInfo::class);
    }

    /** The public method of that name, or null. */
    public function getMethod(string $name, mixed $bindingAttrOrTypes = null): ?Reflection\MethodInfo
    {
        foreach ($this->getMethods()->items as $method) {
            if ($method->Name === $name) {
                return $method;
            }
        }

        return null;
    }

    /**
     * The members, by name.
     *
     * @return array<string, Reflection\MemberInfo>
     */
    private function members(): array
    {
        if ($this->class === null || !class_exists($this->class)) {
            return [];
        }
        /** @var array<string, array{0: string, 1: string}> $declared */
        $declared = defined($this->class . '::SHARP_MEMBERS') ? constant($this->class . '::SHARP_MEMBERS') : [];
        $members = [];
        foreach ((new \ReflectionClass($this->class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();
            if (str_contains((string) $property->getDocComment(), '@internal')) {
                continue;
            }
            [$kind, $spec] = $declared[$name] ?? ['property', TypeName::ofSpec(self::specOf($property->getType()))];
            $type = class_exists($spec) || interface_exists($spec) || enum_exists($spec) ? self::ofClass($spec) : self::named(TypeName::ofSpec($spec));
            $owner = self::ofClass($property->getDeclaringClass()->getName());
            $members[$name] = $kind === 'field'
                ? new Reflection\FieldInfo($name, $owner, $type, $property->isStatic(), $property->isReadOnly())
                : new Reflection\PropertyInfo($name, $owner, $type, !$property->isVirtual() || $property->hasHook(\PropertyHookType::Get), !$property->isReadOnly() && (!$property->isVirtual() || $property->hasHook(\PropertyHookType::Set)) && !$property->isPrivateSet(), $property->isStatic());
        }

        return $members;
    }

    private static function specOf(?\ReflectionType $type): string
    {
        return match (true) {
            $type instanceof \ReflectionNamedType => match ($type->getName()) {
                'int' => 'int',
                'float' => 'double',
                'bool' => 'bool',
                'string' => 'string',
                default => $type->getName(),
            },
            default => 'mixed',
        };
    }

    private function isFlags(): bool
    {
        return $this->class !== null && is_subclass_of($this->class, \SharpPhp\Runtime\FlagsValue::class);
    }
}
