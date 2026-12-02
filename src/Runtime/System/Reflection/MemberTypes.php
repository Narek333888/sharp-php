<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Reflection;

use SharpPhp\Runtime\FlagsValue;

/**
 * System.Reflection.MemberTypes: what a MemberInfo is (MemberType), with .NET's values.
 */
final class MemberTypes extends FlagsValue
{
    public const int Constructor = 1;
    public const int Event = 2;
    public const int Field = 4;
    public const int Method = 8;
    public const int Property = 16;
    public const int TypeInfo = 32;
    public const int Custom = 64;
    public const int NestedType = 128;
    public const int All = 191;
}
