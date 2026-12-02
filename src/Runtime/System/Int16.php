<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Int16 (C# short). Stored as a PHP int.
 */
final class Int16
{
    use IntegerMembers;
    use SignedIntegerMembers;

    public const int MaxValue = 32767;
    public const int MinValue = -32768;

    private const string TYPE = 'short';
    private const int BITS = 16;
    private const bool SIGNED = true;
    private const string PARSE_NAME = 'an Int16';
}
