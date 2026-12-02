<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Security\Cryptography;

use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\IDisposable;
use SharpPhp\Runtime\System\IO\Stream;

/**
 * System.Security.Cryptography.HashAlgorithm: SHA256, SHA1, MD5, ...
 */
abstract class HashAlgorithm implements IDisposable
{
    /**
     * The hash of the last ComputeHash.
     *
     * @var Array_<int>|null
     * @sharp-var byte[]
     */
    public ?Array_ $Hash = null;

    public int $HashSize {
        get => strlen(hash($this->algorithm, '', true)) * 8;
    }

    public function __construct(private readonly string $algorithm, private readonly ?string $key = null)
    {
    }

    /**
     * The hash of the bytes, or of what a stream has left.
     *
     * @param Array_<int>|Stream $buffer
     * @return Array_<int>
     * @sharp-return byte[]
     */
    public function computeHash(Array_|Stream $buffer, int $offset = 0, ?int $count = null): Array_
    {
        $data = $buffer instanceof Stream ? $buffer->rest() : substr(self::text($buffer), $offset, $count);
        $this->Hash = Array_::bytes($this->key === null ? hash($this->algorithm, $data, true) : hash_hmac($this->algorithm, $data, $this->key, true));

        return $this->Hash;
    }

    public function dispose(): void
    {
    }

    /**
     * @internal
     * @param Array_<int> $bytes
     */
    public static function text(Array_ $bytes): string
    {
        return $bytes->items === [] ? '' : pack('C*', ...$bytes->items);
    }
}
