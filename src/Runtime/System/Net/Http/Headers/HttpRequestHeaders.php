<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http\Headers;

/**
 * System.Net.Http.Headers.HttpRequestHeaders: the headers of a request (request.Headers), or the ones a client sends
 * with each (http.DefaultRequestHeaders):
 *
 *   http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", token);
 *   http.DefaultRequestHeaders.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
 *   http.DefaultRequestHeaders.Add("X-Api-Key", key);
 */
final class HttpRequestHeaders extends HttpHeaders
{
    /** The Authorization header, or null; null removes it. */
    public ?AuthenticationHeaderValue $Authorization {
        get => $this->first('Authorization', AuthenticationHeaderValue::class);
        set(?AuthenticationHeaderValue $value) {
            $this->replace('Authorization', $value);
        }
    }

    /** @var HttpHeaderValueCollection<MediaTypeWithQualityHeaderValue> the Accept header's media types */
    public HttpHeaderValueCollection $Accept {
        get => $this->accept ??= HttpHeaderValueCollection::ofObjects($this, 'Accept', MediaTypeWithQualityHeaderValue::class);
    }

    /** @var HttpHeaderValueCollection<ProductInfoHeaderValue> the User-Agent header's products */
    public HttpHeaderValueCollection $UserAgent {
        get => $this->userAgent ??= HttpHeaderValueCollection::ofObjects($this, 'User-Agent', ProductInfoHeaderValue::class);
    }

    /** @var HttpHeaderValueCollection<MediaTypeWithQualityHeaderValue>|null */
    private ?HttpHeaderValueCollection $accept = null;

    /** @var HttpHeaderValueCollection<ProductInfoHeaderValue>|null */
    private ?HttpHeaderValueCollection $userAgent = null;

    /** @internal */
    public function __construct() {}

    protected function holds(string $kind): bool
    {
        return $kind === 'request' || $kind === 'general';
    }
}
