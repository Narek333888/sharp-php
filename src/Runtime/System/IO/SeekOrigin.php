<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

/**
 * System.IO.SeekOrigin
 */
enum SeekOrigin: int
{
    case Begin = 0;
    case Current = 1;
    case End = 2;
}
