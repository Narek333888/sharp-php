<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * name: before a statement, a target of goto
 */
final class LabelStmt extends Stmt
{
    public function __construct(
        public readonly string $name,
        public readonly Stmt $statement,
    ) {
    }
}
