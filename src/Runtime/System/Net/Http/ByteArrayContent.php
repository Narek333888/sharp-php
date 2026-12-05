<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http;

use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;

/**
 * System.Net.Http.ByteArrayContent: a body of bytes, without a Content-Type:
 *
 *   await http.PutAsync(url, new ByteArrayContent(File.ReadAllBytes(path)));
 */
class ByteArrayContent extends HttpContent
{
    /**
     * @param Array_<mixed>|null $content
     * @sharp-overload fn(byte[] $content)
     * @sharp-overload fn(byte[] $content, int $offset, int $count)
     */
    public function __construct(?Array_ $content, int $offset = 0, ?int $count = null)
    {
        $content ?? throw new ArgumentNullException('content');
        $length = count($content->items);
        if ($offset < 0 || $offset > $length) {
            throw new ArgumentOutOfRangeException('offset', $offset, 'Specified argument was out of the range of valid values.');
        }
        if ($count !== null && ($count < 0 || $count > $length - $offset)) {
            throw new ArgumentOutOfRangeException('count', $count, 'Specified argument was out of the range of valid values.');
        }
        /** @var list<int> $bytes */
        $bytes = array_slice($content->items, $offset, $count);
        parent::__construct($bytes === [] ? '' : pack('C*', ...$bytes));
    }
}
