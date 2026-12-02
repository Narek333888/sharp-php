<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Security\Cryptography;

/**
 * System.Security.Cryptography.HashAlgorithmName: HashAlgorithmName.SHA256
 *
 * @sharp-struct
 */
final class HashAlgorithmName
{
    public function __construct(public readonly string $Name = '')
    {
    }

    /** @sharp-property */
    public static function getSHA256(): self
    {
        return new self('SHA256');
    }

    /** @sharp-property */
    public static function getSHA1(): self
    {
        return new self('SHA1');
    }

    /** @sharp-property */
    public static function getSHA384(): self
    {
        return new self('SHA384');
    }

    /** @sharp-property */
    public static function getSHA512(): self
    {
        return new self('SHA512');
    }

    /** @sharp-property */
    public static function getMD5(): self
    {
        return new self('MD5');
    }

    public function toString(): string
    {
        return $this->Name;
    }
}
