<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * stackalloc int[3], stackalloc[] { 1, 2 }: a Span<int> over a new array.
 */
final class StackAllocExpr extends Expr
{
    public function __construct(public readonly ArrayCreationExpr $array)
    {
    }
}
