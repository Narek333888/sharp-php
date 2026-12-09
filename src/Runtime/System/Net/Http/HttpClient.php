<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http;

use SharpPhp\Runtime\EventLoop;
use SharpPhp\Runtime\Op;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use SharpPhp\Runtime\System\Array_;
use SharpPhp\Runtime\System\InvalidOperationException;
use SharpPhp\Runtime\System\IO\IOException;
use SharpPhp\Runtime\System\IO\MemoryStream;
use SharpPhp\Runtime\System\Net\Http\Headers\HttpHeaders;
use SharpPhp\Runtime\System\Net\Http\Headers\HttpRequestHeaders;
use SharpPhp\Runtime\System\Net\HttpStatusCode;
use SharpPhp\Runtime\System\Net\Sockets\SocketException;
use SharpPhp\Runtime\System\NotSupportedException;
use SharpPhp\Runtime\System\ObjectDisposedException;
use SharpPhp\Runtime\System\Threading\CancellationToken;
use SharpPhp\Runtime\System\Threading\Tasks\Task;
use SharpPhp\Runtime\System\Threading\Tasks\TaskCanceledException;
use SharpPhp\Runtime\System\Threading\Timeout;
use SharpPhp\Runtime\System\TimeoutException;
use SharpPhp\Runtime\System\TimeSpan;
use SharpPhp\Runtime\System\Uri;
use SharpPhp\Runtime\System\Version;

/**
 * System.Net.Http.HttpClient: HTTP requests that run in the background, so several can be in flight:
 *
 *   using var http = new HttpClient { BaseAddress = new Uri("https://api.example.com/") };
 *   http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", token);
 *   string page = await http.GetStringAsync("items");
 *   var pages = await Task.WhenAll(urls.Select(u => http.GetStringAsync(u)));
 *
 * As .NET's, its properties can change only before its first request, and it sends HTTP/1.1. Needs PHP's curl
 * extension.
 */
class HttpClient implements \SharpPhp\Runtime\System\IDisposable
{
    /** Prefix for relative request addresses: new Uri("https://api.example.com/"). */
    public ?Uri $BaseAddress = null {
        set(?Uri $value) {
            if ($value !== null && !$value->IsAbsoluteUri) {
                throw new ArgumentException('The base address must be an absolute URI.', 'value');
            }
            $this->checkNotStarted();
            $this->BaseAddress = $value;
        }
    }

    /** How long a request may take: 100 seconds, or Timeout.InfiniteTimeSpan. */
    public TimeSpan $Timeout {
        set(TimeSpan $value) {
            if (!$value->equals(Timeout::$InfiniteTimeSpan)) {
                if ($value->Ticks <= 0) {
                    throw new ArgumentOutOfRangeException('value', $value, "value ('{$value->toString()}') must be greater than '00:00:00'.");
                }
                if ($value->TotalMilliseconds > 2147483647) {
                    throw new ArgumentOutOfRangeException('value', $value, "value ('{$value->toString()}') must be less than or equal to '24.20:31:23.6470000'.");
                }
            }
            $this->checkNotStarted();
            $this->Timeout = $value;
        }
    }

    /**
     * The most bytes a response's body may have (int.MaxValue): a longer one fails with HttpRequestException.
     *
     * @sharp-var long
     */
    public int $MaxResponseContentBufferSize = 2147483647 {
        set(int $value) {
            if ($value <= 0) {
                throw new ArgumentOutOfRangeException('value', $value, "value ('$value') must be a non-negative and non-zero value.");
            }
            if ($value > 2147483647) {
                throw new ArgumentOutOfRangeException('value', $value, "value ('$value') must be less than or equal to '2147483647'.");
            }
            $this->checkNotStarted();
            $this->MaxResponseContentBufferSize = $value;
        }
    }

    /** The headers sent with each request: Authorization, Accept, ... */
    public readonly HttpRequestHeaders $DefaultRequestHeaders;

    private bool $started = false;

    private bool $disposed = false;

    /** @var array<int, array{0: \CurlHandle, 1: Task<mixed>}> the requests in flight, by handle */
    private array $pending = [];

    public function __construct()
    {
        $this->Timeout = TimeSpan::fromSeconds(100);
        $this->DefaultRequestHeaders = new HttpRequestHeaders();
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<string> the body; fails with HttpRequestException unless the status is 2xx
     */
    public function getStringAsync(Uri|string|null $requestUri, ?CancellationToken $cancellationToken = null): Task
    {
        return Task::async(fn(): string => $this->successful($requestUri, $cancellationToken)->Content->text());
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<byte[]> the body; fails with HttpRequestException unless the status is 2xx
     */
    public function getByteArrayAsync(Uri|string|null $requestUri, ?CancellationToken $cancellationToken = null): Task
    {
        return Task::async(fn(): Array_ => Array_::bytes($this->successful($requestUri, $cancellationToken)->Content->bytes()));
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<Stream> the body; fails with HttpRequestException unless the status is 2xx
     */
    public function getStreamAsync(Uri|string|null $requestUri, ?CancellationToken $cancellationToken = null): Task
    {
        return Task::async(fn(): MemoryStream => new MemoryStream(Array_::bytes($this->successful($requestUri, $cancellationToken)->Content->bytes()), false));
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<HttpResponseMessage>
     */
    public function getAsync(Uri|string|null $requestUri, ?CancellationToken $cancellationToken = null): Task
    {
        return $this->sendAsync(new HttpRequestMessage(HttpMethod::$Get, $requestUri), $cancellationToken);
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<HttpResponseMessage>
     */
    public function postAsync(Uri|string|null $requestUri, ?HttpContent $content, ?CancellationToken $cancellationToken = null): Task
    {
        return $this->sendAsync($this->request(HttpMethod::$Post, $requestUri, $content), $cancellationToken);
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<HttpResponseMessage>
     */
    public function putAsync(Uri|string|null $requestUri, ?HttpContent $content, ?CancellationToken $cancellationToken = null): Task
    {
        return $this->sendAsync($this->request(HttpMethod::$Put, $requestUri, $content), $cancellationToken);
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<HttpResponseMessage>
     */
    public function patchAsync(Uri|string|null $requestUri, ?HttpContent $content, ?CancellationToken $cancellationToken = null): Task
    {
        return $this->sendAsync($this->request(HttpMethod::$Patch, $requestUri, $content), $cancellationToken);
    }

    /**
     * @return Task<mixed>
     * @sharp-return Task<HttpResponseMessage>
     */
    public function deleteAsync(Uri|string|null $requestUri, ?CancellationToken $cancellationToken = null): Task
    {
        return $this->sendAsync(new HttpRequestMessage(HttpMethod::$Delete, $requestUri), $cancellationToken);
    }

    /**
     * Sends a request (once: a second time is an InvalidOperationException); the response comes whatever its status.
     *
     * @return Task<mixed>
     * @sharp-return Task<HttpResponseMessage>
     */
    public function sendAsync(?HttpRequestMessage $request, ?CancellationToken $cancellationToken = null): Task
    {
        $request ?? throw new ArgumentNullException('request');
        if ($this->disposed) {
            throw new ObjectDisposedException('System.Net.Http.HttpClient');
        }
        $request->markSent();
        $this->started = true;
        $uri = $this->absolute($request->RequestUri);
        $request->RequestUri = $uri;
        if (!in_array(strtolower($uri->Scheme), ['http', 'https'], true)) {
            throw new NotSupportedException("The '{$uri->Scheme}' scheme is not supported.");
        }
        $request->Headers->addMissing($this->DefaultRequestHeaders);

        $task = Task::pending();
        if ($cancellationToken?->IsCancellationRequested === true) {
            $task->fail(new TaskCanceledException('A task was canceled.', new TaskCanceledException('A task was canceled.')));

            return $task;
        }
        if (!function_exists('curl_init')) {
            throw new NotSupportedException('HttpClient needs the PHP curl extension (ext-curl).');
        }
        $handle = $this->handle($request, $uri, $received);
        EventLoop::request($handle, function (\CurlHandle $handle, int $error) use ($task, &$received, $request, $uri): void {
            unset($this->pending[spl_object_id($handle)]);
            if ($error !== 0) {
                $task->fail($this->failure($error, $handle, $uri));

                return;
            }
            $length = strlen((string) curl_multi_getcontent($handle));
            if ($length > $this->MaxResponseContentBufferSize) {
                $task->fail(new HttpRequestException(HttpRequestError::ConfigurationLimitExceeded, "Cannot write more bytes to the buffer than the configured maximum buffer size: {$this->MaxResponseContentBufferSize}."));

                return;
            }
            $task->succeed($this->response($handle, $received, $request, $uri));
        });
        $this->pending[spl_object_id($handle)] = [$handle, $task];
        $cancellationToken?->register(fn() => $this->cancel($handle));

        return $task;
    }

    /** Cancels the requests in flight: they end with TaskCanceledException. */
    public function cancelPendingRequests(): void
    {
        foreach ($this->pending as [$handle]) {
            $this->cancel($handle);
        }
    }

    /** http.Dispose() (a using block): cancels the requests in flight; a later request throws ObjectDisposedException. */
    public function dispose(): void
    {
        $this->disposed = true;
        $this->cancelPendingRequests();
    }

    /** The response to a GET, after EnsureSuccessStatusCode: what GetStringAsync and the like read. */
    private function successful(Uri|string|null $requestUri, ?CancellationToken $cancellationToken): HttpResponseMessage
    {
        $response = Task::await($this->getAsync($requestUri, $cancellationToken));
        if (!$response instanceof HttpResponseMessage) {
            throw new HttpRequestException();
        }

        return $response->ensureSuccessStatusCode();
    }

    private function request(HttpMethod $method, Uri|string|null $uri, ?HttpContent $content): HttpRequestMessage
    {
        $request = new HttpRequestMessage($method, $uri);
        $request->Content = $content;

        return $request;
    }

    private function checkNotStarted(): void
    {
        if ($this->disposed) {
            throw new ObjectDisposedException('System.Net.Http.HttpClient');
        }
        if ($this->started) {
            throw new InvalidOperationException('This instance has already started one or more requests. Properties can only be modified before sending the first request.');
        }
    }

    /** The address a request goes to: its own if it is absolute, else relative to BaseAddress. */
    private function absolute(?Uri $uri): Uri
    {
        if ($uri !== null && $uri->IsAbsoluteUri) {
            return $uri;
        }
        if ($this->BaseAddress === null) {
            throw new InvalidOperationException('An invalid request URI was provided. Either the request URI must be an absolute URI or BaseAddress must be set.');
        }

        return $uri === null ? $this->BaseAddress : new Uri($this->BaseAddress, $uri);
    }

    /**
     * A curl handle that sends the request as .NET does: its headers and no others (curl's "Accept: *\/*" and
     * "Expect: 100-continue" are left out), a body for a request that has content, "Content-Length: 0" for a POST, PUT
     * or PATCH without one.
     *
     * @param array{reason: string, headers: list<array{0: string, 1: string}>}|null $received the status line's reason
     *     and the headers of the response, as curl reads them
     * @param-out array{reason: string, headers: list<array{0: string, 1: string}>}|null $received
     */
    private function handle(HttpRequestMessage $request, Uri $uri, ?array &$received): \CurlHandle
    {
        $received = null;
        $content = $request->Content;
        $content?->Headers->storeLength();
        $lines = [...$request->Headers->lines(), ...array_filter($content?->Headers->lines() ?? [], static fn(string $l): bool => stripos($l, 'Content-Length:') !== 0)];
        $has = static fn(string $name): bool => array_filter($lines, static fn(string $l): bool => stripos($l, "$name:") === 0) !== [];
        if (!$has('Accept')) {
            $lines[] = 'Accept:';
        }
        if (!$has('Content-Type')) {
            $lines[] = 'Content-Type:';
        }
        $lines[] = 'Expect:';

        $handle = curl_init($uri->AbsoluteUri);
        $method = strtoupper($request->Method->Method);
        $body = $content?->bytes() ?? (in_array($method, ['POST', 'PUT', 'PATCH'], true) ? '' : null);
        /** @var array<int, mixed> $options */
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 50,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use (&$received): int {
                if (preg_match('~^HTTP/\S+\s+\d{3}(?:\s+(.*))?$~', rtrim($line, "\r\n"), $m) === 1) {
                    $received = ['reason' => $m[1] ?? '', 'headers' => []]; // a redirect, or the final response
                } elseif ($received !== null && str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $received['headers'][] = [trim($name), trim($value)];
                }

                return strlen($line);
            },
        ];
        if (!$this->Timeout->equals(Timeout::$InfiniteTimeSpan)) {
            $options[CURLOPT_TIMEOUT_MS] = (int) ceil($this->Timeout->TotalMilliseconds);
        }
        match (true) {
            $method === 'HEAD' => $options[CURLOPT_NOBODY] = true,
            $method === 'POST' => $options[CURLOPT_POST] = true, // a redirect (301, 302, 303) makes it a GET, as .NET does
            $method === 'GET' && $body === null => $options[CURLOPT_HTTPGET] = true,
            default => $options[CURLOPT_CUSTOMREQUEST] = $request->Method->Method,
        };
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        // PHP for Windows trusts no certificate authority unless php.ini names a file of them (curl.cainfo,
        // openssl.cafile): HTTPS would fail with "unable to get local issuer certificate". .NET trusts Windows'
        // certificate store, which curl reads with this option.
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')
            && in_array(ini_get('curl.cainfo'), ['', false], true) && in_array(ini_get('openssl.cafile'), ['', false], true)) {
            $options[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        curl_setopt_array($handle, $options);

        return $handle;
    }

    /** @param array{reason: string, headers: list<array{0: string, 1: string}>}|null $received */
    private function response(\CurlHandle $handle, ?array $received, HttpRequestMessage $request, Uri $uri): HttpResponseMessage
    {
        $response = new HttpResponseMessage(HttpStatusCode::from((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE)));
        $reason = $received['reason'] ?? '';
        $response->ReasonPhrase = $reason === '' ? null : $reason;
        $response->Version = match (curl_getinfo($handle, CURLINFO_HTTP_VERSION)) {
            CURL_HTTP_VERSION_1_0 => new Version(1, 0),
            CURL_HTTP_VERSION_2_0 => new Version(2, 0),
            default => new Version(1, 1),
        };
        $content = new ReceivedContent((string) curl_multi_getcontent($handle));
        foreach ($received['headers'] ?? [] as [$name, $value]) {
            if (HttpHeaders::isContentHeader($name)) {
                $content->Headers->received($name, $value);
            } else {
                $response->Headers->received($name, $value);
            }
        }
        $response->Content = $content;
        $effective = curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
        if ($effective !== $uri->AbsoluteUri) {
            $request->RequestUri = new Uri($effective); // where the redirects ended
        }
        $response->RequestMessage = $request;

        return $response;
    }

    /** The exception of a request that failed, as .NET's: "Connection refused (localhost:8080)" (a SocketException in it), ... */
    private function failure(int $error, \CurlHandle $handle, Uri $uri): \Throwable
    {
        $where = "({$uri->Host}:{$uri->Port})";
        $detail = curl_error($handle) !== '' ? curl_error($handle) : (string) curl_strerror($error);
        $socket = $error === CURLE_COULDNT_RESOLVE_HOST ? SocketException::hostNotFound() : SocketException::ofErrno((int) curl_getinfo($handle, CURLINFO_OS_ERRNO), (string) curl_strerror($error));

        return match ($error) {
            CURLE_OPERATION_TIMEDOUT => new TaskCanceledException('The request was canceled due to the configured HttpClient.Timeout of ' . Op::doubleText($this->Timeout->TotalSeconds) . ' seconds elapsing.', new TimeoutException('The operation was canceled.')),
            CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT => new HttpRequestException(
                $error === CURLE_COULDNT_CONNECT ? HttpRequestError::ConnectionError : HttpRequestError::NameResolutionError,
                "{$socket->Message} $where",
                $socket,
            ),
            CURLE_GOT_NOTHING, CURLE_RECV_ERROR, CURLE_PARTIAL_FILE => new HttpRequestException(HttpRequestError::ResponseEnded, 'An error occurred while sending the request.', new IOException('The response ended prematurely.')),
            CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CACERT, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CIPHER, CURLE_SSL_CACERT_BADFILE
                => new HttpRequestException(HttpRequestError::SecureConnectionError, 'The SSL connection could not be established, see inner exception.', new IOException($detail)),
            default => new HttpRequestException(HttpRequestError::Unknown, 'An error occurred while sending the request.', new IOException($detail)),
        };
    }

    /** Stops a request in flight: it ends with TaskCanceledException. */
    private function cancel(\CurlHandle $handle): void
    {
        $id = spl_object_id($handle);
        if (!isset($this->pending[$id])) {
            return;
        }
        $task = $this->pending[$id][1];
        unset($this->pending[$id]);
        EventLoop::cancelRequest($handle);
        $task->fail(new TaskCanceledException('The operation was canceled.', new TaskCanceledException('The operation was canceled.')));
    }
}
