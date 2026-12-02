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
    public function __construct(string $name, Type $declaringType, public readonly Type $PropertyType, public readonly bool $CanRead, public readonly bool $CanWrite, private readonly bool $static = false)
    {
        parent::__construct($name, $declaringType);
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
