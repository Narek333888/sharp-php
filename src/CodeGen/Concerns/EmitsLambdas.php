<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\CodeWriter;
use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\FunctionContext;
use SharpPhp\CodeGen\LambdaContext;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\Block;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\LambdaExpr;
use SharpPhp\Syntax\Node;

/**
 * Lambdas and delegates: lambdas as PHP closures that capture variables as C# does (by reference when the code
 * changes them), method groups as first-class callables, and calls of delegates.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsLambdas
{
    /**
     * Func<int, int> f = (a, b) => 1: a lambda has as many parameters as the delegate it converts to (CS1593);
     * delegate { } without a parameter list fits any. Not asked of the runtime library's delegates, whose PHP
     * closures may take more than .NET's (an index after the element).
     */
    private function requireLambdaArity(Expr $e, Type $delegate): void
    {
        if ($e instanceof LambdaExpr && $delegate->kind === 'closure' && $delegate->args !== [] && !$e->anyParameters && count($e->params) !== count($delegate->args) - 1) {
            throw $this->error('SP1593', "Delegate '{$this->delegateDisplayName($delegate)}' does not take " . count($e->params) . ' arguments', $e);
        }
    }

    private function lambda(LambdaExpr $e, ?Type $expected): Emitted
    {
        $context = new LambdaContext();
        $expectedParams = $expected !== null && $expected->kind === 'closure' ? array_slice($expected->args, 0, -1) : [];

        $expectedReturn = $expected !== null && $expected->kind === 'closure' && $expected->args !== [] ? $expected->closureReturn() : null;
        // async () => ...: the body returns the T of the Task<T> the delegate returns.
        if ($e->isAsync && $expectedReturn !== null) {
            $expectedReturn = $expectedReturn->isUnknown() ? null : ($this->asyncResultType($expectedReturn)
                ?? throw $this->error('SP4010', "Cannot convert async lambda expression to delegate type returning '{$expectedReturn->display()}'", $e));
        }

        $outer = $this->flow->save();
        $this->flow->restore($outer ?? []); // a lambda in unreachable code is still checked
        try {
            return $this->lambdaInScope($e, $context, $expectedParams, $expectedReturn, $expected?->kind === 'closure' ? $expected : null);
        } finally {
            $this->flow->restore($outer); // a lambda may never run: its assignments do not count
        }
    }

    /**
     * @param list<Type> $expectedParams
     * @param ?Type $delegate the delegate type the lambda converts to; null for its natural type (var f = (int a) => a)
     */
    private function lambdaInScope(LambdaExpr $e, LambdaContext $context, array $expectedParams, ?Type $expectedReturn, ?Type $delegate = null): Emitted
    {
        return $this->inScope(function () use ($e, $context, $expectedParams, $expectedReturn, $delegate): Emitted {
            $params = [];
            $paramTypes = [];
            // (params int[] xs) => ..., or a lambda of a delegate with a params parameter: the arguments, which the
            // lambda takes as its array.
            $variadic = null;
            foreach ($e->params as $i => $param) {
                $type = $param->type !== null ? $this->resolveType($param->type) : ($expectedParams[$i] ?? Type::mixed());
                $isLast = $i === count($e->params) - 1;
                if ($param->modifier === 'params' && (!$isLast || !$type->isArray() || $type->rank() > 1)) {
                    throw $this->error($isLast ? 'SP0225' : 'SP0231', $isLast ? 'The params parameter must have a valid collection type' : 'A params parameter must be the last parameter in a parameter list', $param);
                }
                // ref, out and in as the delegate's parameters have them (CS1676, CS1677).
                $has = in_array($param->modifier, ['ref', 'out', 'in'], true) ? (string) $param->modifier : '';
                $wanted = $delegate !== null ? ($delegate->delegateShape()['refs'][$i] ?? '') : $has;
                if ($wanted !== $has) {
                    throw $wanted !== ''
                        ? $this->error('SP1676', 'Parameter ' . ($i + 1) . " must be declared with the '$wanted' keyword", $param)
                        : $this->error('SP1677', 'Parameter ' . ($i + 1) . " should not be declared with the '$has' keyword", $param);
                }
                $spread = $isLast && $type->isArray() && (($param->modifier === 'params' && $delegate === null) || ($delegate?->delegateShape()['params'] ?? false));
                // (An out parameter is null until the lambda assigns it, as a method's: see parameters().)
                $decl = $param->type !== null ? $this->signatureTypeDecl($spread ? $type->element() : ($param->modifier === 'out' ? $type->withNullable() : $type)) . ' ' : '';
                $ref = in_array($param->modifier, ['ref', 'out'], true) ? '&' : '';
                $params[] = $decl . $ref . ($spread ? '...' : '') . '$' . $param->name . ($param->default !== null ? ' = ' . $this->constantValue($param->default, $type) : '');
                $paramTypes[] = $type;
                $this->declareLocal($param->name, $type, $param, kind: 'parameter');
                if ($spread) {
                    $variadic = "\${$param->name} = " . $this->paramsArray('$' . $param->name, $type->element()) . ';';
                }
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
                    $this->inFunction($function, function () use ($e, $paramTypes, $variadic): void {
                        if ($variadic !== null) {
                            $this->w->line($variadic);
                        }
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
                        $arrow = $e;
                        if ($e->arrowLine > 0) {
                            $arrow = new \SharpPhp\Syntax\EmptyStmt();
                            [$arrow->line, $arrow->column] = [$e->arrowLine, $e->arrowColumn];
                        }
                        throw $this->error('SP1643', "Not all code paths return a value in lambda expression of type '$delegate'", $arrow);
                    }
                    $body = $this->w->embedded();
                } finally {
                    $this->w = $outerWriter;
                }
                if ($e->isAsync) {
                    // The task runs the body: function (x) use (...) { return Task::async(function () use (x, ...) { body }); }
                    $use = $this->useClause($context, array_map(static fn($p): string => $p->name, $e->params));
                    $body = '    return ' . $task . '::async(' . ($static ? 'static ' : '') . 'function ()' . $use . " {\n" . $body . "\n    });";
                }
                $code = 'function (' . $paramCode . ')' . $this->useClause($context) . " {\n" . $body . "\n}";
                $returnType = $expectedReturn !== null && !$expectedReturn->isUnknown() ? $expectedReturn : ($this->bestCommonType($function->returned) ?? Type::mixed());
            } else {
                $value = $this->inFunction($function, function () use ($e, $expectedReturn): Emitted {
                    $value = $this->expr($e->body, $expectedReturn);
                    // Func<int, int> f = x => "s": the value converts to what the delegate returns, as a return
                    // statement's does (CS0029).
                    $checked = $expectedReturn !== null && $expectedReturn->kind !== 'void' && !$expectedReturn->isUnknown()
                        && !self::mentionsTypeParam($expectedReturn) && !$e->body instanceof \SharpPhp\Syntax\ThrowExpr;

                    return $this->copied($checked ? $this->converted($value, $expectedReturn, $e->body) : $value);
                });
                $returnType = $expectedReturn !== null && !$expectedReturn->isUnknown() ? $expectedReturn : $value->type;
                $byReference = in_array(true, $context->captures, true) || $variadic !== null;
                $valueCode = $e->isAsync ? $task . '::async(' . ($static ? 'static ' : '') . 'fn () => ' . $value->code . ')' : $value->code;
                $code = $byReference
                    ? 'function (' . $paramCode . ')' . $this->useClause($context) . " {\n" . ($variadic !== null ? "    $variadic\n" : '') . '    return ' . $valueCode . ";\n}"
                    : 'fn (' . $paramCode . ') => ' . $valueCode;
            }
            if ($e->isStatic) {
                $code = 'static ' . $code;
            }
            if ($e->isAsync) {
                $returnType = Type::class(self::TASK_CLASS, $returnType->kind === 'void' ? [] : [$returnType]);
            }

            $type = Type::closure([...$paramTypes, $returnType], $this->naturalShape($e->params, $delegate === null));

            return Emitted::value($code, $delegate !== null ? $type->withShapeOf($delegate) : $type, Prec::LOWEST);
        }, $context);
    }

    /** @param list<string> $alsoByValue more variables to capture (an async lambda's parameters) */
    private function useClause(LambdaContext $context, array $alsoByValue = []): string
    {
        $vars = array_map(static fn(string $name): string => '$' . $name, $alsoByValue);
        foreach ($context->captures as $name => $byRef) {
            $vars[] = ($byRef ? '&$' : '$') . $name;
        }
        if ($vars === []) {
            return '';
        }

        return ' use (' . implode(', ', $vars) . ')';
    }

    /**
     * A method used as a value (list.ForEach(Print)): a first-class callable.
     *
     * @param list<\SharpPhp\Syntax\TypeRef> $typeArgs
     */
    private function methodGroup(Emitted $result, array $typeArgs = []): Emitted
    {
        $in = str_starts_with($result->code, '$this') || $result->code === 'self::' ? $this->class : null;
        $member = $this->overloadForDelegate($result->member ?? throw new \LogicException('A method group has a member'), $in);

        return $this->grouped($this->methodGroupValue($result, $member, $typeArgs), $member, $in);
    }

    /** $value, marked as the method group of $member (with the number of methods of its name). */
    private function grouped(Emitted $value, MemberSymbol $member, ?TypeSymbol $in = null): Emitted
    {
        $value->group = $member;
        $value->overloads = count($this->signatures->methods($in ?? $member->owner, $member->name));
        // (A runtime method stands for .NET's overloads by its optional parameters: string.Trim(params char[]).)
        if (self::isRuntimeLibrary($member->owner) && ($member->overloads !== [] || array_filter($member->params, static fn(ParameterSymbol $p): bool => $p->optional || $p->modifier === 'params') !== [])) {
            $value->overloads = max($value->overloads, 2);
        }

        return $value;
    }

    /**
     * The code of a method group: a first-class callable of $member.
     *
     * @param list<\SharpPhp\Syntax\TypeRef> $typeArgs
     */
    private function methodGroupValue(Emitted $result, MemberSymbol $member, array $typeArgs): Emitted
    {
        // (The runtime's char.IsDigit() takes a one-character string.)
        $chars = strcasecmp($member->owner->fqn, Names::RUNTIME_NAMESPACE . '\\System\\Char') === 0;
        $types = array_map(static fn(ParameterSymbol $p): Type => $chars && $p->type->isString() ? Type::char() : $p->type, $member->params);
        // names.Select(int.Parse): Parse has optional parameters, which the delegate does not pass.
        $wanted = $this->delegateHint->args ?? [];
        $passed = $wanted !== [] ? count($wanted) - 1 : count($types);
        if ($passed < count($types) && self::isRuntimeLibrary($member->owner)) {
            $args = implode(', ', array_map(static fn(int $i): string => '$a' . $i, $passed > 0 ? range(1, $passed) : []));

            return Emitted::value("fn ($args) => {$result->code}{$member->emittedName()}($args)", Type::closure([...array_slice($types, 0, $passed), $member->type]), Prec::LOWEST);
        }

        if ($member->reified !== []) {
            $subst = count($typeArgs) === count($member->typeParams) ? array_combine($member->typeParams, array_map($this->resolveType(...), $typeArgs)) : [];
            $specs = '';
            foreach ($member->reified as $param => $variable) {
                $spec = isset($subst[$param]) ? $this->typeArgument($subst[$param]) : null;
                $specs .= $spec !== null ? ", $variable: $spec" : '';
            }
            $params = implode(', ', array_map(static fn(ParameterSymbol $p): string => (in_array($p->modifier, ['ref', 'out'], true) ? '&$' : '$') . $p->name, $member->params));
            $static = str_starts_with($result->code, '$this') ? '' : 'static ';
            $static = str_starts_with($member->emittedName(), '$') ? '' : $static;

            return Emitted::value(
                "{$static}fn ($params) => " . $result->code . $member->emittedName() . '(' . ltrim("$params$specs", ', ') . ')',
                Type::closure([...array_map(static fn(ParameterSymbol $p): Type => $p->type->substitute($subst), $member->params), $member->type->substitute($subst)], $this->naturalShape($member->params, $this->delegateHint === null && !self::isRuntimeLibrary($member->owner))),
            );
        }

        $type = Type::closure([...$types, $member->type], $this->naturalShape($member->params, $this->delegateHint === null && !self::isRuntimeLibrary($member->owner)));

        return Emitted::value($this->paramsDelegate($result->code . $member->emittedName() . '(...)', $member), $this->delegateHint !== null ? $type->withShapeOf($this->delegateHint) : $type);
    }

    /**
     * var f = Sum of Sum(params int[] xs), var g = (int a = 1) => a: the natural type of a method or a lambda whose
     * parameters are not all required is an anonymous delegate type, which keeps the optional and params parameters.
     *
     * @param list<ParameterSymbol|\SharpPhp\Syntax\Parameter> $params
     * @return array{required?: int, params?: bool}
     */
    private function naturalShape(array $params, bool $natural): array
    {
        if (!$natural) {
            return [];
        }
        $required = 0;
        foreach ($params as $param) {
            $optional = $param instanceof ParameterSymbol ? $param->optional : $param->default !== null;
            $required += !$optional && $param->modifier !== 'params' ? 1 : 0;
        }
        $last = $params !== [] ? $params[array_key_last($params)] : null;

        return $required === count($params) ? [] : ['required' => $required, 'params' => $last?->modifier === 'params'];
    }

    /**
     * Func<int[], int> f = Sum of Sum(params int[] xs): the delegate passes the array, which the method takes as it
     * is (Array_::delegate()); a delegate that keeps params (var f = Sum) passes the elements.
     */
    private function paramsDelegate(string $callable, MemberSymbol $member): string
    {
        $last = $member->params !== [] ? $member->params[array_key_last($member->params)] : null;
        $wanted = $this->delegateHint->args ?? [];
        $array = $wanted[count($member->params) - 1] ?? null;
        if ($last?->modifier !== 'params' || count($wanted) - 1 !== count($member->params) || $array?->kind !== 'array' || ($this->delegateHint?->delegateShape()['params'] ?? false)) {
            return $callable;
        }
        $runtime = self::isRuntimeLibrary($member->owner);

        return $this->classRef(Type::ARRAY_CLASS) . "::delegate($callable" . ($runtime ? ', ' . $this->nullArrayRule($last, $array) : '') . ')';
    }

    /** @param list<Argument> $args */
    private function callClosure(Emitted $value, array $args, Node $at): Emitted
    {
        $t = $value->type;
        if ((!$t->isUnknown() || $this->hasObjectMembersOnly($t)) && $t->kind !== 'closure' && !($t->isClass() && strcasecmp((string) $t->class, 'Closure') === 0)) {
            throw $this->error('SP0149', 'Method name expected', $at);
        }
        $params = [];
        if ($t->kind === 'closure') {
            // var f = Sum of Sum(params int[] xs): f(1, 2, 3); delegate int D(int a, int b = 2): d(1).
            $shape = $t->delegateShape();
            $count = count($t->args) - 1;
            foreach (array_slice($t->args, 0, -1) as $i => $paramType) {
                $isParams = $shape !== null && $shape['params'] && $i === $count - 1;
                $modifier = ($shape['refs'][$i] ?? '') !== '' ? $shape['refs'][$i] : ($isParams ? 'params' : null);
                $params[] = new ParameterSymbol($this->delegateParameterName($t, $i), $paramType, $modifier, $shape !== null && $i >= $shape['required'] && !$isParams);
            }
            // PHP silently ignores extra arguments to a closure; C# rejects the call.
            if ($t->args !== [] && count($args) > count($params) && !($shape['params'] ?? false)) {
                throw $this->error('SP1593', "Delegate '{$this->delegateDisplayName($t)}' does not take " . count($args) . ' arguments', $at);
            }
            $positional = count(array_filter($args, static fn(Argument $a): bool => $a->name === null));
            $required = $shape['required'] ?? count($params);
            if ($t->args !== [] && $positional < $required && !in_array($params[$positional]->name, array_map(static fn(Argument $a): ?string => $a->name, $args), true)) {
                throw $this->error('SP7036', "There is no argument given that corresponds to the required parameter '{$params[$positional]->name}' of '{$this->delegateDisplayName($t)}'", $at);
            }
        }
        [$code] = $this->arguments($args, $params);
        $code = $this->delegateDefaults($t, $args, $params, $code);
        $callee = preg_match('/^\$[\w\x80-\xff]+$/', $value->code) === 1 ? $value->code : '(' . $value->code . ')';

        return Emitted::value("$callee($code)", $t->closureReturn());
    }

    /**
     * delegate int D(int first, int second = 5): d(1) passes the delegate's default, as C# does, whatever the method
     * or lambda it holds takes ((a, b) => a + b has none).
     *
     * @param list<Argument> $args
     * @param list<ParameterSymbol> $params
     */
    private function delegateDefaults(Type $closure, array $args, array $params, string $code): string
    {
        $decl = $closure->delegateShape()['decl'] ?? null;
        $invoke = $decl !== null ? $this->symbols->find($decl)?->delegateDecl?->members[0] ?? null : null;
        if (!$invoke instanceof \SharpPhp\Syntax\MethodDecl || count($args) >= count($params) || array_filter($args, static fn(Argument $a): bool => $a->name !== null) !== []) {
            return $code;
        }
        $defaults = [];
        foreach (array_slice($invoke->params, count($args)) as $i => $param) {
            if ($param->default === null || $param->modifier === 'params') {
                break;
            }
            $defaults[] = $this->constantValue($param->default, $params[count($args) + $i]->type);
        }

        return implode(', ', array_filter([$code, ...$defaults], static fn(string $c): bool => $c !== ''));
    }

    /** The name of a delegate in messages: a declared one's own, "<anonymous delegate>", or Func<int, string>. */
    private function delegateDisplayName(Type $closure): string
    {
        $shape = $closure->delegateShape();

        return $shape === null ? $this->delegateName($closure) : ($shape['name'] ?? '<anonymous delegate>');
    }

    /** The name of a delegate's parameter, as C# gives it: its declared name, "obj" of Action<T>, "arg" of Func<T, TResult>, "arg1" of more. */
    private function delegateParameterName(Type $closure, int $i): string
    {
        $shape = $closure->delegateShape();
        if ($shape !== null && isset($shape['names'][$i])) {
            return $shape['names'][$i];
        }
        if ($shape === null && count($closure->args) === 2) {
            return $closure->closureReturn()->kind === 'void' ? 'obj' : 'arg';
        }

        return 'arg' . ($i + 1);
    }

    /** Func<int, string> / Action<int> for a closure type. */
    private function delegateName(Type $closure): string
    {
        if ($closure->kind !== 'closure' || $closure->args === []) {
            return $closure->args === [] ? 'Action' : $closure->delegateName();
        }
        // Its type arguments as C#'s messages name them, without namespaces: "Action<List<int>>", "Func<Guid>".
        $return = $closure->closureReturn();
        $args = array_slice($closure->args, 0, -1);
        if ($return->kind !== 'void') {
            $args[] = $return;
        }
        $base = $return->kind === 'void' ? 'Action' : 'Func';

        return $args === [] ? $base : $base . '<' . implode(', ', array_map(static fn(Type $t): string => $t->display(), $args)) . '>';
    }
}
