<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Tasks;

use SharpPhp\Runtime\FlagsValue;

/**
 * System.Threading.Tasks.TaskContinuationOptions: when ContinueWith's continuation runs (OnlyOnRanToCompletion,
 * NotOnFaulted, ...); a continuation that does not run is canceled, as in .NET.
 */
final class TaskContinuationOptions extends FlagsValue
{
    public const int None = 0;
    public const int PreferFairness = 1;
    public const int LongRunning = 2;
    public const int AttachedToParent = 4;
    public const int DenyChildAttach = 8;
    public const int HideScheduler = 16;
    public const int LazyCancellation = 32;
    public const int RunContinuationsAsynchronously = 64;
    public const int NotOnRanToCompletion = 65536;
    public const int NotOnFaulted = 131072;
    public const int OnlyOnCanceled = 196608;
    public const int NotOnCanceled = 262144;
    public const int OnlyOnFaulted = 327680;
    public const int OnlyOnRanToCompletion = 393216;
    public const int ExecuteSynchronously = 524288;
}
