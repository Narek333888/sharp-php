<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;

/**
 * System.ArgumentOutOfRangeException. Note the C# argument order: (paramName, message).
 */
class ArgumentOutOfRangeException extends ArgumentException
{
    protected const ?string DEFAULT_MESSAGE = 'Specified argument was out of the range of valid values.';

    /** The value that was out of range, when it was given. */
    public readonly mixed $ActualValue;

    /** (paramName), (paramName, message), (paramName, actualValue, message) or (message, innerException). */
    public function __construct(?string $paramName = null, mixed $actualValue = null, ?string $message = null)
    {
        $withValue = func_num_args() > 2;
        $this->ActualValue = $withValue ? $actualValue : null;
        if ($actualValue instanceof \Throwable && !$withValue) {
            parent::__construct($paramName, null, $actualValue);

            return;
        }
        parent::__construct($withValue ? $message : ($actualValue === null ? null : Op::str($actualValue)), $paramName);
        if ($withValue && $actualValue !== null) {
            $this->message .= PHP_EOL . 'Actual value was ' . Op::str($actualValue) . '.';
        }
    }
}
