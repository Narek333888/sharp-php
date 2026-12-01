<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Globalization;

use SharpPhp\Runtime\FlagsValue;

/**
 * System.Globalization.NumberStyles: what Parse takes in a number.
 */
final class NumberStyles extends FlagsValue
{
    public const int None = 0;
    public const int AllowLeadingWhite = 1;
    public const int AllowTrailingWhite = 2;
    public const int AllowLeadingSign = 4;
    public const int Integer = 7;
    public const int AllowTrailingSign = 8;
    public const int AllowParentheses = 16;
    public const int AllowDecimalPoint = 32;
    public const int AllowThousands = 64;
    public const int Number = 111;
    public const int AllowExponent = 128;
    public const int Float = 167;
    public const int AllowCurrencySymbol = 256;
    public const int Currency = 383;
    public const int Any = 511;
    public const int AllowHexSpecifier = 512;
    public const int HexNumber = 515;
    public const int AllowBinarySpecifier = 1024;
    public const int BinaryNumber = 1027;
}
