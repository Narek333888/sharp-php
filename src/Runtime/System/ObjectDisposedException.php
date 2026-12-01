<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.ObjectDisposedException: an object was used after Dispose() (a closed reader or writer). As in .NET the
 * first argument is the object's name, which the message ends with: (objectName), (objectName, message).
 */
class ObjectDisposedException extends InvalidOperationException
{
    protected const ?string DEFAULT_MESSAGE = 'Cannot access a disposed object.';

    public readonly string $ObjectName;

    public function __construct(?string $objectName = null, string|\Throwable|null $message = null)
    {
        $inner = $message instanceof \Throwable ? $message : null;
        // (message, innerException)
        $this->ObjectName = $inner !== null ? '' : (string) $objectName;
        $text = $inner !== null ? $objectName : ($message ?? self::DEFAULT_MESSAGE);
        parent::__construct($this->ObjectName === '' ? $text : $text . PHP_EOL . "Object name: '{$this->ObjectName}'.", $inner);
    }

    /** ObjectDisposedException.ThrowIf(disposed, this): throws when the condition is true. */
    public static function ThrowIf(bool $condition, mixed $instance): void
    {
        if ($condition) {
            throw new self(\SharpPhp\Runtime\TypeName::of($instance));
        }
    }
}
