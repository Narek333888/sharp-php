<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Boolean (C# bool): bool.Parse and bool.TryParse.
 */
final class Boolean
{
    public const string TrueString = 'True';
    public const string FalseString = 'False';

    /** bool.Parse(s): "true" or "false" in any case, with spaces, tabs or line breaks around; else FormatException. */
    public static function parse(string $s): bool
    {
        return match (strtolower(self::trimmed($s))) {
            'true' => true,
            'false' => false,
            default => throw new FormatException("String '$s' was not recognized as a valid Boolean."),
        };
    }

    /** @param-out bool $result */
    public static function tryParse(?string $s, ?bool &$result): bool
    {
        $normalized = strtolower(self::trimmed((string) $s));
        $result = $normalized === 'true';

        return $normalized === 'true' || $normalized === 'false';
    }

    /** .NET takes white space and NUL characters around the word away. */
    private static function trimmed(string $s): string
    {
        return preg_replace('/^(?:' . String_::WHITE_SPACE . '|\x00)+|(?:' . String_::WHITE_SPACE . '|\x00)+$/Du', '', $s) ?? $s;
    }
}
