<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * A type as written in source. Arrays use the name "[]" with the element in $args[0].
 */
final class TypeRef extends Node
{
    public function __construct(
        public readonly string $name,
        /** @var list<TypeRef> */
        public readonly array $args,
        public readonly bool $nullable,
        /** @var list<?string> the element names of a tuple type, whose name is "()" */
        public readonly array $names = [],
    ) {
    }

    /** typeof(List<>), typeof(Dictionary<,>): the number of type parameters of an unbound generic type, else 0. */
    public int $unbound = 0;
}
