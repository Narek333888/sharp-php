<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Globalization;

use SharpPhp\Runtime\FlagsValue;

/**
 * System.Globalization.DateTimeStyles: how Parse reads a date.
 */
final class DateTimeStyles extends FlagsValue
{
    public const int None = 0;
    public const int AllowLeadingWhite = 1;
    public const int AllowTrailingWhite = 2;
    public const int AllowInnerWhite = 4;
    public const int AllowWhiteSpaces = 7;
    public const int NoCurrentDateDefault = 8;
    public const int AdjustToUniversal = 16;
    public const int AssumeLocal = 32;
    public const int AssumeUniversal = 64;
    public const int RoundtripKind = 128;
}
