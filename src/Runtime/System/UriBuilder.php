<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System;

/**
 * System.UriBuilder: an address made of its parts.
 */
final class UriBuilder
{
    public string $Scheme = 'http';

    public string $Host = 'localhost';

    public int $Port = -1;

    public string $Path = '/';

    public string $Query = '';

    public string $Fragment = '';

    public string $UserName = '';

    public string $Password = '';

    public Uri $Uri {
        get => new Uri($this->toString());
    }

    /** (), (address), (scheme, host[, port[, path]]) */
    public function __construct(Uri|string|null $uri = null, ?string $host = null, int $port = -1, string $path = '/')
    {
        if ($host !== null) {
            [$this->Scheme, $this->Host, $this->Port, $this->Path] = [(string) $uri, $host, $port, $path];

            return;
        }
        if ($uri !== null) {
            $uri = $uri instanceof Uri ? $uri : new Uri(str_contains($uri, '://') ? $uri : "http://$uri");
            [$this->Scheme, $this->Host, $this->Path, $this->Query, $this->Fragment] = [$uri->Scheme, $uri->Host, $uri->AbsolutePath, $uri->Query, $uri->Fragment];
            $this->Port = $uri->Port;
        }
    }

    /** "https://example.com:8080/a?x=1" */
    public function toString(): string
    {
        $default = ['http' => 80, 'https' => 443][$this->Scheme] ?? -1;
        $user = $this->UserName !== '' ? $this->UserName . ($this->Password !== '' ? ':' . $this->Password : '') . '@' : '';
        $query = $this->Query === '' || str_starts_with($this->Query, '?') ? $this->Query : '?' . $this->Query;
        $fragment = $this->Fragment === '' || str_starts_with($this->Fragment, '#') ? $this->Fragment : '#' . $this->Fragment;

        return $this->Scheme . '://' . $user . $this->Host . ($this->Port === -1 || $this->Port === $default ? '' : ':' . $this->Port)
            . (str_starts_with($this->Path, '/') ? $this->Path : '/' . $this->Path) . $query . $fragment;
    }
}
