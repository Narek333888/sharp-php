<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Reflection;

use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Type;

/**
 * System.Reflection.ConstructorInfo: a constructor of a type (Name ".ctor"); Invoke(args) makes an instance.
 *
 * A MethodInfo in PHP; .NET's ConstructorInfo is a MethodBase, without a MethodInfo's members.
 *
 * @sharp-hidden CreateDelegate, GetBaseDefinition, MakeGenericMethod, ReturnParameter, ReturnType
 */
final class ConstructorInfo extends MethodInfo
{
    public function __construct(Type $declaringType)
    {
        parent::__construct('.ctor', $declaringType, '__construct', false);
    }

    public bool $IsConstructor {
        get => true;
    }

    public Type $ReturnType {
        get => Type::named('System.Void');
    }

    public function memberType(): MemberTypes
    {
        return MemberTypes::from(MemberTypes::Constructor);
    }

    /**
     * A new instance, made with the arguments.
     *
     * @param mixed $obj the arguments (Invoke(args))
     * @param Array_<mixed>|null $parameters
     * @sharp-overload fn(object[] $parameters)
     */
    public function invoke(mixed $obj = null, ?Array_ $parameters = null): mixed
    {
        $arguments = match (true) {
            $obj instanceof Array_ => $obj->items,
            is_array($obj) => array_values($obj),
            default => $parameters->items ?? [],
        };
        $class = $this->DeclaringType->phpClass() ?? throw new TargetException();
        try {
            return new $class(...$arguments);
        } catch (\ArgumentCountError) {
            throw new TargetParameterCountException('Parameter count mismatch.');
        }
    }

    /**
     * @return Array_<ParameterInfo>
     * @sharp-return ParameterInfo[]
     */
    public function getParameters(): Array_
    {
        $class = $this->DeclaringType->phpClass();
        $constructor = $class !== null ? (new \ReflectionClass($class))->getConstructor() : null;
        $parameters = [];
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $hasDefault = $parameter->isDefaultValueAvailable();
            $parameters[] = new ParameterInfo($parameter->getName(), count($parameters), $parameter->isOptional(), Type::fromPhpType($parameter->getType()), $parameter->isPassedByReference() ? 'ref' : '', $hasDefault, $hasDefault ? $parameter->getDefaultValue() : null, $this);
        }

        return new Array_($parameters, ParameterInfo::class);
    }

    public function toString(): string
    {
        return 'Void .ctor(' . implode(', ', array_map(static fn(ParameterInfo $p): string => $p->ParameterType->FullName, $this->getParameters()->items)) . ')';
    }
}
