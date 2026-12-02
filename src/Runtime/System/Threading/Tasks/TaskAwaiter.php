<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Tasks;

/**
 * System.Runtime.CompilerServices.TaskAwaiter: task.GetAwaiter().GetResult() waits for the task and gives its result,
 * or throws its exception itself (not an AggregateException, unlike Result and Wait()).
 *
 * @template T
 * @sharp-struct
 */
final class TaskAwaiter
{
    /** @param Task<T> $task */
    public function __construct(private readonly Task $task)
    {
    }

    public bool $IsCompleted {
        get => $this->task->IsCompleted;
    }

    /** @return T */
    public function getResult(): mixed
    {
        /** @var T $result */
        $result = Task::await($this->task);

        return $result;
    }

    /** Runs $continuation when the task has finished. */
    public function onCompleted(\Closure $continuation): void
    {
        $this->task->continueWith(static fn () => $continuation());
    }

    public function unsafeOnCompleted(\Closure $continuation): void
    {
        $this->onCompleted($continuation);
    }
}
