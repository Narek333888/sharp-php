<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.Environment
 */
final class Environment
{
    public const string NewLine = PHP_EOL;

    public static function Exit(int $exitCode): never
    {
        exit($exitCode);
    }

    /** Environment.GetEnvironmentVariable("HOME"): its value (PHP's getenv()), or null when it is not set. */
    public static function getEnvironmentVariable(string $name): ?string
    {
        $value = getenv($name);

        return $value === false ? null : $value;
    }

    /**
     * Environment.TickCount: milliseconds since an arbitrary start (for measuring durations).
     *
     * @sharp-property
     */
    public static function getTickCount(): int
    {
        return (int) (hrtime(true) / 1_000_000);
    }
}
