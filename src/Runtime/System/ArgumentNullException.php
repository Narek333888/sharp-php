<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * Note the C# argument order: (paramName, message).
 */
class ArgumentNullException extends ArgumentException
{
    protected const ?string DEFAULT_MESSAGE = 'Value cannot be null.';

    /** (paramName), (paramName, message), (message, innerException) */
    public function __construct(?string $paramName = null, string|\Throwable|null $message = null)
    {
        if ($message instanceof \Throwable) {
            parent::__construct($paramName, null, $message);

            return;
        }
        parent::__construct($message, $paramName);
    }

    /** @sharp-caller-argument-expression $paramName argument */
    public static function throwIfNull(mixed $argument, ?string $paramName = null): void
    {
        if ($argument === null) {
            throw new self($paramName); // (paramName, message), as in C#
        }
    }
}
