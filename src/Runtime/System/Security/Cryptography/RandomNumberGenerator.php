<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Security\Cryptography;

use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\IDisposable;

/**
 * System.Security.Cryptography.RandomNumberGenerator: numbers for keys and tokens (PHP's random_bytes and random_int).
 */
final class RandomNumberGenerator implements IDisposable
{
    /** A new one. */
    public static function create(): self
    {
        return new self();
    }

    /**
     * That many random bytes.
     *
     * @return Array_<int>
     * @sharp-return byte[]
     */
    public static function getBytes(int $count): Array_
    {
        return Array_::bytes($count > 0 ? random_bytes($count) : '');
    }

    /** A random int from $fromInclusive to $toExclusive (or from 0). */
    public static function getInt32(int $fromInclusive, ?int $toExclusive = null): int
    {
        [$from, $to] = $toExclusive === null ? [0, $fromInclusive] : [$fromInclusive, $toExclusive];

        return random_int($from, $to - 1);
    }

    /** A random string of the characters given. */
    public static function getString(string $choices, int $length): string
    {
        $chars = mb_str_split($choices);
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $chars[random_int(0, count($chars) - 1)];
        }

        return $out;
    }

    /** A random hexadecimal string. */
    public static function getHexString(int $stringLength, bool $lowercase = false): string
    {
        $hex = substr(bin2hex(random_bytes(max(1, intdiv($stringLength + 1, 2)))), 0, max(0, $stringLength));

        return $lowercase ? $hex : strtoupper($hex);
    }

    /**
     * Fills the array with random bytes.
     *
     * @param Array_<int> $data
     * @sharp-param byte[] $data
     */
    public static function fill(Array_ $data): void
    {
        foreach (self::getBytes(count($data->items))->items as $i => $byte) {
            $data->items[$i] = $byte;
        }
    }

    /**
     * Fills the array with random bytes.
     *
     * @param Array_<int> $data
     * @sharp-param byte[] $data
     */
    public function getNonZeroBytes(Array_ $data): void
    {
        foreach (array_keys($data->items) as $i) {
            $data->items[$i] = random_int(1, 255);
        }
    }

    /**
     * Whether two byte arrays are equal, in a time that does not depend on where they differ.
     *
     * CryptographicOperations.FixedTimeEquals in .NET.
     *
     * @sharp-hidden
     */
    public static function fixedTimeEquals(mixed $left, mixed $right): bool
    {
        $text = static fn(mixed $bytes): string => $bytes instanceof Array_ ? HashAlgorithm::text($bytes) : '';

        return hash_equals($text($left), $text($right));
    }

    public function dispose(): void {}
}
