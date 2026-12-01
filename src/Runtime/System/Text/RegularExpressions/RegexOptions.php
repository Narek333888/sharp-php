<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Text\RegularExpressions;

use SharpPhp\Runtime\FlagsValue;

/**
 * System.Text.RegularExpressions.RegexOptions: RegexOptions.IgnoreCase | RegexOptions.Multiline.
 */
final class RegexOptions extends FlagsValue
{
    public const int None = 0;
    public const int IgnoreCase = 1;
    /** ^ and $ match at the start and end of every line. */
    public const int Multiline = 2;
    /** (...) groups do not capture; only named (?<name>...) groups do. */
    public const int ExplicitCapture = 4;
    /** Accepted and ignored: PHP caches compiled patterns anyway. */
    public const int Compiled = 8;
    /** . matches \n too. */
    public const int Singleline = 16;
    /** Whitespace in the pattern is ignored and # starts a comment. */
    public const int IgnorePatternWhitespace = 32;
    public const int CultureInvariant = 512;
}
