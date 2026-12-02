<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.MemoryExtensions: "text".AsMemory() (arrays have AsSpan and AsMemory, spans their searching methods).
 */
final class MemoryExtensions
{
    /**
     * The characters of a string (or $length of them from $start on) as a ReadOnlyMemory<char>.
     *
     * @sharp-extension
     * @return ReadOnlyMemory<mixed>
     * @sharp-return ReadOnlyMemory<char>
     */
    public static function asMemory(?string $text, int $start = 0, ?int $length = null): ReadOnlyMemory
    {
        return ReadOnlyMemory::ofString($text ?? '', $start, $length);
    }
}
