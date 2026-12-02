<?php

declare(strict_types=1);

namespace SharpPhp\Parser\Concerns;

use SharpPhp\Syntax\CatchClause;
use SharpPhp\Syntax\DeclarationExpr;
use SharpPhp\Syntax\ForeachStmt;
use SharpPhp\Syntax\LocalFunctionStmt;
use SharpPhp\Syntax\MethodDecl;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\NodeFinder;
use SharpPhp\Syntax\Parameter;
use SharpPhp\Syntax\Pattern;
use SharpPhp\Syntax\PropertyDecl;
use SharpPhp\Syntax\Stmt;
use SharpPhp\Syntax\TypeRef;
use SharpPhp\Syntax\VarDeclarator;

/**
 * Local functions: the statement that declares one, and what it becomes. One that uses no variable of the code
 * around it becomes a method of the type (static in static code), so it can be generic, recursive, an iterator or async
 * and be called before its declaration; one that does, or whose method would clash with another of the same name,
 * becomes a closure where it is declared.
 *
 * @internal part of {@see \SharpPhp\Parser\Parser}
 */
trait ParsesLocalFunctions
{
    /** @var array<int, LocalFunctionStmt> the statement of each local function, by the function's object id */
    private array $localStatements = [];

    /**
     * A local function ("static int Square(int x) => x * x;", "async Task SaveAsync() { ... }"):
     * compiled to a private method of the type (static in static code), so it can be generic,
     * recursive, an iterator or async, and be called before its declaration, or to a closure where
     * it is declared when it uses variables of the code around it (see takeLocalFunctions()).
     */
    private function tryParseLocalFunction(): ?Stmt
    {
        $start = $this->pos;
        $token = $this->current();
        if ($this->inAsync && $token->isIdentifier('await') && $this->startsAwaitOperand($this->peek(1))) {
            return null;
        }
        $modifiers = [];
        while ($this->current()->is('static') || ($this->current()->isIdentifier('async') && !$this->peek(1)->is('(') && !$this->peek(1)->is('=>'))) {
            $modifiers[] = $this->advance()->text();
        }
        $returnsRef = $this->accept('ref') !== null;
        if ($returnsRef) {
            $this->accept('readonly');
        }
        $typeToken = $this->current();
        if ($typeToken->is('void')) {
            $this->advance();
            $type = (new TypeRef('void', [], false))->at($typeToken);
        } else {
            $type = $this->tryParseType();
        }
        if ($type === null || !$this->current()->isIdentifier() || !($this->peek(1)->is('(') || $this->peek(1)->is('<'))) {
            $this->pos = $start;

            return null;
        }
        $nameToken = $this->advance();
        $typeParams = $this->check('<') ? $this->parseTypeParameterList() : [];
        if (!$this->check('(')) {
            $this->pos = $start;

            return null;
        }
        // A local function of a generic method may use the method's T: the method it becomes has it too
        // (inferred from the arguments).
        $typeParams = [...array_values(array_diff($this->enclosingTypeParams, $typeParams)), ...$typeParams];
        $params = $this->parseParameterList();
        $constraints = $this->parseConstraints();
        $outerStatic = $this->inStaticMember;
        $outerTypeParams = $this->enclosingTypeParams;
        $static = in_array('static', $modifiers, true) || $outerStatic;
        try {
            $this->inStaticMember = $static;
            $this->enclosingTypeParams = $typeParams;
            [$body, $exprBody] = $this->inAsyncContext(in_array('async', $modifiers, true), fn (): array => $this->parseMethodBody());
        } finally {
            $this->inStaticMember = $outerStatic;
            $this->enclosingTypeParams = $outerTypeParams;
        }
        if ($body === null && $exprBody === null) {
            throw $this->error("'{$nameToken->text()}' must declare a body", $nameToken, 'SP0501');
        }
        $methodModifiers = ['private', ...($static ? ['static'] : []), ...(in_array('async', $modifiers, true) ? ['async'] : [])];
        $this->localFunctions[] = (new MethodDecl($methodModifiers, $type, $nameToken->text(), $typeParams, $params, $body, $exprBody, 'method', null, [], $constraints, isLocalFunction: true))->at($nameToken)->named($nameToken);
        $function = $this->localFunctions[count($this->localFunctions) - 1];
        $function->doc = $token->doc;
        $function->isDeclaredStatic = in_array('static', $modifiers, true);
        $function->returnsRef = $returnsRef;

        $statement = (new LocalFunctionStmt($function))->at($token);
        $this->localStatements[spl_object_id($function)] = $statement;

        return $statement;
    }

    /**
     * The local functions parsed since the last call, which become methods of the type. $enclosing
     * is the code around them: they cannot use its variables.
     *
     * @param list<Node> $enclosing
     * @return list<MethodDecl>
     */
    private function takeLocalFunctions(array $enclosing): array
    {
        $functions = $this->localFunctions;
        $this->localFunctions = [];
        if ($functions === []) {
            return [];
        }
        $names = self::declaredNames($enclosing);
        foreach ($functions as $function) {
            $function->enclosingLocals = $names;
        }
        $closures = self::closures($functions, $enclosing, $names);

        return array_values(array_filter($functions, static fn (MethodDecl $f): bool => !isset($closures[spl_object_id($f)])));
    }

    /**
     * Local functions that would become methods of the same name as another (two methods with a local function F):
     * closures where they are declared instead.
     *
     * @param list<Node> $members
     * @return list<Node>
     */
    private function closuresOfClashes(array $members): array
    {
        $count = [];
        foreach ($members as $member) {
            $name = $member instanceof MethodDecl || $member instanceof PropertyDecl ? strtolower($member->name) : null;
            if ($name !== null) {
                $count[$name] = ($count[$name] ?? 0) + 1;
            }
        }
        $kept = [];
        foreach ($members as $member) {
            $statement = $member instanceof MethodDecl ? $this->localStatements[spl_object_id($member)] ?? null : null;
            if ($statement !== null && $member->isLocalFunction && ($count[strtolower($member->name)] ?? 0) > 1) {
                $statement->closure = $member;
                continue;
            }
            $kept[] = $member;
        }

        return $kept;
    }

    /**
     * The local functions that use variables of the code around them (or other such functions): they become closures
     * where they are declared, while the others become methods.
     *
     * @param list<MethodDecl> $functions
     * @param list<Node> $enclosing
     * @param list<string> $outerNames
     * @return array<int, true> by object id
     */
    private static function closures(array $functions, array $enclosing, array $outerNames): array
    {
        $bodyOf = static fn (MethodDecl $f): array => [$f->body, $f->exprBody, ...$f->params];
        $statements = [];
        $inside = [];
        foreach ($functions as $f) {
            $inside[spl_object_id($f)] = [];
            foreach (NodeFinder::all($bodyOf($f), static fn (Node $n): bool => $n instanceof LocalFunctionStmt) as $stmt) {
                \assert($stmt instanceof LocalFunctionStmt);
                $inside[spl_object_id($f)][] = $stmt->function();
                $statements[spl_object_id($stmt->function())] = $stmt;
            }
        }
        foreach (NodeFinder::all($enclosing, static fn (Node $n): bool => $n instanceof LocalFunctionStmt) as $stmt) {
            \assert($stmt instanceof LocalFunctionStmt);
            $statements[spl_object_id($stmt->function())] = $stmt;
        }
        $own = [];
        $visible = [];
        foreach ($functions as $f) {
            $own[spl_object_id($f)] = self::declaredNames(array_values(array_filter($bodyOf($f))));
            $visible[spl_object_id($f)] = $outerNames;
        }
        $see = static function (MethodDecl $f) use (&$see, &$visible, $inside, $own): void {
            foreach ($inside[spl_object_id($f)] as $inner) {
                $visible[spl_object_id($inner)] = [...$visible[spl_object_id($f)], ...$own[spl_object_id($f)]];
                $see($inner);
            }
        };
        $isInner = array_merge(...array_values($inside));
        foreach ($functions as $f) {
            if (!in_array($f, $isInner, true)) {
                $see($f);
            }
        }
        $captured = [];
        $used = [];
        foreach ($functions as $f) {
            $id = spl_object_id($f);
            $used[$id] = array_map(static fn (Node $n): string => $n instanceof NameExpr ? $n->name : '', NodeFinder::all($bodyOf($f), static fn (Node $n): bool => $n instanceof NameExpr));
            $captured[$id] = array_values(array_diff(array_intersect($visible[$id], $used[$id]), $own[$id]));
            $f->enclosingLocals = array_values(array_unique($visible[$id]));
        }
        do {
            $changed = false;
            foreach ($functions as $f) {
                $id = spl_object_id($f);
                foreach ($functions as $other) {
                    $otherId = spl_object_id($other);
                    // What a function inside it captures, unless it is its own; another function that is a closure.
                    $more = in_array($other, $inside[$id], true) ? array_diff($captured[$otherId], $own[$id]) : [];
                    if ($other !== $f && $captured[$otherId] !== [] && in_array($other->name, $used[$id], true) && !in_array($other, $inside[$id], true)) {
                        $more[] = $other->name;
                    }
                    foreach (array_diff($more, $captured[$id]) as $name) {
                        $captured[$id][] = $name;
                        $changed = true;
                    }
                }
            }
        } while ($changed);

        $closures = [];
        foreach ($functions as $f) {
            $id = spl_object_id($f);
            if ($captured[$id] !== [] && !$f->isDeclaredStatic && isset($statements[$id])) {
                $statements[$id]->closure = $f;
                $closures[$id] = true;
            }
        }

        return $closures;
    }

    /**
     * The names of the variables and parameters declared in $roots.
     *
     * @param list<Node> $roots
     * @return list<string>
     */
    private static function declaredNames(array $roots): array
    {
        $names = [];
        foreach (NodeFinder::all($roots, static fn (Node $n): bool => true) as $node) {
            $name = match (true) {
                $node instanceof VarDeclarator, $node instanceof Parameter, $node instanceof DeclarationExpr => $node->name,
                $node instanceof ForeachStmt, $node instanceof CatchClause => $node->variable,
                $node instanceof Pattern => $node->designation,
                default => null,
            };
            if ($name !== null && $name !== '_') {
                $names[$name] = true;
            }
        }

        return array_keys($names);
    }
}
