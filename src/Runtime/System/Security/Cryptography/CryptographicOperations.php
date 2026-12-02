<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Security\Cryptography;

/**
 * System.Security.Cryptography.CryptographicOperations
 */
final class CryptographicOperations
{
    /** Whether two byte arrays are equal, in a time that does not depend on where they differ. */
    public static function fixedTimeEquals(mixed $left, mixed $right): bool
    {
        return RandomNumberGenerator::fixedTimeEquals($left, $right);
    }
}
