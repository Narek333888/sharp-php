<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Channels;

/**
 * System.Threading.Channels.Channel: a queue between tasks, which writers add to and readers wait on.
 *
 *   var channel = Channel.CreateUnbounded<int>();
 *   await channel.Writer.WriteAsync(1);
 *   channel.Writer.Complete();
 *   await foreach (var item in channel.Reader.ReadAllAsync()) ...
 *
 * @template T
 */
class Channel
{
    /** @var ChannelReader<T> */
    public readonly ChannelReader $Reader;

    /** @var ChannelWriter<T> */
    public readonly ChannelWriter $Writer;

    protected function __construct(?int $capacity)
    {
        $state = new ChannelState($capacity);
        $this->Reader = new ChannelReader($state);
        $this->Writer = new ChannelWriter($state);
    }

    /**
     * A channel of any length.
     *
     * @sharp-template TItem
     * @return Channel<mixed>
     * @sharp-return Channel<TItem>
     */
    public static function createUnbounded(mixed $options = null): self
    {
        return new self(null);
    }

    /**
     * A channel of up to $capacity items: writers wait while it is full.
     *
     * @sharp-template TItem
     * @return Channel<mixed>
     * @sharp-return Channel<TItem>
     */
    public static function createBounded(int|BoundedChannelOptions $capacity): self
    {
        return new self($capacity instanceof BoundedChannelOptions ? $capacity->Capacity : $capacity);
    }
}
