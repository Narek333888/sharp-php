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

    private function __construct(public readonly string $FullName) {}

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

        if (!is_object($value) || $value instanceof \Closure || $value instanceof Array_ || $value instanceof ValueTuple) {
            return self::named(TypeName::of($value));
        }
        $type = self::ofClass($value instanceof \SharpPhp\Runtime\EnumNumber ? $value->enum : $value::class);
        if (!$type->IsGenericType) {
            return $type;
        }
        // An object of a generic class does not keep its type arguments (they are erased in PHP): its type is List`1 of
        // some arguments, equal to typeof(List<int>) and typeof(List<string>), not to typeof(List<>).
        $erased = self::$erasedTypes[$type->FullName] ??= new self($type->FullName);
        $erased->class = $type->class;
        $erased->erased = true;

        return $erased;
    }

    /** @var array<string, self> */
    private static array $erasedTypes = [];

    /** Whether it is the type of an object whose type arguments are not known (x.GetType() of a List<int>). */
    private bool $erased = false;

    /** type.Equals(other): true for the same type (see same()). */
    public function equals(mixed $other): bool
    {
        return $other instanceof self && self::same($this, $other);
    }

    /**
     * a == b of two types: the same type. A generic object's type, whose arguments are erased, equals the type of each
     * instantiation of its class: list.GetType() == typeof(List<int>).
     *
     * @internal the compiler emits it for ==
     */
    public static function same(?self $a, ?self $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if ($a === null || $b === null) {
            return false;
        }
        if (!$a->erased && !$b->erased) {
            return $a->FullName === $b->FullName;
        }
        $other = $a->erased ? $b : $a;

        return self::withoutArguments($other->FullName) === $a->FullName && ($other->erased || $other->IsConstructedGenericType)
            || self::withoutArguments($other->FullName) === $b->FullName && ($other->erased || $other->IsConstructedGenericType);
    }

    /** From the name without type arguments, as Equals: equal types always have the same hash code. */
    public function getHashCode(): int
    {
        return crc32(self::withoutArguments($this->FullName));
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
        get => $this->class !== null && class_exists($this->class) && !enum_exists($this->class) && !is_subclass_of($this->class, \SharpPhp\Runtime\ValueType::class) && !$this->isEnumValue();
    }

    public bool $IsInterface {
        get => $this->class !== null && interface_exists($this->class);
    }

    public bool $IsEnum {
        get => $this->class !== null && (enum_exists($this->class) || $this->isEnumValue());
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
        get => preg_match('/\[,*\]$/', $this->FullName) === 1;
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
        $interfaces = $this->class !== null ? array_values(array_filter(class_implements($this->class) ?: [], static fn(string $i): bool => !str_starts_with($i, 'Stringable') && !in_array($i, ['JsonSerializable', 'ArrayAccess', 'IteratorAggregate', 'Traversable', 'Countable', \SharpPhp\Runtime\ValueType::class, \SharpPhp\Runtime\FlagsEnum::class, \SharpPhp\Runtime\NonGenericCollection::class, \SharpPhp\Runtime\NonGenericList::class, 'UnitEnum', 'BackedEnum'], true))) : [];
        $types = array_map(self::ofClass(...), $interfaces);
        // The collections of the runtime library name their .NET interfaces in a docblock (@sharp-collection IList, ...):
        // IList<T>, ICollection<T>, IEnumerable<T> and the non-generic IList, ICollection, IEnumerable.
        // (and @sharp-nongeneric ICollection, IList: System.Collections' ones; an ArrayList has only those), the class's,
        // its base classes' and its interfaces' (a HashSet<T> is an ISet<T>, which is an ICollection<T>).
        $runtime = $this->class !== null && class_exists($this->class);
        $generic = $runtime ? \SharpPhp\Runtime\CollectionTypes::ofClass($this->class) : [];
        $nonGeneric = $runtime ? \SharpPhp\Runtime\CollectionTypes::nonGenericOfClass($this->class) : [];
        foreach ($generic !== [] ? [...$generic, 'IEnumerable'] : [] as $name) {
            $types[] = self::named('System.Collections.Generic.' . $name . (in_array($name, ['IDictionary', 'IReadOnlyDictionary'], true) ? '`2' : '`1'));
        }
        foreach ($generic !== [] || $nonGeneric !== [] ? [...$nonGeneric, 'IEnumerable'] : [] as $name) {
            $types[] = self::named('System.Collections.' . $name);
        }
        // A class of the program: the collection interfaces that the compiler wrote ("@sharp-interfaces"), its own and
        // its base classes'.
        foreach ($this->class !== null && class_exists($this->class) ? [$this->class, ...array_values(class_parents($this->class) ?: [])] : [] as $class) {
            $doc = (string) (new \ReflectionClass($class))->getDocComment();
            if (!str_starts_with($class, 'SharpPhp\\Runtime\\') && preg_match('/@sharp-interfaces\s+([\w.`, ]+)/', $doc, $m) === 1) {
                foreach (array_map('trim', explode(',', $m[1])) as $name) {
                    $types[] = self::named($name);
                }
            }
        }
        $unique = [];
        foreach ($types as $type) {
            $unique[$type->FullName] ??= $type;
        }

        return new Array_(array_values($unique), self::class);
    }

    /**
     * The public properties.
     *
     * @return Array_<Reflection\PropertyInfo>
     * @sharp-return Reflection.PropertyInfo[]
     */
    public function getProperties(mixed $bindingAttr = null): Array_
    {
        return new Array_(array_values(array_filter($this->members(), static fn(Reflection\MemberInfo $m): bool => $m instanceof Reflection\PropertyInfo)), Reflection\PropertyInfo::class);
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
        return new Array_(array_values(array_filter($this->members(), static fn(Reflection\MemberInfo $m): bool => $m instanceof Reflection\FieldInfo)), Reflection\FieldInfo::class);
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
                /** @var array<string, array{0: string, 1: string, 2: list<array{0: string, 1: string, 2: string}>}>|null $signatures */
                $signatures = self::ownConstant($declaring, 'SHARP_METHODS');
                // The compiler's list of the public methods: internal ones are public in PHP, not in C#.
                if ($signatures !== null && !isset($signatures[$method->getName()]) && !str_starts_with($method->getName(), 'get') && !str_starts_with($method->getName(), 'set')) {
                    continue;
                }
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
            $required = count(array_filter($parameters, static fn(Reflection\ParameterInfo $p): bool => !$p->IsOptional));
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
        return new Array_(array_values(array_filter($this->getMembers()->items, static fn(Reflection\MemberInfo $m): bool => $m->Name === $name)), Reflection\MemberInfo::class);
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

        return new Array_(array_map(static fn(string $a): self => self::named(trim($a, '[] ')), $arguments), self::class);
    }

    /**
     * Its type arguments as a property.
     *
     * @return Array_<Type>
     * @sharp-return Type[]
     * GenericTypeArguments is the property.
     *
     * @sharp-hidden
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

    /**
     * The generic type made of this definition and these type arguments: typeof(List<>).MakeGenericType(typeof(int)).
     *
     * @sharp-null-params typeArguments
     */
    public function makeGenericType(Type ...$typeArguments): self
    {
        $definition = $this->IsGenericType ? $this->getGenericTypeDefinition()->FullName : $this->FullName;
        $type = self::named($definition . '[' . implode(',', array_map(static fn(self $t): string => $t->FullName, $typeArguments)) . ']');
        $type->class ??= $this->class;

        return $type;
    }

    /** Whether it is a generic type without type arguments (typeof(List<>)). */
    public bool $IsGenericTypeDefinition {
        get => $this->IsGenericType && !$this->erased && !str_contains($this->FullName, '[');
    }

    public bool $IsConstructedGenericType {
        get => $this->IsGenericType && ($this->erased || str_contains($this->FullName, '['));
    }

    public bool $ContainsGenericParameters {
        get => $this->IsGenericTypeDefinition;
    }

    /** The separator of namespaces in a type's name. */
    public const string Delimiter = '.';

    /** Whether it is declared inside another type: Outer+Inner. */
    public bool $IsNested {
        get => str_contains(self::withoutArguments($this->FullName), '+');
    }

    /** The type it is declared in, for a nested type; else null. */
    public ?self $DeclaringType {
        get => $this->IsNested ? self::named(substr(self::withoutArguments($this->FullName), 0, (int) strrpos(self::withoutArguments($this->FullName), '+'))) : null;
    }

    /** The type it was reached through: its DeclaringType for a nested type. */
    public ?self $ReflectedType {
        get => $this->DeclaringType;
    }

    public bool $IsNestedPublic {
        get => $this->IsNested;
    }

    public bool $IsNestedPrivate {
        get => false;
    }

    public bool $IsNestedFamily {
        get => false;
    }

    public bool $IsNestedAssembly {
        get => false;
    }

    public bool $IsNestedFamANDAssem {
        get => false;
    }

    public bool $IsNestedFamORAssem {
        get => false;
    }

    /** Whether code outside the assembly can see it: the public types (all of them here). */
    public bool $IsVisible {
        get => true;
    }

    /** Whether it is a top-level type that is not public (none here: the access is not kept at run time). */
    public bool $IsNotPublic {
        get => false;
    }

    /** Whether it stands for a type parameter (T of List<T>); never, as typeof(T) gives what T stands for. */
    public bool $IsGenericParameter {
        get => false;
    }

    public bool $IsGenericTypeParameter {
        get => false;
    }

    public bool $IsGenericMethodParameter {
        get => false;
    }

    /** Whether it is a by-reference type (Int32&, of a ref or out parameter). */
    public bool $IsByRef {
        get => str_ends_with($this->FullName, '&');
    }

    /** Whether it is a pointer type (Int32*). */
    public bool $IsPointer {
        get => str_ends_with($this->FullName, '*');
    }

    /** Whether it is a ref struct: Span<T>, ReadOnlySpan<T>. */
    public bool $IsByRefLike {
        get => in_array(self::withoutArguments($this->FullName), ['System.Span`1', 'System.ReadOnlySpan`1'], true);
    }

    /** Whether it is a type as declared (not an array, a by-reference type, a pointer or a generic instantiation). */
    public bool $IsTypeDefinition {
        get => !$this->IsArray && !$this->IsByRef && !$this->IsPointer && !$this->IsConstructedGenericType;
    }

    /** A class's fields laid out by the runtime, a struct's in order: as C# declares them by default. */
    public bool $IsAutoLayout {
        get => !$this->IsLayoutSequential;
    }

    public bool $IsLayoutSequential {
        get => $this->IsValueType && !$this->IsEnum;
    }

    public bool $IsExplicitLayout {
        get => false;
    }

    public bool $IsAnsiClass {
        get => true;
    }

    public bool $IsUnicodeClass {
        get => false;
    }

    public bool $IsAutoClass {
        get => false;
    }

    public bool $IsCOMObject {
        get => false;
    }

    public bool $IsContextful {
        get => false;
    }

    public bool $IsMarshalByRef {
        get => false;
    }

    public bool $IsImport {
        get => false;
    }

    public bool $IsSpecialName {
        get => false;
    }

    public bool $IsFunctionPointer {
        get => false;
    }

    public bool $IsUnmanagedFunctionPointer {
        get => false;
    }

    public bool $IsSignatureType {
        get => false;
    }

    /** Whether it is marked [Serializable]: the primitive types, string and arrays, as in .NET. */
    public bool $IsSerializable {
        get => $this->IsPrimitive || $this->IsArray || $this->IsEnum || in_array($this->FullName, ['System.String', 'System.Decimal', 'System.Object'], true);
    }

    /** Every type is "security critical" in .NET Core (the transparency model is gone). */
    public bool $IsSecurityCritical {
        get => true;
    }

    public bool $IsSecuritySafeCritical {
        get => false;
    }

    public bool $IsSecurityTransparent {
        get => false;
    }

    /** The type itself. */
    public self $UnderlyingSystemType {
        get => $this;
    }

    /**
     * The type arguments of a generic instantiation; empty for another type.
     *
     * @var Array_<Type>
     */
    public Array_ $GenericTypeArguments {
        get => $this->IsConstructedGenericType ? $this->getGenericArguments() : new Array_([], self::class);
    }

    /** What member a Type is: TypeInfo, or NestedType for a nested one. */
    public Reflection\MemberTypes $MemberType {
        get => Reflection\MemberTypes::from($this->IsNested ? 128 : 32);
    }

    /** The generic method a type parameter belongs to; null (no type stands for a type parameter here). */
    public ?Reflection\MethodInfo $DeclaringMethod {
        get => null;
    }

    /** The by-reference type of it: Int32& of int. */
    public function makeByRefType(): self
    {
        return self::named($this->FullName . '&');
    }

    /** The pointer type of it: Int32* of int. */
    public function makePointerType(): self
    {
        return self::named($this->FullName . '*');
    }

    /** Whether both are the same type. */
    public function isEquivalentTo(?self $other): bool
    {
        return self::same($this, $other);
    }

    /**
     * An enum type's values as numbers.
     *
     * @return Array_<int>
     * @sharp-return Array_
     */
    public function getEnumValuesAsUnderlyingType(): Array_
    {
        return Enum_::getValuesAsUnderlyingType($this->enumOnly());
    }

    /**
     * The interfaces it implements that $filter accepts (with $filterCriteria).
     *
     * @param \Closure(Type, mixed): bool $filter
     * @return Array_<Type>
     * @sharp-return Type[]
     */
    public function findInterfaces(\Closure $filter, mixed $filterCriteria): Array_
    {
        return new Array_(array_values(array_filter($this->getInterfaces()->items, static fn(self $t): bool => (bool) $filter($t, $filterCriteria))), self::class);
    }

    /**
     * The members marked [DefaultMember]: the indexer (Item) of a type that has one.
     *
     * @return Array_<Reflection\MemberInfo>
     * @sharp-return Reflection.MemberInfo[]
     */
    public function getDefaultMembers(): Array_
    {
        return $this->getMember('Item');
    }

    /**
     * The types nested in it.
     *
     * @return Array_<Type>
     * @sharp-return Type[]
     */
    public function getNestedTypes(mixed $bindingAttr = null): Array_
    {
        $nested = [];
        $prefix = self::withoutArguments($this->FullName) . '+';
        foreach (get_declared_classes() as $class) {
            $name = TypeName::ofClass($class);
            if (str_starts_with($name, $prefix) && !str_contains(substr($name, strlen($prefix)), '+')) {
                $nested[] = self::ofClass($class);
            }
        }

        return new Array_($nested, self::class);
    }

    /** The type nested in it of that name, or null. */
    public function getNestedType(string $name, mixed $bindingAttr = null): ?self
    {
        foreach ($this->getNestedTypes()->items as $type) {
            if ($type->Name === $name) {
                return $type;
            }
        }

        return null;
    }

    /**
     * The types of the values: Type.GetTypeArray(new object[] { 1, "a" }) is Int32, String.
     *
     * @param Array_<mixed>|null $args
     * @return Array_<Type>
     * @sharp-param object[] $args
     * @sharp-return Type[]
     */
    public static function getTypeArray(?Array_ $args): Array_
    {
        $args ??= throw new ArgumentNullException('args');

        return new Array_(array_map(static fn(mixed $v): self => $v === null ? throw new ArgumentNullException(null, 'The array contains a null element.') : self::fromValue($v), array_values($args->items)), self::class);
    }

    /** The TypeCode of a type: Int32 of typeof(int), Object of a class, Empty of null; an enum's of its underlying type. */
    public static function getTypeCode(?self $type): TypeCode
    {
        if ($type === null) {
            return TypeCode::Empty;
        }
        if ($type->IsEnum) {
            return TypeCode::Int32;
        }

        return match ($type->FullName) {
            'System.Boolean' => TypeCode::Boolean,
            'System.Char' => TypeCode::Char,
            'System.SByte' => TypeCode::SByte,
            'System.Byte' => TypeCode::Byte,
            'System.Int16' => TypeCode::Int16,
            'System.UInt16' => TypeCode::UInt16,
            'System.Int32' => TypeCode::Int32,
            'System.UInt32' => TypeCode::UInt32,
            'System.Int64' => TypeCode::Int64,
            'System.UInt64' => TypeCode::UInt64,
            'System.Single' => TypeCode::Single,
            'System.Double' => TypeCode::Double,
            'System.Decimal' => TypeCode::Decimal,
            'System.DateTime' => TypeCode::DateTime,
            'System.String' => TypeCode::String,
            'System.DBNull' => TypeCode::DBNull,
            default => TypeCode::Object,
        };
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
        $members = [];
        foreach ((new \ReflectionClass($this->class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();
            if (str_contains((string) $property->getDocComment(), '@internal')) {
                continue;
            }
            // The compiler's list of the class's public members: internal ones are public in PHP, not in C#.
            /** @var array<string, array{0: string, 1: string}>|null $declared */
            $declared = self::ownConstant($property->getDeclaringClass()->getName(), 'SHARP_MEMBERS');
            if ($declared !== null && !isset($declared[$name])) {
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

    /**
     * A constant the class itself declares (not one it inherits), or null.
     *
     * @return array<string, mixed>|null
     */
    private static function ownConstant(string $class, string $name): ?array
    {
        if (!class_exists($class)) {
            return null;
        }
        $constant = (new \ReflectionClass($class))->getReflectionConstant($name);
        $value = $constant !== false && $constant->getDeclaringClass()->getName() === $class ? $constant->getValue() : null;
        if (!is_array($value)) {
            return null;
        }
        /** @var array<string, mixed> $value */

        return $value;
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

    private function isEnumValue(): bool
    {
        return $this->class !== null && is_subclass_of($this->class, \SharpPhp\Runtime\EnumValue::class);
    }
}
