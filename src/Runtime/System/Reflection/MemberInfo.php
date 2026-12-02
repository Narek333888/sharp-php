<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Reflection;

use SharpPhp\Runtime\System\Attribute;
use SharpPhp\Runtime\System\Type;

/**
 * System.Reflection.MemberInfo: a property, field or method of a type.
 */
abstract class MemberInfo
{
    public function __construct(public readonly string $Name, public readonly Type $DeclaringType)
    {
    }

    /** @return list<\ReflectionAttribute<object>> */
    abstract protected function phpAttributes(): array;

    /**
     * Its attributes.
     *
     * @return \SharpPhp\Runtime\System\Array_<Attribute>
     * @sharp-return Attribute[]
     */
    public function getCustomAttributes(Type|bool $attributeType = true, bool $inherit = true): \SharpPhp\Runtime\System\Array_
    {
        $found = [];
        foreach ($this->phpAttributes() as $attribute) {
            $wanted = $attributeType instanceof Type ? $attributeType->phpClass() : null;
            if (is_subclass_of($attribute->getName(), Attribute::class) && ($wanted === null || is_a($attribute->getName(), $wanted, true))) {
                $found[] = Attribute::create($attribute->getName(), $attribute->getArguments());
            }
        }

        return new \SharpPhp\Runtime\System\Array_($found, Attribute::class);
    }

    /**
     * member.GetCustomAttribute<MyAttribute>(): the attribute of that type, or null.
     *
     * @sharp-template T
     * @sharp-reified T $attributeClass
     * @sharp-return T
     */
    public function getCustomAttribute(Type|string|null $attributeType = null, ?string $attributeClass = null): ?Attribute
    {
        $type = $attributeType instanceof Type ? $attributeType : Type::ofClass((string) ($attributeType ?? $attributeClass));

        return $this->getCustomAttributes($type)->items[0] ?? null;
    }

    /** Whether it has the attribute. */
    public function isDefined(Type $attributeType, bool $inherit = true): bool
    {
        return $this->getCustomAttributes($attributeType)->items !== [];
    }

    /** What it is: a method, property, field, constructor. */
    abstract public function memberType(): MemberTypes;

    public MemberTypes $MemberType {
        get => $this->memberType();
    }

    /** The type it was obtained from: its declaring type here. */
    public Type $ReflectedType {
        get => $this->DeclaringType;
    }

    public bool $IsCollectible {
        get => false;
    }

    public int $MetadataToken {
        get => crc32($this->DeclaringType->FullName . '.' . $this->Name) & 0x00FFFFFF;
    }

    /** Whether the other is the same member. */
    public function hasSameMetadataDefinitionAs(MemberInfo $other): bool
    {
        return $other::class === static::class && $other->Name === $this->Name && $other->DeclaringType === $this->DeclaringType;
    }

    public function toString(): string
    {
        return $this->Name;
    }
}
