<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Channels;

use SharpPhp\Runtime\EventLoop;
use SharpPhp\Runtime\System\Threading\Tasks\Task;

/**
 * The items and the waiting tasks of a channel.
 *
 * @internal
 */
final class ChannelState
{
    /** @var list<mixed> */
    public array $items = [];

    public bool $completed = false;

    public ?\Throwable $error = null;

    /** @var list<Task<mixed>> readers waiting for an item */
    public array $readers = [];

    /** @var list<Task<mixed>> writers waiting for room */
    public array $writers = [];

    /** @var Task<mixed> */
    public Task $completion;

    public function __construct(public readonly ?int $capacity)
    {
        $this->completion = Task::pending();
    }

    public function wakeReaders(): void
    {
        $readers = $this->readers;
        $this->readers = [];
        foreach ($readers as $reader) {
            EventLoop::defer(static fn () => $reader->succeed(null));
        }
        if ($this->completed && $this->items === []) {
            $this->error !== null ? $this->completion->fail($this->error) : $this->completion->succeed(null);
        }
    }

    public function wakeWriters(): void
    {
        $writers = $this->writers;
        $this->writers = [];
        foreach ($writers as $writer) {
            EventLoop::defer(static fn () => $writer->succeed(null));
        }
    }
}
