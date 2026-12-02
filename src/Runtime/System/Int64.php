<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Int64 (C# long). Stored as a PHP int.
 */
final class Int64
{
    use IntegerMembers;
    use SignedIntegerMembers;

    public const int MaxValue = PHP_INT_MAX;
    public const int MinValue = PHP_INT_MIN;

    private const string TYPE = 'long';
    private const int BITS = 64;
    private const bool SIGNED = true;
    private const string PARSE_NAME = 'an Int64';
}
