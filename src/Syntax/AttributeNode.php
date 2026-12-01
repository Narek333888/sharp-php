<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * [JsonPropertyName("id")] of a declaration. $target is "property" in [property: JsonIgnore].
 */
final class AttributeNode extends Node
{
    public function __construct(
        public readonly TypeRef $name,
        /** @var list<Argument> the constructor's arguments */
        public readonly array $args,
        /** @var array<string, Expr> the properties it sets: Name = "x" */
        public readonly array $properties,
        public readonly ?string $target = null,
    ) {
    }

    /** Whether it is the attribute of that (short) name. */
    public function is(string $name): bool
    {
        $short = substr((string) strrchr('.' . $this->name->name, '.'), 1);

        return $short === $name || $short === $name . 'Attribute';
    }

    /** The text it was given: "id" of [JsonPropertyName("id")]. */
    public function text(): ?string
    {
        $value = ($this->args[0] ?? null)?->value;

        return $value instanceof LiteralExpr && $value->kind === 'string' ? $value->stringValue() : null;
    }
}
