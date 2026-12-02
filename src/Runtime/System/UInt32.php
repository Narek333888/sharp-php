<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;

/**
 * System.UInt32 (C# uint). Stored as a PHP int.
 */
final class UInt32
{
    use IntegerMembers;

    public const int MaxValue = 4294967295;
    public const int MinValue = 0;

    private const string TYPE = 'uint';
    private const int BITS = 32;
    private const bool SIGNED = false;
    private const string PARSE_NAME = 'a UInt32';

    /**
     * uint.BigMul(left, right): the whole product, as a ulong (above long.MaxValue the negative long of its 64 bits,
     * as SharpPHP keeps a ulong).
     *
     * @sharp-param uint $left
     * @sharp-param uint $right
     * @sharp-return ulong
     */
    public static function bigMul(int $left, int $right): int
    {
        return Op::wrapLong($left, '*', $right);
    }
}
