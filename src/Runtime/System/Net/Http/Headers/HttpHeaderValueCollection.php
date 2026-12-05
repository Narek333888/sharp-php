<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http\Headers;

use SharpPhp\Runtime\System\ArgumentNullException;
use SharpPhp\Runtime\System\FormatException;

/**
 * System.Net.Http.Headers.HttpHeaderValueCollection<T>: the values of one header as objects, a view of the headers:
 *
 *   http.DefaultRequestHeaders.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
 *   http.DefaultRequestHeaders.UserAgent.ParseAdd("MyApp/1.0");
 *
 * @template T
 * @sharp-element T
 *
 * @implements \IteratorAggregate<int, T>
 */
final class HttpHeaderValueCollection implements \IteratorAggregate, \Countable
{
    public int $Count {
        get => count($this->items());
    }

    public bool $IsReadOnly {
        get => false;
    }

    /** @param class-string<HeaderValue>|null $class the values' class; null: the values are text */
    private function __construct(private readonly HttpHeaders $headers, private readonly string $name, private readonly ?string $class) {}

    /**
     * The values of a typed header (headers.Accept).
     *
     * @internal
     * @template V of HeaderValue
     * @param class-string<V> $class
     * @return self<V>
     */
    public static function ofObjects(HttpHeaders $headers, string $name, string $class): self
    {
        /** @var self<V> */
        return new self($headers, $name, $class);
    }

    /**
     * The values of a header as text (content.Headers.ContentLanguage).
     *
     * @internal
     * @return self<string>
     */
    public static function ofTexts(HttpHeaders $headers, string $name): self
    {
        /** @var self<string> */
        return new self($headers, $name, null);
    }

    /** @param T|null $item */
    public function add(mixed $item): void
    {
        $item ?? throw new ArgumentNullException('item');
        $item instanceof HeaderValue ? $this->headers->addObject($this->name, $item) : $this->headers->add($this->name, is_string($item) ? $item : null);
    }

    /** collection.ParseAdd("a/b, c/d"): FormatException when a value is not valid (nothing is added then). */
    public function parseAdd(?string $input): void
    {
        $this->headers->add($this->name, $input);
    }

    /** collection.TryParseAdd(text): false when a value is not valid (nothing is added then). */
    public function tryParseAdd(?string $input): bool
    {
        try {
            $this->headers->add($this->name, $input);
        } catch (FormatException) {
            return false;
        }

        return true;
    }

    public function clear(): void
    {
        $this->headers->removeHeader($this->name);
    }

    /** @param T|null $item */
    public function contains(mixed $item): bool
    {
        $item ?? throw new ArgumentNullException('item');

        return $item instanceof HeaderValue ? $this->headers->containsObject($this->name, $item) : in_array($item, $this->items(), true);
    }

    /** @param T|null $item */
    public function remove(mixed $item): bool
    {
        $item ?? throw new ArgumentNullException('item');

        return $item instanceof HeaderValue ? $this->headers->removeObject($this->name, $item) : is_string($item) && $this->headers->removeText($this->name, $item);
    }

    /** The values as the header writes them: "application/json, text/plain; q=0.5". */
    public function toString(): string
    {
        return $this->headers->joined($this->name);
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    /** @return \Generator<int, T> */
    public function getIterator(): \Generator
    {
        yield from $this->items();
    }

    /** @return list<T> */
    private function items(): array
    {
        /** @var list<T> */
        return $this->class === null ? $this->headers->texts($this->name) : $this->headers->objects($this->name, $this->class);
    }

    public function count(): int
    {
        return count($this->items());
    }
}
