<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Tasks;

/**
 * System.Threading.Tasks.TaskFactory (Task.Factory): StartNew runs an action or function as a task, as Task.Run does;
 * ContinueWhenAll and ContinueWhenAny run a continuation after tasks.
 */
final class TaskFactory
{
    /**
     * @template TResult
     * @param \Closure(): TResult|\Closure(mixed): TResult $function
     * @return Task<mixed>
     * @sharp-return Task<TResult>
     */
    public function startNew(\Closure $function, mixed $stateOrToken = null, mixed $more = null, mixed $options = null, mixed $scheduler = null): Task
    {
        $task = new Task($function, $stateOrToken);
        $task->start();

        return $task;
    }

    /**
     * Runs $continuation(tasks) when all the tasks have finished.
     *
     * @param Task<mixed>[]|\SharpPhp\Runtime\System\Array_<Task<mixed>> $tasks
     * @sharp-param Task[] $tasks
     * @return Task<mixed>
     */
    public function continueWhenAll(mixed $tasks, \Closure $continuation, mixed $more = null): Task
    {
        $all = Task::whenAll($tasks);

        return $all->continueWith(static fn () => $continuation($tasks));
    }

    /**
     * Runs $continuation(task) when the first of the tasks has finished.
     *
     * @param Task<mixed>[]|\SharpPhp\Runtime\System\Array_<Task<mixed>> $tasks
     * @sharp-param Task[] $tasks
     * @return Task<mixed>
     */
    public function continueWhenAny(mixed $tasks, \Closure $continuation, mixed $more = null): Task
    {
        return Task::whenAny($tasks)->continueWith(static fn (Task $first) => $continuation($first->Result));
    }
}
