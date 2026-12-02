<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Reflection;

use SharpPhp\Runtime\System\Type;

/**
 * System.Reflection.ParameterInfo: a parameter of a method or constructor (or, at Position -1, its return value).
 */
final class ParameterInfo
{
    /**
     * @param string $modifier "out", "ref", "in", "params" or ""
     */
    public function __construct(
        public readonly ?string $Name,
        public readonly int $Position,
        public readonly bool $IsOptional,
        private readonly ?Type $type = null,
        private readonly string $modifier = '',
        private readonly bool $hasDefault = false,
        private readonly mixed $default = null,
        private readonly ?MemberInfo $member = null,
    ) {
    }

    /** Its type; Int32& (by reference) for an out or ref parameter, as .NET's. */
    public Type $ParameterType {
        get => in_array($this->modifier, ['out', 'ref'], true) ? Type::named(($this->type ?? Type::named('System.Object'))->FullName . '&') : ($this->type ?? Type::named('System.Object'));
    }

    /** The method or constructor it belongs to. */
    public ?MemberInfo $Member {
        get => $this->member;
    }

    public bool $HasDefaultValue {
        get => $this->hasDefault;
    }

    /** The default value; null when it has none (DBNull in .NET). */
    public mixed $DefaultValue {
        get => $this->hasDefault ? $this->default : null;
    }

    public mixed $RawDefaultValue {
        get => $this->DefaultValue;
    }

    public bool $IsOut {
        get => $this->modifier === 'out';
    }

    public bool $IsIn {
        get => $this->modifier === 'in';
    }

    public bool $IsRetval {
        get => $this->Position === -1;
    }

    public bool $IsLcid {
        get => false;
    }

    public ParameterAttributes $Attributes {
        get => ParameterAttributes::from(($this->IsOut ? ParameterAttributes::Out : 0) | ($this->IsIn ? ParameterAttributes::In : 0)
            | ($this->IsOptional ? ParameterAttributes::Optional : 0) | ($this->hasDefault ? ParameterAttributes::HasDefault : 0));
    }

    public int $MetadataToken {
        get => 0x08000000 + $this->Position + 1;
    }

    /** "Int32 count", as .NET writes a parameter. */
    public function toString(): string
    {
        $primitive = ['Boolean', 'Byte', 'SByte', 'Int16', 'UInt16', 'Int32', 'UInt32', 'Int64', 'UInt64', 'Char', 'Double', 'Single', 'IntPtr', 'UIntPtr', 'Void'];
        $parameterType = $this->ParameterType;
        $type = $parameterType->Namespace === 'System' && in_array(rtrim($parameterType->Name, '[]&'), $primitive, true) ? $parameterType->Name : $parameterType->FullName;

        return $this->Name === null ? $type : "$type $this->Name";
    }

    public function __toString(): string
    {
        return $this->toString();
    }
}
