<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.UInt16 (C# ushort). Stored as a PHP int.
 */
final class UInt16
{
    use IntegerMembers;

    public const int MaxValue = 65535;
    public const int MinValue = 0;

    private const string TYPE = 'ushort';
    private const int BITS = 16;
    private const bool SIGNED = false;
    private const string PARSE_NAME = 'a UInt16';
}
