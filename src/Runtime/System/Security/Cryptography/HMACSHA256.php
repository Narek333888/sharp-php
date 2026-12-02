<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Security\Cryptography;

use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\IO\Stream;

/**
 * System.Security.Cryptography.HMACSHA256: a sha256 HMAC, a hash that needs a key.
 *
 *   byte[] mac = HMACSHA256.HashData(key, Encoding.UTF8.GetBytes(message));
 */
final class HMACSHA256 extends HashAlgorithm
{
    /**
     * @var Array_<int>
     * @sharp-var byte[]
     */
    public Array_ $Key;

    /**
     * @param Array_<int>|null $key
     * @sharp-param byte[] $key
     */
    public function __construct(?Array_ $key = null)
    {
        $this->Key = $key ?? RandomNumberGenerator::getBytes(64);
        parent::__construct('sha256', HashAlgorithm::text($this->Key));
    }

    /**
     * The HMAC of the bytes, or of what a stream has left.
     *
     * @param Array_<int> $key
     * @sharp-param byte[] $key
     * @param Array_<int>|Stream $source
     * @return Array_<int>
     * @sharp-return byte[]
     */
    public static function hashData(Array_ $key, Array_|Stream $source): Array_
    {
        return Array_::bytes(hash_hmac('sha256', $source instanceof Stream ? $source->rest() : HashAlgorithm::text($source), HashAlgorithm::text($key), true));
    }
}
