<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Reflection;

use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Type;

/**
 * System.Reflection.MethodInfo: a method of a type, which calls it by name.
 */
final class MethodInfo extends MemberInfo
{
    public function __construct(string $name, Type $declaringType, private readonly string $phpName, public readonly bool $IsStatic)
    {
        parent::__construct($name, $declaringType);
    }

    public bool $IsPublic {
        get => true;
    }

    /**
     * The parameters.
     *
     * @return Array_<ParameterInfo>
     * @sharp-return ParameterInfo[]
     */
    public function getParameters(): Array_
    {
        $parameters = [];
        foreach ($this->php()->getParameters() as $parameter) {
            if (!str_starts_with($parameter->getName(), 'type') || !$parameter->isOptional()) {
                $parameters[] = new ParameterInfo($parameter->getName(), $parameter->getPosition(), $parameter->isOptional());
            }
        }

        return new Array_($parameters, ParameterInfo::class);
    }

    /**
     * Calls it on the object (null for a static method) with the arguments.
     *
     * @param Array_<mixed>|null $parameters
     * @sharp-param object[] $parameters
     */
    public function invoke(?object $obj, ?Array_ $parameters = null): mixed
    {
        $arguments = $parameters->items ?? [];
        try {
            return $this->IsStatic ? $this->php()->invoke(null, ...$arguments) : $this->php()->invoke($obj ?? throw new TargetException('Non-static method requires a target.'), ...$arguments);
        } catch (\ArgumentCountError) {
            throw new TargetParameterCountException('Parameter count mismatch.');
        }
    }

    protected function phpAttributes(): array
    {
        return $this->php()->getAttributes();
    }

    private function php(): \ReflectionMethod
    {
        return new \ReflectionMethod($this->DeclaringType->phpClass() ?? throw new TargetException(), $this->phpName);
    }
}
