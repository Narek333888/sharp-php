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

    /** Sets a variable of the process; null removes it. */
    public static function setEnvironmentVariable(string $variable, ?string $value): void
    {
        putenv($value === null || $value === '' ? $variable : "$variable=$value");
    }

    /**
     * The number of processors.
     *
     * @sharp-property
     */
    public static function getProcessorCount(): int
    {
        $count = match (PHP_OS_FAMILY) {
            'Windows' => getenv('NUMBER_OF_PROCESSORS'),
            'Darwin', 'BSD' => function_exists('shell_exec') ? shell_exec('sysctl -n hw.ncpu 2>/dev/null') : null,
            default => function_exists('shell_exec') ? shell_exec('nproc 2>/dev/null') : null,
        };

        return max(1, (int) trim((string) $count));
    }

    /**
     * The name of the computer.
     *
     * @sharp-property
     */
    public static function getMachineName(): string
    {
        return (string) gethostname();
    }

    /**
     * The name of the user that the process runs as.
     *
     * @sharp-property
     */
    public static function getUserName(): string
    {
        return get_current_user();
    }

    /**
     * The working directory.
     *
     * @sharp-property
     */
    public static function getCurrentDirectory(): string
    {
        return (string) getcwd();
    }

    /** @sharp-property */
    public static function setCurrentDirectory(string $value): void
    {
        IO\Directory::setCurrentDirectory($value);
    }

    /**
     * The code the program exits with when Main returns no number; 0 until set.
     *
     * @sharp-property
     */
    public static function getExitCode(): int
    {
        return self::$exitCode;
    }

    /** @sharp-property */
    public static function setExitCode(int $value): void
    {
        self::$exitCode = $value;
    }

    private static int $exitCode = 0;

    /**
     * Milliseconds since an arbitrary start.
     *
     * @sharp-property
     */
    public static function getTickCount64(): int
    {
        return intdiv(hrtime(true), 1_000_000);
    }

    /**
     * The number of the process.
     *
     * @sharp-property
     */
    public static function getProcessId(): int
    {
        return (int) getmypid();
    }

    /**
     * Whether integers have 64 bits.
     *
     * @sharp-property
     */
    public static function getIs64BitProcess(): bool
    {
        return PHP_INT_SIZE === 8;
    }

    /**
     * The command line, with the program first.
     *
     * @return Array_<string>
     * @sharp-return string[]
     */
    public static function getCommandLineArgs(): Array_
    {
        $args = $_SERVER['argv'] ?? [];

        return new Array_(is_array($args) ? array_values(array_map(\SharpPhp\Runtime\Op::str(...), $args)) : [], 'string');
    }
}
