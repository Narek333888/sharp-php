<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Channels;

use SharpPhp\Runtime\System\Threading\Tasks\Task;

/**
 * System.Threading.Channels.ChannelWriter<T>
 *
 * @template T
 */
final class ChannelWriter
{
    /** @internal */
    public function __construct(private readonly ChannelState $state)
    {
    }

    /** Adds the item when there is room; false when there is none, or the channel is complete. */
    public function tryWrite(mixed $item): bool
    {
        if ($this->state->completed || ($this->state->capacity !== null && count($this->state->items) >= $this->state->capacity)) {
            return false;
        }
        $this->state->items[] = $item;
        $this->state->wakeReaders();

        return true;
    }

    /**
     * Adds the item, waiting for room.
     *
     * @return Task<mixed>
     * @sharp-return ValueTask
     */
    public function writeAsync(mixed $item, mixed $cancellationToken = null): Task
    {
        return Task::async(function () use ($item): mixed {
            while (!$this->tryWrite($item)) {
                if ($this->state->completed) {
                    throw new ChannelClosedException();
                }
                $room = Task::pending();
                $this->state->writers[] = $room;
                Task::await($room);
            }

            return null;
        });
    }

    /**
     * True when there is room, false once the channel is complete.
     *
     * @return Task<mixed>
     * @sharp-return ValueTask<bool>
     */
    public function waitToWriteAsync(mixed $cancellationToken = null): Task
    {
        return Task::async(function (): bool {
            while (!$this->state->completed && $this->state->capacity !== null && count($this->state->items) >= $this->state->capacity) {
                $room = Task::pending();
                $this->state->writers[] = $room;
                Task::await($room);
            }

            return !$this->state->completed;
        });
    }

    /** No more items: readers finish when they have read the ones there are. */
    public function complete(?\Throwable $error = null): void
    {
        if (!$this->tryComplete($error)) {
            throw new ChannelClosedException();
        }
    }

    public function tryComplete(?\Throwable $error = null): bool
    {
        if ($this->state->completed) {
            return false;
        }
        $this->state->completed = true;
        $this->state->error = $error;
        $this->state->wakeReaders();
        $this->state->wakeWriters();

        return true;
    }
}
