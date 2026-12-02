<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Reflection;

use SharpPhp\Runtime\System\Type;

/**
 * System.Reflection.PropertyInfo: a property of a type, which reads and writes it by name.
 *
 *   foreach (var p in typeof(User).GetProperties()) Console.WriteLine($"{p.Name} = {p.GetValue(user)}");
 */
class PropertyInfo extends MemberInfo
{
    public function __construct(string $name, Type $declaringType, public readonly Type $PropertyType, public readonly bool $CanRead, public readonly bool $CanWrite, protected readonly bool $static = false)
    {
        parent::__construct($name, $declaringType);
    }

    public function memberType(): MemberTypes
    {
        return MemberTypes::from(MemberTypes::Property);
    }

    public bool $IsSpecialName {
        get => false;
    }

    /** Its get accessor as a method (get_Name), or null when it has none. */
    public ?MethodInfo $GetMethod {
        get => $this->CanRead ? new AccessorMethodInfo($this, false, $this->static) : null;
    }

    /** Its set accessor as a method (set_Name), or null when it has none. */
    public ?MethodInfo $SetMethod {
        get => $this->CanWrite ? new AccessorMethodInfo($this, true, $this->static) : null;
    }

    public function getGetMethod(bool $nonPublic = false): ?MethodInfo
    {
        return $this->GetMethod;
    }

    public function getSetMethod(bool $nonPublic = false): ?MethodInfo
    {
        return $this->SetMethod;
    }

    /**
     * Its accessors.
     *
     * @return \SharpPhp\Runtime\System\Array_<MethodInfo>
     * @sharp-return MethodInfo[]
     */
    public function getAccessors(bool $nonPublic = false): \SharpPhp\Runtime\System\Array_
    {
        return new \SharpPhp\Runtime\System\Array_(array_values(array_filter([$this->GetMethod, $this->SetMethod])), MethodInfo::class);
    }

    /**
     * The parameters of an indexer: none for a property.
     *
     * @return \SharpPhp\Runtime\System\Array_<ParameterInfo>
     * @sharp-return ParameterInfo[]
     */
    public function getIndexParameters(): \SharpPhp\Runtime\System\Array_
    {
        return new \SharpPhp\Runtime\System\Array_([], ParameterInfo::class);
    }

    /** "Int32 Age", as .NET writes a property. */
    public function toString(): string
    {
        return $this->PropertyType->Name . ' ' . $this->Name;
    }

    /** The value of the property of the object (null for a static one). */
    public function getValue(?object $obj, mixed $index = null): mixed
    {
        $class = $this->DeclaringType->phpClass() ?? throw new TargetException();

        return $this->static ? (new \ReflectionProperty($class, $this->Name))->getValue() : ($obj ?? throw new \SharpPhp\Runtime\System\Reflection\TargetException('Non-static method requires a target.'))->{$this->Name};
    }

    /** Sets the property of the object. */
    public function setValue(?object $obj, mixed $value, mixed $index = null): void
    {
        if (!$this->CanWrite) {
            throw new \SharpPhp\Runtime\System\ArgumentException('Property set method not found.');
        }
        $class = $this->DeclaringType->phpClass() ?? throw new TargetException();
        $property = new \ReflectionProperty($class, $this->Name);
        if ($this->static) {
            $property->setValue(null, $value);

            return;
        }
        $property->setValue($obj ?? throw new TargetException('Non-static method requires a target.'), $value);
    }

    protected function phpAttributes(): array
    {
        $class = $this->DeclaringType->phpClass();

        return $class !== null && property_exists($class, $this->Name) ? (new \ReflectionProperty($class, $this->Name))->getAttributes() : [];
    }
}
