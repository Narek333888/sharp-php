<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * Where a local function is declared. One that uses variables of the code around it becomes a closure there; any other
 * is a private method of the class, and this statement does nothing.
 */
final class LocalFunctionStmt extends Stmt
{
    /** The function, when it is a closure. (Until then it is not part of the tree.) */
    public ?MethodDecl $closure = null;

    public function __construct(private readonly MethodDecl $function)
    {
    }

    public function function(): MethodDecl
    {
        return $this->function;
    }
}
