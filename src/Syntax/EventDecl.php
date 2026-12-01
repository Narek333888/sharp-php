<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * event Action Changed { add { ... } remove { ... } }: its accessors are the methods add_Changed and remove_Changed.
 */
final class EventDecl extends Node
{
    public function __construct(
        /** @var list<string> */
        public readonly array $modifiers,
        public readonly TypeRef $type,
        public readonly string $name,
    ) {
    }
}
