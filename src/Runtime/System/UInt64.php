<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.UInt64 (C# ulong). Stored as a PHP int, so values are limited to long.MaxValue;
 * ulong.MaxValue (2^64 - 1) does not exist in SharpPHP.
 */
final class UInt64
{
    use IntegerMembers;

    public const int MinValue = 0;

    private const string TYPE = 'ulong';
    private const int BITS = 64;
    private const bool SIGNED = false;
    private const string PARSE_NAME = 'a UInt64';
}
