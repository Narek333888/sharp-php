<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.UriKind: whether an address is absolute.
 */
enum UriKind: int
{
    case RelativeOrAbsolute = 0;
    case Absolute = 1;
    case Relative = 2;
}
