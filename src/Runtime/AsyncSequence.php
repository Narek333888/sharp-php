<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

use SharpPhp\Runtime\System\Collections\Generic\IAsyncEnumerable;
use SharpPhp\Runtime\System\Collections\Generic\IAsyncEnumerator;
use SharpPhp\Runtime\System\Threading\Tasks\Task;

/**
 * What an async iterator returns. Its body is a generator that runs in the task that enumerates it, so awaiting in it
 * suspends that task.
 *
 * @internal
 * @template T
 * @implements IAsyncEnumerable<T>
 */
final class AsyncSequence implements IAsyncEnumerable
{
    /** @param \Closure(): \Generator<mixed, T> $body */
    public function __construct(private readonly \Closure $body)
    {
    }

    /**
     * What PHP's foreach goes through for "await foreach".
     *
     * @param IAsyncEnumerable<mixed>|null $source
     * @return \Generator<mixed, mixed>
     */
    public static function iterate(?IAsyncEnumerable $source): \Generator
    {
        if ($source instanceof self) {
            return ($source->body)();
        }

        return self::steps(($source ?? throw new System\NullReferenceException())->getAsyncEnumerator());
    }

    /**
     * @param IAsyncEnumerator<mixed> $enumerator
     * @return \Generator<int, mixed>
     */
    private static function steps(IAsyncEnumerator $enumerator): \Generator
    {
        try {
            while (Task::await($enumerator->moveNextAsync())) {
                yield $enumerator->Current;
            }
        } finally {
            Task::await($enumerator->disposeAsync());
        }
    }

    public function getAsyncEnumerator(): IAsyncEnumerator
    {
        return new AsyncEnumerator(($this->body)());
    }
}
