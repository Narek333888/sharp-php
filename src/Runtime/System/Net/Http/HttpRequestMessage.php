<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http;

use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\Net\Http\Headers\HttpRequestHeaders;
use SharpPhp\Runtime\System\Uri;
use SharpPhp\Runtime\System\UriKind;
use SharpPhp\Runtime\System\Version;

/**
 * System.Net.Http.HttpRequestMessage: a request that HttpClient.SendAsync sends, once:
 *
 *   var request = new HttpRequestMessage(HttpMethod.Post, "/items") { Content = new StringContent(json) };
 *   request.Headers.Add("X-Request-ID", id);
 *   var response = await http.SendAsync(request);
 */
class HttpRequestMessage implements \SharpPhp\Runtime\System\IDisposable, \Stringable
{
    /** GET by default; ArgumentNullException for null. */
    public HttpMethod $Method {
        set(?HttpMethod $value) {
            $this->Method = $value ?? throw new ArgumentNullException('value');
        }
    }

    /** Where it goes; relative to the client's BaseAddress, or absolute. SendAsync makes it absolute. */
    public ?Uri $RequestUri = null;

    /** The body, or null. */
    public ?HttpContent $Content = null;

    public readonly HttpRequestHeaders $Headers;

    /** The HTTP version: 1.1. */
    public Version $Version;

    private bool $sent = false;

    /**
     * @sharp-overload fn()
     * @sharp-overload fn(HttpMethod $method, string|null $requestUri)
     * @sharp-overload fn(HttpMethod $method, Uri|null $requestUri)
     */
    public function __construct(?HttpMethod $method = null, Uri|string|null $requestUri = null)
    {
        if ($method === null && func_num_args() > 0) {
            throw new ArgumentNullException('method');
        }
        $this->Method = $method ?? HttpMethod::$Get;
        $this->RequestUri = is_string($requestUri) && $requestUri !== '' ? new Uri($requestUri, UriKind::RelativeOrAbsolute) : (is_string($requestUri) ? null : $requestUri);
        $this->Headers = new HttpRequestHeaders();
        $this->Version = new Version(1, 1);
    }

    /** "Method: GET, RequestUri: '...', Version: 1.1, Content: ..., Headers: { ... }", as .NET writes it. */
    public function toString(): string
    {
        $uri = $this->RequestUri->OriginalString ?? '<null>';
        $content = $this->Content === null ? '<null>' : \SharpPhp\Runtime\TypeName::of($this->Content);

        return "Method: {$this->Method->Method}, RequestUri: '$uri', Version: {$this->Version->toString()}, Content: $content, Headers:"
            . PHP_EOL . HttpResponseMessage::headerBlock([...$this->Headers->lines(), ...($this->Content?->Headers->lines() ?? [])]);
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    /** As .NET's: it disposes of the content. */
    public function dispose(): void
    {
        $this->Content?->dispose();
    }

    /**
     * Marks it sent: InvalidOperationException when it was already, as .NET sends a request once.
     *
     * @internal
     */
    public function markSent(): void
    {
        if ($this->sent) {
            throw new \SharpPhp\Runtime\System\InvalidOperationException('The request message was already sent. Cannot send the same request message multiple times.');
        }
        $this->sent = true;
    }
}
