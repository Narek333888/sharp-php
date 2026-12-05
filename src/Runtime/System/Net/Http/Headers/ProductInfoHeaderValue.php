<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http\Headers;

use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\FormatException;

/**
 * System.Net.Http.Headers.ProductInfoHeaderValue: a value of a User-Agent header, a product ("MyApp/1.0") or a comment
 * ("(compatible)"):
 *
 *   http.DefaultRequestHeaders.UserAgent.Add(new ProductInfoHeaderValue("MyApp", "1.0"));
 */
final class ProductInfoHeaderValue implements HeaderValue
{
    /** The product, or null for a comment. */
    public readonly ?ProductHeaderValue $Product;

    /** The comment, "(...)", or null for a product. */
    public readonly ?string $Comment;

    /**
     * @sharp-overload fn(string $productName, string|null $productVersion)
     * @sharp-overload fn(ProductHeaderValue $product)
     * @sharp-overload fn(string $comment)
     */
    public function __construct(ProductHeaderValue|string|null $productOrComment, ?string $productVersion = null)
    {
        if ($productOrComment instanceof ProductHeaderValue || func_num_args() > 1) {
            $this->Product = $productOrComment instanceof ProductHeaderValue ? $productOrComment : new ProductHeaderValue($productOrComment, $productVersion);
            $this->Comment = null;

            return;
        }
        if ($productOrComment === null || $productOrComment === '') {
            throw new ArgumentException('The value cannot be null or empty.', 'comment');
        }
        if (preg_match('/^\((?:[^()\\\\]|\\\\.|\((?:[^()\\\\]|\\\\.)*\))*\)$/', $productOrComment) !== 1) {
            throw new FormatException("The format of value '$productOrComment' is invalid.");
        }
        $this->Product = null;
        $this->Comment = $productOrComment;
    }

    /** ProductInfoHeaderValue.Parse("MyApp/1.0"): FormatException when it is not one. */
    public static function parse(?string $input): self
    {
        return self::parseOrNull($input) ?? throw new FormatException("The format of value '$input' is invalid.");
    }

    /** @param-out self|null $parsedValue */
    public static function tryParse(?string $input, mixed &$parsedValue): bool
    {
        $parsedValue = self::parseOrNull($input);

        return $parsedValue !== null;
    }

    /**
     * The value a text is, or null.
     *
     * @internal
     */
    public static function parseOrNull(?string $input): ?self
    {
        $input = trim((string) $input);
        if (str_starts_with($input, '(')) {
            try {
                return new self($input);
            } catch (FormatException) {
                return null;
            }
        }
        $product = ProductHeaderValue::parseOrNull($input);

        return $product === null ? null : new self($product);
    }

    /** The product, or the comment. */
    public function toString(): string
    {
        return $this->Product?->toString() ?? (string) $this->Comment;
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    public function equals(mixed $obj): bool
    {
        return $obj instanceof self && ($this->Product !== null ? $this->Product->equals($obj->Product) : $obj->Product === null && $this->Comment === $obj->Comment);
    }

    public function getHashCode(): int
    {
        return \SharpPhp\Runtime\Op::hashCode(strtolower($this->toString()));
    }
}
