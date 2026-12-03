<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.UnauthorizedAccessException: the operating system denied access (a file without permission, a directory
 * opened as a file), or a MemoryStream's buffer that may not be handed out.
 */
class UnauthorizedAccessException extends SystemException
{
    protected const ?string DEFAULT_MESSAGE = 'Attempted to perform an unauthorized operation.';
}
