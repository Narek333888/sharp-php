<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Security\Cryptography;

use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\IO\Stream;

/**
 * System.Security.Cryptography.SHA512: the sha512 hash (512 bits).
 *
 *   byte[] hash = SHA512.HashData(Encoding.UTF8.GetBytes(text));
 */
final class SHA512 extends HashAlgorithm
{
    public const int HashSizeInBits = 512;

    public const int HashSizeInBytes = 64;

    public function __construct()
    {
        parent::__construct('sha512');
    }

    /** A new one. */
    public static function create(): self
    {
        return new self();
    }

    /**
     * The hash of the bytes, or of what a stream has left.
     *
     * @param Array_<int>|Stream $source
     * @return Array_<int>
     * @sharp-return byte[]
     */
    public static function hashData(Array_|Stream $source): Array_
    {
        return Array_::bytes(hash('sha512', $source instanceof Stream ? $source->rest() : HashAlgorithm::text($source), true));
    }
}
