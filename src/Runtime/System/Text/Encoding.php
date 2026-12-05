<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Text;

/**
 * System.Text.Encoding: text to bytes and back.
 *
 *   byte[] bytes = Encoding.UTF8.GetBytes("Hello");
 *   string text = Encoding.UTF8.GetString(bytes);
 *
 * UTF8, ASCII (characters above 127 become '?'), Unicode (UTF-16 little endian), BigEndianUnicode,
 * UTF32 and Latin1.
 */
final class Encoding
{
    public static Encoding $UTF8;
    public static Encoding $ASCII;
    public static Encoding $Unicode;
    public static Encoding $BigEndianUnicode;
    public static Encoding $UTF32;
    public static Encoding $Latin1;

    /**
     * The name PHP knows the encoding by: "UTF-16LE".
     *
     * @internal
     */
    public function phpName(): string
    {
        return $this->php;
    }

    /** @internal use the static encodings */
    public function __construct(private readonly string $php, public readonly string $WebName, public readonly string $EncodingName) {}

    /**
     * encoding.GetBytes(s) of a string or of a char array.
     *
     * @param string|list<string> $s
     * @return list<int>
     * @sharp-return byte[]
     * @sharp-overload fn(string $s): byte[]
     * @sharp-overload fn(char[] $chars): byte[]
     * @sharp-not-null s chars
     */
    public function getBytes(string|array $s): array
    {
        $s = is_array($s) ? implode('', $s) : $s;
        if ($this->php === 'ASCII') {
            $s = (string) preg_replace('/[^\x00-\x7F]/u', '?', $s);
        }
        $bytes = $this->php === 'UTF-8' || $this->php === 'ASCII' ? $s : mb_convert_encoding($s, $this->php, 'UTF-8');

        return self::bytesOf($bytes);
    }

    /**
     * The bytes of a PHP string, as numbers.
     *
     * @internal
     * @return list<int>
     */
    public static function bytesOf(string $bytes): array
    {
        return array_values(array_map(static fn(mixed $b): int => is_int($b) ? $b : 0, unpack('C*', $bytes) ?: []));
    }

    /**
     * encoding.GetString(bytes[, index, count]): the text; as .NET decodes, an invalid UTF-8 sequence becomes U+FFFD
     * and an ASCII byte above 127 "?".
     *
     * @param array<int> $bytes
     * @sharp-not-null bytes
     */
    public function getString(array $bytes, int $index = 0, ?int $count = null): string
    {
        return $this->decodeRaw(pack('C*', ...array_slice($bytes, $index, $count)));
    }

    /**
     * Bytes of this encoding (a PHP string) as PHP's UTF-8 text, as .NET decodes them.
     *
     * @internal
     */
    public function decodeRaw(string $raw): string
    {
        return match ($this->php) {
            'UTF-8' => self::scrub($raw),
            'ASCII' => (string) preg_replace('/[\x80-\xFF]/', '?', $raw),
            default => (string) mb_convert_encoding($raw, 'UTF-8', $this->php),
        };
    }

    /**
     * UTF-8 bytes with each invalid sequence replaced by U+FFFD, as .NET's UTF-8 decoder does (PHP's own
     * replacement is "?").
     *
     * @internal
     */
    public static function scrub(string $bytes): string
    {
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }
        $previous = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        try {
            return mb_scrub($bytes, 'UTF-8');
        } finally {
            mb_substitute_character($previous);
        }
    }

    /** encoding.GetByteCount(s): how many bytes GetBytes(s) gives (UTF-8: 3 for "€"), without a byte order mark. */
    public function getByteCount(string $s): int
    {
        return count($this->getBytes($s));
    }

    /**
     * encoding.ToString(): the name of .NET's class, as .NET 10 gives it ("System.Text.UTF8Encoding+UTF8EncodingSealed"
     * for Encoding.UTF8, "System.Text.UnicodeEncoding" for Encoding.Unicode and BigEndianUnicode).
     */
    public function toString(): string
    {
        return 'System.Text.' . match ($this->php) {
            'UTF-8' => 'UTF8Encoding+UTF8EncodingSealed',
            'ASCII' => 'ASCIIEncoding+ASCIIEncodingSealed',
            'UTF-16LE', 'UTF-16BE' => 'UnicodeEncoding',
            'UTF-32LE', 'UTF-32BE' => 'UTF32Encoding',
            'ISO-8859-1' => 'Latin1Encoding+Latin1EncodingSealed',
            default => str_replace(' ', '', $this->EncodingName) . 'Encoding',
        };
    }
}

Encoding::$UTF8 = new Encoding('UTF-8', 'utf-8', 'Unicode (UTF-8)');
Encoding::$ASCII = new Encoding('ASCII', 'us-ascii', 'US-ASCII');
Encoding::$Unicode = new Encoding('UTF-16LE', 'utf-16', 'Unicode');
Encoding::$BigEndianUnicode = new Encoding('UTF-16BE', 'utf-16BE', 'Unicode (Big-Endian)');
Encoding::$UTF32 = new Encoding('UTF-32LE', 'utf-32', 'Unicode (UTF-32)');
Encoding::$Latin1 = new Encoding('ISO-8859-1', 'iso-8859-1', 'Western European (ISO)');
