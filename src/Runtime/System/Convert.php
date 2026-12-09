<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\Buffers\OperationStatus;
use SharpPhp\Runtime\System\Globalization\CultureInfo;
use SharpPhp\Runtime\System\Text\Encoding;

/**
 * System.Convert: values of one base type as another (Convert.ToInt32("12")), numbers as text of base 2, 8, 10 or 16
 * and back, bytes as base64 or hexadecimal text and back, Convert.ChangeType.
 */
final class Convert
{
    private const RANGES = [
        'sbyte' => [-128, 127], 'byte' => [0, 255], 'short' => [-32768, 32767], 'ushort' => [0, 65535],
        'int' => [-2147483648, 2147483647], 'uint' => [0, 4294967295], 'long' => [PHP_INT_MIN, PHP_INT_MAX], 'ulong' => [0, PHP_INT_MAX],
    ];

    /** The names .NET's OverflowException gives the integral types. */
    private const NAMES = [
        'sbyte' => 'a signed byte', 'byte' => 'an unsigned byte', 'short' => 'an Int16', 'ushort' => 'a UInt16',
        'int' => 'an Int32', 'uint' => 'a UInt32', 'long' => 'an Int64', 'ulong' => 'a UInt64',
    ];

    private const string BAD_BASE64 = 'The input is not a valid Base-64 string as it contains a non-base 64 character, more than two padding characters, or an illegal character among the padding characters.';

    /**
     * Convert.DBNull: DBNull.Value, the value of a database field without one.
     *
     * @sharp-property
     * @sharp-return object
     */
    public static function getDBNull(): DBNull
    {
        return DBNull::getValue();
    }

    /** Convert.IsDBNull(value): whether it is DBNull.Value. */
    public static function isDBNull(mixed $value): bool
    {
        return $value instanceof DBNull;
    }

    /**
     * Rounds doubles to the nearest integer (2.5 => 2); OverflowException out of int's range. Convert.ToInt32(text,
     * fromBase) reads the digits of base 2, 8, 10 or 16.
     *
     * @sharp-char-as-int $value Convert.ToInt32('A') is 65, as in C#
     */
    public static function toInt32(mixed $value, mixed $fromBaseOrProvider = null): int
    {
        if (is_int($fromBaseOrProvider) && (is_string($value) || $value === null)) {
            return self::fromBase($value, $fromBaseOrProvider, 'int');
        }

        return self::integral($value, 'int', Int32::parse(...));
    }

    /**
     * @sharp-return byte
     * @sharp-char-as-int $value
     */
    public static function toByte(mixed $value, mixed $fromBaseOrProvider = null): int
    {
        if (is_int($fromBaseOrProvider) && (is_string($value) || $value === null)) {
            return self::fromBase($value, $fromBaseOrProvider, 'byte');
        }

        return self::integral($value, 'byte', Byte::parse(...));
    }

    /**
     * @sharp-return sbyte
     * @sharp-char-as-int $value
     */
    public static function toSByte(mixed $value, mixed $fromBaseOrProvider = null): int
    {
        if (is_int($fromBaseOrProvider) && (is_string($value) || $value === null)) {
            return self::fromBase($value, $fromBaseOrProvider, 'sbyte');
        }

        return self::integral($value, 'sbyte', SByte::parse(...));
    }

    /**
     * @sharp-return short
     * @sharp-char-as-int $value
     */
    public static function toInt16(mixed $value, mixed $fromBaseOrProvider = null): int
    {
        if (is_int($fromBaseOrProvider) && (is_string($value) || $value === null)) {
            return self::fromBase($value, $fromBaseOrProvider, 'short');
        }

        return self::integral($value, 'short', Int16::parse(...));
    }

    /**
     * @sharp-return ushort
     * @sharp-char-as-int $value
     */
    public static function toUInt16(mixed $value, mixed $fromBaseOrProvider = null): int
    {
        if (is_int($fromBaseOrProvider) && (is_string($value) || $value === null)) {
            return self::fromBase($value, $fromBaseOrProvider, 'ushort');
        }

        return self::integral($value, 'ushort', UInt16::parse(...));
    }

    /**
     * @sharp-return uint
     * @sharp-char-as-int $value
     */
    public static function toUInt32(mixed $value, mixed $fromBaseOrProvider = null): int
    {
        if (is_int($fromBaseOrProvider) && (is_string($value) || $value === null)) {
            return self::fromBase($value, $fromBaseOrProvider, 'uint');
        }

        return self::integral($value, 'uint', UInt32::parse(...));
    }

    /**
     * @sharp-return long
     * @sharp-char-as-int $value
     */
    public static function toInt64(mixed $value, mixed $fromBaseOrProvider = null): int
    {
        if (is_int($fromBaseOrProvider) && (is_string($value) || $value === null)) {
            return self::fromBase($value, $fromBaseOrProvider, 'long');
        }

        return self::integral($value, 'long', Int64::parse(...));
    }

    /**
     * Convert.ToUInt64(value); a ulong above long.MaxValue is not represented (SharpPHP's integers are PHP's).
     *
     * @sharp-return ulong
     * @sharp-char-as-int $value
     */
    public static function toUInt64(mixed $value, mixed $fromBaseOrProvider = null): int
    {
        if (is_int($fromBaseOrProvider) && (is_string($value) || $value === null)) {
            return self::fromBase($value, $fromBaseOrProvider, 'ulong');
        }

        return self::integral($value, 'ulong', UInt64::parse(...));
    }

    /**
     * A char from its code (Convert.ToChar(65) is 'A') or a one-character string.
     *
     * @sharp-return char
     * @sharp-char-as-int $value
     */
    public static function toChar(mixed $value): string
    {
        if (is_string($value)) {
            return mb_strlen($value) === 1 ? $value : throw new FormatException('String must be exactly one character long.');
        }
        if ($value === null) {
            return "\0";
        }
        if (is_float($value) || $value instanceof Decimal || is_bool($value)) {
            self::invalidCast(match (true) {
                is_float($value) => 'Double',
                is_bool($value) => 'Boolean',
                default => 'Decimal',
            }, 'Char');
        }
        $code = is_int($value) ? $value : self::integral($value, 'ushort', static fn(string $s): int => throw new FormatException());
        if ($code < 0 || $code > 65535) {
            throw new OverflowException('Value was either too large or too small for a character.');
        }

        return (string) mb_chr($code, 'UTF-8');
    }

    /** @param \Closure(string): int $parse */
    private static function integral(mixed $value, string $type, \Closure $parse): int
    {
        $number = match (true) {
            is_int($value) => $value,
            is_float($value) => is_finite($value) && abs($value) < 9.3e18 ? (int) round($value, 0, PHP_ROUND_HALF_EVEN) : null,
            $value instanceof Decimal => Decimal::toInt64(Decimal::round($value)),
            is_bool($value) => (int) $value,
            $value === null => 0,
            $value instanceof \BackedEnum || $value instanceof \SharpPhp\Runtime\EnumValue => (int) $value->value,
            default => $parse(Op::str($value)),
        };
        [$min, $max] = self::RANGES[$type];
        if ($number === null || $number < $min || $number > $max) {
            throw new OverflowException('Value was either too large or too small for ' . self::NAMES[$type] . '.');
        }

        return $number;
    }

    /**
     * Convert.ToDouble(value): a number as a double, true as 1 and false as 0, null as 0. Anything else (a char or an
     * enum too) is turned into text and read by double.Parse ("1,234.5"): FormatException when it is no number.
     */
    public static function toDouble(mixed $value): float
    {
        if ($value instanceof Decimal) {
            return Decimal::toDouble($value);
        }
        return match (true) {
            is_int($value), is_float($value), is_bool($value) => (float) $value,
            $value === null => 0.0,
            $value instanceof \BackedEnum || $value instanceof \SharpPhp\Runtime\EnumValue => (float) $value->value,
            $value instanceof \SharpPhp\Runtime\TypedNumber, is_string($value) => Double::parse(Op::str($value)),
            default => self::notConvertible($value, 'Double'),
        };
    }

    /**
     * Convert.ToBoolean(value): a string by bool.Parse ("true" or "false" in any case, else FormatException), a number is
     * true when it is not 0 (NaN too), null is false; any other value by PHP's (bool) cast (an object is true).
     */
    public static function toBoolean(mixed $value): bool
    {
        return match (true) {
            is_string($value) => Boolean::parse($value),
            is_int($value), is_float($value), is_bool($value), $value === null => (bool) $value,
            $value instanceof \BackedEnum || $value instanceof \SharpPhp\Runtime\EnumValue => $value->value !== 0,
            $value instanceof \SharpPhp\Runtime\TypedNumber => Op::str($value) !== '0',
            $value instanceof Decimal => Decimal::sign($value) !== 0,
            default => self::notConvertible($value, 'Boolean'),
        };
    }

    /**
     * Convert.ToString(value[, provider]): the value's text, written as the culture writes it.
     *
     * @sharp-typed-numbers $value
     */
    public static function toString(mixed $value): string
    {
        return Op::str($value);
    }

    /**
     * Convert.ToString(value, provider) with a provider that is no culture expression (null): the value's text.
     * (With a culture, Convert.ToString(value, culture) is Convert.ToString(value) in that culture.)
     *
     * @sharp-name ToString
     * @sharp-typed-numbers $value
     */
    public static function toStringWithProvider(mixed $value, ?IFormatProvider $provider): string
    {
        return CultureInfo::using($provider, static fn(): string => Op::str($value));
    }

    /**
     * Convert.ToString(long value, int toBase): a negative number as its 64 bits.
     *
     * @sharp-name ToString
     * @sharp-param long $value
     */
    public static function toStringOfLong(int $value, int $toBase): string
    {
        return self::toBase($value, $toBase, 64);
    }

    /**
     * Convert.ToString(short value, int toBase): a negative number as its 16 bits.
     *
     * @sharp-name ToString
     * @sharp-param short $value
     */
    public static function toStringOfShort(int $value, int $toBase): string
    {
        return self::toBase($value, $toBase, 16);
    }

    /**
     * Convert.ToString(byte value, int toBase).
     *
     * @sharp-name ToString
     * @sharp-param byte $value
     */
    public static function toStringOfByte(int $value, int $toBase): string
    {
        return self::toBase($value, $toBase, 8);
    }

    /**
     * Convert.ToString(int value, int toBase): its digits in base 2, 8, 10 or 16, a negative number as its 32 bits
     * (two's complement).
     *
     * @sharp-name ToString
     * @sharp-param int32 $value
     */
    public static function toStringOfInt(int $value, int $toBase): string
    {
        return self::toBase($value, $toBase, 32);
    }

    /** The digits of a number of that many bits in base 2, 8, 10 or 16 (a negative one as two's complement). */
    private static function toBase(int $value, int $toBase, int $bits): string
    {
        if (!in_array($toBase, [2, 8, 10, 16], true)) {
            throw new ArgumentException('Invalid Base.');
        }
        if ($toBase === 10) {
            return (string) $value;
        }
        $digits = ['2' => 1, '8' => 3, '16' => 4][(string) $toBase];
        $mask = $bits === 64 ? -1 : (1 << $bits) - 1;
        $unsigned = $value & $mask;
        if ($unsigned >= 0) {
            return base_convert((string) $unsigned, 10, $toBase);
        }
        // A negative 64-bit pattern: its digits from the low bits up.
        $text = '';
        for ($i = 0; $i < 64; $i += $digits) {
            $text = dechex(($unsigned >> $i) & ((1 << $digits) - 1)) . $text;
        }

        return ltrim($text, '0');
    }

    /**
     * Convert.ToDouble('5'), Convert.ToBoolean('x'): .NET has the overloads, which only throw.
     *
     * @internal the compiler calls it for a char argument
     */
    public static function invalidCast(string $from, string $to): never
    {
        throw new InvalidCastException("Invalid cast from '$from' to '$to'.");
    }

    private static function notConvertible(mixed $value, string $to): never
    {
        if ($value instanceof DateTime) {
            self::invalidCast('DateTime', $to);
        }
        throw new InvalidCastException("Unable to cast object of type '" . \SharpPhp\Runtime\TypeName::of($value) . "' to type 'System.IConvertible'.");
    }

    /**
     * Convert.ChangeType(value, type[, provider]): the value as that type, by the Convert method of the type
     * (ToInt32 for typeof(int)); a value of the type itself as it is. InvalidCastException for null and a value
     * type, or a value that cannot be converted; ArgumentNullException for no type.
     *
     * @sharp-overload fn(object|null $value, Type|null $conversionType)
     * @sharp-overload fn(object|null $value, Type|null $conversionType, IFormatProvider|null $provider)
     */
    public static function changeType(mixed $value, ?Type $conversionType, ?IFormatProvider $provider = null): mixed
    {
        if ($conversionType === null) {
            throw new ArgumentNullException('conversionType');
        }
        $name = $conversionType->FullName;
        $convert = match ($name) {
            'System.Boolean' => self::toBoolean(...),
            'System.Char' => self::toChar(...),
            'System.SByte' => self::toSByte(...),
            'System.Byte' => self::toByte(...),
            'System.Int16' => self::toInt16(...),
            'System.UInt16' => self::toUInt16(...),
            'System.Int32' => self::toInt32(...),
            'System.UInt32' => self::toUInt32(...),
            'System.Int64' => self::toInt64(...),
            'System.UInt64' => self::toUInt64(...),
            'System.Single' => self::toSingle(...),
            'System.Double' => self::toDouble(...),
            'System.Decimal' => self::toDecimal(...),
            'System.DateTime' => self::toDateTime(...),
            // A boxed double is written as double.ToString() writes it, in the culture.
            'System.String' => static fn(mixed $v): string => is_float($v) ? Op::doubleText($v) : Op::str($v),
            default => null,
        };
        if ($value === null) {
            if ($convert !== null && $name !== 'System.String') {
                throw new InvalidCastException('Null object cannot be converted to a value type.');
            }

            return null;
        }
        if ($convert === null) {
            if ($name === 'System.Object' || $conversionType->isInstanceOfType($value)) {
                return $value;
            }
            $from = \SharpPhp\Runtime\TypeName::of($value);
            if (is_scalar($value) || $value instanceof Decimal || $value instanceof DateTime) {
                throw new InvalidCastException("Invalid cast from '$from' to '$name'.");
            }
            throw new InvalidCastException('Object must implement IConvertible.');
        }
        if (!is_scalar($value) && !$value instanceof Decimal && !$value instanceof DateTime && !$value instanceof \SharpPhp\Runtime\TypedNumber
            && !$value instanceof \BackedEnum && !$value instanceof \SharpPhp\Runtime\EnumValue) {
            throw new InvalidCastException('Object must implement IConvertible.');
        }
        if ($name === 'System.DateTime' && !is_string($value) && !$value instanceof DateTime) {
            self::invalidCast(substr(\SharpPhp\Runtime\TypeName::of($value), 7), 'DateTime');
        }

        return CultureInfo::using($provider, static fn(): mixed => $convert($value));
    }

    /**
     * Convert.ToBase64String(bytes[, options]) and (bytes, offset, length[, options]): the bytes as base64 text; with
     * InsertLineBreaks in lines of 76 characters, "\r\n" between them, as .NET writes them.
     *
     * @param Array_<mixed>|ReadOnlySpan<mixed>|Span<mixed>|null $inArray
     * @param int|Base64FormattingOptions|null $offset
     * @sharp-overload fn(byte[]|null $inArray)
     * @sharp-overload fn(byte[]|null $inArray, Base64FormattingOptions $options)
     * @sharp-overload fn(byte[]|null $inArray, int $offset, int $length)
     * @sharp-overload fn(byte[]|null $inArray, int $offset, int $length, Base64FormattingOptions $options)
     * @sharp-overload fn(ReadOnlySpan<byte> $bytes, Base64FormattingOptions $options = Base64FormattingOptions.None)
     */
    public static function toBase64String(Array_|ReadOnlySpan|Span|null $inArray, int|Base64FormattingOptions|null $offset = null, ?int $length = null, ?Base64FormattingOptions $options = null): string
    {
        if ($offset instanceof Base64FormattingOptions || $offset === null) {
            $options = $offset;
            $offset = 0;
        }
        $bytes = self::bytes($inArray, 'inArray', $offset, $length, 'offset', 'length');
        $lines = self::lineBreaks($options);

        return self::base64($bytes, $lines);
    }

    /**
     * Convert.ToBase64CharArray(inArray, offsetIn, length, outArray, offsetOut[, options]): the base64 text of length
     * bytes from offsetIn, written into outArray from offsetOut; returns how many chars.
     *
     * @param Array_<int>|null $inArray
     * @param Array_<mixed>|null $outArray
     * @sharp-param byte[]|null $inArray
     * @sharp-param char[]|null $outArray
     */
    public static function toBase64CharArray(?Array_ $inArray, int $offsetIn, int $length, ?Array_ $outArray, int $offsetOut, ?Base64FormattingOptions $options = null): int
    {
        if ($inArray === null) {
            throw new ArgumentNullException('inArray');
        }
        if ($outArray === null) {
            throw new ArgumentNullException('outArray');
        }
        String_::checkNonNegative('length', $length);
        String_::checkNonNegative('offsetIn', $offsetIn);
        String_::checkNonNegative('offsetOut', $offsetOut);
        $lines = self::lineBreaks($options);
        String_::checkAtMost('offsetIn', $offsetIn, count($inArray->items) - $length);
        if ($inArray->items === []) {
            return 0;
        }
        $text = self::base64(self::packed(array_slice($inArray->items, $offsetIn, $length)), $lines);
        String_::checkAtMost('offsetOut', $offsetOut, count($outArray->items) - strlen($text));
        foreach (str_split($text) as $i => $c) {
            $outArray->items[$offsetOut + $i] = $c;
        }

        return strlen($text);
    }

    /**
     * Convert.TryToBase64Chars(bytes, chars, out charsWritten[, options]): writes the base64 text into the span when it
     * is long enough.
     *
     * @param ReadOnlySpan<mixed>|Span<mixed>|Array_<mixed> $bytes
     * @param Span<mixed>|Array_<mixed> $chars
     * @param-out int $charsWritten
     * @sharp-param ReadOnlySpan<byte> $bytes
     * @sharp-param Span<char> $chars
     */
    public static function tryToBase64Chars(ReadOnlySpan|Span|Array_ $bytes, Span|Array_ $chars, mixed &$charsWritten, ?Base64FormattingOptions $options = null): bool
    {
        $text = self::base64(self::bytes($bytes, 'bytes'), self::lineBreaks($options));

        return self::write($text === '' ? [] : str_split($text, 1), $chars, $charsWritten);
    }

    /**
     * The bytes of base64 text. White space (space, tab, \r, \n) is ignored; FormatException for other characters,
     * padding other than one or two '=' at the end, or a length that is no multiple of 4, as in .NET.
     *
     * @return Array_<int>
     * @sharp-return byte[]
     */
    public static function fromBase64String(?string $s): Array_
    {
        if ($s === null) {
            throw new ArgumentNullException('s');
        }

        return Array_::bytes(self::fromBase64($s) ?? throw new FormatException(self::BAD_BASE64));
    }

    /**
     * Convert.FromBase64CharArray(chars, offset, length): the bytes of the base64 text of those chars.
     *
     * @param Array_<mixed>|null $inArray
     * @sharp-param char[]|null $inArray
     * @return Array_<int>
     * @sharp-return byte[]
     */
    public static function fromBase64CharArray(?Array_ $inArray, int $offset, int $length): Array_
    {
        if ($inArray === null) {
            throw new ArgumentNullException('inArray');
        }
        String_::checkNonNegative('length', $length);
        String_::checkNonNegative('offset', $offset);
        String_::checkAtMost('offset', $offset, count($inArray->items) - $length);
        $text = implode('', array_map(Op::str(...), array_slice($inArray->items, $offset, $length)));

        return Array_::bytes(self::fromBase64($text) ?? throw new FormatException(self::BAD_BASE64));
    }

    /**
     * Convert.TryFromBase64String(s, bytes, out bytesWritten): whether s is base64 text whose bytes fit into the span,
     * which gets them.
     *
     * @param Span<mixed>|Array_<mixed> $bytes
     * @param-out int $bytesWritten
     * @sharp-param Span<byte> $bytes
     */
    public static function tryFromBase64String(?string $s, Span|Array_ $bytes, mixed &$bytesWritten): bool
    {
        if ($s === null) {
            throw new ArgumentNullException('s');
        }
        $decoded = self::fromBase64($s);

        return self::write($decoded === null ? null : Encoding::bytesOf($decoded), $bytes, $bytesWritten);
    }

    /**
     * Convert.TryFromBase64Chars(chars, bytes, out bytesWritten): as TryFromBase64String, of a span of chars.
     *
     * @param ReadOnlySpan<mixed>|Span<mixed>|Array_<mixed>|string $chars
     * @param Span<mixed>|Array_<mixed> $bytes
     * @param-out int $bytesWritten
     * @sharp-param ReadOnlySpan<char> $chars
     * @sharp-param Span<byte> $bytes
     */
    public static function tryFromBase64Chars(ReadOnlySpan|Span|Array_|string $chars, Span|Array_ $bytes, mixed &$bytesWritten): bool
    {
        $decoded = self::fromBase64(ReadOnlySpan::of($chars)->toString());

        return self::write($decoded === null ? null : Encoding::bytesOf($decoded), $bytes, $bytesWritten);
    }

    /**
     * Convert.ToHexString(bytes) and (bytes, offset, length): the bytes as hexadecimal text in upper case ("0FAB").
     *
     * @param Array_<mixed>|ReadOnlySpan<mixed>|Span<mixed>|null $inArray
     * @sharp-overload fn(byte[]|null $inArray)
     * @sharp-overload fn(byte[]|null $inArray, int $offset, int $length)
     * @sharp-overload fn(ReadOnlySpan<byte> $bytes)
     */
    public static function toHexString(Array_|ReadOnlySpan|Span|null $inArray, int $offset = 0, ?int $length = null): string
    {
        return strtoupper(bin2hex(self::bytes($inArray, 'inArray', $offset, $length, 'offset', 'length')));
    }

    /**
     * Convert.ToHexStringLower(bytes) and (bytes, offset, length): the bytes as hexadecimal text in lower case
     * ("0fab").
     *
     * @param Array_<mixed>|ReadOnlySpan<mixed>|Span<mixed>|null $inArray
     * @sharp-overload fn(byte[]|null $inArray)
     * @sharp-overload fn(byte[]|null $inArray, int $offset, int $length)
     * @sharp-overload fn(ReadOnlySpan<byte> $bytes)
     */
    public static function toHexStringLower(Array_|ReadOnlySpan|Span|null $inArray, int $offset = 0, ?int $length = null): string
    {
        return bin2hex(self::bytes($inArray, 'inArray', $offset, $length, 'offset', 'length'));
    }

    /**
     * Convert.TryToHexString(bytes, destination, out written): writes the hexadecimal text (upper case) into a span of
     * chars, or its UTF-8 bytes into a span of bytes, when it is long enough.
     *
     * @param ReadOnlySpan<mixed>|Span<mixed>|Array_<mixed> $source
     * @param Span<mixed>|Array_<mixed> $destination
     * @param-out int $written
     * @sharp-overload fn(ReadOnlySpan<byte> $source, Span<char> $destination, out int32 $charsWritten)
     * @sharp-overload fn(ReadOnlySpan<byte> $source, Span<byte> $utf8Destination, out int32 $bytesWritten)
     */
    public static function tryToHexString(ReadOnlySpan|Span|Array_ $source, Span|Array_ $destination, mixed &$written): bool
    {
        return self::writeHex(strtoupper(bin2hex(self::bytes($source, 'source'))), $destination, $written);
    }

    /**
     * Convert.TryToHexStringLower(bytes, destination, out written): as TryToHexString, in lower case.
     *
     * @param ReadOnlySpan<mixed>|Span<mixed>|Array_<mixed> $source
     * @param Span<mixed>|Array_<mixed> $destination
     * @param-out int $written
     * @sharp-overload fn(ReadOnlySpan<byte> $source, Span<char> $destination, out int32 $charsWritten)
     * @sharp-overload fn(ReadOnlySpan<byte> $source, Span<byte> $utf8Destination, out int32 $bytesWritten)
     */
    public static function tryToHexStringLower(ReadOnlySpan|Span|Array_ $source, Span|Array_ $destination, mixed &$written): bool
    {
        return self::writeHex(bin2hex(self::bytes($source, 'source')), $destination, $written);
    }

    /**
     * The hexadecimal text as chars, or as its bytes for a span of bytes.
     *
     * @param Span<mixed>|Array_<mixed> $destination
     * @param-out int $written
     */
    private static function writeHex(string $hex, Span|Array_ $destination, mixed &$written): bool
    {
        $span = Span::of($destination);
        $asBytes = $span->whole()->of === 'byte';

        return self::write($asBytes ? Encoding::bytesOf($hex) : ($hex === '' ? [] : str_split($hex, 1)), $span, $written);
    }

    /**
     * Convert.FromHexString(text): the bytes of hexadecimal text (either case); FormatException for an odd length or
     * a character that is no hexadecimal digit, as in .NET. Of a span of chars or of UTF-8 bytes too.
     *
     * @param string|ReadOnlySpan<mixed>|Span<mixed>|null $s
     * @return Array_<int>
     * @sharp-return byte[]
     * @sharp-overload fn(string|null $s)
     * @sharp-overload fn(ReadOnlySpan<char> $chars)
     * @sharp-overload fn(ReadOnlySpan<byte> $utf8Source)
     */
    public static function fromHexString(string|ReadOnlySpan|Span|null $s): Array_
    {
        if ($s === null) {
            throw new ArgumentNullException('s');
        }
        $text = self::hexText($s);
        if (strlen($text) % 2 !== 0) {
            throw new FormatException('The input is not a valid hex string as its length is not a multiple of 2.');
        }
        if (!ctype_xdigit($text) && $text !== '') {
            throw new FormatException('The input is not a valid hex string as it contains a non-hex character.');
        }

        return Array_::bytes((string) hex2bin($text));
    }

    /**
     * Convert.FromHexString(source, destination, out charsConsumed, out bytesWritten): decodes as much as fits, and
     * tells how it ended (Done, DestinationTooSmall, NeedMoreData for an odd length, InvalidData), as .NET does.
     *
     * @sharp-name FromHexString
     * @param string|ReadOnlySpan<mixed>|Span<mixed>|null $source
     * @param Span<mixed>|Array_<mixed> $destination
     * @param-out int $charsConsumed
     * @param-out int $bytesWritten
     * @sharp-overload fn(string|null $source, Span<byte> $destination, out int32 $charsConsumed, out int32 $bytesWritten)
     * @sharp-overload fn(ReadOnlySpan<char> $source, Span<byte> $destination, out int32 $charsConsumed, out int32 $bytesWritten)
     * @sharp-overload fn(ReadOnlySpan<byte> $utf8Source, Span<byte> $destination, out int32 $bytesConsumed, out int32 $bytesWritten)
     */
    public static function fromHexStringInto(string|ReadOnlySpan|Span|null $source, Span|Array_ $destination, mixed &$charsConsumed, mixed &$bytesWritten): OperationStatus
    {
        if ($source === null) {
            throw new ArgumentNullException('source');
        }
        $text = self::hexText($source);
        $target = Span::of($destination);
        $pairs = intdiv(strlen($text), 2);
        if ($pairs === 0) {
            [$charsConsumed, $bytesWritten] = [0, 0];

            return strlen($text) % 2 === 1 ? OperationStatus::NeedMoreData : OperationStatus::Done;
        }
        if ($target->Length < $pairs) {
            $text = substr($text, 0, $target->Length * 2);
            $pairs = $target->Length;
            $status = OperationStatus::DestinationTooSmall;
        } else {
            $status = strlen($text) % 2 === 1 ? OperationStatus::NeedMoreData : OperationStatus::Done;
            $text = substr($text, 0, $pairs * 2);
        }
        // As .NET: the pairs up to the first invalid one, whose first char counts as consumed when only the second is bad.
        for ($i = 0, $j = 0; $j < $pairs; $j++, $i += 2) {
            $high = ctype_xdigit($text[$i]);
            $low = ctype_xdigit($text[$i + 1]);
            if (!$high || !$low) {
                $charsConsumed = $low ? $i : $i + 1;
                $bytesWritten = intdiv($charsConsumed, 2);

                return OperationStatus::InvalidData;
            }
            $target[$j] = (int) hexdec(substr($text, $i, 2));
        }
        [$charsConsumed, $bytesWritten] = [strlen($text), $pairs];

        return $status;
    }

    /**
     * The text of a hex string, of a span of chars or of UTF-8 bytes.
     *
     * @param string|ReadOnlySpan<mixed>|Span<mixed> $source
     */
    private static function hexText(string|ReadOnlySpan|Span $source): string
    {
        if (is_string($source)) {
            return $source;
        }
        $items = ReadOnlySpan::of($source)->toArray()->items;
        if ($items !== [] && is_int($items[array_key_first($items)])) {
            return self::packed($items);
        }

        return implode('', array_map(Op::str(...), $items));
    }

    /**
     * The bytes of base64 text (white space ignored), or null when it is no valid base64 text.
     */
    private static function fromBase64(string $s): ?string
    {
        $text = str_replace([' ', "\t", "\r", "\n"], '', $s);
        if (strlen($text) % 4 !== 0 || preg_match('/^[A-Za-z0-9+\/]*={0,2}$/D', $text) !== 1) {
            return null;
        }
        $bytes = base64_decode($text, true);

        return $bytes === false ? null : $bytes;
    }

    /** Base64 text, with "\r\n" after every 76 characters when $lines. */
    private static function base64(string $bytes, bool $lines): string
    {
        $text = base64_encode($bytes);

        return $lines && strlen($text) > 76 ? implode("\r\n", str_split($text, 76)) : $text;
    }

    /** Whether the options ask for line breaks; ArgumentException for a value that is no option, as .NET. */
    private static function lineBreaks(?Base64FormattingOptions $options): bool
    {
        $value = $options->value ?? 0;
        if ($value < 0 || $value > 1) {
            throw new ArgumentException("Illegal enum value: $value.", 'options');
        }

        return $value === 1;
    }

    /**
     * The bytes of an array (or a range of it, checked as .NET checks it) or of a span, as a PHP string.
     *
     * @param Array_<mixed>|ReadOnlySpan<mixed>|Span<mixed>|null $bytes
     */
    private static function bytes(Array_|ReadOnlySpan|Span|null $bytes, string $name, int $offset = 0, ?int $length = null, string $offsetName = 'offset', string $lengthName = 'length'): string
    {
        if ($bytes === null) {
            throw new ArgumentNullException($name);
        }
        $items = $bytes instanceof Array_ ? $bytes->items : $bytes->toArray()->items;
        if ($length !== null) {
            String_::checkNonNegative($lengthName, $length);
            String_::checkNonNegative($offsetName, $offset);
            String_::checkAtMost($offsetName, $offset, count($items) - $length);
            $items = array_slice($items, $offset, $length);
        }

        return self::packed($items);
    }

    /**
     * The bytes of a list of byte values, as a PHP string.
     *
     * @param array<mixed> $items
     */
    private static function packed(array $items): string
    {
        return $items === [] ? '' : pack('C*', ...array_map(static fn(mixed $b): int => is_int($b) ? $b : 0, array_values($items)));
    }

    /**
     * Writes the items into a span (or an array) when they fit: how many, or false (and 0) when they do not or
     * when $items is null.
     *
     * @param list<mixed>|null $items
     * @param Span<mixed>|Array_<mixed> $destination
     * @param-out int $written
     */
    private static function write(?array $items, Span|Array_ $destination, mixed &$written): bool
    {
        $span = Span::of($destination);
        if ($items === null || count($items) > $span->Length) {
            $written = 0;

            return false;
        }
        foreach ($items as $i => $item) {
            $span[$i] = $item;
        }
        $written = count($items);

        return true;
    }

    /** Convert.ToDecimal(value): a number, a bool or the text of a number; FormatException for other text. */
    public static function toDecimal(mixed $value): Decimal
    {
        return match (true) {
            $value instanceof Decimal => $value,
            is_string($value) => Decimal::parse($value),
            is_bool($value) => Decimal::lit($value ? '1' : '0'),
            is_int($value), is_float($value) => new Decimal($value),
            $value === null => Decimal::lit('0'),
            default => new Decimal(self::toDouble($value)),
        };
    }

    /**
     * Convert.ToSingle(value): a number, a bool or the text of a number.
     *
     * @sharp-return single
     */
    public static function toSingle(mixed $value): float
    {
        return is_string($value) ? Single::parse($value) : (float) \SharpPhp\Runtime\Op::single(self::toDouble($value));
    }

    /** Convert.ToDateTime(text): DateTime.Parse(text). */
    public static function toDateTime(mixed $value): DateTime
    {
        return match (true) {
            $value instanceof DateTime => $value,
            is_string($value) => DateTime::parse($value),
            default => throw new InvalidCastException(),
        };
    }

    /**
     * Convert.ToInt32("ff", 16): the digits of base 2, 8, 10 or 16 as .NET's ParseNumbers reads them: a "0x" before
     * hexadecimal digits, a '-' only in base 10, no spaces; the bits of the type for the other bases (two's
     * complement: Convert.ToSByte("ff", 16) is -1). null is 0.
     */
    private static function fromBase(?string $value, int $base, string $type): int
    {
        if (!in_array($base, [2, 8, 10, 16], true)) {
            throw new ArgumentException('Invalid Base.');
        }
        if ($value === null) {
            return 0;
        }
        $wide = $type === 'long' || $type === 'ulong';
        $unsigned = in_array($type, ['byte', 'ushort', 'uint', 'ulong'], true);
        $length = strlen($value);
        if ($length === 0) {
            throw new ArgumentOutOfRangeException('Index was out of range. Must be non-negative and less than the size of the collection.');
        }
        $i = 0;
        $sign = 1;
        if ($value[0] === '-') {
            if ($base !== 10) {
                throw new ArgumentException('String cannot contain a minus sign if the base is not 10.');
            }
            if ($unsigned) {
                throw new OverflowException('The string was being parsed as an unsigned number and could not have a negative sign.');
            }
            $sign = -1;
            $i++;
        } elseif ($value[0] === '+') {
            $i++;
        }
        if ($base === 16 && $i + 1 < $length && $value[$i] === '0' && ($value[$i + 1] === 'x' || $value[$i + 1] === 'X')) {
            $i += 2;
        }
        $start = $i;
        while ($i < $length && ctype_alnum($value[$i]) && (int) base_convert($value[$i], 36, 10) < $base) {
            $i++;
        }
        if ($i === $start) {
            throw new FormatException('Could not find any recognizable digits.');
        }
        if ($i < $length) {
            throw new FormatException('Additional non-parsable characters are at the end of the string.');
        }
        $digits = ltrim(substr($value, $start, $i - $start), '0');
        $bits = $wide ? 64 : 32;
        if ($base === 10 && !$unsigned) {
            // Signed decimal digits: within int's (long's) range, the minimum included.
            $limit = $wide ? '9223372036854775808' : '2147483648';
            if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)
                || ($sign === 1 && $digits === $limit)) {
                throw new OverflowException('Value was either too large or too small for ' . ($wide ? 'an Int64' : 'an Int32') . '.');
            }
            $number = $digits === '' ? 0 : ($digits === $limit ? ($wide ? PHP_INT_MIN : -2147483648) : $sign * (int) $digits);
        } else {
            // Unsigned digits of the type's bits (32 or 64).
            $binary = $digits === '' ? '' : ltrim(self::digitsToBinary($digits, $base), '0');
            if (strlen($binary) > $bits) {
                throw new OverflowException('Value was either too large or too small for ' . ($wide ? 'a UInt64' : 'a UInt32') . '.');
            }
            $number = $binary === '' ? 0 : (int) bindec($binary);
            if (strlen($binary) === 64) {
                // bindec gives a float above PHP_INT_MAX: the bits as a (negative) int.
                $number = (int) bindec('0' . substr($binary, 1)) | PHP_INT_MIN;
            }
            if (!$wide && $type !== 'uint' && $number > 0x7FFFFFFF) {
                $number -= 0x100000000; // an int's bits
            }
        }
        // The smaller types: their own bits for bases other than 10, their range else.
        [$min, $max] = self::RANGES[$type];
        if ($base !== 10 && ($type === 'sbyte' || $type === 'short')) {
            $width = $type === 'sbyte' ? 8 : 16;
            if ($number >= 0 && $number < (1 << $width)) {
                return $number >= 1 << ($width - 1) ? $number - (1 << $width) : $number;
            }
        }
        if (!$wide && ($number < $min || $number > $max)) {
            throw new OverflowException('Value was either too large or too small for ' . self::NAMES[$type] . '.');
        }

        return $number;
    }

    /** The binary digits of digits of base 2, 8, 10 or 16 (of any length). */
    private static function digitsToBinary(string $digits, int $base): string
    {
        if ($base === 2) {
            return $digits;
        }
        if ($base === 8 || $base === 16) {
            $width = $base === 8 ? 3 : 4;
            $binary = '';
            foreach (str_split(strtolower($digits)) as $d) {
                $binary .= str_pad(decbin((int) hexdec($d)), $width, '0', STR_PAD_LEFT);
            }

            return $binary;
        }
        // Decimal digits: by repeated division by 2 of the digit string.
        $binary = '';
        while ($digits !== '' && $digits !== '0') {
            $carry = 0;
            $next = '';
            foreach (str_split($digits) as $d) {
                $current = $carry * 10 + (int) $d;
                $next .= (string) intdiv($current, 2);
                $carry = $current % 2;
            }
            $binary = $carry . $binary;
            $digits = ltrim($next, '0');
        }

        return $binary;
    }
}
