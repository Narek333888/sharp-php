<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Channels;

use SharpPhp\Runtime\AsyncSequence;
use SharpPhp\Runtime\System\Collections\Generic\IAsyncEnumerable;
use SharpPhp\Runtime\System\Threading\Tasks\Task;

/**
 * System.Threading.Channels.ChannelReader<T>
 *
 * @template T
 */
final class ChannelReader
{
    /** The number of items waiting. */
    public int $Count {
        get => count($this->state->items);
    }

    public bool $CanCount {
        get => true;
    }

    /**
     * Completes when the channel is complete and empty.
     *
     * @var Task<mixed>
     * @sharp-var Task
     */
    public Task $Completion {
        get => $this->state->completion;
    }

    /** @internal */
    public function __construct(private readonly ChannelState $state)
    {
    }

    /**
     * Takes an item, if there is one.
     *
     * @param-out T|null $item
     */
    public function tryRead(mixed &$item): bool
    {
        if ($this->state->items === []) {
            $item = null;

            return false;
        }
        /** @var T $first */
        $first = array_shift($this->state->items);
        $item = $first;
        $this->state->wakeWriters();
        if ($this->state->completed && $this->state->items === []) {
            $this->state->wakeReaders();
        }

        return true;
    }

    /**
     * Takes an item, if there is one, without removing it.
     *
     * @param-out T|null $item
     */
    public function tryPeek(mixed &$item): bool
    {
        /** @var T|null $first */
        $first = $this->state->items[0] ?? null;
        $item = $first;

        return $this->state->items !== [];
    }

    /**
     * True when there is an item to read, false once the channel is complete and empty.
     *
     * @return Task<mixed>
     * @sharp-return ValueTask<bool>
     */
    public function waitToReadAsync(mixed $cancellationToken = null): Task
    {
        return Task::async(function (): bool {
            while ($this->state->items === [] && !$this->state->completed) {
                $item = Task::pending();
                $this->state->readers[] = $item;
                Task::await($item);
            }
            if ($this->state->items === [] && $this->state->error !== null) {
                throw $this->state->error;
            }

            return $this->state->items !== [];
        });
    }

    /**
     * Takes an item, waiting for one; ChannelClosedException when the channel is complete and empty.
     *
     * @return Task<mixed>
     * @sharp-return ValueTask<T>
     */
    public function readAsync(mixed $cancellationToken = null): Task
    {
        return Task::async(function (): mixed {
            if (!Task::await($this->waitToReadAsync()) || !$this->tryRead($item)) {
                throw new ChannelClosedException();
            }

            return $item;
        });
    }

    /**
     * Every item, as it comes, until the channel is complete.
     *
     * @return IAsyncEnumerable<T>
     */
    public function readAllAsync(mixed $cancellationToken = null): IAsyncEnumerable
    {
        return new AsyncSequence(function (): \Generator {
            while (Task::await($this->waitToReadAsync())) {
                while ($this->tryRead($item)) {
                    yield $item;
                }
            }
        });
    }
}
