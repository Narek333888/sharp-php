<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading;

/**
 * System.Threading.Timeout: Timeout.Infinite (-1) waits forever (Task.Delay(Timeout.Infinite, token)), and
 * Timeout.InfiniteTimeSpan.
 */
final class Timeout
{
    public const int Infinite = -1;

    /** -1 millisecond: no time limit (HttpClient.Timeout). */
    public static \SharpPhp\Runtime\System\TimeSpan $InfiniteTimeSpan;
}

Timeout::$InfiniteTimeSpan = \SharpPhp\Runtime\System\TimeSpan::fromMilliseconds(-1);
