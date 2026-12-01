<?php

declare(strict_types=1);

namespace SharpPhp\Runtime;

use SharpPhp\Runtime\System\Collections\Generic\IAsyncEnumerator;
use SharpPhp\Runtime\System\Threading\Tasks\Task;

/**
 * The IAsyncEnumerator<T> of an async iterator.
 *
 * @internal
 * @template T
 * @implements IAsyncEnumerator<T>
 */
final class AsyncEnumerator implements IAsyncEnumerator
{
    private bool $started = false;

    /** @var T */
    public mixed $Current {
        get => $this->generator?->current() ?? throw new System\InvalidOperationException('Enumeration has not started. Call MoveNext.');
    }

    /** @param \Generator<mixed, T>|null $generator */
    public function __construct(private ?\Generator $generator)
    {
    }

    public function moveNextAsync(): Task
    {
        /** @var Task<bool> */
        return Task::async(function (): bool {
            if ($this->generator === null) {
                return false;
            }
            if ($this->started) {
                $this->generator->next();
            }
            $this->started = true;

            return $this->generator->valid();
        });
    }

    public function disposeAsync(): Task
    {
        $this->generator = null;

        return Task::fromResult(null);
    }
}
