<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Threading;

/**
 * System.Threading.Volatile: reads and writes that other threads see; SharpPHP runs on one thread.
 */
final class Volatile
{
    /**
     * @template T
     * @param T $location
     * @return T
     */
    public static function read(mixed &$location): mixed
    {
        return $location;
    }

    /**
     * @template T
     * @param T $location
     * @param T $value
     * @param-out T $location
     */
    public static function write(mixed &$location, mixed $value): void
    {
        $location = $value;
    }
}
