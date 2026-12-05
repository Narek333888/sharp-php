<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http;

use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\FormatException;
use SharpPhp\Runtime\System\Net\Http\Headers\HttpResponseHeaders;
use SharpPhp\Runtime\System\Net\HttpStatusCode;
use SharpPhp\Runtime\System\Version;

/**
 * System.Net.Http.HttpResponseMessage: the answer to an HttpClient request.
 *
 *   var response = await http.GetAsync(url);
 *   if (response.StatusCode == HttpStatusCode.NotFound) ...
 *   string body = await response.EnsureSuccessStatusCode().Content.ReadAsStringAsync();
 */
class HttpResponseMessage implements \SharpPhp\Runtime\System\IDisposable, \Stringable
{
    /** .NET's reason phrases of the statuses it knows. */
    private const array REASONS = [
        100 => 'Continue', 101 => 'Switching Protocols', 102 => 'Processing', 103 => 'Early Hints',
        200 => 'OK', 201 => 'Created', 202 => 'Accepted', 203 => 'Non-Authoritative Information', 204 => 'No Content',
        205 => 'Reset Content', 206 => 'Partial Content', 207 => 'Multi-Status', 208 => 'Already Reported', 226 => 'IM Used',
        300 => 'Multiple Choices', 301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other', 304 => 'Not Modified',
        305 => 'Use Proxy', 307 => 'Temporary Redirect', 308 => 'Permanent Redirect',
        400 => 'Bad Request', 401 => 'Unauthorized', 402 => 'Payment Required', 403 => 'Forbidden', 404 => 'Not Found',
        405 => 'Method Not Allowed', 406 => 'Not Acceptable', 407 => 'Proxy Authentication Required', 408 => 'Request Timeout',
        409 => 'Conflict', 410 => 'Gone', 411 => 'Length Required', 412 => 'Precondition Failed',
        413 => 'Request Entity Too Large', 414 => 'Request-Uri Too Long', 415 => 'Unsupported Media Type',
        416 => 'Requested Range Not Satisfiable', 417 => 'Expectation Failed', 421 => 'Misdirected Request',
        422 => 'Unprocessable Entity', 423 => 'Locked', 424 => 'Failed Dependency', 426 => 'Upgrade Required',
        428 => 'Precondition Required', 429 => 'Too Many Requests', 431 => 'Request Header Fields Too Large',
        451 => 'Unavailable For Legal Reasons',
        500 => 'Internal Server Error', 501 => 'Not Implemented', 502 => 'Bad Gateway', 503 => 'Service Unavailable',
        504 => 'Gateway Timeout', 505 => 'Http Version Not Supported', 506 => 'Variant Also Negotiates',
        507 => 'Insufficient Storage', 508 => 'Loop Detected', 510 => 'Not Extended', 511 => 'Network Authentication Required',
    ];

    /** HttpStatusCode.OK, .NotFound, ...: (int)response.StatusCode is the number. */
    public HttpStatusCode $StatusCode {
        set(HttpStatusCode $value) {
            if ($value->value < 0 || $value->value > 999) {
                throw new ArgumentOutOfRangeException('value', $value->value, "value ('{$value->value}') must be " . ($value->value < 0 ? "greater than or equal to '0'." : "less than or equal to '999'."));
            }
            $this->StatusCode = $value;
        }
    }

    /** The server's reason phrase ("Not Found"), or .NET's for the status. */
    public ?string $ReasonPhrase {
        get => $this->reasonPhrase ?? self::REASONS[$this->StatusCode->value] ?? null;
        set(?string $value) {
            if ($value !== null && strpbrk($value, "\r\n") !== false) {
                throw new FormatException('The reason phrase must not contain new-line characters.');
            }
            $this->reasonPhrase = $value;
        }
    }

    public bool $IsSuccessStatusCode {
        get => $this->StatusCode->value >= 200 && $this->StatusCode->value <= 299;
    }

    /** The body (an empty one when it has none). */
    public HttpContent $Content {
        get => $this->content ??= new ReceivedContent('');
        set(?HttpContent $value) {
            $this->content = $value;
        }
    }

    /** The headers of the response; the headers of its body are Content.Headers. */
    public readonly HttpResponseHeaders $Headers;

    /** The HTTP version: 1.1. */
    public Version $Version;

    /** The request it answers (with the address that answered, after redirects). */
    public ?HttpRequestMessage $RequestMessage = null;

    private ?string $reasonPhrase = null;

    private ?HttpContent $content = null;

    /**
     * @sharp-overload fn()
     * @sharp-overload fn(HttpStatusCode $statusCode)
     */
    public function __construct(?HttpStatusCode $statusCode = null)
    {
        $this->StatusCode = $statusCode ?? HttpStatusCode::from(HttpStatusCode::OK);
        $this->Headers = new HttpResponseHeaders();
        $this->Version = new Version(1, 1);
    }

    /** Throws HttpRequestException unless the status code is 2xx. */
    public function ensureSuccessStatusCode(): self
    {
        if (!$this->IsSuccessStatusCode) {
            throw new HttpRequestException("Response status code does not indicate success: {$this->StatusCode->value} ({$this->ReasonPhrase}).", null, $this->StatusCode);
        }

        return $this;
    }

    /** "StatusCode: 200, ReasonPhrase: 'OK', Version: 1.1, Content: ..., Headers: { ... }", as .NET writes it. */
    public function toString(): string
    {
        $content = $this->content === null ? '<null>' : \SharpPhp\Runtime\TypeName::of($this->content);

        return "StatusCode: {$this->StatusCode->value}, ReasonPhrase: '{$this->ReasonPhrase}', Version: {$this->Version->toString()}, Content: $content, Headers:"
            . PHP_EOL . self::headerBlock([...$this->Headers->lines(), ...($this->content?->Headers->lines() ?? [])]);
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    /** As .NET's: it disposes of the content. */
    public function dispose(): void
    {
        $this->content?->dispose();
    }

    /**
     * Header lines as ToString() writes them: "{", each indented, "}".
     *
     * @internal
     * @param list<string> $lines
     */
    public static function headerBlock(array $lines): string
    {
        $text = '{' . PHP_EOL;
        foreach ($lines as $line) {
            $text .= "  $line" . PHP_EOL;
        }

        return $text . '}';
    }
}
