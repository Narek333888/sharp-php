<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Channels;

/**
 * System.Threading.Channels.UnboundedChannelOptions
 */
final class UnboundedChannelOptions
{
    public bool $SingleReader = false;

    public bool $SingleWriter = false;
}
