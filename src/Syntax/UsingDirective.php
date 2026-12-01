<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * using A.B; / using X = A.B.C;
 */
final class UsingDirective extends Node
{
    public function __construct(
        public readonly string $name,
        public readonly ?string $alias,
        public readonly bool $isStatic = false,
        public readonly bool $isGlobal = false,
        /** using Names = List<string>: the type an alias stands for, when it is more than a name. */
        public readonly ?TypeRef $type = null,
    ) {
    }
}
