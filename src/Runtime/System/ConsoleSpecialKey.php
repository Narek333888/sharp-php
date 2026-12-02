<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.ConsoleSpecialKey: what raised Console.CancelKeyPress.
 */
enum ConsoleSpecialKey: int
{
    case ControlC = 0;
    case ControlBreak = 1;
}
