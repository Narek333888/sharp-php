<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * foreach (var x in items) ..., or foreach (var (key, value) in pairs) ...
 */
final class ForeachStmt extends Stmt
{
    public function __construct(
        public readonly ?TypeRef $type,
        public readonly ?string $variable,
        /** foreach (var (a, b) in pairs): the variables. */
        public readonly ?TupleExpr $deconstruction,
        public readonly Expr $collection,
        public readonly Stmt $body,
    ) {
    }

    /** await foreach, await using */
    public bool $isAwait = false;
}
