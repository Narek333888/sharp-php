<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Reflection;

use SharpPhp\Runtime\FlagsValue;

/**
 * System.Reflection.ParameterAttributes: In, Out, Optional, HasDefault (ParameterInfo.Attributes).
 */
final class ParameterAttributes extends FlagsValue
{
    public const int None = 0;
    public const int In = 1;
    public const int Out = 2;
    public const int Lcid = 4;
    public const int Retval = 8;
    public const int Optional = 16;
    public const int HasDefault = 4096;
    public const int HasFieldMarshal = 8192;
}
