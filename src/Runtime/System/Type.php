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
        get => substr((string) strrchr('+' . substr((string) strrchr('.' . self::withoutArguments($this->FullName), '.'), 1), '+'), 1);
    }

    /** The name without the type arguments of a generic type (List`1 of List`1[System.Int32]); an array's brackets stay. */
    private static function withoutArguments(string $name): string
    {
        $open = strpos($name, '[');
        while ($open !== false) {
            // Type arguments name types (letters); an array's brackets hold commas at most.
            if (preg_match('/^\[[A-Za-z]/', substr($name, $open)) === 1) {
                return substr($name, 0, $open);
            }
            $open = strpos($name, '[', $open + 1);
        }

        return $name;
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
                $declaring = $method->getDeclaringClass()->getName();
                /** @var array<string, array{0: string, 1: string, 2: list<array{0: string, 1: string, 2: string}>}> $signatures */
                $signatures = defined($declaring . '::SHARP_METHODS') ? constant($declaring . '::SHARP_METHODS') : [];
                $signature = $signatures[$method->getName()] ?? null;
                $methods[] = new Reflection\MethodInfo($signature[0] ?? ucfirst($method->getName()), self::ofClass($declaring), $method->getName(), $method->isStatic(), $signature);
            }
        }
        // The accessors of the properties: get_Name, set_Name, as .NET lists them.
        foreach ($this->getProperties()->items as $property) {
            foreach ([$property->GetMethod, $property->SetMethod] as $accessor) {
                if ($accessor !== null) {
                    $methods[] = $accessor;
                }
            }
        }

        return new Array_($methods, Reflection\MethodInfo::class);
    }

    /**
     * The public constructors.
     *
     * @return Array_<Reflection\ConstructorInfo>
     * @sharp-return Reflection.ConstructorInfo[]
     */
    public function getConstructors(mixed $bindingAttr = null): Array_
    {
        $instantiable = $this->class !== null && class_exists($this->class) && !(new \ReflectionClass($this->class))->isAbstract()
            && (new \ReflectionClass($this->class))->getConstructor()?->isPublic() !== false;

        return new Array_($instantiable ? [new Reflection\ConstructorInfo($this)] : [], Reflection\ConstructorInfo::class);
    }

    /**
     * The public constructor that takes arguments of these types, or null.
     *
     * @param Array_<Type>|mixed $types
     * @sharp-overload fn(Type[] $types)
     */
    public function getConstructor(mixed $types = null, mixed ...$more): ?Reflection\ConstructorInfo
    {
        $wanted = $types instanceof Array_ ? $types->items : (($more[0] ?? null) instanceof Array_ ? $more[0]->items : []);
        foreach ($this->getConstructors()->items as $constructor) {
            $parameters = $constructor->getParameters()->items;
            $required = count(array_filter($parameters, static fn (Reflection\ParameterInfo $p): bool => !$p->IsOptional));
            if (count($wanted) >= $required && count($wanted) <= count($parameters)) {
                return $constructor;
            }
        }

        return null;
    }

    /**
     * Its public members: properties, fields, methods and constructors.
     *
     * @return Array_<Reflection\MemberInfo>
     * @sharp-return Reflection.MemberInfo[]
     */
    public function getMembers(mixed $bindingAttr = null): Array_
    {
        return new Array_([...$this->getMethods()->items, ...$this->getConstructors()->items, ...array_values($this->members())], Reflection\MemberInfo::class);
    }

    /**
     * The public members of that name.
     *
     * @return Array_<Reflection\MemberInfo>
     * @sharp-return Reflection.MemberInfo[]
     */
    public function getMember(string $name, mixed $typeOrBinding = null, mixed $bindingAttr = null): Array_
    {
        return new Array_(array_values(array_filter($this->getMembers()->items, static fn (Reflection\MemberInfo $m): bool => $m->Name === $name)), Reflection\MemberInfo::class);
    }

    /** The interface of that name (its short or full name) it implements, or null. */
    public function getInterface(string $name, bool $ignoreCase = false): ?self
    {
        foreach ($this->getInterfaces()->items as $interface) {
            if (strcmp($interface->Name, $name) === 0 || strcmp($interface->FullName, $name) === 0
                || ($ignoreCase && (strcasecmp($interface->Name, $name) === 0 || strcasecmp($interface->FullName, $name) === 0))) {
                return $interface;
            }
        }

        return null;
    }

    /**
     * An enum type's names, in the order of their values.
     *
     * @return Array_<string>
     * @sharp-return string[]
     */
    public function getEnumNames(): Array_
    {
        return new Array_(Enum_::getNames($this->enumOnly()), 'string');
    }

    /**
     * An enum type's values.
     *
     * @return Array_<mixed>
     * @sharp-return Array_
     */
    public function getEnumValues(): Array_
    {
        /** @var Array_<mixed> $values */
        $values = new Array_(Enum_::getValues($this->enumOnly()), $this->phpClass());

        return $values;
    }

    /** The name of an enum type's member of that value, or null. */
    public function getEnumName(mixed $value): ?string
    {
        return Enum_::getName($this->enumOnly(), $value);
    }

    /** An enum's underlying type: System.Int32. */
    public function getEnumUnderlyingType(): self
    {
        $this->enumOnly();

        return self::named('System.Int32');
    }

    /** Whether an enum type has a member of that value (or name). */
    public function isEnumDefined(mixed $value): bool
    {
        return Enum_::isDefined($this->enumOnly(), $value);
    }

    /**
     * The type arguments of a generic type: Int32 of List<int>.
     *
     * @return Array_<Type>
     * @sharp-return Type[]
     */
    public function getGenericArguments(): Array_
    {
        if (preg_match('/`\d+\[(.*)\]$/', $this->FullName, $m) !== 1) {
            return new Array_([], self::class);
        }
        $arguments = [];
        $depth = 0;
        $current = '';
        foreach (str_split($m[1]) as $char) {
            if ($char === '[') {
                $depth++;
            } elseif ($char === ']') {
                $depth--;
            }
            if ($char === ',' && $depth === 0) {
                $arguments[] = $current;
                $current = '';
                continue;
            }
            $current .= $char;
        }
        $arguments[] = $current;

        return new Array_(array_map(static fn (string $a): self => self::named(trim($a, '[] ')), $arguments), self::class);
    }

    /**
     * Its type arguments as a property.
     *
     * @return Array_<Type>
     * @sharp-return Type[]
     */
    public function getGenericTypeArguments(): Array_
    {
        return $this->getGenericArguments();
    }

    /** The generic type it is made of: List`1 of List<int>. */
    public function getGenericTypeDefinition(): self
    {
        if (!$this->IsGenericType) {
            throw new InvalidOperationException('This operation is only valid on generic types.');
        }
        $definition = (string) preg_replace('/(`\d+)\[.*\]$/', '$1', $this->FullName);
        $type = self::named($definition);
        $type->class ??= $this->class;

        return $type;
    }

    /** The generic type made of this definition and these type arguments: typeof(List<>).MakeGenericType(typeof(int)). */
    public function makeGenericType(Type ...$typeArguments): self
    {
        $definition = $this->IsGenericType ? $this->getGenericTypeDefinition()->FullName : $this->FullName;
        $type = self::named($definition . '[' . implode(',', array_map(static fn (self $t): string => $t->FullName, $typeArguments)) . ']');
        $type->class ??= $this->class;

        return $type;
    }

    /** Whether it is a generic type without type arguments (typeof(List<>)). */
    public bool $IsGenericTypeDefinition {
        get => $this->IsGenericType && !str_contains($this->FullName, '[');
    }

    public bool $IsConstructedGenericType {
        get => $this->IsGenericType && str_contains($this->FullName, '[');
    }

    public bool $ContainsGenericParameters {
        get => $this->IsGenericTypeDefinition;
    }

    /** "System.Int32, System.Private.CoreLib"-like: here its full name. */
    public ?string $AssemblyQualifiedName {
        get => $this->FullName;
    }

    /**
     * An empty array of types.
     *
     * @sharp-property
     * @return Array_<Type>
     * @sharp-return Type[]
     */
    public static function getEmptyTypes(): Array_
    {
        return new Array_([], self::class);
    }

    /**
     * Type.GetType("System.Int32"), Type.GetType("App.Person"): the type of that full name, or null.
     *
     * @sharp-overload fn(string $typeName)
     * @sharp-overload fn(string $typeName, bool $throwOnError)
     */
    public static function getType(string $typeName, bool $throwOnError = false): ?self
    {
        $php = str_replace('.', '\\', $typeName);
        foreach ([$php, 'SharpPhp\\Runtime\\' . $php, 'SharpPhp\\Runtime\\' . $php . '_'] as $class) {
            if (class_exists($class) || interface_exists($class) || enum_exists($class)) {
                return self::ofClass($class);
            }
        }
        $primitive = ['System.Int32', 'System.Int64', 'System.Int16', 'System.Byte', 'System.SByte', 'System.UInt16', 'System.UInt32', 'System.UInt64', 'System.Double', 'System.Single', 'System.Boolean', 'System.Char', 'System.String', 'System.Object', 'System.Void'];
        if (in_array($typeName, $primitive, true)) {
            return self::named($typeName);
        }
        if ($throwOnError) {
            throw new TypeLoadException("Could not load type '$typeName'.");
        }

        return null;
    }

    /**
     * The type of a C# type spec the compiler records ("int", "long", "string?", a PHP class name, "byte[]").
     *
     * @internal
     */
    public static function fromSpec(string $spec): self
    {
        $nullable = str_ends_with($spec, '?');
        $base = $nullable ? substr($spec, 0, -1) : $spec;
        $type = match (true) {
            $base === 'float' => self::named('System.Single'),
            $base === 'void' => self::named('System.Void'),
            class_exists($base) || interface_exists($base) || enum_exists($base) => self::ofClass($base),
            default => self::named(str_contains($base, '<') || str_contains($base, '(') ? $base : TypeName::ofSpec($base)),
        };
        $valueType = in_array($base, ['int', 'long', 'short', 'byte', 'sbyte', 'uint', 'ulong', 'ushort', 'double', 'float', 'decimal', 'bool', 'char'], true)
            || (class_exists($base) && (is_subclass_of($base, \SharpPhp\Runtime\ValueType::class) || enum_exists($base)));

        return $nullable && $valueType ? self::named('System.Nullable`1[' . $type->FullName . ']') : $type;
    }

    /**
     * The type of a PHP declared type, for members without the compiler's record.
     *
     * @internal
     */
    public static function fromPhpType(?\ReflectionType $type): self
    {
        if (!$type instanceof \ReflectionNamedType) {
            return self::named('System.Object');
        }

        return match ($type->getName()) {
            'void', 'never' => self::named('System.Void'),
            'int' => self::named('System.Int32'),
            'float' => self::named('System.Double'),
            'bool' => self::named('System.Boolean'),
            'string' => self::named('System.String'),
            'mixed', 'object' => self::named('System.Object'),
            'array', 'iterable' => self::named('System.Object[]'),
            default => class_exists($type->getName()) || interface_exists($type->getName()) || enum_exists($type->getName()) ? self::ofClass($type->getName()) : self::named('System.Object'),
        };
    }

    /** InvalidOperationException-free check that it is an enum type: ArgumentException otherwise, as .NET. */
    private function enumOnly(): self
    {
        if (!$this->IsEnum) {
            throw new ArgumentException('Type provided must be an Enum.', 'enumType');
        }

        return $this;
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
