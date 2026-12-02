<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Reflection;

use SharpPhp\Runtime\System\Type;

/**
 * System.Reflection.FieldInfo: a field of a type.
 */
final class FieldInfo extends MemberInfo
{
    public function __construct(string $name, Type $declaringType, public readonly Type $FieldType, private readonly bool $static = false, public readonly bool $IsInitOnly = false)
    {
        parent::__construct($name, $declaringType);
    }

    public bool $IsStatic {
        get => $this->static;
    }

    public bool $IsPublic {
        get => true;
    }

    public bool $IsPrivate {
        get => false;
    }

    public bool $IsFamily {
        get => false;
    }

    public bool $IsAssembly {
        get => false;
    }

    public bool $IsFamilyAndAssembly {
        get => false;
    }

    public bool $IsFamilyOrAssembly {
        get => false;
    }

    /** Whether it is a const (reflection here sees fields, not constants). */
    public bool $IsLiteral {
        get => false;
    }

    public bool $IsNotSerialized {
        get => false;
    }

    public bool $IsSpecialName {
        get => false;
    }

    public bool $IsPinvokeImpl {
        get => false;
    }

    public function memberType(): MemberTypes
    {
        return MemberTypes::from(MemberTypes::Field);
    }

    /** A const's value; InvalidOperationException for a field that is not one. */
    public function getRawConstantValue(): mixed
    {
        throw new \SharpPhp\Runtime\System\InvalidOperationException('Operation is not valid due to the current state of the object.');
    }

    /** The value of the field of the object (null for a static one). */
    public function getValue(?object $obj): mixed
    {
        $property = new \ReflectionProperty($this->DeclaringType->phpClass() ?? throw new TargetException(), $this->Name);

        return $this->static ? $property->getValue() : $property->getValue($obj ?? throw new TargetException('Non-static field requires a target.'));
    }

    /** Sets the field of the object. */
    public function setValue(?object $obj, mixed $value): void
    {
        $property = new \ReflectionProperty($this->DeclaringType->phpClass() ?? throw new TargetException(), $this->Name);
        $this->static ? $property->setValue(null, $value) : $property->setValue($obj ?? throw new TargetException('Non-static field requires a target.'), $value);
    }

    protected function phpAttributes(): array
    {
        $class = $this->DeclaringType->phpClass();

        return $class !== null && property_exists($class, $this->Name) ? (new \ReflectionProperty($class, $this->Name))->getAttributes() : [];
    }
}
