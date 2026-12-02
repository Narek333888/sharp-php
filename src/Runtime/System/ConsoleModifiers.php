<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\FlagsValue;

/**
 * System.ConsoleModifiers: the modifier keys of a ConsoleKeyInfo (Alt, Shift, Control), combined with |.
 */
final class ConsoleModifiers extends FlagsValue
{
    public const int None = 0;
    public const int Alt = 1;
    public const int Shift = 2;
    public const int Control = 4;
}
