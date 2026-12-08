<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\EmitStep;
use SharpPhp\CodeGen\Emitted;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\AwaitExpr;
use SharpPhp\Syntax\AssignExpr;
use SharpPhp\Syntax\RefExpr;
use SharpPhp\Syntax\LabelStmt;
use SharpPhp\Syntax\GotoStmt;
use SharpPhp\Syntax\CheckedStmt;
use SharpPhp\CodeGen\FunctionContext;
use SharpPhp\CodeGen\LambdaContext;
use SharpPhp\CodeGen\CodeWriter;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Syntax\MethodDecl;
use SharpPhp\Syntax\LocalFunctionStmt;
use SharpPhp\Syntax\BinaryExpr;
use SharpPhp\Syntax\Block;
use SharpPhp\Syntax\BreakStmt;
use SharpPhp\Syntax\ContinueStmt;
use SharpPhp\Syntax\DoStmt;
use SharpPhp\Syntax\EmptyStmt;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\ExprStmt;
use SharpPhp\Syntax\ForeachStmt;
use SharpPhp\Syntax\ForStmt;
use SharpPhp\Syntax\IfStmt;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\LiteralExpr;
use SharpPhp\Syntax\LocalDecl;
use SharpPhp\Syntax\LockStmt;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\NodeFinder;
use SharpPhp\Syntax\ReturnStmt;
use SharpPhp\Syntax\Stmt;
use SharpPhp\Syntax\SwitchStmt;
use SharpPhp\Syntax\ThrowStmt;
use SharpPhp\Syntax\TryStmt;
use SharpPhp\Syntax\UnaryExpr;
use SharpPhp\Syntax\UsingStmt;
use SharpPhp\Syntax\WhileStmt;
use SharpPhp\Syntax\YieldStmt;

/**
 * Statements: blocks, local declarations and local functions, if, the loops, switch, try, using, lock, goto, yield,
 * return and throw, with the rules on reachability and definite assignment that C# checks in them.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsStatements
{
    /** C# exception => PHP engine errors that should be caught by the same catch clause. */
    private const NATIVE_EXCEPTIONS = [
        'System\\DivideByZeroException' => ['DivisionByZeroError'],
        'System\\ArithmeticException' => ['ArithmeticError'],
        'System\\InvalidCastException' => ['TypeError'],
        'System\\ArgumentException' => ['ValueError'],
    ];

    /** @param list<Stmt> $statements */
    private function statements(array $statements): void
    {
        // A local's scope is its whole block, also before its declaration (CS0841, CS0136).
        foreach ($statements as $statement) {
            if ($statement instanceof LocalDecl) {
                foreach ($statement->declarators as $declarator) {
                    $this->scope->declarations()->declareLater($declarator->name);
                }
            }
        }
        $functions = [];
        foreach ($statements as $statement) {
            if ($statement instanceof LocalFunctionStmt && $statement->closure !== null) {
                $functions[] = [$statement->closure, $this->declareLocalFunction($statement->closure)];
            }
        }
        $mark = $this->w->mark();
        $writer = $this->w;
        foreach ($statements as $statement) {
            // A return or throw with an error still ends the code that follows: no "not all code paths return a value".
            $this->tolerating(fn() => $this->statement($statement), $statement instanceof ReturnStmt || $statement instanceof ThrowStmt);
        }
        if ($functions !== []) {
            // Now that the variables of the block are known. The closures come first, as they may be called anywhere.
            $writer->insert($mark, $this->localFunctions($functions));
        }
    }

    /** A local function that is a closure: a variable with the name and the signature of a method. */
    private function declareLocalFunction(MethodDecl $function): MemberSymbol
    {
        $outer = $this->currentFunction();
        $typeParams = $this->declarator->typeParamsOf($function, $this->ctx, $outer->typeParams);
        $member = new MemberSymbol(
            'method',
            $function->name,
            true,
            $this->resolver->resolve($function->returnType ?? throw new \LogicException('Local functions have a return type'), $this->ctx, $typeParams),
            $this->currentClass(),
            $this->declarator->parametersOf($function, $this->ctx, $typeParams),
            $function->typeParams,
            'public',
        );
        $member->isLocalFunction = true;
        $member->reified = $this->declarator->reifiedOf($function);
        $member->constraints = $this->declarator->constraintsOf($function, $this->ctx, $typeParams);
        $member->returnsRef = $function->returnsRef;
        $member->doc = $function->doc;
        $member->phpName = '$' . $function->name;
        $member->location = [$this->file->path, $function->line, $function->column];
        $this->declareLocal($function->name, Type::closure([...array_map(static fn(ParameterSymbol $p): Type => $p->type, $member->params), $member->type]), $function);
        $this->scope->declarations()->declareFunction($function->name, $member);
        // A closure refers to itself and to the others through their variables.
        if ($outer->root()->reassigned !== null) {
            $outer->root()->reassigned[$function->name] = true;
        }

        return $member;
    }

    /** @param list<array{0: MethodDecl, 1: MemberSymbol}> $functions */
    private function localFunctions(array $functions): CodeWriter
    {
        $out = new CodeWriter();
        $flow = $this->flow->save();
        foreach ($functions as [$function, $member]) {
            $this->flow->restore([]);
            [$code, $captured] = $this->localFunction($function, $member);
            $out->sourceLine = $function->line;
            $own = array_intersect($captured, array_diff($this->scope->ownNames(), array_map(static fn(array $f): string => $f[0]->name, $functions)));
            if ($own !== [] && in_array('loop', $this->currentFunction()->breakables, true)) {
                // Each iteration has variables of its own.
                $out->line('unset(' . implode(', ', array_map(static fn(string $n): string => '$' . $n, $own)) . ');');
            }
            $out->line("\${$function->name} = $code;");
        }
        $this->flow->restore($flow);

        return $out;
    }

    /** @return array{0: string, 1: list<string>} the closure, and the variables it captures */
    private function localFunction(MethodDecl $function, MemberSymbol $member): array
    {
        $outer = $this->currentFunction();
        $async = in_array('async', $function->modifiers, true);
        $isGenerator = $function->body !== null && NodeFinder::contains($function->body, static fn(\SharpPhp\Syntax\Node $n): bool => $n instanceof YieldStmt);
        $asyncIterator = $async && $isGenerator && $member->type->isAsyncSequence();
        $bodyType = $async && !$asyncIterator ? $this->asyncResultType($member->type) ?? throw $this->error('SP1983', 'The return type of an async method must be void, Task, Task<T>, a task-like type, IAsyncEnumerable<T>, or IAsyncEnumerator<T>', $this->nameAt($function)) : $member->type;
        $context = new LambdaContext();
        $typeParams = $this->declarator->typeParamsOf($function, $this->ctx, $outer->typeParams);
        $inner = new FunctionContext($outer->isStatic, $bodyType, $typeParams, $outer);
        $inner->isAsync = $async;
        $inner->member = $member;
        $inner->doc = $function->doc;

        return $this->inScope(function () use ($function, $member, $inner, $async, $isGenerator, $asyncIterator, $bodyType, $context): array {
            $outerWriter = $this->w;
            $phpCallable = $this->phpCallable;
            $this->phpCallable = false;
            $this->w = new CodeWriter();
            $this->w->sourceLine = $function->line;
            $this->w->indent();
            if ($async || $isGenerator) {
                $this->w->indent();
            }
            try {
                $params = $this->inFunction($inner, function () use ($function, $bodyType, $member, $isGenerator): string {
                    $params = $this->withReified($this->parameters($function->params), $member->reified);
                    $this->emitParamConversions();
                    $this->methodBody($function, $bodyType);
                    if ($isGenerator) {
                        $this->emptyIteratorYield($function->body);
                    }
                    $this->requireOutParamsAssigned($function);
                    if ($function->body !== null && $bodyType->kind !== 'void') {
                        $this->requireReturnOnAllPaths($function->body, "'{$member->displayName()}'", $function);
                    }

                    return $params;
                });
                $body = $this->w->embedded();
            } finally {
                $this->w = $outerWriter;
                $this->phpCallable = $phpCallable;
            }
            $captured = array_keys($context->captures);
            $use = $captured === [] ? '' : ' use (' . implode(', ', array_map(static fn(string $n): string => '&$' . $n, $captured)) . ')';
            $static = $inner->isStatic ? 'static ' : '';
            $names = array_map(static fn(\SharpPhp\Syntax\Parameter $p): string => ($p->modifier === 'ref' || $p->modifier === 'out' ? '&$' : '$') . $p->name, $function->params);
            $names = [...$names, ...array_map(static fn(string $n): string => '$' . $n, array_values($member->reified))];
            $innerUse = [...$names, ...array_map(static fn(string $n): string => '&$' . $n, $captured)];
            $innerUse = $innerUse === [] ? '' : ' use (' . implode(', ', $innerUse) . ')';
            if ($async && !$asyncIterator) {
                $body = '    ' . ($member->type->kind === 'void' ? '' : 'return ') . $this->classRef(self::TASK_CLASS) . "::async({$static}function ()$innerUse {\n$body\n    });";
            } elseif ($isGenerator) {
                $sequence = 'new ' . $this->runtime($asyncIterator ? 'AsyncSequence' : 'Sequence') . "({$static}function ()$innerUse: \\Generator {\n$body\n    })";
                $body = '    return ' . ($member->type->isClass() && !$asyncIterator ? $this->runtime('Enumerator') . "::of($sequence)" : $sequence) . ';';
            }
            $return = $isGenerator && $member->type->kind === 'iterable' ? 'iterable' : $this->signatureTypeDecl($member->type);

            return ["{$static}function " . ($function->returnsRef ? '&' : '') . "($params)$use" . ($return !== null ? ": $return" : '') . " {\n$body\n}", $captured];
        }, $context);
    }

    /**
     * Emits one statement by its kind, after setting the source line for the line map; an EmitStep runs its callback
     * (the rest of a using statement). SP1010 for a statement that is not supported.
     */
    private function statement(Stmt $s): void
    {
        $this->w->sourceLine = $s->line;

        match (true) {
            $s instanceof Block => $this->blockStatement($s),
            $s instanceof LocalDecl => $this->localDeclaration($s),
            $s instanceof ExprStmt && $s->expr instanceof AssignExpr && $s->expr->value instanceof RefExpr => $this->w->line($this->place($s->expr->target)->code . ' = &' . $this->variable($s->expr->value)->code . ';'),
            $s instanceof ExprStmt => $this->w->line($this->effect($s->expr) . ';'),
            $s instanceof IfStmt => $this->ifStatement($s),
            $s instanceof WhileStmt => $this->whileStatement($s),
            $s instanceof DoStmt => $this->doStatement($s),
            $s instanceof ForStmt => $this->forStatement($s),
            $s instanceof ForeachStmt => $this->foreachStatement($s),
            $s instanceof SwitchStmt => $this->switchStatement($s),
            $s instanceof ReturnStmt => $this->returnStatement($s),
            $s instanceof BreakStmt => $this->breakStatement($s),
            $s instanceof ContinueStmt => $this->continueStatement($s),
            $s instanceof ThrowStmt => $this->throwStatement($s),
            $s instanceof TryStmt => $this->tryStatement($s),
            $s instanceof YieldStmt => $this->yieldStatement($s),
            $s instanceof UsingStmt => $this->usingStatement($s),
            $s instanceof LockStmt => $this->lockStatement($s),
            $s instanceof EmitStep => ($s->emit)(),
            $s instanceof CheckedStmt => $this->withOverflow($s->checked, fn() => $this->blockStatement($s->block)),
            $s instanceof GotoStmt => $this->gotoStatement($s),
            $s instanceof LabelStmt => $this->labelStatement($s),
            $s instanceof EmptyStmt, $s instanceof LocalFunctionStmt => null,
            default => throw $this->error('SP1010', 'Unsupported statement', $s),
        };
    }

    /** Emits the body of a compound statement (inside braces already written by the caller). */
    private function body(Stmt $s): void
    {
        $this->w->indent();
        $this->inScope(function () use ($s): void {
            if ($s instanceof Block) {
                $this->statements($s->statements);
            } else {
                if ($s instanceof LocalDecl) {
                    throw $this->error('SP1023', 'Embedded statement cannot be a declaration', $s);
                }
                $this->statement($s);
            }
        });
        $this->w->outdent();
    }

    private function blockStatement(Block $block): void
    {
        $this->w->line('{');
        $this->body($block);
        $this->w->line('}');
    }

    /** @param 'using'|null $kind a using statement's resource (CS1656 when it is assigned) */
    private function localDeclaration(LocalDecl $s, ?string $kind = null): void
    {
        if ($s->isConst && $s->type?->name === 'var' && $s->type->args === [] && $this->resolver->findClass('var', $this->ctx, $s) === null) {
            throw $this->error('SP0822', 'Implicitly-typed variables cannot be constant', $s->type);
        }
        $declared = $s->type !== null ? $this->resolveType($s->type) : null;
        $kind = $s->isConst ? 'const' : $kind;
        if ($declared !== null && $declared->kind === 'class' && $this->symbolForType($declared)?->isStatic === true) {
            throw $this->error('SP0723', "Cannot declare a variable of static type '{$declared->display()}'", $s->type ?? $s);
        }

        foreach ($s->isRef ? $s->declarators : [] as $declarator) {
            $this->w->sourceLine = $declarator->line;
            if (!$declarator->init instanceof RefExpr) {
                throw $this->error('SP8172', 'Cannot initialize a by-reference variable with a value', $declarator);
            }
            $variable = $this->variable($declarator->init);
            if ($declared !== null && $this->signatures->identity($declared) !== $this->signatures->identity($variable->type) && !$variable->type->isUnknown()) {
                throw $this->error('SP8173', "The expression must be of type '{$declared->display()}' because it is being assigned by reference", $declarator->init->target);
            }
            $this->declareLocal($declarator->name, $declared ?? $variable->type, $declarator);
            $this->w->line("\${$declarator->name} = &{$variable->code};");
        }
        foreach ($s->isRef ? [] : $s->declarators as $declarator) {
            $this->w->sourceLine = $declarator->line;
            if ($s->isConst && $declarator->init === null) {
                throw $this->error('SP0145', 'A const field requires a value to be provided', $declarator);
            }
            if ($s->isConst && !$this->isCSharpConstant($declarator->init)) {
                throw $this->startError('SP0133', "The expression being assigned to '{$declarator->name}' must be constant", $declarator->init);
            }
            if ($declarator->init === null) {
                if ($declared === null) {
                    throw $this->error('SP0818', 'Implicitly-typed variables must be initialized', $declarator);
                }
                $this->declareLocal($declarator->name, $declared, $declarator, assigned: false);
                continue;
            }

            try {
                if ($declared !== null) {
                    $value = $this->convert($declarator->init, $declared);
                } else {
                    $converting = $this->converting;
                    $this->converting = [$declarator->init, null];
                    try {
                        $value = $this->expr($declarator->init);
                    } finally {
                        $this->converting = $converting;
                    }
                    // var f = F of several methods F: C# cannot tell which (CS8917).
                    if ($value->group !== null && $value->overloads > 1) {
                        throw $this->startError('SP8917', 'The delegate type could not be inferred.', $declarator->init);
                    }
                    $value = $this->copied($value);
                }
            } catch (\SharpPhp\Compiler\CompileError $e) {
                // Analysis mode goes on after the error: later uses of the variable still resolve.
                if ($this->model !== null && !$this->scope->declaresLocally($declarator->name)) {
                    $this->declareLocal($declarator->name, $declared ?? Type::mixed(), $declarator);
                }
                throw $e;
            }
            if ($declared === null && $value->type->isNull()) {
                throw $this->error('SP0815', "Cannot assign <null> to an implicitly-typed variable", $declarator);
            }
            if ($declared === null && $value->type->kind === 'void') {
                throw $this->error('SP0815', 'Cannot assign void to an implicitly-typed variable', $declarator);
            }
            $this->declareLocal($declarator->name, $declared ?? $value->type, $declarator, kind: $kind);
            if ($s->isConst && $value->intValue !== null) {
                $this->scope->declarations()->setConstant($declarator->name, $value->intValue);
            }
            if ($s->isConst && $this->isNaNConstant($declarator->init)) {
                $this->scope->declarations()->nanConstants[$declarator->name] = true;
            }
            $root = $this->fn?->root();
            if ($root !== null && isset($root->reassigned[$declarator->name], $root->capturedByLambdas[$declarator->name])
                && in_array('loop', $this->fn->breakables, true)) {
                // A lambda captures this variable by reference: each iteration needs a new one, as in C#.
                $this->w->line('unset($' . $declarator->name . ');');
            }
            $this->w->line('$' . $declarator->name . ' = ' . $value->code . ';');
        }
    }

    private function condition(\SharpPhp\Syntax\Expr $expr): string
    {
        return $this->truth($expr)->code;
    }

    /** switch (flag) { case true: ... case false: ... } handles every bool. */
    private function coversTrueAndFalse(SwitchStmt $s): bool
    {
        $values = [];
        foreach ($s->sections as $section) {
            foreach ($section->labels as $label) {
                $expr = $label->isConstantCase() && $label->when === null ? $label->pattern?->expr : null;
                if ($expr instanceof LiteralExpr && $expr->kind === 'bool') {
                    $values[$expr->value ? 'true' : 'false'] = true;
                }
            }
        }

        return count($values) === 2;
    }

    /**
     * Whether a condition is a C# constant expression equal to true: the literal, a const field
     * (while (Forever)) or !, && and || over those. Such loops only end through break.
     */
    private function isConstantTrue(Expr $condition): bool
    {
        return $this->constantCondition($condition, 0) === true;
    }

    /**
     * The value of a condition that is a C# constant, or null: a literal (folded), !, && and || over constants, a
     * const field (Verbose, Config.Verbose) followed to its value; past a $depth of 16 (const fields that refer to
     * each other) it gives up.
     */
    private function constantCondition(Expr $e, int $depth): ?bool
    {
        if ($depth > 16) {
            return null; // const fields referring to each other in a cycle
        }
        $value = $this->evaluateConstant($e);
        if (is_bool($value)) {
            return $value;
        }
        if ($e instanceof UnaryExpr && $e->operator === '!' && !$e->postfix) {
            $operand = $this->constantCondition($e->operand, $depth + 1);

            return $operand === null ? null : !$operand;
        }
        if ($e instanceof BinaryExpr && ($e->operator === '&&' || $e->operator === '||')) {
            $left = $this->constantCondition($e->left, $depth + 1);
            $right = $this->constantCondition($e->right, $depth + 1);
            if ($left === null || $right === null) {
                return null;
            }

            return $e->operator === '&&' ? $left && $right : $left || $right;
        }
        $constant = $this->constantMember($e)?->constantValue;

        return $constant !== null ? $this->constantCondition($constant, $depth + 1) : null;
    }

    /** The const field that Verbose or Config.Verbose refers to, if it is one. */
    private function constantMember(Expr $e): ?MemberSymbol
    {
        $member = match (true) {
            $e instanceof NameExpr && $this->scope->lookup($e->name) === null && $this->class !== null
                => $this->symbols->findMember($this->class, $e->name),
            $e instanceof MemberAccessExpr && $e->target instanceof NameExpr && $this->scope->lookup($e->target->name) === null
                => ($type = $this->resolver->findClass($e->target->name, $this->ctx)) !== null ? $this->symbols->findMember($type, $e->name) : null,
            default => null,
        };

        return $member?->kind === 'const' ? $member : null;
    }

    /**
     * if / else if / else as one PHP if ... elseif ... else chain. Each branch starts from the flow state in which the
     * conditions before it were false, and the states at the ends of the branches are merged (with the state of no
     * branch run when there is no else); after a constant true condition, the later clauses are unreachable.
     */
    private function ifStatement(IfStmt $s): void
    {
        $outcomes = [];
        $clause = $s;
        $keyword = 'if';
        while (true) {
            $this->w->sourceLine = $clause->line;
            $this->w->line(($keyword === 'if' ? 'if (' : '} elseif (') . $this->condition($clause->condition) . ') {');
            $whenFalse = $this->flow->save();
            if ($this->isConstantTrue($clause->condition)) {
                $whenFalse = null; // the remaining clauses never run
            }
            $this->body($clause->then);
            $outcomes[] = $this->flow->save();
            $this->flow->restore($whenFalse);
            if (!$clause->else instanceof IfStmt) {
                break;
            }
            $clause = $clause->else;
            $keyword = 'elseif';
        }
        if ($clause->else !== null) {
            $this->w->line('} else {');
            $this->body($clause->else);
        }
        $outcomes[] = $this->flow->save();
        $this->flow->merge($outcomes);
        $this->w->line('}');
    }

    /**
     * Emits a loop body as a jump target for break/continue.
     *
     * @return array{breaks: list<array<string, true>>, continues: list<array<string, true>>} flow states recorded by its jumps
     */
    private function loopBody(Stmt $body): array
    {
        $this->currentFunction()->breakables[] = 'loop';
        $this->flow->enterJumpTarget('loop');
        try {
            $this->body($body);
        } finally {
            array_pop($this->currentFunction()->breakables);
        }

        return $this->flow->exitJumpTarget();
    }

    /** The variables that the condition declares (while (o is int i)) are the statement's: not after it, as in C#. */
    private function whileStatement(WhileStmt $s): void
    {
        $this->inScope(function () use ($s): void {
            $this->w->line('while (' . $this->condition($s->condition) . ') {');
            $whenFalse = $this->isConstantTrue($s->condition) ? null : $this->flow->save();
            // while (i < n) { ...; i++; }: the one step of i cannot overflow.
            $outer = $this->boundedStep;
            $this->boundedStep = $this->steppedOnce($s->condition, $s->body) ?? $outer;
            try {
                $jumps = $this->loopBody($s->body);
            } finally {
                $this->boundedStep = $outer;
            }
            $this->flow->merge([$whenFalse, ...$jumps['breaks']]);
            $this->w->line('}');
        });
    }

    private function doStatement(DoStmt $s): void
    {
        $this->inScope(function () use ($s): void {
            $this->w->line('do {');
            $jumps = $this->loopBody($s->body);
            $this->flow->merge([$this->flow->save(), ...$jumps['continues']]); // the condition is reached from both
            $this->w->sourceLine = $s->condition->line;
            $this->w->line('} while (' . $this->condition($s->condition) . ');');
            $whenFalse = $this->isConstantTrue($s->condition) ? null : $this->flow->save();
            $this->flow->merge([$whenFalse, ...$jumps['breaks']]);
        });
    }

    /**
     * for (int i = 0; i < a.Length; i++): in its body, a[i] is inside the array, so that writing it needs no check.
     * "$a[$i]", or null when the loop is another one.
     */
    private function safeIndex(ForStmt $s): ?string
    {
        $declarator = $s->declaration !== null && count($s->declaration->declarators) === 1 ? $s->declaration->declarators[0] : null;
        $condition = $s->condition;
        $step = count($s->iterators) === 1 ? $s->iterators[0] : null;
        if ($declarator === null || !$declarator->init instanceof LiteralExpr || $declarator->init->kind !== 'int' || !$condition instanceof BinaryExpr || $condition->operator !== '<'
            || !$condition->left instanceof NameExpr || $condition->left->name !== $declarator->name
            || !$condition->right instanceof MemberAccessExpr || $condition->right->name !== 'Length' || !$condition->right->target instanceof NameExpr
            || !$step instanceof UnaryExpr || $step->operator !== '++' || !$step->operand instanceof NameExpr || $step->operand->name !== $declarator->name) {
            return null;
        }
        $index = $declarator->name;
        $array = $condition->right->target->name;
        $local = $this->scope->lookup($array);
        $changesIndex = static fn(\SharpPhp\Syntax\Node $n): bool => match (true) {
            $n instanceof AssignExpr => ($n->target instanceof NameExpr && $n->target->name === $index) || $n->target instanceof \SharpPhp\Syntax\TupleExpr,
            $n instanceof UnaryExpr => in_array($n->operator, ['++', '--'], true) && $n->operand instanceof NameExpr && $n->operand->name === $index,
            $n instanceof \SharpPhp\Syntax\Argument => $n->modifier !== null && $n->value instanceof NameExpr && $n->value->name === $index,
            $n instanceof RefExpr => true,
            default => false,
        };
        if ($local === null || !$local[0]->isArray() || $local[0]->rank() > 1 || isset($this->currentFunction()->root()->reassigned[$array])
            || $this->currentFunction()->root()->reassigned === null || NodeFinder::contains($s->body, $changesIndex, true)) {
            return null;
        }

        return "\$$array" . "[\$$index]";
    }

    /**
     * for (init; condition; iterators) as PHP's for, in a scope of its own; declared variables must be initialized
     * (SP0818). The body goes to a writer of its own first, so that the iterators, which run after it, are analysed
     * after it (definite assignment); without a condition or with a constant true one, only break leaves the loop.
     */
    private function forStatement(ForStmt $s): void
    {
        $this->inScope(function () use ($s): void {
            $init = [];
            if ($s->declaration !== null) {
                $declared = $s->declaration->type !== null ? $this->resolveType($s->declaration->type) : null;
                foreach ($s->declaration->declarators as $declarator) {
                    if ($declarator->init === null) {
                        throw $this->error('SP0818', 'Variables declared in a for statement must be initialized', $declarator);
                    }
                    $value = $declared !== null ? $this->convert($declarator->init, $declared) : $this->copied($this->expr($declarator->init));
                    $this->declareLocal($declarator->name, $declared ?? $value->type, $declarator);
                    $init[] = '$' . $declarator->name . ' = ' . $value->code;
                }
            }
            foreach ($s->initializers as $expr) {
                $init[] = $this->effect($expr);
            }
            $condition = $s->condition !== null ? $this->condition($s->condition) : '';
            $whenFalse = $s->condition === null || $this->isConstantTrue($s->condition) ? null : $this->flow->save();

            // The iterators run after the body, so they are analysed after it: the body goes to its own writer.
            $outer = $this->w;
            $this->w = new \SharpPhp\CodeGen\CodeWriter();
            $this->w->sourceLine = $outer->sourceLine;
            $safe = $this->safeIndex($s);
            try {
                if ($safe !== null) {
                    $this->safeIndexes[$safe] = true;
                }
                $jumps = $this->loopBody($s->body);
                $this->flow->merge([$this->flow->save(), ...$jumps['continues']]);
                $this->boundedStep = $this->boundedStepOf($s);
                try {
                    $iterators = array_map(fn(Expr $e): string => $this->effect($e), $s->iterators);
                } finally {
                    $this->boundedStep = null;
                }
                $body = $this->w;
            } finally {
                $this->w = $outer;
                if ($safe !== null) {
                    unset($this->safeIndexes[$safe]);
                }
            }
            $this->flow->merge([$whenFalse, ...$jumps['breaks']]);

            // PSR-12: for ($i = 0; $i < 3; $i++), and for (;;) without spaces around what is left out.
            $parts = [implode(', ', $init), $condition, implode(', ', $iterators)];
            $this->w->line('for (' . $parts[0] . ';' . ($parts[1] !== '' ? ' ' . $parts[1] : '') . ';' . ($parts[2] !== '' ? ' ' . $parts[2] : '') . ') {');
            $this->w->append($body);
            $this->w->line('}');
        });
    }

    /** await foreach: a generator that awaits the next element in this task. */
    private function asyncEnumerable(Emitted $collection, ForeachStmt $s): Emitted
    {
        $symbol = $collection->type->isClass() ? $this->symbolForType($collection->type) : null;
        if ($symbol === null || !$this->symbols->isSubtypeOf($symbol->fqn, Type::ASYNC_SEQUENCE_CLASS)) {
            throw $this->error('SP8411', "Asynchronous foreach statement cannot operate on variables of type '{$collection->type->display()}' because '{$collection->type->display()}' does not contain a suitable public instance or extension definition for 'GetAsyncEnumerator'", $s->collection);
        }
        $arguments = $this->symbols->supertypeArgs($symbol, $collection->type->args, Type::ASYNC_SEQUENCE_CLASS);

        return Emitted::value($this->runtime('AsyncSequence') . "::iterate({$collection->code})", Type::iterable($arguments[0] ?? $this->symbols->elementType($collection->type) ?? Type::mixed()));
    }

    /**
     * foreach of a class with GetEnumerator(), MoveNext() and Current that is not an IEnumerable<T>.
     *
     * @return array{0: Emitted, 1: Type}|null
     */
    private function enumeratorPattern(Emitted $collection, ForeachStmt $s): ?array
    {
        $symbol = $collection->type->isClass() ? $this->symbolForType($collection->type) : null;
        $get = $symbol !== null && !$symbol->external && !$this->symbols->isSubtypeOf($symbol->fqn, \Traversable::class) ? $this->findMethod($symbol, 'GetEnumerator') : null;
        if ($symbol === null || $get === null || $get->isStatic || $get->params !== []) {
            return null;
        }
        $enumerator = $get->type->substitute($get->owner->substitutionFor($collection->type));
        $enumeratorSymbol = $enumerator->isClass() ? $this->symbolForType($enumerator) : null;
        $current = $enumeratorSymbol !== null ? $this->symbols->findMember($enumeratorSymbol, 'Current') : null;
        if ($enumeratorSymbol === null || $current === null || $this->findMethod($enumeratorSymbol, 'MoveNext') === null) {
            throw $this->error('SP0202', "foreach requires that the return type '{$enumerator->display()}' of '{$symbol->displayName()}.GetEnumerator()' must have a suitable public 'MoveNext' method and public 'Current' property", $s->collection);
        }
        $element = $current->type->substitute($current->owner->substitutionFor($enumerator));

        return [Emitted::value($this->runtime('Enumerator') . '::iterate(' . $this->wrap($collection, \SharpPhp\CodeGen\Prec::ATOM) . '->' . $get->emittedName() . '())', Type::iterable($element)), $element];
    }

    /**
     * foreach as PHP's foreach over the collection's value, a string by its chars (`\mb_str_split()`). The variable
     * has the declared type or the element type and cannot be assigned (SP1656); `var (k, v)` deconstructs into
     * `[$k, $v]` with the element type's arguments. SP1579 when the type cannot be enumerated.
     */
    /**
     * for (...; i < n; i++), for (...; i > n; i--): the variable whose step stays in the range of an int, as the
     * condition held before it ("$i"); null for other loops.
     */
    private function boundedStepOf(ForStmt $s): ?string
    {
        $step = $s->iterators[0] ?? null;

        return count($s->iterators) === 1 && $step instanceof UnaryExpr ? $this->boundedBy($s->condition, $step) : null;
    }

    /** The variable that a loop's body steps once, and writes nowhere else, while the condition keeps it in range. */
    private function steppedOnce(Expr $condition, Stmt $body): ?string
    {
        $name = $condition instanceof BinaryExpr && $condition->left instanceof NameExpr ? $condition->left->name : null;
        if ($name === null) {
            return null;
        }
        $isIt = static fn(?Expr $e): bool => $e instanceof NameExpr && $e->name === $name;
        $writes = NodeFinder::all([$body], static fn(\SharpPhp\Syntax\Node $n): bool => ($n instanceof UnaryExpr && in_array($n->operator, ['++', '--'], true) && $isIt($n->operand))
            || ($n instanceof \SharpPhp\Syntax\AssignExpr && $isIt($n->target))
            || ($n instanceof \SharpPhp\Syntax\Argument && $n->modifier !== null && $isIt($n->value))
            || ($n instanceof \SharpPhp\Syntax\TupleExpr && array_filter($n->elements, static fn(\SharpPhp\Syntax\Argument $a): bool => $isIt($a->value)) !== []));
        $step = $writes[0] ?? null;

        // (A statement of the body itself: in a loop inside the body it would run many times.)
        $direct = array_filter($body instanceof \SharpPhp\Syntax\Block ? $body->statements : [$body], static fn(Stmt $x): bool => $x instanceof ExprStmt && $x->expr === $step) !== [];

        return count($writes) === 1 && $direct && $step instanceof UnaryExpr ? $this->boundedBy($condition, $step) : null;
    }

    private function boundedBy(?Expr $test, UnaryExpr $step): ?string
    {
        if (!$step->operand instanceof NameExpr || !$test instanceof BinaryExpr || !$test->left instanceof NameExpr || $test->left->name !== $step->operand->name) {
            return null;
        }
        $literal = $test->right instanceof \SharpPhp\Syntax\LiteralExpr;
        $bounded = match ($step->operator) {
            '++' => $test->operator === '<' || ($test->operator === '<=' && $literal),
            '--' => $test->operator === '>' || ($test->operator === '>=' && $literal),
            default => false,
        };

        return $bounded ? '$' . $step->operand->name : null;
    }

    private function foreachStatement(ForeachStmt $s): void
    {
        $collection = $this->expr($s->collection);
        if ($s->isAwait) {
            $collection = $this->asyncEnumerable($collection, $s);
        }
        $this->requireEnumerable($collection, $s->collection);
        $elementType = $this->elementTypeOf($collection->type);
        $byPattern = $this->enumeratorPattern($collection, $s);
        if ($byPattern !== null) {
            [$collection, $elementType] = $byPattern;
        }
        $source = $collection->type->isString()
            ? '\\mb_str_split(' . $collection->code . ')'
            : ($collection->type->isArray() ? $this->itemsOf($collection) : $this->wrap($collection, \SharpPhp\CodeGen\Prec::ASSIGN));
        // foreach of an IDictionary: DictionaryEntry values (a Dictionary<TKey, TValue> gives them so to IDictionary).
        if ($byPattern === null && $collection->type->kind === 'iterable' && $collection->type->isNonGeneric() && $collection->type->collectionInterface() === 'IDictionary') {
            $source = $this->runtime('System\\Collections\\DictionaryMethods') . '::entries(' . $collection->code . ')';
        }

        $this->inScope(function () use ($s, $source, $elementType): void {
            if ($s->deconstruction !== null) {
                $target = $this->currentFunction()->temp('item');
                $this->w->line("foreach ($source as $target) {");
                $this->w->indent();
                foreach ($this->deconstructed($s->deconstruction, Emitted::value($target, $elementType), $s, 'foreach') as $code) {
                    $this->w->line($code . ';');
                }
                $this->w->outdent();
                $empty = $this->flow->save();
                $jumps = $this->loopBody($s->body);
                $this->flow->merge([$empty, ...$jumps['breaks']]);
                $this->w->line('}');

                return;
            } else {
                $type = $s->type !== null ? $this->resolveType($s->type) : $elementType;
                $this->declareLocal((string) $s->variable, $type, $s, kind: 'foreach');
                $target = '$' . $s->variable;
            }

            $this->w->line("foreach ($source as $target) {");
            // foreach (int x in doubles): each element is cast to the declared type.
            if ($s->type !== null) {
                // (C# reports an element that cannot be cast at the foreach.)
                $element = $this->castValue(Emitted::value($target, $elementType), $this->resolveType($s->type), $s);
            } else {
                $element = Emitted::value($target, $elementType);
            }
            $element = $this->copied($element);
            if ($element->code !== $target) {
                $this->w->indent();
                $this->w->line("$target = {$element->code};");
                $this->w->outdent();
            }
            $empty = $this->flow->save(); // the collection may be empty
            $jumps = $this->loopBody($s->body);
            $this->flow->merge([$empty, ...$jumps['breaks']]);
            $this->w->line('}');
        });
    }

    /**
     * C#'s CS0160: a catch clause after one without a filter that catches its type or a base type.
     * The general catch clause (catch { }) is not checked (C# only warns there).
     *
     * @param list<Type> $previous the types of the clauses before, without a filter
     */
    private function requireReachableCatch(\SharpPhp\Syntax\CatchClause $catch, Type $type, array &$previous): void
    {
        if ($catch->type === null) {
            return;
        }
        foreach ($previous as $earlier) {
            if ($this->symbols->isSubtypeOf((string) $type->class, (string) $earlier->class)) {
                throw $this->error('SP0160', "A previous catch clause already catches all exceptions of this or of a super type ('{$earlier->display()}')", $catch->type);
            }
        }
        if ($catch->when === null) {
            $previous[] = $type;
        }
    }

    /** C#'s CS0157: a break or continue in a finally block stays inside it. $target: index of the loop or switch it leaves. */
    private function requireInsideFinally(int $target, Stmt $at): void
    {
        $blocks = $this->currentFunction()->finallyBlocks;
        if ($blocks !== [] && $target < $blocks[array_key_last($blocks)]) {
            throw $this->error('SP0157', 'Control cannot leave the body of a finally clause', $at);
        }
    }

    /** The value of a member of an enum of the program (B of "enum E { A = 5, B }" is 6), or null. */
    private function enumMemberValue(TypeSymbol $enum, string $name): ?int
    {
        $decl = $this->declarator->declarationOf($enum);
        if ($decl === null) {
            return null;
        }
        $saved = $this->enumValues;
        $this->enumValues = [];
        try {
            $next = 0;
            foreach ($decl->enumMembers as $member) {
                if ($member->value !== null) {
                    $value = $member->value instanceof LiteralExpr && $member->value->kind === 'char' ? mb_ord($member->value->stringValue(), 'UTF-8') : $this->evaluateConstant($member->value);
                    if (!is_int($value)) {
                        return null;
                    }
                    $next = $value;
                }
                if ($member->name === $name) {
                    return $next;
                }
                $this->enumValues[$member->name] = $next++;
            }

            return null;
        } finally {
            $this->enumValues = $saved;
        }
    }

    /** C#'s CS0152: two labels of a switch statement with the same constant value, or two defaults. */
    private function requireDistinctLabels(SwitchStmt $s): void
    {
        $seen = [];
        foreach ($s->sections as $section) {
            foreach ($section->labels as $label) {
                if ($label->pattern === null) {
                    [$key, $text] = ['default', 'default'];
                } elseif ($label->isConstantCase() && $label->when === null && $label->pattern->expr !== null) {
                    $shown = $this->caseValue($label->pattern->expr);
                    if ($shown === null) {
                        continue;
                    }
                    [$key, $text] = $shown;
                } else {
                    continue;
                }
                if (isset($seen[$key])) {
                    throw $this->error('SP0152', "The switch statement contains multiple cases with the label value '$text'", $label);
                }
                $seen[$key] = true;
            }
        }
    }

    /**
     * The value of a case label: a key that is the same for equal values, and the value as C#'s messages show it ("a"
     * of a string in quotes, a char without, True, 0.1 of a float, an enum member by its number); null when it is no
     * constant.
     *
     * @return array{string, string}|null
     */
    private function caseValue(Expr $expr): ?array
    {
        $value = $this->evaluateConstant($expr);
        if ($value !== self::notConstant()) {
            $key = match (true) {
                is_int($value), is_float($value) => 'number:' . (float) $value,
                is_bool($value) => 'bool:' . var_export($value, true),
                $value === null => 'null',
                default => 'text:' . \SharpPhp\Runtime\Op::str($value),
            };
            $text = match (true) {
                $expr instanceof LiteralExpr && $expr->kind === 'char' => \SharpPhp\Runtime\Op::str($value),
                is_string($value) => '"' . $value . '"',
                is_bool($value) => $value ? 'True' : 'False',
                $value === null => 'null',
                is_float($value) && $expr instanceof LiteralExpr && $expr->floating === 'float' => \SharpPhp\Runtime\Op::singleText($value),
                is_float($value) => \SharpPhp\Runtime\Op::shortest($value),
                default => \SharpPhp\Runtime\Op::str($value),
            };

            return [$key, $text];
        }
        if ($expr instanceof \SharpPhp\Syntax\MemberAccessExpr && $expr->target instanceof \SharpPhp\Syntax\NameExpr) {
            // An enum member (or another constant of a type): E.A, shown by its value as C# does.
            $enum = $this->resolver->findClass($expr->target->name, $this->ctx, $expr);

            $number = $enum !== null && $enum->isEnum() ? $this->enumMemberValue($enum, $expr->name) : null;

            return ['member:' . $expr->target->name . '.' . $expr->name, $number !== null ? (string) $number : $expr->target->name . '.' . $expr->name];
        }

        return null;
    }

    /**
     * C#'s CS1579: foreach needs a GetEnumerator(): not a number, bool, char, enum or struct, nor a class of
     * the program or the library without one. Values of PHP classes and of unknown types are not checked.
     */
    private function requireEnumerable(Emitted $collection, \SharpPhp\Syntax\Node $at): void
    {
        $kind = $this->hasObjectMembersOnly($collection->type) ? 'object' : $this->operandKind($collection->type);
        if ($collection->type->isAsyncSequence()) {
            throw $this->error('SP8414', "foreach statement cannot operate on variables of type '{$collection->type->display()}' because '{$collection->type->display()}' does not contain a public instance or extension definition for 'GetEnumerator'. Did you mean 'await foreach' rather than 'foreach'?", $at);
        }
        if ($kind === null || $kind === 'string' || $kind === 'null' || $collection->type->kind === 'array') {
            return;
        }
        if ($kind === 'class' || $kind === 'struct') {
            $symbol = $this->symbolForType($collection->type);
            if ($symbol === null || ($symbol->external && !self::isRuntimeLibrary($symbol)) || $symbol->elementType !== null
                || $this->symbols->findMember($symbol, 'GetEnumerator') !== null || $this->findMethod($symbol, 'GetEnumerator') !== null
                || $this->symbols->isSubtypeOf($symbol->fqn, \Traversable::class)) {
                return;
            }
        }
        $type = $collection->type->display();
        throw $this->startError('SP1579', "foreach statement cannot operate on variables of type '$type' because '$type' does not contain a public instance or extension definition for 'GetEnumerator'", $at);
    }

    private function elementTypeOf(Type $type): Type
    {
        if (in_array($type->kind, ['array', 'iterable', 'string'], true)) {
            return $type->element();
        }
        return $this->symbols->elementType($type) ?? Type::mixed();
    }

    /**
     * A switch statement as PHP's switch: on an int or enum with only constant labels `switch ($x) { case 1: ... }`,
     * otherwise `switch (true)` with each label's pattern condition and when clause (a subject that is not simple is
     * stored in a temporary first). Each section has a scope of its own and must not fall through (SP0163); equal
     * labels are SP0152. Without a default label, a non-constant pattern or both true and false, no section may run.
     */
    private function switchStatement(SwitchStmt $s): void
    {
        $subject = $this->expr($s->subject);
        $this->requireDistinctLabels($s);
        $subjectSymbol = $this->symbolForType($subject->type);
        $strictSafe = $subject->type->isInt() || ($subjectSymbol !== null && $subjectSymbol->isEnum());

        $simple = $strictSafe;
        foreach ($s->sections as $section) {
            foreach ($section->labels as $label) {
                if ($label->pattern !== null && ($label->when !== null || !$this->isConstantPattern($label->pattern))) {
                    $simple = false;
                }
            }
        }

        if ($simple) {
            $this->w->line('switch (' . $subject->code . ') {');
        } else {
            if (!$subject->isSimple()) {
                $temp = $this->currentFunction()->temp('switch');
                $this->w->line("$temp = {$subject->code};");
                $subject = Emitted::value($temp, $subject->type);
            }
            $this->w->line('switch (true) {');
        }

        $before = $this->flow->save();
        $catchAll = false;
        $this->currentFunction()->breakables[] = 'switch';
        $hasGoto = NodeFinder::contains(new Block(array_merge(...array_map(static fn($section): array => $section->statements, $s->sections))), static fn(\SharpPhp\Syntax\Node $n): bool => $n instanceof GotoStmt && $n->label === null);
        $switchId = $this->currentFunction()->root()->nextSwitch();
        $this->currentFunction()->switches[] = ['id' => $switchId, 'sections' => $s->sections];
        $this->flow->enterJumpTarget('switch');
        // The sections are one declaration space: a local of one section is in scope (unassigned) in the next ones.
        $outerScope = $this->scope;
        $block = $this->scope = new \SharpPhp\CodeGen\Scope($outerScope);
        try {
            $this->w->indent();
            foreach ($s->sections as $sectionIndex => $section) {
                $this->w->sourceLine = $section->line;
                $this->flow->restore($before);
                foreach ($block->ownNames() as $name) {
                    $this->flow->declare($block, $name, false);
                }
                foreach ($section->labels as $label) {
                    $catchAll = $catchAll || !$label->isConstantCase();
                }
                $this->inScope(function () use ($section, $sectionIndex, $simple, $subject, $hasGoto, $switchId): void {
                    foreach ($section->labels as $label) {
                        $this->w->sourceLine = $label->line;
                        if ($label->pattern === null) {
                            $this->w->line('default:');
                        } elseif ($simple) {
                            $this->w->line('case ' . $this->expr($label->pattern->expression(), $subject->type)->code . ':');
                        } else {
                            $condition = $this->patternCondition($label->pattern, $subject, $label->pattern);
                            if ($label->when !== null) {
                                $condition = $this->wrap($condition, \SharpPhp\CodeGen\Prec::AND + 1) . ' && ' . $this->wrap($this->expr($label->when, Type::bool()), \SharpPhp\CodeGen\Prec::AND + 1);
                            } else {
                                $condition = $condition->code;
                            }
                            $this->w->line("case $condition:");
                        }
                    }
                    $this->w->indent();
                    if ($hasGoto) {
                        $this->w->line("case_{$switchId}_$sectionIndex:");
                    }
                    $this->scope->isSwitchSection = true;
                    $this->statements($section->statements);
                    $this->w->outdent();
                });
                if ($this->flow->isReachable()) {
                    // PHP would silently fall through into the next case; out of the last one C# says so (CS8070).
                    $last = $section->labels[array_key_last($section->labels)] ?? null;
                    throw $section === $s->sections[array_key_last($s->sections)]
                        ? $this->error('SP8070', "Control cannot fall out of switch from final case label ('" . ($last->text ?? '') . "')", $last ?? $section)
                        : $this->error('SP0163', "Control cannot fall through from one case label ('" . ($last->text ?? '') . "') to another", $last ?? $section);
                }
            }
            $this->w->outdent();
        } finally {
            $this->scope = $outerScope;
            array_pop($this->currentFunction()->breakables);
            array_pop($this->currentFunction()->switches);
        }
        $jumps = $this->flow->exitJumpTarget();
        $catchAll = $catchAll || ($subject->type->isBool() && $this->coversTrueAndFalse($s));
        // Without a catch-all label no section may run. Non-constant patterns (case < 0: ... case >= 0:)
        // can be exhaustive; that is not analysed, so they count as covering every value.
        $this->flow->merge([$catchAll ? null : $before, ...$jumps['breaks']]);
        $this->w->line('}');
    }

    private function yieldStatement(YieldStmt $s): void
    {
        if ($s->value === null) {
            $this->w->line('return;'); // yield break
            $this->flow->markUnreachable();

            return;
        }
        $returns = $this->currentFunction()->returnType;
        // (An IEnumerator, as an IEnumerable, yields objects.)
        $element = $returns->isClass() && ($returns->class === Type::ENUMERATOR_CLASS || $returns->class === Type::NONGENERIC_ENUMERATOR_CLASS || $returns->isAsyncSequence()) ? $returns->args[0] ?? Type::mixed() : $returns->element();
        $this->w->line('yield ' . $this->convert($s->value, $element)->code . ';');
    }

    /**
     * lock (gate) { ... }: one thread runs SharpPHP code, so only C#'s rules remain: the gate is an
     * object that is not null (ArgumentNullException), and no await inside (CS1996), where another
     * async method could run before the lock is released.
     */
    private function lockStatement(LockStmt $s): void
    {
        $gate = $this->expr($s->target);
        if ($gate->type->isNumeric() || $gate->type->isBool() || $gate->type->isChar() || ($gate->type->isClass() && $this->isValueType($gate->type))) {
            throw $this->error('SP0185', "'{$gate->type->display()}' is not a reference type as required by the lock statement", $s->target);
        }
        $await = NodeFinder::find($s->body, static fn(Node $n): bool => $n instanceof AwaitExpr);
        if ($await !== null) {
            // (At the await, as C# reports it.)
            throw $this->error('SP1996', 'Cannot await in the body of a lock statement', $await);
        }
        $this->w->line($this->runtime('Op') . '::lockTarget(' . $gate->code . ');');
        $this->w->line('{');
        $this->body($s->body);
        $this->w->line('}');
    }

    private function returnStatement(ReturnStmt $s): void
    {
        if ($this->currentFunction()->finallyBlocks !== []) {
            throw $this->error('SP0157', 'Control cannot leave the body of a finally clause', $s);
        }
        if ($s->value instanceof RefExpr) {
            $this->w->line('return ' . $this->variable($s->value)->code . ';');
            $this->flow->markUnreachable();

            return;
        }
        if ($s->value === null) {
            $this->w->line('return;');
        } elseif ($this->currentFunction()->returnType->kind === 'void') {
            $member = $this->currentFunction()->member;
            // (A lambda has no member, but a function around it: C#'s CS8030 and CS8031.)
            $lambda = $member === null && $this->currentFunction()->parent !== null;
            throw match (true) {
                $lambda && $this->currentFunction()->isAsync => $this->error('SP8031', "Async lambda expression converted to a 'Task' returning delegate cannot return a value. Did you intend to return 'Task<T>'?", $s),
                $lambda => $this->error('SP8030', 'Anonymous function converted to a void returning delegate cannot return a value', $s),
                $this->currentFunction()->isAsync => $this->error('SP1997', 'Since ' . ($member !== null ? "'{$member->displayName()}'" : 'this') . " is an async method that returns 'Task', a return keyword must not be followed by an object expression", $s),
                default => $this->error('SP0127', 'Since ' . ($member !== null ? "'{$member->displayName()}'" : 'this method') . ' returns void, a return keyword must not be followed by an object expression', $s),
            };
        } else {
            $value = $this->convert($s->value, $this->currentFunction()->returnType);
            $this->currentFunction()->returned[] = $value->type;
            $this->w->line('return ' . $this->returnedToPhp($value->code) . ';');
        }
        $this->requireOutParamsAssigned($s);
        $this->flow->markUnreachable();
    }

    /** goto name, goto case and goto default, as PHP's goto. */
    private function gotoStatement(GotoStmt $s): void
    {
        if ($s->label !== null) {
            if (!in_array($s->label, $this->currentFunction()->root()->labels, true)) {
                throw $this->error('SP0159', "No such label '{$s->label}' within the scope of the goto statement", $this->nameAt($s));
            }
            $this->w->line("goto label_{$s->label};");
            $this->flow->markUnreachable();

            return;
        }
        $switches = $this->currentFunction()->switches;
        $switch = $switches[array_key_last($switches) ?? -1] ?? throw $this->error('SP0153', 'A goto case is only valid inside a switch statement', $s);
        foreach ($switch['sections'] as $i => $section) {
            foreach ($section->labels as $label) {
                $matches = $s->default ? $label->pattern === null : $label->pattern !== null && $label->isConstantCase()
                    && $label->pattern->expr !== null && $s->case !== null && $this->trial(fn(): string => $this->expr($label->pattern->expr)->code) === $this->trial(fn(): string => $this->expr($s->case)->code);
                if ($matches) {
                    $this->w->line("goto case_{$switch['id']}_$i;");
                    $this->flow->markUnreachable();

                    return;
                }
            }
        }
        $label = $s->default ? 'default:' : 'case ' . ($s->case !== null ? $this->caseValue($s->case)[1] ?? '' : '') . ':';
        throw $this->error('SP0159', "No such label '$label' within the scope of the goto statement", $s);
    }

    private function labelStatement(LabelStmt $s): void
    {
        if (!$this->flow->isReachable()) {
            $this->flow->restore([]);
        }
        $this->w->line("label_{$s->name}:");
        $this->statement($s->statement);
    }

    /** The variable that ref x refers to, or that a method with a ref result gives. */
    private function variable(RefExpr $e): Emitted
    {
        if ($e->target instanceof InvocationExpr) {
            $call = $this->expr($e->target);
            if ($call->member?->returnsRef !== true) {
                throw $this->startError('SP1510', 'A ref or out value must be an assignable variable', $e->target);
            }

            return $call;
        }

        return $this->place($e->target, reference: true);
    }

    private function breakStatement(BreakStmt $s): void
    {
        if ($this->currentFunction()->breakables === []) {
            throw $this->error('SP0139', 'No enclosing loop out of which to break or continue', $s);
        }
        $this->requireInsideFinally(count($this->currentFunction()->breakables) - 1, $s);
        $this->w->line('break;');
        $this->flow->jumpBreak();
    }

    private function continueStatement(ContinueStmt $s): void
    {
        $levels = 1;
        for ($i = count($this->currentFunction()->breakables) - 1; $i >= 0; $i--) {
            if ($this->currentFunction()->breakables[$i] === 'loop') {
                $this->requireInsideFinally($i, $s);
                $this->w->line($levels === 1 ? 'continue;' : "continue $levels;");
                $this->flow->jumpContinue();

                return;
            }
            $levels++;
        }

        throw $this->error('SP0139', 'No enclosing loop out of which to break or continue', $s);
    }

    private function throwStatement(ThrowStmt $s): void
    {
        if ($s->value !== null) {
            $this->w->line('throw ' . $this->thrown($this->expr($s->value), $s->value)->code . ';');
            $this->flow->markUnreachable();

            return;
        }
        $variable = $this->currentFunction()->catchVariables[array_key_last($this->currentFunction()->catchVariables) ?? -1] ?? null;
        if ($variable === null) {
            throw $this->error('SP0156', 'A throw statement with no arguments is not allowed outside of a catch clause', $s);
        }
        $this->w->line("throw $variable;");
        $this->flow->markUnreachable();
    }

    /**
     * using (var a = A(), b = B()) body  =>  a = A(); try { b = B(); try { body } finally { b?.Dispose(); } }
     * finally { a?.Dispose(); }: every resource is disposed, in reverse order, however the body is left.
     */
    private function usingStatement(UsingStmt $s): void
    {
        $body = $s->body ?? throw $this->error('SP1023', 'Embedded statement cannot be a declaration or labeled statement', $s);
        $resources = [];
        if ($s->declaration !== null) {
            foreach ($s->declaration->declarators as $declarator) {
                $resources[] = (new LocalDecl($s->declaration->type, [$declarator], false))->at($declarator);
            }
        } elseif ($s->expression !== null) {
            $resources[] = $s->expression;
        }
        // (C# reports a resource that is not disposable at its declaration, "using var" at the statement.)
        $declaredAt = $s->isDeclaration ? $s : $s->declaration;
        $this->inScope(fn() => $this->usingResources($resources, $body, $s->isAwait, $declaredAt));
    }

    /** @param list<LocalDecl|Expr> $resources */
    private function usingResources(array $resources, Stmt $body, bool $await = false, ?Node $declaredAt = null): void
    {
        if ($resources === []) {
            $body instanceof Block ? $this->statements($body->statements) : $this->statement($body);

            return;
        }
        $resource = array_shift($resources);
        $reported = $resource;
        if ($resource instanceof LocalDecl) {
            $this->localDeclaration($resource, 'using');
            $at = $resource->declarators[0];
            $reported = $declaredAt ?? $at;
            $name = $at->name;
            $type = $this->scope->lookup($name)[0] ?? Type::mixed();
        } else {
            $at = $resource;
            $value = $this->expr($resource);
            $type = $value->type;
            $name = substr($this->currentFunction()->temp('using'), 1);
            $this->declareLocal($name, $type, $resource);
            $this->w->line('$' . $name . ' = ' . $value->code . ';');
        }
        $disposable = Type::class(Names::RUNTIME_NAMESPACE . '\\System\\' . ($await ? 'IAsyncDisposable' : 'IDisposable'));
        if ($await && !$type->isNull() && !$this->conversions->isImplicit($type, $disposable)) {
            throw $this->error('SP8410', "'{$type->display()}': type used in an asynchronous using statement must implement 'System.IAsyncDisposable' or implement a suitable 'DisposeAsync' method.", $reported);
        }
        if (!$await && !$type->isNull() && !$this->conversions->isImplicit($type, $disposable)) {
            throw $this->error('SP1674', "'{$type->display()}': type used in a using statement must implement 'System.IDisposable'.", $reported);
        }

        $dispose = (new ExprStmt((new InvocationExpr(
            (new MemberAccessExpr((new NameExpr($name, []))->at($at), 'Dispose', true, []))->at($at),
            [],
        ))->at($at)))->at($at);
        if ($await) {
            $task = $this->classRef(self::TASK_CLASS);
            $dispose = (new EmitStep(fn() => $this->w->line("if (\$$name !== null) {\n    $task::await(\${$name}->disposeAsync());\n}")))->at($at);
        }
        $rest = (new EmitStep(fn() => $this->usingResources($resources, $body, $await, $declaredAt)))->at($body);
        $this->tryStatement((new TryStmt((new Block([$rest]))->at($body), [], (new Block([$dispose]))->at($at)))->at($at));
    }

    /**
     * try / catch / finally. A catch clause also catches the PHP errors its type stands for (DivideByZeroException:
     * DivisionByZeroError); catch (Exception e) catches every \Throwable and gives e the C# exception (ErrorHandler).
     * With a catch of a specific type, an inner try translates engine errors (a call on null) first. Clauses with a
     * when filter go to filteredCatches(). SP0155 (not an exception type), SP0160 (an earlier clause catches it).
     */
    private function tryStatement(TryStmt $s): void
    {
        $this->w->line('try {');
        $before = $this->flow->save();
        // A PHP engine error that stands for NullReferenceException ("... on null") must reach the
        // catch clause for that type; an inner try turns it into the C# exception first.
        $translate = $this->catchesSpecificExceptions($s);
        if ($translate) {
            $this->w->indent();
            $this->w->line('try {');
        }
        $this->body($s->body);
        if ($translate) {
            $error = $this->currentFunction()->temp('error');
            $this->w->line("} catch (\\Error $error) {");
            $this->w->line('    throw ' . $this->runtime('ErrorHandler') . "::translate($error);");
            $this->w->line('}');
            $this->w->outdent();
        }
        $outcomes = [$this->flow->save()];

        // With an exception filter (catch (E e) when (...)), a clause whose filter is false lets the
        // next clauses try, as in C#: one PHP catch, then the clauses in order.
        $filtered = array_filter($s->catches, static fn($c): bool => $c->when !== null) !== [];
        if ($filtered) {
            $this->filteredCatches($s, $before, $outcomes);
        }
        $previous = [];
        foreach ($filtered ? [] : $s->catches as $catch) {
            $this->w->sourceLine = $catch->line;
            $type = $catch->type !== null
                ? $this->resolveType($catch->type)
                : Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Exception');
            if (!$type->isClass() || !$this->symbols->isThrowable((string) $type->class)) {
                throw $this->error('SP0155', "The type caught or thrown must be derived from System.Exception", $catch->type ?? $catch);
            }
            $this->requireReachableCatch($catch, $type, $previous);

            $this->flow->restore($before); // the exception may come before any assignment in the try block
            $variable = $catch->variable !== null ? '$' . $catch->variable : $this->currentFunction()->temp('e');
            $this->w->line('} catch (' . $this->catchTypes((string) $type->class) . " $variable) {");
            $this->w->indent();
            $this->inScope(function () use ($catch, $type, $variable): void {
                if ($catch->variable !== null) {
                    $this->declareLocal($catch->variable, $type, $catch);
                    if ($this->catchTypes((string) $type->class) === '\\Throwable') {
                        // catch (Exception e) also receives PHP engine errors: give e the C# type.
                        $this->w->line("$variable = " . $this->runtime('ErrorHandler') . "::translate($variable);");
                    }
                }
                $this->currentFunction()->catchVariables[] = $variable;
                try {
                    if ($catch->when !== null) {
                        $this->w->line('if (!' . $this->wrap($this->expr($catch->when, Type::bool()), \SharpPhp\CodeGen\Prec::NOT) . ') {');
                        $this->w->line("    throw $variable;");
                        $this->w->line('}');
                    }
                    $this->statements($catch->body->statements);
                } finally {
                    array_pop($this->currentFunction()->catchVariables);
                }
            });
            $this->w->outdent();
            $outcomes[] = $this->flow->save();
        }
        $this->flow->merge($outcomes);

        if ($s->finally !== null) {
            $afterTry = $this->flow->save();
            $this->flow->restore($before);
            $this->w->line('} finally {');
            $this->currentFunction()->finallyBlocks[] = count($this->currentFunction()->breakables);
            try {
                $this->body($s->finally);
            } finally {
                array_pop($this->currentFunction()->finallyBlocks);
            }
            $this->flow->applyFinally($before, $afterTry);
        }
        $this->w->line('}');
    }

    /**
     * The catch clauses of a try with an exception filter: one PHP catch of every Throwable, then each
     * clause in order, by its type and filter; none matching throws the exception on.
     *
     * @param array<string, true>|null $before the flow state before the try block
     * @param list<array<string, true>|null> $outcomes
     */
    private function filteredCatches(TryStmt $s, ?array $before, array &$outcomes): void
    {
        $caught = $this->currentFunction()->temp('caught');
        $this->w->line("} catch (\\Throwable $caught) {");
        $this->w->indent();
        $this->w->line("$caught = " . $this->runtime('ErrorHandler') . "::translate($caught);");
        $previous = [];
        foreach ($s->catches as $i => $catch) {
            $this->w->sourceLine = $catch->line;
            $type = $catch->type !== null
                ? $this->resolveType($catch->type)
                : Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Exception');
            if (!$type->isClass() || !$this->symbols->isThrowable((string) $type->class)) {
                throw $this->error('SP0155', "The type caught or thrown must be derived from System.Exception", $catch->type ?? $catch);
            }
            $this->requireReachableCatch($catch, $type, $previous);
            $this->flow->restore($before);
            $variable = $catch->variable !== null ? '$' . $catch->variable : $caught;
            $this->inScope(function () use ($catch, $type, $variable, $caught, $i): void {
                $classes = $this->catchTypes((string) $type->class);
                $test = $classes === '\\Throwable' ? 'true' : implode(' || ', array_map(static fn(string $c): string => "$caught instanceof " . trim($c), explode('|', $classes)));
                $condition = $classes === '\\Throwable' ? '' : "($test)";
                if ($catch->variable !== null) {
                    $this->declareLocal($catch->variable, $type, $catch);
                    $condition .= ($condition !== '' ? ' && ' : '') . "(($variable = $caught) || true)";
                }
                if ($catch->when !== null) {
                    $filter = $this->wrap($this->expr($catch->when, Type::bool()), \SharpPhp\CodeGen\Prec::AND);
                    $condition .= ($condition !== '' ? ' && ' : '') . $filter;
                }
                $this->w->line(($i === 0 ? 'if' : '} elseif') . ' (' . ($condition !== '' ? $condition : 'true') . ') {');
                $this->w->indent();
                $this->currentFunction()->catchVariables[] = $variable;
                try {
                    $this->statements($catch->body->statements);
                } finally {
                    array_pop($this->currentFunction()->catchVariables);
                }
                $this->w->outdent();
            });
            $outcomes[] = $this->flow->save();
        }
        $this->w->line('} else {');
        $this->w->line("    throw $caught;");
        $this->w->line('}');
        $this->w->outdent();
    }

    /** Whether a catch clause names an exception type other than System.Exception (which catches everything). */
    private function catchesSpecificExceptions(TryStmt $s): bool
    {
        foreach ($s->catches as $catch) {
            if ($catch->type !== null) {
                $type = $this->resolveType($catch->type);
                if ($type->isClass() && $this->catchTypes((string) $type->class) !== '\\Throwable') {
                    return true;
                }
            }
        }

        return false;
    }

    private function catchTypes(string $fqn): string
    {
        $runtime = Names::RUNTIME_NAMESPACE . '\\';
        if (strcasecmp($fqn, $runtime . 'System\\Exception') === 0) {
            return '\\Throwable';
        }
        $types = [$this->classRef($fqn)];
        $relative = str_starts_with($fqn, $runtime) ? substr($fqn, strlen($runtime)) : '';
        foreach (self::NATIVE_EXCEPTIONS[$relative] ?? [] as $native) {
            $types[] = '\\' . $native;
        }

        return implode(' | ', $types);
    }

    private function isConstantPattern(\SharpPhp\Syntax\Pattern $pattern): bool
    {
        if ($pattern->kind !== 'constant') {
            return false;
        }

        // (double.NaN matches a NaN, which PHP's match and switch do not find.)
        return $pattern->expr instanceof LiteralExpr || (!$this->patternExprIsType($pattern->expr) && !$this->isNaNConstant($pattern->expression()));
    }

    /** Whether a pattern's constant is a NaN: double.NaN, float.NaN, 0.0 / 0.0. */
    private function isNaNConstant(\SharpPhp\Syntax\Expr $e, int $depth = 0, ?\SharpPhp\Semantics\TypeSymbol $in = null): bool
    {
        // const double MyNaN = double.NaN: a local or a const field of the program that is one (M = N in the class of M).
        if ($in !== null && $e instanceof NameExpr && $depth < 16) {
            $member = $this->symbols->findMember($in, $e->name);
            if ($member?->kind === 'const' && $member->constantValue !== null) {
                return $this->isNaNConstant($member->constantValue, $depth + 1, $in);
            }
        }
        if ($e instanceof NameExpr && $this->scope->lookup($e->name) !== null) {
            $declaring = $this->scope->declaringScope($e->name);

            return $declaring !== null && isset($declaring->nanConstants[$e->name]);
        }
        $member = $depth < 16 ? $this->constantMember($e) : null;
        if ($member?->constantValue !== null) {
            $owner = $e instanceof MemberAccessExpr && $e->target instanceof NameExpr ? $this->resolver->findClass($e->target->name, $this->ctx) : $this->class;

            return $this->isNaNConstant($member->constantValue, $depth + 1, $owner);
        }
        $value = $this->evaluateConstant($e);
        if (is_float($value)) {
            return is_nan($value);
        }
        try {
            $emitted = $this->trial(fn(): \SharpPhp\CodeGen\Emitted => $this->expr($e));
        } catch (\SharpPhp\Compiler\CompileError) {
            return false; // (reported where the pattern is emitted)
        }

        return is_nan($this->floatingConstant($emitted) ?? 0.0) || in_array($emitted->code, ['NAN', '\\NAN'], true);
    }
}
