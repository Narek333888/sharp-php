<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Reflection;

/**
 * System.Reflection.ParameterInfo: a parameter of a method.
 */
final class ParameterInfo
{
    public function __construct(public readonly string $Name, public readonly int $Position, public readonly bool $IsOptional)
    {
    }
}
