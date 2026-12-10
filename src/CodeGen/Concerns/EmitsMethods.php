<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\CaptureAnalysis;
use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\FunctionContext;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Syntax\Block;
use SharpPhp\Syntax\LiteralExpr;
use SharpPhp\Syntax\MethodDecl;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\NodeFinder;
use SharpPhp\Syntax\Parameter;
use SharpPhp\Syntax\YieldStmt;

/**
 * Methods: their PHP signatures and parameters, bodies of async methods and iterators, the checks at their end
 * (CS0161, CS0177), and the context a function's body is emitted in.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsMethods
{
    /**
     * A method (or a local function, compiled to a method) with its PHP signature and body: abstract, final for
     * sealed, #[\Override] when it overrides a base class method, a result type that allows null as in C# (not for
     * ToString or a method PHP code declared). An async body runs as a Task, an iterator's as a Sequence.
     * SP0501 (no body), SP8701 (default interface method), SP0115 (nothing to override), SP1983, SP1988, SP1994 and
     * SP1624 (async), SP1623 and SP1624 (iterators), SP0177 (out parameter unassigned), SP0161 (a path returns none).
     */
    private function emitMethod(MethodDecl $method, bool $inInterface): void
    {
        $this->w->sourceLine = $method->line;
        $member = $this->declarator->memberOf($method) ?? $this->currentClass()->members[$method->name];
        $modifiers = $method->modifiers;
        $static = in_array('static', $modifiers, true);
        $abstract = in_array('abstract', $modifiers, true);
        $typeParams = $this->declarator->typeParamsOf($method, $this->ctx, $this->currentClass()->typeParamTypes);
        $isGenerator = $method->body !== null && NodeFinder::contains($method->body, static fn(Node $n): bool => $n instanceof YieldStmt);

        if ($inInterface && ($method->body !== null || $method->exprBody !== null)) {
            // Its body goes to the classes that do not implement it (see emitDefaults()).
            $method = (new MethodDecl($method->modifiers, $method->returnType, $method->name, $method->typeParams, $method->params, null, null, 'method', null, [], $method->constraints))->at($method);
            $isGenerator = false;
            $modifiers = array_values(array_diff($modifiers, ['async']));
        }
        if (!$inInterface && !$abstract && $method->body === null && $method->exprBody === null) {
            throw $this->error('SP0501', "'{$method->name}' must declare a body because it is not marked abstract", $method);
        }

        $this->emitDoc($method, $method->typeParams, $member->params, $member->type);
        if (in_array('override', $modifiers, true)) {
            $this->emitOverride($method, $member);
        }

        $async = in_array('async', $modifiers, true);
        // A method Laravel calls (rules()) is written with its List/Dictionary type and returns a PHP array.
        $bodyType = $member->phpArrayOf ?? $member->type;
        $asyncIterator = $isGenerator && $member->type->isAsyncSequence();
        if ($async && !$asyncIterator) {
            $bodyType = $this->asyncMethodResult($method, $member, $isGenerator, $abstract || $inInterface);
        }
        if ($isGenerator) {
            $this->requireIteratorSignature($method, $member, $async);
        }

        $context = new FunctionContext($static, $bodyType, $typeParams);
        $context->isAsync = $async;
        $this->phpCallable = !$method->isLocalFunction && $member->visibility !== 'private';
        $context->memberName = $method->name;
        $context->doc = $member->doc;
        $context->member = $member;
        $this->recordDeclaration($method, $method->name, $member);
        $context->toPhpArray = $member->phpArrayOf !== null;
        $context->localFunction = $method->isLocalFunction ? $method : null;
        CaptureAnalysis::analyze($context, [$method]);
        $this->inFunction($context, function () use ($method, $member, $modifiers, $static, $abstract, $inInterface, $isGenerator, $async, $bodyType, $asyncIterator): void {
            $this->inScope(function () use ($method, $member, $modifiers, $static, $abstract, $inInterface, $isGenerator, $async, $bodyType, $asyncIterator): void {
                $signature = $this->methodSignature($method, $member, $modifiers, $static, $abstract, $inInterface, $isGenerator);
                if ($method->body === null && $method->exprBody === null) {
                    $this->w->line($signature . ';');

                    return;
                }

                $this->w->line($signature);
                $this->w->line('{');
                $this->w->indent();
                $this->emitParamConversions();
                if ($async && !$asyncIterator) {
                    $this->asyncBody($member->type, $static, array_map(static fn($p): string => $p->name, $method->params), fn() => $this->methodBody($method, $bodyType));
                } elseif ($isGenerator) {
                    $this->iteratorBody($static, array_map(static fn($p): string => $p->name, $method->params), function () use ($method, $bodyType): void {
                        $this->methodBody($method, $bodyType);
                        $this->emptyIteratorYield($method->body);
                    }, match (true) {
                        $member->type->isAsyncSequence() => 'AsyncSequence',
                        $member->type->isClass() => 'Enumerator',
                        default => 'Sequence',
                    });
                } else {
                    $this->methodBody($method, $bodyType);
                }
                $this->requireOutParamsAssigned($method);
                if ($method->body !== null && $bodyType->kind !== 'void') {
                    $this->requireReturnOnAllPaths($method->body, "'{$member->displayName()}'", $method);
                }
                $this->w->outdent();
                $this->w->line('}');
            });
        });
    }

    /**
     * #[\Override] of a method that overrides one of its base class; ToString, Equals and GetHashCode override
     * System.Object's, which PHP does not have; SP0115 when there is nothing to override.
     */
    private function emitOverride(MethodDecl $method, MemberSymbol $member): void
    {
        $base = $this->currentClass()->baseClass !== null ? $this->symbols->find($this->currentClass()->baseClass) : null;
        $overridden = $base !== null ? $this->signatures->inherited($this->currentClass(), $member) : null;
        if ($overridden !== null) {
            $this->w->line('#[\\Override]');
        } elseif (!in_array($method->name, ['ToString', 'Equals', 'GetHashCode'], true)) {
            // ToString/Equals/GetHashCode override System.Object, which has no PHP counterpart.
            throw $this->error('SP0115', "'{$this->currentClass()->displayName()}.{$method->name}()': no suitable method found to override", $this->nameAt($method));
        }
    }

    /**
     * The type that the body of an async method returns: the T of Task<T> (void for Task and async void), SP1983 for
     * another result type; an async method has no ref, in or out parameters (SP1988), is no iterator (SP1624) and
     * has a body (SP1994).
     */
    private function asyncMethodResult(MethodDecl $method, MemberSymbol $member, bool $isGenerator, bool $withoutBody): Type
    {
        $bodyType = $this->asyncResultType($member->type)
            ?? throw $this->error('SP1983', 'The return type of an async method must be void, Task, Task<T>, a task-like type, IAsyncEnumerable<T>, or IAsyncEnumerator<T>', $this->nameAt($method));
        foreach ($method->params as $param) {
            if (in_array($param->modifier, ['ref', 'out', 'in'], true)) {
                throw $this->error('SP1988', 'Async methods cannot have ref, in or out parameters', $this->nameAt($param));
            }
        }
        if ($isGenerator) {
            throw $this->error('SP1624', "The body of '{$member->displayName()}' cannot be an iterator block because 'Task' is not an iterator interface type", $this->nameAt($method));
        }
        if ($withoutBody) {
            throw $this->error('SP1994', "The 'async' modifier can only be used in methods that have a body", $this->nameAt($method));
        }

        return $bodyType;
    }

    /**
     * An iterator has no ref, in or out parameters (CS1623) and returns IEnumerable<T> or IEnumerator<T> (CS1624),
     * or IAsyncEnumerable<T> when it is async; not a List<T> or an int.
     */
    private function requireIteratorSignature(MethodDecl $method, MemberSymbol $member, bool $async): void
    {
        foreach ($method->params as $param) {
            if (in_array($param->modifier, ['ref', 'out', 'in'], true)) {
                throw $this->error('SP1623', 'Iterators cannot have ref, in or out parameters', $this->nameAt($param));
            }
        }
        // An iterator returns IEnumerable<T> or IEnumerator<T> (CS1624), not a List<T> or an int.
        $returns = $member->type;
        if (!$returns->isUnknown() && !($returns->kind === 'iterable' && $returns->collectionInterface() === 'IEnumerable') && !($returns->isClass() && in_array($returns->class, [Type::ENUMERATOR_CLASS, Type::NONGENERIC_ENUMERATOR_CLASS], true)) && !($returns->isAsyncSequence() && $async)) {
            throw $this->error('SP1624', "The body of '{$member->displayName()}' cannot be an iterator block because '{$returns->display()}' is not an iterator interface type", $method);
        }
    }

    /**
     * The PHP signature of a method: its visibility (public for an interface's, an explicit implementation's and
     * one PHP code calls), abstract, final for sealed, static, its parameters with the reified type arguments, and
     * its result type, which allows null as in C# (not where PHP code declared the method, nor for ToString).
     *
     * @param list<string> $modifiers
     */
    private function methodSignature(MethodDecl $method, MemberSymbol $member, array $modifiers, bool $static, bool $abstract, bool $inInterface, bool $isGenerator): string
    {
        $visibility = $inInterface ? 'public' : $member->visibility;
        $prefix = ($abstract && !$inInterface ? 'abstract ' : '')
            . (in_array('sealed', $modifiers, true) ? 'final ' : '')
            . ($member->explicitOf !== null || $method->explicitInterface !== null || $member->phpPublic ? 'public' : $visibility) . ($static ? ' static' : '');
        $inherited = $inInterface ? null : $this->inheritedMethod($member);
        $params = $this->withReified($this->parameters($method->params, $inherited), $member->reified);
        // A result may be null, as in C#; not where PHP code declared the method with a result that does not take null
        // (a PHP parent's "string" result cannot become "?string"; ICustomFormatter's "?string" can), nor ToString
        // (PHP's __toString returns it).
        $returnNullable = ($inherited === null || !$inherited->owner->external || self::phpResultTakesNull($inherited)) && $method->name !== 'ToString';
        $return = $isGenerator && $member->type->kind === 'iterable' ? 'iterable' : ($member->phpArrayOf !== null ? ($member->type->nullable ? '?array' : 'array') : ($returnNullable ? $this->signatureTypeDecl($member->type) : $this->typeDecl($member->type)));
        if (ucfirst($member->emittedName()) !== $method->name) {
            $this->methodNames[$member->owner->fqn . '::' . $member->emittedName()] = $method->name;
        }

        return "$prefix function " . ($member->returnsRef ? '&' : '') . $member->emittedName() . "($params)" . ($return !== null ? ": $return" : '');
    }

    /** Before the method returns (or at its reachable end), every out parameter must be assigned. */
    private function requireOutParamsAssigned(Node $at): void
    {
        if (!$this->flow->isReachable() || $this->fn === null) {
            return;
        }
        foreach ($this->currentFunction()->outParams as $name) {
            if ($this->flow->isUnassigned($this->scope, $name)) {
                // (At the method's name when its end is reached, else at the return.)
                throw $this->error('SP0177', "The out parameter '$name' must be assigned to before control leaves the current method", $this->nameAt($at));
            }
        }
    }

    /**
     * An iterator with only "yield break" is empty: PHP makes a function a generator by a yield in it, so one that is
     * never reached is added.
     */
    private function emptyIteratorYield(?Block $body): void
    {
        if ($body !== null && !NodeFinder::contains($body, static fn(Node $n): bool => $n instanceof YieldStmt && $n->value !== null)) {
            $this->w->line('yield from [];');
        }
    }

    /** After a non-void body: its end must be unreachable (iterators excepted), or C# reports CS0161. */
    private function requireReturnOnAllPaths(Block $body, string $what, Node $at): void
    {
        $isIterator = NodeFinder::contains($body, static fn(Node $n): bool => $n instanceof YieldStmt);
        if ($this->flow->isReachable() && !$isIterator) {
            throw $this->error('SP0161', "$what: not all code paths return a value", $this->nameAt($at));
        }
    }

    /** The base class or interface method that $name overrides or implements, if any. */
    private function inheritedMethod(MemberSymbol $member): ?MemberSymbol
    {
        $name = $member->name;
        if ($member->overloads !== [] || ($this->currentClass()->members[$name]->overloads ?? []) !== []) {
            $same = $this->signatures->inherited($this->currentClass(), $member);
            if ($same !== null) {
                return $same;
            }
            foreach ($this->symbols->interfacesOf($this->currentClass()) as $interface) {
                foreach (\SharpPhp\Semantics\Signatures::own($interface, $name) as $candidate) {
                    if ($this->signatures->implementation($this->currentClass(), $candidate, inherited: false) === $member) {
                        return $candidate;
                    }
                }
            }

            return null;
        }
        $candidates = [...($this->currentClass()->baseClass !== null ? [$this->currentClass()->baseClass] : []), ...$this->currentClass()->interfaces];
        foreach ($candidates as $fqn) {
            $symbol = $this->symbols->find($fqn);
            $method = $symbol !== null ? $this->findMethod($symbol, $name) : null;
            if ($method !== null) {
                return $method;
            }
        }

        return null;
    }

    /**
     * Emits a parameter list and declares the parameters in the current scope.
     *
     * When the method implements a generic declaration (Save(T item) implemented as
     * Save(User item)), the PHP type comes from the inherited declaration: PHP requires
     * parameter types to be at least as wide as the parent's.
     *
     * @param list<Parameter> $params
     */
    private function parameters(array $params, ?\SharpPhp\Semantics\MemberSymbol $inherited = null): string
    {
        $parts = [];
        $this->paramConversions = [];
        foreach ($params as $i => $param) {
            $type = $this->resolveType($param->type ?? throw new \LogicException('Method parameters are typed'));
            $localType = $type;
            $parentType = $inherited?->params[$i]->type ?? null;
            if ($parentType !== null && ($parentType->kind === 'typeparam' || $parentType->isUnknown())) {
                $type = $parentType;
            }
            $prefix = '';
            $default = '';

            if ($param->modifier === 'params') {
                $collection = $this->conversions->collectionName($type, exact: true);
                $span = $this->paramsSpan($type);
                if ((!$type->isArray() || $type->rank() > 1) && $type->kind !== 'iterable' && !in_array($collection, ['List', 'HashSet'], true) && $span === null) {
                    throw $this->error('SP0225', 'The params parameter must have a valid collection type', $param);
                }
                // The method's array (list, sequence, span) of the arguments.
                $element = $this->elementTypeOf($type);
                // The caller's array when it passed one (Array_::spread()), as C# passes it.
                $this->paramConversions[] = "\${$param->name} = " . match (true) {
                    $span !== null => $this->spanOf(Emitted::value($this->paramsArray('$' . $param->name, $element), Type::array($element)), $span)->code,
                    $type->isArray() || $type->kind === 'iterable' => $this->paramsArray('$' . $param->name, $element),
                    default => $this->convertedAtPhpBoundary(Emitted::value('$' . $param->name, Type::phpArray()), $type->withNullable(false))->code,
                } . ';';
                $type = $element;
                $prefix = '...';
            } elseif ($param->modifier === 'ref') {
                $prefix = '&';
            } elseif ($param->modifier === 'out') {
                $prefix = '&';
                $type = $type->withNullable();
            }

            if ($param->default !== null) {
                if ($param->default instanceof LiteralExpr && $param->default->kind === 'null') {
                    $type = $type->withNullable();
                }
                $default = ' = ' . $this->constantValue($param->default, $type);
            }

            // A [Flags] value is made by a call, which PHP has no place for in a signature; so is a number of an enum
            // that no member has (Color c = (Color)5).
            if ($param->default !== null && !$type->nullable
                && ($this->symbolForType($type)?->isFlags === true || ($this->canHoldNumbers($this->symbolForType($type)) && str_contains($default, '::of(')))) {
                $value = $this->convert($param->default, $type);
                $this->paramConversions[] = "\${$param->name} ??= {$value->code};";
                $type = $type->withNullable();
                $default = ' = null';
            }
            $decl = $this->signatureTypeDecl($type);
            // PHP code may pass a plain array where a List, Dictionary or HashSet is expected.
            if ($prefix === '' && $this->phpCallable && $this->conversions->collectionName($type, exact: true) !== null) {
                $decl = $this->typeDecl($type->withNullable(false)) . '|array|null';
                $conversion = $this->convertedAtPhpBoundary(Emitted::value('$' . $param->name, Type::phpArray()), $type->withNullable(false));
                $this->paramConversions[] = "if (\\is_array(\${$param->name})) {\n    \${$param->name} = {$conversion->code};\n}";
            }
            // PHP code may pass an int, a float or a numeric string where a decimal is expected (a price from a database).
            if ($prefix === '' && $this->phpCallable && $type->isDecimal()) {
                $decl = $this->decimalFromPhp($param->name, $type);
            }
            // The PHP method it overrides or implements (the runtime's IFormattable.toString(mixed $format = null, ...)):
            // PHP wants this one to take whatever that one takes, null and nothing too.
            $php = $prefix !== '...' ? self::phpParameter($inherited, $i) : null;
            if ($php !== null) {
                $phpType = $php->getType();
                if ($phpType === null || ($phpType instanceof \ReflectionNamedType && $phpType->getName() === 'mixed')) {
                    $decl = 'mixed';
                } elseif ($phpType->allowsNull() && $decl !== null && !self::declAllowsNull($decl)) {
                    $decl = str_contains($decl, '|') ? $decl . '|null' : '?' . $decl;
                }
                if ($default === '' && $php->isDefaultValueAvailable() && $php->getDefaultValue() === null && ($decl === null || self::declAllowsNull($decl))) {
                    $default = ' = null';
                }
            }
            $attributes = implode(' ', $this->attributes($param, 'param'));
            $parts[] = ($attributes !== '' ? $attributes . ' ' : '') . ($decl !== null ? $decl . ' ' : '') . $prefix . '$' . $param->name . $default;
            $this->declareLocal($param->name, $localType, $param, assigned: $param->modifier !== 'out', kind: 'parameter');
            if ($param->modifier === 'out') {
                $this->currentFunction()->outParams[] = $param->name;
            }
        }

        return implode(', ', $parts);
    }

    /** Whether the PHP method (of the runtime or a PHP library) that a method overrides or implements may return null. */
    private static function phpResultTakesNull(\SharpPhp\Semantics\MemberSymbol $inherited): bool
    {
        if (!method_exists($inherited->owner->fqn, $inherited->emittedName())) {
            return false;
        }
        $type = (new \ReflectionMethod($inherited->owner->fqn, $inherited->emittedName()))->getReturnType();

        return $type !== null && $type->allowsNull() && !($type instanceof \ReflectionNamedType && $type->getName() === 'mixed');
    }

    /** The parameter of the PHP method (of the runtime or a PHP library) that a method overrides or implements. */
    private static function phpParameter(?\SharpPhp\Semantics\MemberSymbol $inherited, int $i): ?\ReflectionParameter
    {
        if ($inherited === null || !$inherited->owner->external || !method_exists($inherited->owner->fqn, $inherited->emittedName())) {
            return null;
        }

        return (new \ReflectionMethod($inherited->owner->fqn, $inherited->emittedName()))->getParameters()[$i] ?? null;
    }

    /** "?string", "int|null", "mixed": a PHP parameter type that takes null. */
    private static function declAllowsNull(string $decl): bool
    {
        return preg_match('/^\?|(?:^|\|)(?:null|mixed)(?:\||$)/i', $decl) === 1;
    }

    /**
     * The PHP type of a decimal parameter that PHP code may call with an int, a float or a numeric string, which
     * Decimal::from() turns into a decimal on entry: "Decimal|int|float|string $price".
     */
    private function decimalFromPhp(string $name, Type $type): string
    {
        $this->paramConversions[] = "\$$name = " . $this->runtime('System\\Decimal') . "::from(\$$name);";

        return $this->typeDecl($type->withNullable(false)) . '|int|float|string' . ($type->nullable ? '|null' : '');
    }

    private function emitParamConversions(): void
    {
        foreach ($this->paramConversions as $statement) {
            foreach (explode("\n", $statement) as $line) {
                $this->w->line($line);
            }
        }
        $this->paramConversions = [];
    }

    /**
     * The parameters of a method that needs to know its type arguments: "?string $typeT = null" after the others.
     *
     * @param array<string, string> $reified
     */
    private function withReified(string $params, array $reified): string
    {
        foreach ($reified as $variable) {
            $params .= ($params === '' ? '' : ', ') . "?string \$$variable = null";
            $this->scope->declare($variable, Type::string(), 'parameter');
        }

        return $params;
    }

    private function methodBody(MethodDecl $method, Type $returnType): void
    {
        if ($method->exprBody instanceof \SharpPhp\Syntax\RefExpr) {
            $this->w->line('return ' . $this->variable($method->exprBody)->code . ';');

            return;
        }
        if ($method->exprBody !== null) {
            $this->w->sourceLine = $method->exprBody->line;
            $value = $returnType->kind === 'void' ? $this->expr($method->exprBody) : $this->convert($method->exprBody, $returnType);
            $this->w->line(($returnType->kind === 'void' ? '' : 'return ') . $this->returnedToPhp($value->code) . ';');

            return;
        }
        if ($method->body !== null) {
            $this->statements($method->body->statements);
        }
    }

    /** A returned List/Dictionary as a PHP array, in a method that PHP code calls (FunctionContext::$toPhpArray). */
    private function returnedToPhp(string $code): string
    {
        return $this->currentFunction()->toPhpArray ? $this->runtime('Interop') . "::toArray($code)" : $code;
    }

    /**
     * The T of an async method's Task<T> (void for Task and for async void), or null when the type is
     * not one an async method can return.
     */
    private function asyncResultType(Type $declared): ?Type
    {
        if ($declared->kind === 'void') {
            return Type::void();
        }
        if ($declared->kind === 'class' && strcasecmp((string) $declared->class, self::TASK_CLASS) === 0) {
            return $declared->args[0] ?? Type::void();
        }

        return null;
    }

    /**
     * The body of an async method, run as a Task on the event loop (until its first await it runs
     * right away, as in C#):
     *
     *   return Task::async(function () use ($id) { ... });
     *
     * @param list<string> $captures the method's parameters
     * @param callable(): void $emitBody
     */
    private function asyncBody(Type $declared, bool $static, array $captures, callable $emitBody): void
    {
        $task = $this->classRef(self::TASK_CLASS);
        $use = $captures === [] ? '' : ' use (' . implode(', ', array_map(static fn(string $n): string => '$' . $n, $captures)) . ')';
        $this->w->line(($declared->kind === 'void' ? '' : 'return ') . "$task::async(" . ($static ? 'static ' : '') . "function ()$use {");
        $this->w->indent();
        $emitBody();
        $this->w->outdent();
        $this->w->line('});');
    }

    /**
     * An iterator method returns a Sequence around its body, which runs again (with the arguments, as
     * captured here) on every enumeration, as C#'s iterator state machine does.
     *
     * @param list<string> $captures the parameter names
     */
    private function iteratorBody(bool $static, array $captures, callable $emitBody, string $as = 'Sequence'): void
    {
        $use = $captures === [] ? '' : ' use (' . implode(', ', array_map(static fn(string $n): string => '$' . $n, $captures)) . ')';
        $this->w->line('return ' . ($as === 'Enumerator' ? $this->runtime('Enumerator') . '::of(' : '') . 'new ' . $this->runtime($as === 'AsyncSequence' ? $as : 'Sequence') . '(' . ($static ? 'static ' : '') . "function ()$use: \\Generator {");
        $this->w->indent();
        $emitBody();
        $this->w->outdent();
        $this->w->line($as === 'Enumerator' ? '}));' : '});');
    }

    /**
     * Runs $callback with $context as the current function. Methods, accessors and constructors
     * also start a fresh flow state; lambdas (which have a parent) see the enclosing one.
     *
     * @template R
     * @param callable(): R $callback
     * @return R
     */
    private function inFunction(FunctionContext $context, callable $callback): mixed
    {
        $outer = $this->fn;
        $this->fn = $context;
        try {
            return $context->parent === null ? $this->flow->inFunction($callback) : $callback();
        } finally {
            $this->fn = $outer;
        }
    }
}
