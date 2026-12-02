<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\IO;

/**
 * System.IO.FileMode
 */
enum FileMode: int
{
    case CreateNew = 1;
    case Create = 2;
    case Open = 3;
    case OpenOrCreate = 4;
    case Truncate = 5;
    case Append = 6;
}
