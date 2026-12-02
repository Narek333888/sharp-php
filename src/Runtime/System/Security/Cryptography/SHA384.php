<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Security\Cryptography;

use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\IO\Stream;

/**
 * System.Security.Cryptography.SHA384: the sha384 hash (384 bits).
 *
 *   byte[] hash = SHA384.HashData(Encoding.UTF8.GetBytes(text));
 */
final class SHA384 extends HashAlgorithm
{
    public const int HashSizeInBits = 384;

    public const int HashSizeInBytes = 48;

    public function __construct()
    {
        parent::__construct('sha384');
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
        return Array_::bytes(hash('sha384', $source instanceof Stream ? $source->rest() : HashAlgorithm::text($source), true));
    }
}
