<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading;

use SharpPhp\Runtime\EventLoop;
use SharpPhp\Runtime\System\IDisposable;
use SharpPhp\Runtime\System\Threading\Tasks\Task;
use SharpPhp\Runtime\System\Threading\Tasks\TaskCanceledException;
use SharpPhp\Runtime\System\TimeSpan;

/**
 * System.Threading.PeriodicTimer: ticks at a fixed interval.
 *
 *   using var timer = new PeriodicTimer(TimeSpan.FromSeconds(1));
 *   while (await timer.WaitForNextTickAsync()) { ... }
 */
final class PeriodicTimer implements IDisposable
{
    private float $next;

    private bool $disposed = false;

    /** @var Task<mixed>|null */
    private ?Task $waiting = null;

    public function __construct(public TimeSpan $Period)
    {
        $this->next = microtime(true) + $Period->TotalSeconds;
    }

    /**
     * True at the next tick, false once the timer is disposed.
     *
     * @return Task<mixed>
     * @sharp-return ValueTask<bool>
     */
    public function waitForNextTickAsync(?CancellationToken $cancellationToken = null): Task
    {
        if ($this->disposed) {
            return Task::fromResult(false);
        }
        $task = Task::pending();
        $this->waiting = $task;
        $cancellationToken?->register(static fn () => $task->fail(new TaskCanceledException()));
        $delay = max(0.0, $this->next - microtime(true));
        EventLoop::delay($delay, function () use ($task): void {
            $this->next = max($this->next + $this->Period->TotalSeconds, microtime(true));
            $task->succeed(!$this->disposed);
        });

        return $task;
    }

    public function dispose(): void
    {
        $this->disposed = true;
        $this->waiting?->succeed(false);
    }
}
