<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.SByte (C# sbyte). Stored as a PHP int.
 */
final class SByte
{
    use IntegerMembers;
    use SignedIntegerMembers;

    public const int MaxValue = 127;
    public const int MinValue = -128;

    private const string TYPE = 'sbyte';
    private const int BITS = 8;
    private const bool SIGNED = true;
    private const string PARSE_NAME = 'a signed byte';
}
