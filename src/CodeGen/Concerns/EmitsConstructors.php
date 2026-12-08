<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\CaptureAnalysis;
use SharpPhp\CodeGen\FunctionContext;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\Compiler\Declarator;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\MethodDecl;
use SharpPhp\Syntax\TypeDecl;

/**
 * Constructors: several of them as PHP's one, the C# order of field initializers, base constructor call and body,
 * the type arguments that generic classes keep, static initialization and finalizers.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsConstructors
{
    /**
     * Several constructors: PHP has one, which calls the method of the constructor that "overload" names (compiled code
     * passes it) or, for PHP code, that the arguments fit.
     *
     * @param list<MethodDecl> $constructors
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $instanceInits
     */
    private function emitConstructors(array $constructors, TypeDecl $decl, TypeSymbol $symbol, array $instanceInits): void
    {
        $specs = [];
        foreach ($symbol->constructors as $constructor) {
            $specs[] = '[' . implode(', ', array_map(
                fn(ParameterSymbol $p): string => PhpLiteral::string(($p->modifier === 'params' ? '...' : ($p->optional ? '=' : '')) . $p->type->runtimeSpec()),
                $constructor->params,
            )) . ']';
        }
        $this->w->line(($symbol->phpPublicConstructor ? 'public' : $symbol->constructorVisibility) . ' function __construct(mixed ...$args)');
        $this->w->line('{');
        $this->w->indent();
        $this->w->line('$overload = $args[\'overload\'] ?? ' . $this->runtime('Op') . '::overload($args, [' . implode(', ', $specs) . ']);');
        $this->w->line("unset(\$args['overload']);");
        foreach ($this->ownReified($symbol) as $param) {
            $this->w->line("\$this->type$param = \$args['type$param'] ?? null;");
        }
        foreach ($symbol->reified as $param) {
            $this->w->line("unset(\$args['type$param']);");
        }
        $this->w->line('match ($overload) {');
        if ($decl->recordParams !== []) {
            array_unshift($constructors, null);
        }
        foreach (array_keys($constructors) as $i) {
            $this->w->line("    $i => \$this->construct$i(...\$args),");
        }
        $this->w->line('};');
        $this->w->outdent();
        $this->w->line('}');
        $this->constructorCalls = [];
        foreach ($constructors as $i => $constructor) {
            foreach ($constructor->params ?? [] as $param) {
                if (in_array($param->modifier, ['ref', 'out'], true)) {
                    throw $this->error('SP1010', "ref and out parameters are not supported in a class with several constructors", $param);
                }
            }
            $this->w->blank();
            $this->emitConstructor($constructor, $decl, $symbol, $constructor?->initializer === 'this' ? [] : $instanceInits, "private function construct$i");
        }
        // : this(...) must end at a constructor without one. C# reports a cycle at the constructor that closes it, going
        // from the first one: at the ": this(...)" of P(int) for "P() : this(1)" and "P(int x) : this()".
        foreach (array_keys($constructors) as $i) {
            $seen = [];
            for ($at = $i; isset($this->constructorCalls[$at]); $at = $next) {
                $seen[$at] = true;
                $next = $this->constructorCalls[$at];
                if (isset($seen[$next])) {
                    $closing = $constructors[$at];
                    throw $this->error('SP0768', "Constructor '{$symbol->constructors[$at]->displayName()}' cannot call itself through another constructor", $closing->initializerColon ?? $closing ?? $decl);
                }
            }
        }
    }

    /**
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $instanceInits
     * @param string|null $signature the method it is compiled to, for one of several constructors
     */
    private function emitConstructor(?MethodDecl $constructor, TypeDecl $decl, TypeSymbol $symbol, array $instanceInits, ?string $signature = null): void
    {
        $this->w->sourceLine = $constructor->line ?? $decl->line;
        $context = new FunctionContext(false, Type::void(), $symbol->typeParamTypes, isConstructor: true);
        $context->member = $constructor !== null ? $this->declarator->memberOf($constructor) : null;
        $context->memberName = '.ctor';
        $context->doc = $constructor->doc ?? $decl->doc;
        CaptureAnalysis::analyze($context, [$constructor]);

        $this->inFunction($context, function () use ($constructor, $decl, $symbol, $instanceInits, $signature): void {
            $this->inScope(function () use ($constructor, $decl, $symbol, $instanceInits, $signature): void {
                $visibility = $constructor !== null && !$symbol->phpPublicConstructor ? Declarator::visibility($constructor->modifiers) : 'public';
                // PHP code may call it (its parameters take PHP arrays and numbers for collections and decimals).
                $this->phpCallable = $visibility !== 'private';
                $assignments = [];

                if ($decl->recordParams !== [] && $constructor === null) {
                    // Positional record: promoted readonly properties.
                    $params = [];
                    $this->paramConversions = [];
                    foreach ($decl->recordParams as $param) {
                        $own = $symbol->members[$param->name] ?? null;
                        $own = $own?->isPositional === true ? $own : null;
                        $type = $own !== null ? $own->type : $this->resolveType($param->type ?? throw new \LogicException('Record parameters are typed'));
                        $default = $param->default !== null ? ' = ' . $this->constantValue($param->default, $type) : '';
                        $property = $own !== null ? ($own->setter === 'public' ? 'public ' : 'public readonly ') : '';
                        // A decimal that PHP code passes as a number or a string is converted first, so it is set, not promoted.
                        $fromPhp = $this->phpCallable && $type->isDecimal();
                        if (($signature !== null || $fromPhp) && $own !== null) {
                            // Several constructors: a property is declared, and this one sets it.
                            $this->w->line($property . $this->signatureTypeDecl($type) . ' $' . $param->name . ';');
                            $assignments[] = "\$this->{$param->name} = \${$param->name};";
                            $property = '';
                        }
                        $paramDecl = $fromPhp ? $this->decimalFromPhp($param->name, $type) : $this->signatureTypeDecl($type);
                        $attributes = implode(' ', [...$this->attributes($param, 'param'), ...$this->attributes($param, 'property')]);
                        $params[] = ($attributes !== '' ? $attributes . ' ' : '') . $property . $paramDecl . ' $' . $param->name . $default;
                        $this->scope->declare($param->name, $type, 'parameter');
                    }
                    foreach ($signature === null ? $symbol->reified : [] as $param) {
                        $params[] = "?string \$type$param = null";
                        $this->scope->declare('type' . $param, Type::string(), 'parameter');
                        if (in_array($param, $this->ownReified($symbol), true)) {
                            $assignments[] = "\$this->type$param = \$type$param;";
                        }
                    }
                    $this->w->line(($signature ?? "$visibility function __construct") . '(');
                    foreach ($params as $param) {
                        $this->w->line("    $param,");
                    }
                    $this->w->line($signature !== null ? '): void {' : ') {');
                } else {
                    $this->emitDoc($constructor, [], $constructor !== null ? $this->declarator->memberOf($constructor)->params ?? [] : []);
                    $this->w->line(($signature ?? "$visibility function __construct") . '(' . $this->withReified($this->parameters($constructor->params ?? []), $this->constructorTypes($symbol, $signature !== null)) . ')' . ($signature !== null ? ': void' : ''));
                    $this->w->line('{');
                }

                $this->w->indent();
                $this->emitParamConversions();
                foreach ($assignments as $assignment) {
                    $this->w->line($assignment);
                }
                foreach ($signature === null && ($decl->recordParams === [] || $constructor !== null) ? $this->ownReified($symbol) : [] as $param) {
                    $this->w->line("\$this->type$param = \$type$param;");
                }
                $this->emitConstructorBody($constructor, $decl, $symbol, $instanceInits);
                $this->w->outdent();
                $this->w->line('}');
            });
        });
    }

    /**
     * Field initializers, then the base constructor call, then the body (C# order).
     *
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $instanceInits
     */
    private function emitConstructorBody(?MethodDecl $constructor, TypeDecl $decl, TypeSymbol $symbol, array $instanceInits): void
    {
        foreach ($instanceInits as [$target, $init, $type, $line]) {
            $this->w->sourceLine = $line;
            $code = $this->convert($init, $type)->code;
            // A field that PHP code reads (Laravel's $casts): a PHP array.
            $toArray = isset($this->phpArrayFields[$symbol->fqn . '::' . $target]);
            $this->w->line("$target = " . ($toArray ? $this->runtime('Interop') . "::toArray($code)" : $code) . ';');
        }

        $this->w->sourceLine = $constructor->line ?? $decl->line;
        if ($constructor?->initializer === 'this') {
            $itself = 'Constructor \'' . ($this->declarator->memberOf($constructor) ?? throw new \LogicException('A declared constructor'))->displayName() . "' cannot call itself";
            [$target, $number] = $this->constructorOverload($symbol, $constructor->initializerArgs, $constructor)
                ?? throw $this->error('SP0516', $itself, $constructor->initializerKeyword ?? $constructor);
            $own = (int) array_search($this->declarator->memberOf($constructor), $symbol->constructors, true);
            if ($number === $own) {
                throw $this->error('SP0516', $itself, $constructor->initializerKeyword ?? $constructor);
            }
            $this->constructorCalls[$own] = $number;
            $this->checkArguments($constructor->initializerArgs, $target->params, $symbol->displayName(), $this->signature($symbol->displayName() . '.' . $decl->name, $target->params), $constructor, constructor: true);
            [$args] = $this->arguments($constructor->initializerArgs, $target->params);
            $this->w->line("\$this->construct$number($args);");
            $this->methodBody($constructor, Type::void());

            return;
        }
        $initializerArgs = $decl->baseArgs ?? $constructor->initializerArgs ?? [];
        if ($constructor?->initializer === 'base' || $decl->baseArgs !== null) {
            if ($symbol->baseClass === null) {
                throw $this->error('SP0516', "'{$decl->name}' has no base class", $constructor ?? $decl);
            }
            $baseParams = $this->baseConstructorParams($symbol);
            $baseSymbol = $this->symbols->find((string) $symbol->baseClass);
            $overload = $baseSymbol !== null ? $this->constructorOverload($baseSymbol, $initializerArgs, $constructor ?? $decl, $this->baseType($symbol)) : null;
            if ($overload !== null) {
                $baseParams = $overload[0]->params;
            }
            if ($baseParams !== null) {
                $this->checkArguments($initializerArgs, $baseParams, Names::csharpName((string) $symbol->baseClass), $this->baseConstructorSignature($symbol, $baseParams), $constructor ?? $decl, constructor: true);
            }
            $base = $this->symbols->find((string) $symbol->baseClass);
            [$args] = $this->arguments($initializerArgs, $baseParams ?? [], $base?->external === true ? $base->substitutionFor($this->baseType($symbol)) : [], runtime: $base->external ?? false, phpCode: $base !== null && self::isPhpCode($base));
            if ($overload !== null && !$overload[0]->owner->external) {
                $args .= ($args !== '' ? ', ' : '') . "overload: {$overload[1]}";
            }
            $this->w->line('parent::__construct(' . ltrim($args . $this->baseTypeArguments($symbol), ', ') . ');');
        } elseif ($symbol->baseClass !== null && ($this->symbols->hasConstructor($symbol->baseClass) || $this->passesTypes($symbol))) {
            $baseParams = $this->baseConstructorParams($symbol);
            $baseSymbol = $this->symbols->find($symbol->baseClass);
            // (The implicit base() of a constructor is reported at its name, of the default constructor at the class's.)
            $implicitAt = $this->nameAt($constructor ?? $decl);
            $overload = $baseSymbol !== null ? $this->constructorOverload($baseSymbol, [], $implicitAt, $this->baseType($symbol)) : null;
            if ($overload !== null) {
                $baseParams = $overload[0]->params;
            }
            if ($baseParams !== null) {
                $this->checkArguments([], $baseParams, Names::csharpName((string) $symbol->baseClass), $this->baseConstructorSignature($symbol, $baseParams), $implicitAt, constructor: true);
            }
            $this->w->line('parent::__construct(' . ltrim(($overload !== null && !$overload[0]->owner->external ? "overload: {$overload[1]}" : '') . $this->baseTypeArguments($symbol), ', ') . ');');
        }

        if ($constructor !== null) {
            $this->methodBody($constructor, Type::void());
        }
    }

    private function baseType(TypeSymbol $symbol): Type
    {
        return Type::class((string) $symbol->baseClass, $symbol->supertypeArgs[strtolower((string) $symbol->baseClass)] ?? []);
    }

    /** @return list<\SharpPhp\Semantics\ParameterSymbol>|null */
    private function baseConstructorParams(TypeSymbol $symbol): ?array
    {
        $base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null;

        return $base !== null ? $this->symbols->constructorParams($base) : null;
    }

    /** @param list<\SharpPhp\Semantics\ParameterSymbol> $params */
    private function baseConstructorSignature(TypeSymbol $symbol, array $params): string
    {
        $base = $this->symbols->find((string) $symbol->baseClass);
        $name = Names::csharpName((string) $symbol->baseClass);

        return $this->signature($name . '.' . ($base?->shortName() ?? $name), $params);
    }

    /**
     * The type parameters that objects of the class keep the arguments of (a base class keeps its own).
     *
     * @return list<string>
     */
    private function ownReified(TypeSymbol $symbol): array
    {
        $inherited = [];
        for ($base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null; $base !== null; $base = $base->baseClass !== null ? $this->symbols->find($base->baseClass) : null) {
            array_push($inherited, ...$base->reified);
        }

        return $symbol->isInterface() ? [] : array_values(array_diff($symbol->reified, $inherited));
    }

    /** Whether the base class's constructor takes type arguments. */
    private function passesTypes(TypeSymbol $symbol): bool
    {
        $base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null;

        return $base !== null && !$base->external && $base->reified !== [];
    }

    /** @return array<string, string> */
    private function constructorTypes(TypeSymbol $symbol, bool $overload): array
    {
        $types = [];
        foreach ($overload ? [] : $symbol->reified as $param) {
            $types[$param] = 'type' . $param;
        }

        return $types;
    }

    /** The type arguments for the base class's constructor: ", typeT: User::class". */
    private function baseTypeArguments(TypeSymbol $symbol): string
    {
        $base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null;
        $code = '';
        if ($base === null || $base->external) {
            return $code;
        }
        foreach ($base->reified as $param) {
            $index = (int) array_search($param, $base->typeParams, true);
            $argument = $symbol->supertypeArgs[strtolower($base->fqn)][$index] ?? null;
            $spec = $argument !== null ? $this->typeArgument($argument) : null;
            if ($spec !== null) {
                $code .= ", type$param: $spec";
            }
        }

        return $code;
    }

    /**
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $staticInits
     */
    private function emitStaticInitializer(array $staticInits, ?MethodDecl $staticConstructor): void
    {
        $this->w->line('/** @internal Runs static field initializers and the static constructor. */');
        $this->w->line('public static function sharpStaticConstructor(): void');
        $this->w->line('{');
        $this->w->indent();
        $staticContext = new FunctionContext(true, Type::void(), isConstructor: true);
        $staticContext->memberName = '.cctor';
        $this->inFunction($staticContext, function () use ($staticInits, $staticConstructor): void {
            $this->inScope(function () use ($staticInits, $staticConstructor): void {
                foreach ($staticInits as [$target, $init, $type, $line]) {
                    $this->w->sourceLine = $line;
                    $this->w->line("$target = " . $this->convert($init, $type)->code . ';');
                }
                if ($staticConstructor !== null) {
                    $this->methodBody($staticConstructor, Type::void());
                }
            });
        });
        $this->w->outdent();
        $this->w->line('}');
    }

    /**
     * ~Name() as __destruct: PHP runs it as soon as the object is freed (when its last reference goes,
     * or when the cycle collector frees it), unless GC.SuppressFinalize(obj) was called. Like C#, the
     * base class's finalizer runs after it, even when it throws.
     */
    private function emitFinalizer(MethodDecl $finalizer, TypeSymbol $symbol): void
    {
        $this->w->sourceLine = $finalizer->line;
        $this->w->line('public function __destruct()');
        $this->w->line('{');
        $this->w->indent();
        $this->w->line('if (' . $this->runtime('System\\GC') . '::isFinalizerSuppressed($this)) {');
        $this->w->line('    return;');
        $this->w->line('}');
        $callsBase = $this->baseHasFinalizer($symbol);
        if ($callsBase) {
            $this->w->line('try {');
            $this->w->indent();
        }
        $this->inFunction(new FunctionContext(false, Type::void(), $symbol->typeParamTypes), function () use ($finalizer): void {
            $this->inScope(fn() => $this->methodBody($finalizer, Type::void()));
        });
        if ($callsBase) {
            $this->w->outdent();
            $this->w->line('} finally {');
            $this->w->line('    parent::__destruct();');
            $this->w->line('}');
        }
        $this->w->outdent();
        $this->w->line('}');
    }

    private function baseHasFinalizer(TypeSymbol $symbol): bool
    {
        for ($base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null; $base !== null; $base = $base->baseClass !== null ? $this->symbols->find($base->baseClass) : null) {
            if ($base->hasFinalizer || ($base->external && method_exists($base->fqn, '__destruct'))) {
                return true;
            }
        }

        return false;
    }
}
