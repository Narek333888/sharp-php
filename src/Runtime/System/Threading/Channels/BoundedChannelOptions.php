<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading\Channels;

/**
 * System.Threading.Channels.BoundedChannelOptions
 */
final class BoundedChannelOptions
{
    public bool $SingleReader = false;

    public bool $SingleWriter = false;

    public function __construct(public int $Capacity)
    {
    }
}
