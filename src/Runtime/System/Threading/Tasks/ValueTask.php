<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Tasks;

/**
 * System.Threading.Tasks.ValueTask: a Task, as SharpPHP has no reason to tell them apart.
 *
 * @template TResult
 * @extends Task<TResult>
 */
final class ValueTask extends Task
{
    /**
     * new ValueTask<int>(5): completed with a result; new ValueTask(task): completes as the task does.
     *
     * @param TResult|Task<TResult> $result
     * @sharp-overload fn(TResult $result)
     * @sharp-overload fn(Task $task)
     */
    public function __construct(mixed $result = null)
    {
        parent::__construct();
        if ($result instanceof Task) {
            $result->continueWith(function (Task $done): void {
                try {
                    $this->succeed(Task::await($done));
                } catch (\Throwable $e) {
                    $this->fail($e);
                }
            });

            return;
        }
        $this->succeed($result);
    }

    /**
     * The ValueTask as a Task.
     *
     * @return Task<TResult>
     */
    public function asTask(): Task
    {
        return $this;
    }

    /**
     * The same ValueTask, which may be awaited more than once.
     *
     * @return self<TResult>
     */
    public function preserve(): self
    {
        return $this;
    }
}
