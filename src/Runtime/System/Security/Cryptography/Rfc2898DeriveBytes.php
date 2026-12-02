<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Security\Cryptography;

use SharpPhp\Runtime\System\Array_;

/**
 * System.Security.Cryptography.Rfc2898DeriveBytes: keys from passwords (PBKDF2).
 */
final class Rfc2898DeriveBytes
{
    /**
     * Rfc2898DeriveBytes.Pbkdf2(password, salt, iterations, HashAlgorithmName.SHA256, 32)
     *
     * @param string|Array_<int> $password
     * @param Array_<int> $salt
     * @sharp-param byte[] $salt
     * @return Array_<int>
     * @sharp-return byte[]
     */
    public static function pbkdf2(string|Array_ $password, Array_ $salt, int $iterations, HashAlgorithmName $hashAlgorithm, int $outputLength): Array_
    {
        $secret = $password instanceof Array_ ? HashAlgorithm::text($password) : $password;

        $algorithm = strtolower($hashAlgorithm->Name);
        if (!in_array($algorithm, ['sha1', 'sha256', 'sha384', 'sha512', 'md5'], true) || $iterations < 1 || $outputLength < 0) {
            throw new \SharpPhp\Runtime\System\ArgumentOutOfRangeException('iterations');
        }

        return Array_::bytes(hash_pbkdf2($algorithm, $secret, HashAlgorithm::text($salt), $iterations, $outputLength, true));
    }
}
