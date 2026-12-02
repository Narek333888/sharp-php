<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Reflection;

use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\Type;

/**
 * The get_X and set_X methods of a property (PropertyInfo.GetMethod, SetMethod), which read and write it.
 *
 * @internal
 */
final class AccessorMethodInfo extends MethodInfo
{
    public function __construct(private readonly PropertyInfo $property, private readonly bool $setter, bool $static)
    {
        parent::__construct(($setter ? 'set_' : 'get_') . $property->Name, $property->DeclaringType, '', $static);
    }

    public Type $ReturnType {
        get => $this->setter ? Type::named('System.Void') : $this->property->PropertyType;
    }

    /**
     * @return Array_<ParameterInfo>
     * @sharp-return ParameterInfo[]
     */
    public function getParameters(): Array_
    {
        return new Array_($this->setter ? [new ParameterInfo('value', 0, false, $this->property->PropertyType, member: $this)] : [], ParameterInfo::class);
    }

    /**
     * @param Array_<mixed>|null $parameters
     * @sharp-param object[] $parameters
     */
    public function invoke(?object $obj, ?Array_ $parameters = null): mixed
    {
        if ($this->setter) {
            $this->property->setValue($obj, $parameters->items[0] ?? null);

            return null;
        }

        return $this->property->getValue($obj);
    }

    protected function phpAttributes(): array
    {
        return [];
    }
}
