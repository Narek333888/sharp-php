<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Channels;

/**
 * System.Threading.Channels.ChannelClosedException
 */
class ChannelClosedException extends \SharpPhp\Runtime\System\InvalidOperationException
{
    protected const ?string DEFAULT_MESSAGE = 'The channel has been closed.';
}
