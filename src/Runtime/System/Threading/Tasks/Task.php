<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Tasks;

use SharpPhp\Runtime\EventLoop;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\Threading\CancellationToken;

/**
 * System.Threading.Tasks.Task and Task<T>: an operation that completes later.
 *
 *   static async Task<string> LoadAsync(HttpClient http, string url) => await http.GetStringAsync(url);
 *
 *   var pages = await Task.WhenAll(urls.Select(u => LoadAsync(http, u)));   // in parallel
 *   await Task.Delay(500);
 *
 * Async methods run in PHP Fibers on SharpPHP's event loop: while one awaits a timer or the network,
 * the others go on. It is one thread, like JavaScript: waiting overlaps, CPU work does not.
 *
 * @template T
 */
class Task implements \SharpPhp\Runtime\System\IDisposable
{
    /**
     * A task that has already completed.
     *
     * @var Task<mixed>
     */
    public static Task $CompletedTask;

    private const PENDING = 0;
    private const SUCCEEDED = 1;
    private const FAULTED = 2;

    private int $state = self::PENDING;

    /** @var T|null */
    private mixed $result = null;

    private ?\Throwable $error = null;

    /** @var list<\Throwable> every exception of a faulted task (WhenAll gathers those of all its tasks) */
    private array $errors = [];

    private ?\SharpPhp\Runtime\System\AggregateException $aggregate = null;

    /** @var list<\Closure(): void> */
    private array $continuations = [];

    /** What new Task(action) runs when started; null for tasks that other code completes. */
    private ?\Closure $body = null;

    private bool $started = false;

    /** Whether it is an async method's (WaitingForActivation while it runs). */
    private bool $promise = true;

    private mixed $asyncState = null;

    private int $options = 0;

    private ?int $id = null;

    private static int $lastId = 0;

    /** @var Task<mixed>|null the task whose body is running */
    private static ?Task $running = null;

    /**
     * new Task(action), new Task(action, state), new Task<TResult>(function), with a CancellationToken and
     * TaskCreationOptions: a task that runs when started (Start()).
     *
     * @param (\Closure(): T)|(\Closure(mixed): T)|null $action
     * @sharp-overload fn(\Closure(): void $action)
     * @sharp-overload fn(\Closure(): void $action, CancellationToken $cancellationToken)
     * @sharp-overload fn(\Closure(): void $action, TaskCreationOptions $creationOptions)
     * @sharp-overload fn(\Closure(mixed): void $action, mixed $state)
     * @sharp-overload fn(\Closure(mixed): void $action, mixed $state, CancellationToken $cancellationToken)
     */
    public function __construct(?\Closure $action = null, mixed $stateOrToken = null, mixed $options = null)
    {
        if ($action === null) {
            return;
        }
        $this->promise = false;
        if ($stateOrToken instanceof TaskCreationOptions) {
            [$stateOrToken, $options] = [null, $stateOrToken];
        }
        $this->options = $options instanceof TaskCreationOptions ? $options->value : 0;
        if ($stateOrToken instanceof CancellationToken) {
            $stateOrToken->register(function (): void {
                if (!$this->started) {
                    $this->started = true;
                    $this->fail(new TaskCanceledException());
                }
            });
        } elseif ((new \ReflectionFunction($action))->getNumberOfParameters() > 0) {
            $this->asyncState = $stateOrToken;
        }
        $state = $this->asyncState;
        $this->body = (new \ReflectionFunction($action))->getNumberOfParameters() > 0 ? static fn() => $action($state) : $action;
    }

    /** A number of its own, given at first use (from 1), as .NET's Task.Id. */
    public int $Id {
        get => $this->id ??= ++self::$lastId;
    }

    /**
     * The Id of the task whose code is running, or null outside a task.
     *
     * @sharp-property
     */
    public static function getCurrentId(): ?int
    {
        return self::$running?->Id;
    }

    /** Where the task is: Created, WaitingForActivation, Running, RanToCompletion, Canceled, Faulted. */
    public TaskStatus $Status {
        get => match (true) {
            $this->state === self::SUCCEEDED => TaskStatus::RanToCompletion,
            $this->IsCanceled => TaskStatus::Canceled,
            $this->state === self::FAULTED => TaskStatus::Faulted,
            $this->body !== null && !$this->started => TaskStatus::Created,
            $this->promise => TaskStatus::WaitingForActivation,
            self::$running === $this => TaskStatus::Running,
            default => TaskStatus::WaitingToRun,
        };
    }

    /** The state object given to new Task(action, state), or null. */
    public mixed $AsyncState {
        get => $this->asyncState;
    }

    public TaskCreationOptions $CreationOptions {
        get => TaskCreationOptions::from($this->options);
    }

    /**
     * Task.Factory: StartNew, ContinueWhenAll, ContinueWhenAny.
     *
     * @sharp-property
     */
    public static function getFactory(): TaskFactory
    {
        return new TaskFactory();
    }

    /** Starts a task made with new Task(action): it runs as Task.Run's do. */
    public function start(mixed $scheduler = null): void
    {
        if ($this->body === null || $this->started) {
            throw new \SharpPhp\Runtime\System\InvalidOperationException(match (true) {
                $this->body === null => 'Start may not be called on a promise-style task.',
                $this->IsCompleted => 'Start may not be called on a task that has completed.',
                default => 'Start may not be called on a task that was already started.',
            });
        }
        $this->started = true;
        $body = $this->body;
        EventLoop::defer(fn() => EventLoop::start(fn() => $this->runBody($body)));
    }

    /** Runs a task made with new Task(action) now, until it has finished. */
    public function runSynchronously(mixed $scheduler = null): void
    {
        if ($this->body === null || $this->started) {
            throw new \SharpPhp\Runtime\System\InvalidOperationException('RunSynchronously may not be called on a task that was already started.');
        }
        $this->started = true;
        $body = $this->body;
        EventLoop::start(fn() => $this->runBody($body));
        self::await($this->IsCompleted ? $this : $this->continueWith(static fn() => null));
    }

    /**
     * A task that runs $continuation(this task) when this one has finished (or is canceled when $options say it
     * should not run); its result is what the continuation returns.
     *
     * @template TNewResult
     * @param \Closure(Task<T>): TNewResult|\Closure(Task<T>, mixed): TNewResult $continuation
     * @return Task<mixed>
     * @sharp-return Task<TNewResult>
     */
    public function continueWith(\Closure $continuation, mixed $stateOrOptions = null, mixed $options = null, mixed $more = null, mixed $scheduler = null): self
    {
        $flags = 0;
        foreach ([$stateOrOptions, $options, $more] as $argument) {
            if ($argument instanceof TaskContinuationOptions) {
                $flags = $argument->value;
            }
        }
        $state = $stateOrOptions instanceof TaskContinuationOptions || $stateOrOptions instanceof CancellationToken ? null : $stateOrOptions;
        $next = new self();
        $next->promise = false;
        $next->started = true;
        $next->asyncState = $state;
        $this->onComplete(function () use ($next, $continuation, $flags, $state): void {
            $skip = ($flags & TaskContinuationOptions::NotOnRanToCompletion && $this->state === self::SUCCEEDED)
                || ($flags & TaskContinuationOptions::NotOnFaulted && $this->IsFaulted)
                || ($flags & TaskContinuationOptions::NotOnCanceled && $this->IsCanceled);
            if ($skip) {
                $next->fail(new TaskCanceledException());

                return;
            }
            $takesState = (new \ReflectionFunction($continuation))->getNumberOfParameters() > 1;
            EventLoop::defer(fn() => EventLoop::start(fn() => $next->runBody(fn() => $takesState ? $continuation($this, $state) : $continuation($this))));
        });

        return $next;
    }

    /**
     * task.GetAwaiter().GetResult(): the result, or the exception itself.
     *
     * @return TaskAwaiter<T>
     */
    public function getAwaiter(): TaskAwaiter
    {
        return new TaskAwaiter($this);
    }

    /**
     * A task that completes as this one does, or fails with TimeoutException after $timeout, or is canceled by the
     * token, whatever comes first.
     *
     * @sharp-overload fn(\SharpPhp\Runtime\System\TimeSpan $timeout)
     * @sharp-overload fn(CancellationToken $cancellationToken)
     * @sharp-overload fn(\SharpPhp\Runtime\System\TimeSpan $timeout, CancellationToken $cancellationToken)
     * @return Task<T>
     */
    public function waitAsync(mixed $timeoutOrToken, ?CancellationToken $cancellationToken = null): self
    {
        $token = $timeoutOrToken instanceof CancellationToken ? $timeoutOrToken : $cancellationToken;
        $timeout = $timeoutOrToken instanceof \SharpPhp\Runtime\System\TimeSpan ? $timeoutOrToken->TotalMilliseconds : null;
        /** @var Task<T> $result */
        $result = new self();
        $this->onComplete(function () use ($result): void {
            if ($this->error !== null) {
                $result->failWith($this->errors !== [] ? $this->errors : [$this->error]);
            } else {
                $result->succeed($this->result);
            }
        });
        $token?->register(static fn() => $result->fail(new TaskCanceledException()));
        if ($timeout !== null && $timeout >= 0 && $result->state === self::PENDING) {
            EventLoop::delay($timeout / 1000, static fn() => $result->fail(new \SharpPhp\Runtime\System\TimeoutException('The operation has timed out.')));
        }

        return $result;
    }

    /**
     * Waits for all the tasks; an AggregateException with the exceptions of every one that failed. With a timeout
     * (milliseconds or TimeSpan): whether they finished in time.
     *
     * @sharp-overload fn(Task ...$tasks)
     * @sharp-overload fn(Task[] $tasks, int $millisecondsTimeout)
     * @sharp-overload fn(Task[] $tasks, \SharpPhp\Runtime\System\TimeSpan $timeout)
     * @sharp-overload fn(Task[] $tasks, CancellationToken $cancellationToken)
     * @sharp-null-params IEnumerable tasks
     * @sharp-null-params tasks
     */
    public static function waitAll(mixed ...$tasks): bool
    {
        $limit = null;
        $last = end($tasks);
        if (count($tasks) === 2 && !$last instanceof self) {
            $limit = $last instanceof \SharpPhp\Runtime\System\TimeSpan ? $last->TotalMilliseconds : (is_int($last) ? $last : null);
            array_pop($tasks);
        }
        $all = self::taskList(array_values($tasks));
        $whenAll = self::whenAll($all);
        if ($limit !== null && $limit >= 0) {
            $deadline = self::delay((int) $limit);
            self::await(self::whenAny($whenAll, $deadline));
            if (!$whenAll->IsCompleted) {
                return false;
            }
        } else {
            EventLoop::runUntil(static fn(): bool => !$whenAll->isPending());
        }
        $errors = [];
        foreach ($all as $task) {
            array_push($errors, ...$task->errors);
        }
        if ($errors !== []) {
            throw new \SharpPhp\Runtime\System\AggregateException($errors);
        }

        return true;
    }

    /**
     * Waits for the first of the tasks to finish: its index (-1 after a timeout).
     *
     * @sharp-overload fn(Task ...$tasks)
     * @sharp-overload fn(Task[] $tasks, int $millisecondsTimeout)
     * @sharp-overload fn(Task[] $tasks, \SharpPhp\Runtime\System\TimeSpan $timeout)
     * @sharp-overload fn(Task[] $tasks, CancellationToken $cancellationToken)
     * @sharp-null-params tasks
     */
    public static function waitAny(mixed ...$tasks): int
    {
        $limit = null;
        $last = end($tasks);
        if (count($tasks) === 2 && !$last instanceof self) {
            $limit = $last instanceof \SharpPhp\Runtime\System\TimeSpan ? $last->TotalMilliseconds : (is_int($last) ? $last : null);
            array_pop($tasks);
        }
        $all = self::taskList(array_values($tasks));
        $candidates = $all;
        if ($limit !== null && $limit >= 0) {
            $candidates[] = self::delay((int) $limit);
        }
        $first = self::await(self::whenAny($candidates));
        $index = array_search($first, $all, true);

        return $index === false ? -1 : $index;
    }

    /**
     * A task canceled by the token.
     *
     * @return Task<mixed>
     */
    public static function fromCanceled(CancellationToken $cancellationToken): self
    {
        if (!$cancellationToken->IsCancellationRequested) {
            throw new ArgumentException("The cancellation token has not been canceled. (Parameter 'cancellationToken')");
        }
        $task = new self();
        $task->fail(new TaskCanceledException());

        return $task;
    }

    /**
     * The tasks as they finish, for await foreach: Task.WhenEach(tasks).
     *
     * @return \SharpPhp\Runtime\AsyncSequence<Task<mixed>>
     * @sharp-return \SharpPhp\Runtime\System\Collections\Generic\IAsyncEnumerable<Task>
     * @sharp-null-params IEnumerable tasks
     * @sharp-null-params tasks
     */
    public static function whenEach(mixed ...$tasks): \SharpPhp\Runtime\AsyncSequence
    {
        $all = self::taskList($tasks);

        return new \SharpPhp\Runtime\AsyncSequence(static function () use ($all): \Generator {
            $left = $all;
            while ($left !== []) {
                $done = self::await(self::whenAny($left));
                $left = array_values(array_filter($left, static fn(self $t): bool => $t !== $done));
                yield $done;
            }
        });
    }

    /** True once the task has finished, successfully or not. */
    public bool $IsCompleted {
        get => $this->state !== self::PENDING;
    }

    public bool $IsCompletedSuccessfully {
        get => $this->state === self::SUCCEEDED;
    }

    public bool $IsFaulted {
        get => $this->state === self::FAULTED && !$this->error instanceof \SharpPhp\Runtime\System\OperationCanceledException;
    }

    /** Ended by its CancellationToken (TaskCanceledException). */
    public bool $IsCanceled {
        get => $this->state === self::FAULTED && $this->error instanceof \SharpPhp\Runtime\System\OperationCanceledException;
    }

    /**
     * The exceptions that ended the task, in an AggregateException, as in .NET; null when it did not
     * fail (or was canceled).
     */
    public ?\SharpPhp\Runtime\System\AggregateException $Exception {
        get => $this->error === null || $this->IsCanceled ? null : ($this->aggregate ??= new \SharpPhp\Runtime\System\AggregateException($this->errors));
    }

    /**
     * The result; waits for it when the task is still running. A failed task throws an
     * AggregateException around its exceptions, as in .NET (await throws the exception itself).
     *
     * @var T
     */
    public mixed $Result {
        get => $this->waitFor();
    }

    /**
     * Runs $function as a task. The task's result is what it returns.
     *
     * @template TResult
     * @param \Closure(): TResult $function
     * @return Task<mixed>
     * @sharp-return Task<TResult>
     */
    public static function run(\Closure $function, ?CancellationToken $cancellationToken = null): self
    {
        $task = new self();
        $task->promise = false;
        $task->started = true;
        if ($cancellationToken?->IsCancellationRequested === true) {
            $task->fail(new TaskCanceledException());

            return $task;
        }
        EventLoop::defer(static fn() => EventLoop::start(static fn() => $task->runBody($function)));

        return $task;
    }

    /**
     * await Task.Yield(): lets the other tasks run, then goes on.
     *
     * @return Task<mixed>
     * @sharp-return Task
     */
    public static function yield(): self
    {
        $task = new self();
        EventLoop::defer(static fn() => $task->succeed(null));

        return $task;
    }

    /**
     * A task that completes after $milliseconds.
     *
     * @return Task<mixed>
     * @sharp-return Task
     */
    public static function delay(int $milliseconds, ?CancellationToken $cancellationToken = null): self
    {
        if ($milliseconds < -1) {
            throw new ArgumentException("The value needs to be either -1 (signifying an infinite timeout), 0 or a positive integer. (Parameter 'millisecondsDelay')");
        }
        $task = new self();
        // A canceled token ends the delay with TaskCanceledException; -1 (Timeout.Infinite) waits for that.
        $cancellationToken?->register(static fn() => $task->fail(new TaskCanceledException()));
        if ($milliseconds >= 0 && $task->state === self::PENDING) {
            EventLoop::delay($milliseconds / 1000, static fn() => $task->succeed(null));
        }

        return $task;
    }

    /**
     * A completed task with this result.
     *
     * @template TResult
     * @param TResult $result
     * @return Task<mixed>
     * @sharp-return Task<TResult>
     */
    public static function fromResult(mixed $result): self
    {
        $task = new self();
        $task->succeed($result);

        return $task;
    }

    /** @return Task<mixed> */
    public static function fromException(\Throwable $exception): self
    {
        $task = new self();
        $task->fail($exception);

        return $task;
    }

    /**
     * A task that completes when all the tasks have: its result is their results, in order. It fails
     * with the first exception, after all of them finished. Takes tasks, or one collection of tasks.
     *
     * @param mixed ...$tasks
     * @return Task<mixed>
     * @sharp-return Task<object[]>
     * @sharp-null-params IEnumerable tasks
     * @sharp-null-params tasks
     */
    public static function whenAll(mixed ...$tasks): self
    {
        $tasks = self::taskList($tasks);
        $all = new self();
        if ($tasks === []) {
            $all->succeed([]);

            return $all;
        }
        $remaining = count($tasks);
        foreach ($tasks as $task) {
            $task->onComplete(static function () use (&$remaining, $tasks, $all): void {
                if (--$remaining > 0) {
                    return;
                }
                // As .NET: the exceptions of every failed task; canceled only when none failed.
                $errors = [];
                $canceled = null;
                foreach ($tasks as $t) {
                    if ($t->error === null) {
                        continue;
                    }
                    if ($t->IsCanceled) {
                        $canceled ??= $t->error;
                    } else {
                        array_push($errors, ...$t->errors);
                    }
                }
                if ($errors !== []) {
                    $all->failWith($errors);
                } elseif ($canceled !== null) {
                    $all->fail($canceled);
                } else {
                    $all->succeed(new \SharpPhp\Runtime\System\Array_(array_map(static fn(self $t): mixed => $t->result, $tasks)));
                }
            });
        }

        return $all;
    }

    /**
     * A task that completes when the first of the tasks does; its result is that task.
     *
     * @param mixed ...$tasks
     * @return Task<mixed>
     * @sharp-return Task<Task>
     * @sharp-null-params IEnumerable tasks
     * @sharp-null-params tasks
     */
    public static function whenAny(mixed ...$tasks): self
    {
        $tasks = self::taskList($tasks);
        if ($tasks === []) {
            throw new ArgumentException("The tasks argument contains no tasks. (Parameter 'tasks')");
        }
        $any = new self();
        foreach ($tasks as $task) {
            $task->onComplete(static function () use ($task, $any): void {
                if ($any->state === self::PENDING) {
                    $any->succeed($task);
                }
            });
        }

        return $any;
    }

    /** Waits (blocking) until the task has finished; a failed task throws an AggregateException around its exceptions. */
    public function wait(): void
    {
        $this->waitFor();
    }

    /** @return T */
    private function waitFor(): mixed
    {
        try {
            /** @var T $result */
            $result = self::await($this);

            return $result;
        } catch (\Throwable) {
            throw new \SharpPhp\Runtime\System\AggregateException($this->errors);
        }
    }

    /** task.ToString(): "System.Threading.Tasks.Task", also for a Task<T> (without .NET's type argument). */
    public function toString(): string
    {
        return 'System.Threading.Tasks.Task';
    }

    /**
     * "await task": the task's result. In an async method the method is suspended until then;
     * elsewhere the event loop runs until the task completes.
     *
     * @internal the compiler emits it for await
     */
    public static function await(mixed $task): mixed
    {
        if (!$task instanceof self) {
            return $task;
        }
        if ($task->state === self::PENDING) {
            $fiber = EventLoop::currentAsyncFiber();
            if ($fiber !== null) {
                $task->onComplete(static fn() => EventLoop::defer(static fn() => $fiber->resume()));
                \Fiber::suspend();
            } else {
                EventLoop::runUntil(static fn(): bool => !$task->isPending());
            }
        }
        if ($task->error !== null) {
            throw $task->error;
        }

        return $task->result;
    }

    /**
     * Runs the body of an async method: synchronously until its first await, as in C#.
     *
     * @internal the compiler emits it for async methods and lambdas
     * @template TResult
     * @param \Closure(): TResult $body
     * @return Task<mixed>
     * @sharp-return Task<TResult>
     */
    public static function async(\Closure $body): self
    {
        $task = new self();
        EventLoop::start(static fn() => $task->runBody($body));

        return $task;
    }

    /**
     * @internal for SharpPHP runtime classes that complete tasks themselves (HttpClient)
     * @return Task<mixed>
     */
    public static function pending(): self
    {
        return new self();
    }

    /** @internal */
    public function succeed(mixed $result): void
    {
        if ($this->state === self::PENDING) {
            $this->state = self::SUCCEEDED;
            $this->result = $result;
            $this->completed();
        }
    }

    /** @internal */
    public function fail(\Throwable $error): void
    {
        $this->failWith([$error]);
    }

    /** @param non-empty-list<\Throwable> $errors */
    private function failWith(array $errors): void
    {
        if ($this->state === self::PENDING) {
            $this->state = self::FAULTED;
            $this->error = $errors[0];
            $this->errors = $errors;
            $this->completed();
        }
    }

    private function isPending(): bool
    {
        return $this->state === self::PENDING;
    }

    private function runBody(\Closure $body): void
    {
        $outer = self::$running;
        self::$running = $this;
        try {
            $this->succeed($body());
        } catch (\Throwable $e) {
            $this->fail($e);
        } finally {
            self::$running = $outer;
        }
    }

    private function onComplete(\Closure $continuation): void
    {
        if ($this->state !== self::PENDING) {
            $continuation();

            return;
        }
        $this->continuations[] = $continuation;
    }

    private function completed(): void
    {
        $continuations = $this->continuations;
        $this->continuations = [];
        foreach ($continuations as $continuation) {
            $continuation();
        }
    }

    /**
     * @param array<mixed> $arguments
     * @return list<self<mixed>>
     */
    private static function taskList(array $arguments): array
    {
        if (count($arguments) === 1 && !$arguments[0] instanceof self && is_iterable($arguments[0])) {
            $arguments = [...$arguments[0]];
        }
        $tasks = [];
        foreach ($arguments as $task) {
            if (!$task instanceof self) {
                throw new ArgumentException("The tasks argument included a null value or something that is not a task. (Parameter 'tasks')");
            }
            $tasks[] = $task;
        }

        return $tasks;
    }

    /**
     * task.ConfigureAwait(false): the task itself, as there is one thread and no context to come back to.
     *
     * @return Task<T>
     */
    public function configureAwait(mixed $continueOnCapturedContext): self
    {
        return $this;
    }

    /** As .NET's: nothing to release in PHP. */
    public function dispose(): void {}
}

Task::$CompletedTask = Task::fromResult(null);
