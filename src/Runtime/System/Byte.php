<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Byte (C# byte). Stored as a PHP int.
 */
final class Byte
{
    use IntegerMembers;

    public const int MaxValue = 255;
    public const int MinValue = 0;

    private const string TYPE = 'byte';
    private const int BITS = 8;
    private const bool SIGNED = false;
    private const string PARSE_NAME = 'an unsigned byte';
}
