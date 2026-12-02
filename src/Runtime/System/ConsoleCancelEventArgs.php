<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.ConsoleCancelEventArgs: what Console.CancelKeyPress passes; setting Cancel to true keeps the program running.
 */
final class ConsoleCancelEventArgs extends EventArgs
{
    public bool $Cancel = false;

    public function __construct(public readonly ConsoleSpecialKey $SpecialKey = ConsoleSpecialKey::ControlC)
    {
    }
}
