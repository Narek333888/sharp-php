<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * new int[5], new int[2, 3], new[] { ... }, new int[,] { { ... } }, and the initializer { ... } of a variable or inside
 * another one.
 */
final class ArrayCreationExpr extends Expr
{
    public function __construct(
        public readonly ?TypeRef $elementType,
        /** @var list<Expr> */
        public readonly array $sizes,
        /** @var list<Expr>|null */
        public readonly ?array $elements,
        /** The number of dimensions; null when it is that of the variable's type. */
        public readonly ?int $rank = null,
        /** { ... } without new inside another initializer. */
        public readonly bool $isNested = false,
    ) {}

    /** Where the { of the initializer of new int[3] { ... } is (C# reports a wrong length there). */
    public int $braceLine = 0;
    public int $braceColumn = 0;
}
