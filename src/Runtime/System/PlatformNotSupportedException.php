<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.PlatformNotSupportedException: what .NET does not do on Linux and macOS (Console.CapsLock,
 * Console.SetWindowSize), as SharpPHP does not either.
 */
class PlatformNotSupportedException extends NotSupportedException
{
    protected const ?string DEFAULT_MESSAGE = 'Operation is not supported on this platform.';
}
