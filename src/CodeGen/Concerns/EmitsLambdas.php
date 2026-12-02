<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\CodeWriter;
use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\FunctionContext;
use SharpPhp\CodeGen\LambdaContext;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\AssignExpr;
use SharpPhp\Syntax\Block;
use SharpPhp\Syntax\LambdaExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\NodeFinder;
use SharpPhp\Syntax\TupleExpr;
use SharpPhp\Syntax\UnaryExpr;

/**
 * Lambdas and delegates: lambdas as PHP closures that capture variables as C# does (by reference when the code
 * changes them), method groups as first-class callables, and calls of delegates.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsLambdas
{
    private function lambda(LambdaExpr $e, ?Type $expected): Emitted
    {
        $context = new LambdaContext();
        $expectedParams = $expected !== null && $expected->kind === 'closure' ? array_slice($expected->args, 0, -1) : [];
        $expectedReturn = $expected !== null && $expected->kind === 'closure' && $expected->args !== [] ? $expected->closureReturn() : null;
        // async () => ...: the body returns the T of the Task<T> the delegate returns.
        if ($e->isAsync && $expectedReturn !== null) {
            $expectedReturn = $expectedReturn->isUnknown() ? null : ($this->asyncResultType($expectedReturn)
                ?? throw $this->error('SP4010', "Cannot convert async lambda expression to delegate type returning '{$expectedReturn->describe()}'", $e));
        }

        $outer = $this->flow->save();
        $this->flow->restore($outer ?? []); // a lambda in unreachable code is still checked
        try {
            return $this->lambdaInScope($e, $context, $expectedParams, $expectedReturn);
        } finally {
            $this->flow->restore($outer); // a lambda may never run: its assignments do not count
        }
    }

    /**
     * @param list<Type> $expectedParams
     */
    private function lambdaInScope(LambdaExpr $e, LambdaContext $context, array $expectedParams, ?Type $expectedReturn): Emitted
    {
        return $this->inScope(function () use ($e, $context, $expectedParams, $expectedReturn): Emitted {
            $params = [];
            $paramTypes = [];
            foreach ($e->params as $i => $param) {
                $type = $param->type !== null ? $this->resolveType($param->type) : ($expectedParams[$i] ?? Type::mixed());
                $decl = $param->type !== null ? $this->signatureTypeDecl($type) . ' ' : '';
                $ref = in_array($param->modifier, ['ref', 'out'], true) ? '&' : '';
                $params[] = $decl . $ref . '$' . $param->name . ($param->default !== null ? ' = ' . $this->constantValue($param->default, $type) : '');
                $paramTypes[] = $type;
                $this->declareLocal($param->name, $type, $param, kind: 'parameter');
            }
            foreach ($e->queryVariables as $i => $variable) {
                $tuple = $e->params[0]->name;
                $elements = $paramTypes[0]->isTuple() ? $paramTypes[0]->args : [];
                $this->scope->declareAlias($variable, $elements[$i] ?? Type::mixed(), "\$$tuple" . "->items[$i]", $tuple);
            }
            $paramCode = implode(', ', $params);

            $outerFn = $this->fn;
            $static = $e->isStatic || $this->class === null || $outerFn === null || $outerFn->isStatic;
            $function = new FunctionContext($static, $expectedReturn ?? Type::mixed(), $outerFn->typeParams ?? [], $outerFn);
            $function->isAsync = $e->isAsync;
            $task = $this->classRef(self::TASK_CLASS);

            if ($e->body instanceof Block) {
                $outerWriter = $this->w;
                $this->w = new CodeWriter();
                $this->w->sourceLine = $outerWriter->sourceLine;
                $this->w->indent();
                if ($e->isAsync) {
                    $this->w->indent(); // the body goes inside Task::async(function () { ... })
                }
                try {
                    $this->inFunction($function, function () use ($e, $paramTypes): void {
                        foreach ($e->params as $i => $param) {
                            // A struct parameter is the lambda's own copy (the caller may be a list's ForEach).
                            if ($param->modifier === null && $this->isMutableStruct($paramTypes[$i])) {
                                $this->w->line("\${$param->name} = " . $this->copied(Emitted::value('$' . $param->name, $paramTypes[$i]))->code . ';');
                            }
                        }
                        $this->statements($e->body->statements);
                    });
                    if ($this->flow->isReachable() && $expectedReturn !== null && !$expectedReturn->isUnknown() && $expectedReturn->kind !== 'void') {
                        $delegate = $this->delegateName(Type::closure([...$paramTypes, $expectedReturn]));
                        throw $this->error('SP1643', "Not all code paths return a value in lambda expression of type '$delegate'", $e);
                    }
                    $body = $this->w->embedded();
                } finally {
                    $this->w = $outerWriter;
                }
                if ($e->isAsync) {
                    // The task runs the body: function (x) use (...) { return Task::async(function () use (x, ...) { body }); }
                    $use = $this->useClause($context, array_map(static fn ($p): string => $p->name, $e->params));
                    $body = '    return ' . $task . '::async(' . ($static ? 'static ' : '') . 'function ()' . $use . " {\n" . $body . "\n    });";
                }
                $code = 'function (' . $paramCode . ')' . $this->useClause($context) . " {\n" . $body . "\n}";
                $returnType = $expectedReturn !== null && !$expectedReturn->isUnknown() ? $expectedReturn : ($this->bestCommonType($function->returned) ?? Type::mixed());
            } else {
                $value = $this->inFunction($function, fn (): Emitted => $this->copied($this->expr($e->body, $expectedReturn)));
                $returnType = $expectedReturn !== null && !$expectedReturn->isUnknown() ? $expectedReturn : $value->type;
                $byReference = in_array(true, $context->captures, true);
                $valueCode = $e->isAsync ? $task . '::async(' . ($static ? 'static ' : '') . 'fn () => ' . $value->code . ')' : $value->code;
                $code = $byReference
                    ? 'function (' . $paramCode . ')' . $this->useClause($context) . " {\n    return " . $valueCode . ";\n}"
                    : 'fn (' . $paramCode . ') => ' . $valueCode;
            }
            if ($e->isStatic) {
                $code = 'static ' . $code;
            }
            if ($e->isAsync) {
                $returnType = Type::class(self::TASK_CLASS, $returnType->kind === 'void' ? [] : [$returnType]);
            }

            return Emitted::value($code, Type::closure([...$paramTypes, $returnType]), Prec::LOWEST);
        }, $context);
    }

    /** @param list<string> $alsoByValue more variables to capture (an async lambda's parameters) */
    private function useClause(LambdaContext $context, array $alsoByValue = []): string
    {
        $vars = array_map(static fn (string $name): string => '$' . $name, $alsoByValue);
        foreach ($context->captures as $name => $byRef) {
            $vars[] = ($byRef ? '&$' : '$') . $name;
        }
        if ($vars === []) {
            return '';
        }

        return ' use (' . implode(', ', $vars) . ')';
    }

    /**
     * Finds the variables a lambda must capture by reference: C# lambdas capture variables, not
     * values, so "() => count" sees a later "count = 10". PHP's fn () => captures by value, which
     * stays right for variables that are never reassigned (a per-iteration "var item = ...").
     *
     * @param list<Node|null> $roots
     */
    private static function analyzeCaptures(FunctionContext $context, array $roots): void
    {
        $reassigned = [];
        $inLambdas = [];
        foreach (NodeFinder::all($roots, static fn (Node $n): bool => $n instanceof AssignExpr || $n instanceof UnaryExpr
            || $n instanceof Argument || $n instanceof LambdaExpr) as $node) {
            $target = match (true) {
                $node instanceof AssignExpr => $node->target,
                $node instanceof UnaryExpr => in_array($node->operator, ['++', '--'], true) ? $node->operand : null,
                $node instanceof Argument => in_array($node->modifier, ['ref', 'out'], true) ? $node->value : null,
                default => null,
            };
            if ($target instanceof NameExpr) {
                $reassigned[$target->name] = true;
            }
            if ($target instanceof TupleExpr) {
                foreach (NodeFinder::all([$target], static fn (Node $n): bool => $n instanceof NameExpr) as $name) {
                    \assert($name instanceof NameExpr);
                    $reassigned[$name->name] = true;
                }
            }
            if ($node instanceof LambdaExpr) {
                foreach (NodeFinder::all([$node->body], static fn (Node $n): bool => $n instanceof NameExpr) as $name) {
                    \assert($name instanceof NameExpr);
                    $inLambdas[$name->name] = true;
                }
            }
        }
        $context->reassigned = $reassigned;
        $context->capturedByLambdas = $inLambdas;
        foreach (NodeFinder::all($roots, static fn (Node $n): bool => $n instanceof \SharpPhp\Syntax\LabelStmt) as $label) {
            \assert($label instanceof \SharpPhp\Syntax\LabelStmt);
            $context->labels[] = $label->name;
        }
    }

    /**
     * A method used as a value (list.ForEach(Print)): a first-class callable.
     *
     * @param list<\SharpPhp\Syntax\TypeRef> $typeArgs
     */
    private function methodGroup(Emitted $result, array $typeArgs = []): Emitted
    {
        $member = $this->overloadForDelegate($result->member ?? throw new \LogicException('A method group has a member'), str_starts_with($result->code, '$this') || $result->code === 'self::' ? $this->class : null);
        // (The runtime's char.IsDigit() takes a one-character string.)
        $chars = strcasecmp($member->owner->fqn, Names::RUNTIME_NAMESPACE . '\\System\\Char') === 0;
        $types = array_map(static fn (ParameterSymbol $p): Type => $chars && $p->type->isString() ? Type::char() : $p->type, $member->params);
        // names.Select(int.Parse): Parse has optional parameters, which the delegate does not pass.
        $wanted = $this->delegateHint->args ?? [];
        $passed = $wanted !== [] ? count($wanted) - 1 : count($types);
        if ($passed < count($types) && self::isRuntimeLibrary($member->owner)) {
            $args = implode(', ', array_map(static fn (int $i): string => '$a' . $i, $passed > 0 ? range(1, $passed) : []));

            return Emitted::value("fn ($args) => {$result->code}{$member->emittedName()}($args)", Type::closure([...array_slice($types, 0, $passed), $member->type]), Prec::LOWEST);
        }

        if ($member->reified !== []) {
            $subst = count($typeArgs) === count($member->typeParams) ? array_combine($member->typeParams, array_map($this->resolveType(...), $typeArgs)) : [];
            $specs = '';
            foreach ($member->reified as $param => $variable) {
                $spec = isset($subst[$param]) ? $this->typeArgument($subst[$param]) : null;
                $specs .= $spec !== null ? ", $variable: $spec" : '';
            }
            $params = implode(', ', array_map(static fn (ParameterSymbol $p): string => (in_array($p->modifier, ['ref', 'out'], true) ? '&$' : '$') . $p->name, $member->params));
            $static = str_starts_with($result->code, '$this') ? '' : 'static ';
            $static = str_starts_with($member->emittedName(), '$') ? '' : $static;

            return Emitted::value(
                "{$static}fn ($params) => " . $result->code . $member->emittedName() . '(' . ltrim("$params$specs", ', ') . ')',
                Type::closure([...array_map(static fn (ParameterSymbol $p): Type => $p->type->substitute($subst), $member->params), $member->type->substitute($subst)]),
            );
        }

        return Emitted::value($result->code . $member->emittedName() . '(...)', Type::closure([...$types, $member->type]));
    }

    /** @param list<Argument> $args */
    private function callClosure(Emitted $value, array $args, Node $at): Emitted
    {
        $t = $value->type;
        if (!$t->isUnknown() && $t->kind !== 'closure' && !($t->isClass() && strcasecmp((string) $t->class, 'Closure') === 0)) {
            throw $this->error('SP0149', "'{$t->describe()}' is not invocable (method name expected)", $at);
        }
        $params = [];
        if ($t->kind === 'closure') {
            foreach (array_slice($t->args, 0, -1) as $i => $paramType) {
                $params[] = new ParameterSymbol('arg' . $i, $paramType);
            }
            // PHP silently ignores extra arguments to a closure; C# rejects the call.
            if ($t->args !== [] && count($args) > count($params)) {
                throw $this->error('SP1593', "Delegate '{$this->delegateName($t)}' does not take " . count($args) . ' arguments', $at);
            }
        }
        [$code] = $this->arguments($args, $params);
        $callee = preg_match('/^\$[\w\x80-\xff]+$/', $value->code) === 1 ? $value->code : '(' . $value->code . ')';

        return Emitted::value("$callee($code)", $t->closureReturn());
    }

    /** Func<int, string> / Action<int> for a closure type. */
    private function delegateName(Type $closure): string
    {
        return $closure->args === [] ? 'Action' : $closure->delegateName();
    }
}
