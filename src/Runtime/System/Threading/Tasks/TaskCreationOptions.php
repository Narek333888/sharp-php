<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Tasks;

use SharpPhp\Runtime\FlagsValue;

/**
 * System.Threading.Tasks.TaskCreationOptions: accepted and kept (Task.CreationOptions); on one thread they change
 * nothing.
 */
final class TaskCreationOptions extends FlagsValue
{
    public const int None = 0;
    public const int PreferFairness = 1;
    public const int LongRunning = 2;
    public const int AttachedToParent = 4;
    public const int DenyChildAttach = 8;
    public const int HideScheduler = 16;
    public const int RunContinuationsAsynchronously = 64;
}
