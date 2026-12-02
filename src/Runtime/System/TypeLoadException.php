<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.TypeLoadException: Type.GetType(name, throwOnError: true) of a name no type has.
 */
class TypeLoadException extends SystemException
{
    protected const ?string DEFAULT_MESSAGE = 'Failure has occurred while loading a type.';
}
