<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Int32 (C# int). Stored as a PHP int.
 */
final class Int32
{
    use IntegerMembers;
    use SignedIntegerMembers;

    public const int MaxValue = 2147483647;
    public const int MinValue = -2147483648;

    private const string TYPE = 'int';
    private const int BITS = 32;
    private const bool SIGNED = true;
    private const string PARSE_NAME = 'an Int32';

    /**
     * int.BigMul(left, right): the whole product, as a long.
     *
     * @sharp-param int32 $left
     * @sharp-param int32 $right
     * @sharp-return long
     */
    public static function bigMul(int $left, int $right): int
    {
        return $left * $right;
    }
}
