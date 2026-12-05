<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Tasks;

use SharpPhp\Runtime\System\InvalidOperationException;

/**
 * System.Threading.Tasks.TaskCompletionSource<TResult>: a task that code completes when it decides to.
 *
 *   var done = new TaskCompletionSource<int>();
 *   button.Clicked += (s, e) => done.TrySetResult(1);
 *   int result = await done.Task;
 *
 * @template TResult
 */
final class TaskCompletionSource
{
    /**
     * @var Task<mixed>
     * @sharp-var Task<TResult>
     */
    public readonly Task $Task;

    /**
     * What the creator passed: (state) or (state, options).
     *
     * Its Task has it in .NET.
     *
     * @sharp-hidden
     */
    public readonly mixed $AsyncState;

    public function __construct(mixed $state = null, mixed $creationOptions = null)
    {
        $this->Task = Task::pending();
        // TaskCreationOptions.RunContinuationsAsynchronously: continuations run on the event loop anyway.
        $this->AsyncState = $creationOptions === null && !is_object($state) || !$state instanceof \UnitEnum ? $state : null;
    }

    /** @param TResult $result */
    public function setResult(mixed $result = null): void
    {
        if (!$this->trySetResult($result)) {
            throw self::completed();
        }
    }

    /** @param TResult $result */
    public function trySetResult(mixed $result = null): bool
    {
        if ($this->Task->IsCompleted) {
            return false;
        }
        $this->Task->succeed($result);

        return true;
    }

    public function setException(\Throwable $exception): void
    {
        if (!$this->trySetException($exception)) {
            throw self::completed();
        }
    }

    public function trySetException(\Throwable $exception): bool
    {
        if ($this->Task->IsCompleted) {
            return false;
        }
        $this->Task->fail($exception);

        return true;
    }

    public function setCanceled(mixed $cancellationToken = null): void
    {
        if (!$this->trySetCanceled()) {
            throw self::completed();
        }
    }

    public function trySetCanceled(mixed $cancellationToken = null): bool
    {
        return $this->trySetException(new TaskCanceledException());
    }

    /**
     * Completes the task as $completedTask completed (its result, exception or cancellation).
     *
     * @param Task<TResult> $completedTask
     */
    public function setFromTask(Task $completedTask): void
    {
        if (!$this->trySetFromTask($completedTask)) {
            throw self::completed();
        }
    }

    /** @param Task<TResult> $completedTask */
    public function trySetFromTask(Task $completedTask): bool
    {
        if (!$completedTask->IsCompleted) {
            throw new \SharpPhp\Runtime\System\ArgumentException('The provided task must have already completed.', 'completedTask');
        }
        if ($this->Task->IsCompleted) {
            return false;
        }
        try {
            $this->Task->succeed(Task::await($completedTask));
        } catch (\Throwable $e) {
            $this->Task->fail($e);
        }

        return true;
    }

    private static function completed(): InvalidOperationException
    {
        return new InvalidOperationException('An attempt was made to transition a task to a final state when it had already completed.');
    }
}
