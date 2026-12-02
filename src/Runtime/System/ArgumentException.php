<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.ArgumentException: an argument is not valid; ParamName names it.
 */
class ArgumentException extends SystemException
{
    /**
     * ArgumentNullException for null, ArgumentException for "".
     *
     * @sharp-caller-argument-expression $paramName argument
     */
    public static function throwIfNullOrEmpty(?string $argument, ?string $paramName = null): void
    {
        if ($argument === null) {
            throw new ArgumentNullException($paramName);
        }
        if ($argument === '') {
            throw new self('The value cannot be an empty string.', $paramName);
        }
    }

    /**
     * ArgumentNullException for null, ArgumentException for "" and white space only.
     *
     * @sharp-caller-argument-expression $paramName argument
     */
    public static function throwIfNullOrWhiteSpace(?string $argument, ?string $paramName = null): void
    {
        if ($argument === null) {
            throw new ArgumentNullException($paramName);
        }
        if (String_::isNullOrWhiteSpace($argument)) {
            throw new self('The value cannot be an empty string or composed entirely of whitespace.', $paramName);
        }
    }

    protected const ?string DEFAULT_MESSAGE = 'Value does not fall within the expected range.';

    public readonly ?string $ParamName;

    /** (message), (message, paramName), (message, innerException), (message, paramName, innerException) */
    public function __construct(?string $message = null, string|\Throwable|null $paramName = null, ?\Throwable $innerException = null)
    {
        if ($paramName instanceof \Throwable) {
            [$paramName, $innerException] = [null, $paramName];
        }
        $this->ParamName = $paramName;
        $message ??= static::DEFAULT_MESSAGE;
        parent::__construct($paramName !== null ? "$message (Parameter '$paramName')" : $message, $innerException);
    }
}
