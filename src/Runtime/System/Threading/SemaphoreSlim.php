<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading;

use SharpPhp\Runtime\EventLoop;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\IDisposable;
use SharpPhp\Runtime\System\Threading\Tasks\Task;
use SharpPhp\Runtime\System\Threading\Tasks\TaskCanceledException;

/**
 * System.Threading.SemaphoreSlim: lets so many tasks in at a time.
 *
 *   var gate = new SemaphoreSlim(3);
 *   await gate.WaitAsync();
 *   try { ... } finally { gate.Release(); }
 */
final class SemaphoreSlim implements IDisposable
{
    public private(set) int $CurrentCount;

    /** @var list<Task<mixed>> */
    private array $waiting = [];

    public function __construct(int $initialCount, private readonly ?int $maxCount = null)
    {
        if ($initialCount < 0 || ($maxCount !== null && $initialCount > $maxCount)) {
            throw new ArgumentOutOfRangeException('initialCount');
        }
        $this->CurrentCount = $initialCount;
    }

    /**
     * Waits until it lets the task in.
     *
     * @return Task<mixed>
     * @sharp-return Task<bool>
     */
    public function waitAsync(int|CancellationToken|null $millisecondsTimeout = null, ?CancellationToken $cancellationToken = null): Task
    {
        $token = $millisecondsTimeout instanceof CancellationToken ? $millisecondsTimeout : $cancellationToken;
        $timeout = is_int($millisecondsTimeout) ? $millisecondsTimeout : -1;
        if ($this->CurrentCount > 0) {
            $this->CurrentCount--;

            return Task::fromResult(true);
        }
        if ($timeout === 0) {
            return Task::fromResult(false);
        }
        $task = Task::pending();
        $this->waiting[] = $task;
        $token?->register(function () use ($task): void {
            $this->forget($task);
            $task->fail(new TaskCanceledException());
        });
        if ($timeout > 0) {
            EventLoop::delay($timeout / 1000, function () use ($task): void {
                $this->forget($task);
                $task->succeed(false);
            });
        }

        return $task;
    }

    /** Waits (the other tasks run meanwhile) until it lets the code in. */
    public function wait(int|CancellationToken|null $millisecondsTimeout = null, ?CancellationToken $cancellationToken = null): bool
    {
        return (bool) Task::await($this->waitAsync($millisecondsTimeout, $cancellationToken));
    }

    /** Lets $releaseCount more in; the count before. */
    public function release(int $releaseCount = 1): int
    {
        if ($this->maxCount !== null && $this->CurrentCount + $releaseCount > $this->maxCount) {
            throw new SemaphoreFullException('Adding the specified count to the semaphore would cause it to exceed its maximum count.');
        }
        $before = $this->CurrentCount;
        for ($i = 0; $i < $releaseCount; $i++) {
            $next = array_shift($this->waiting);
            if ($next === null) {
                $this->CurrentCount++;
            } else {
                EventLoop::defer(static fn () => $next->succeed(true));
            }
        }

        return $before;
    }

    public function dispose(): void
    {
    }

    /** @param Task<mixed> $task */
    private function forget(Task $task): void
    {
        $this->waiting = array_values(array_filter($this->waiting, static fn (Task $t): bool => $t !== $task));
    }
}
