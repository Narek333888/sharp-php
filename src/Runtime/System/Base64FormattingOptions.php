<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\FlagsValue;

/**
 * System.Base64FormattingOptions: whether Convert.ToBase64String and ToBase64CharArray break the text into lines of
 * 76 characters ("\r\n" between them), as .NET does for InsertLineBreaks.
 */
final class Base64FormattingOptions extends FlagsValue
{
    public const int None = 0;
    public const int InsertLineBreaks = 1;
}
