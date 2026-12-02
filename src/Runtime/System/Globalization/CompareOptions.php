<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Globalization;

use SharpPhp\Runtime\FlagsValue;

/**
 * System.Globalization.CompareOptions: how strings are compared.
 */
final class CompareOptions extends FlagsValue
{
    public const int None = 0;
    public const int IgnoreCase = 1;
    public const int IgnoreNonSpace = 2;
    public const int IgnoreSymbols = 4;
    public const int IgnoreKanaType = 8;
    public const int IgnoreWidth = 16;
    public const int OrdinalIgnoreCase = 268435456;
    public const int StringSort = 536870912;
    public const int Ordinal = 1073741824;
}
