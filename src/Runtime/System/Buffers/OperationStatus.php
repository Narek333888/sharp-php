<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Buffers;

/**
 * System.Buffers.OperationStatus: how a decoding or encoding of a buffer ended (Rune.DecodeFromUtf8), with .NET's
 * values.
 */
enum OperationStatus: int
{
    case Done = 0;
    case DestinationTooSmall = 1;
    case NeedMoreData = 2;
    case InvalidData = 3;
}
