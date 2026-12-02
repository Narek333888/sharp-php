<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Tasks;

/**
 * System.Threading.Tasks.TaskStatus: where a task is in its life, with .NET's values.
 */
enum TaskStatus: int
{
    case Created = 0;
    case WaitingForActivation = 1;
    case WaitingToRun = 2;
    case Running = 3;
    case WaitingForChildrenToComplete = 4;
    case RanToCompletion = 5;
    case Canceled = 6;
    case Faulted = 7;
}
