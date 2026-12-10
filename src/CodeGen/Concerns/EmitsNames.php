<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\LambdaContext;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Compiler\CompileError;
use SharpPhp\Compiler\SemanticModel;
use SharpPhp\Semantics\DocComment;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeResolver;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\BaseExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\PredefinedTypeExpr;
use SharpPhp\Syntax\TypeRef;

/**
 * Simple names and what they denote: a local, a member of the class or of a class around it, a member of a "using
 * static" class, a type, a type parameter or a namespace; also the left side of a member access (target()).
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsNames
{
    /**
     * A simple name, by C#'s lookup: a local (localName()); a member of the class or of a class around it; the
     * backing field of a property (field); a member of a "using static" class; a type; and for PHP a function or a
     * constant. SP0841 and SP0844 for a local used before its declaration, SP8421 for a local of the enclosing method
     * in a static local function, SP0103 for an unknown name. $mode says what the name is used for: a value, a
     * method to call, the left side of a member access, the target of an assignment, or nameof's argument.
     *
     * @param 'value'|'invoke'|'target'|'assign'|'nameof' $mode
     */
    private function name(NameExpr $e, string $mode): Emitted
    {
        $name = $e->name;
        if ($this->model !== null && $name === SemanticModel::PLACEHOLDER) {
            $this->model->scope($this->file, $e, $this->scope->visible(), $this->class, $this->fn === null || $this->fn->isStatic, $this->ctx);
        }

        $local = $this->scope->lookup($name);
        if ($local !== null) {
            return $this->localName($e, $mode, $local[0], $local[1]);
        }
        // A local's scope is its whole block: before its declaration the name is not a field's or a type's.
        if ($this->scope->isDeclaredLater($name) && $mode !== 'target') {
            $field = $this->class !== null ? $this->symbols->findMember($this->class, $name) : null;
            if ($field !== null && in_array($field->kind, ['field', 'property'], true)) {
                throw $this->error('SP0844', "Cannot use local variable '$name' before it is declared. The declaration of the local variable hides the field '{$field->owner->displayName()}.$name'.", $e);
            }
            throw $this->error('SP0841', "Cannot use local variable '$name' before it is declared", $e);
        }

        if ($this->class !== null) {
            $member = $this->symbols->findMember($this->class, $name);
            if ($member !== null) {
                $this->model?->reference($this->file, $e, $name, $member->kind, $member->type, $member);

                return $this->ownMember($member, $e);
            }
            $outer = $this->outerMember($name, $e);
            if ($outer !== null) {
                return $outer;
            }
        }
        if ($name === 'field' && $this->fn?->root()->backingField !== null) {
            [$code, $type] = $this->fn->root()->backingField;

            return Emitted::value($code, $type);
        }
        $static = $this->usingStaticMember($name, $e);
        if ($static !== null) {
            return $static;
        }

        $symbol = $this->resolver->findClass($name, $this->ctx, $e);
        // C# names are case-sensitive: url("/") calls the function url(), not the class URL that PHP
        // would also find under that name.
        if ($symbol !== null && $mode === 'invoke' && function_exists($name) && $symbol->shortName() !== $name) {
            $symbol = null;
        }
        if ($symbol !== null) {
            $result = $this->typeResult($symbol, $e->typeArgs);
            $this->model?->reference($this->file, $e, $name, 'type', $result->type, symbol: $symbol);

            return $result;
        }

        if ($mode === 'invoke' && function_exists($name)) {
            return new Emitted('\\' . $name, $this->symbols->functionReturnType($name), Prec::ATOM, 'function');
        }
        if ($mode === 'value' && defined($name) && !str_contains($name, '\\')) {
            return Emitted::value('\\' . $name, Type::mixed());
        }
        // (nameof(System): a namespace that there is; nameof of a name that is nothing is SP0103.)
        if ($mode === 'target' || ($mode === 'nameof' && $e->typeArgs === [] && $this->symbols->namespaceExists(Names::phpNamespace($name)))) {
            return new Emitted('', Type::mixed(), Prec::ATOM, 'namespace', namespace: $name);
        }
        $function = $this->fn?->root()->localFunction;
        if ($function !== null && in_array($name, $function->enclosingLocals, true)) {
            throw $this->error('SP8421', "A static local function cannot contain a reference to '$name'.", $e);
        }

        throw $this->error('SP0103', "The name '$name' does not exist in the current context", $e);
    }

    /**
     * A local variable, parameter, range variable or local function: recorded for the editor, definitely assigned
     * where it is read, captured by the lambdas between its declaration and here (by reference when it is assigned
     * in one, or the code reassigns it), a local constant with its value; a range variable of a query is read-only
     * (SP1947).
     *
     * @param 'value'|'invoke'|'target'|'assign'|'nameof' $mode
     * @param list<LambdaContext> $crossed the lambdas between the local's scope and here
     */
    private function localName(NameExpr $e, string $mode, Type $type, array $crossed): Emitted
    {
        $name = $e->name;
        if ($this->model !== null) {
            $declaring = $this->scope->declaringScope($name);
            $isParameter = $this->scope->kindOf($name) === 'parameter';
            $this->model->reference(
                $this->file,
                $e,
                $name,
                $isParameter ? 'parameter' : 'local',
                $type,
                declaration: $declaring !== null ? $this->model->localDeclaration($this->file, $declaring->id, $name) : null,
                doc: $isParameter ? $this->parameterDoc($name) : null,
            );
        }
        $alias = $this->scope->alias($name);
        if ($alias !== null) {
            if ($mode === 'assign') {
                throw $this->error('SP1947', "Range variable '$name' cannot be assigned to -- it is read only", $e);
            }
            foreach ($crossed as $lambda) {
                $lambda->capture($alias[1], false);
            }

            return Emitted::value($alias[0], $type);
        }
        if ($mode !== 'assign' && $mode !== 'nameof') {
            $this->requireAssigned($name, $e);
        }
        if ($crossed !== []) {
            $byReference = $mode === 'assign' || isset($this->fn?->root()->reassigned[$name]);
            foreach ($crossed as $lambda) {
                $lambda->capture($name, $byReference);
            }
        }

        $function = $mode === 'invoke' ? $this->scope->function($name) : null;
        $group = $mode === 'value' ? $this->scope->function($name) : null;
        if ($group !== null && $group->reified !== []) {
            return $this->methodGroup(new Emitted('', Type::mixed(), Prec::ATOM, 'method', member: $group), $e->typeArgs);
        }
        if ($function !== null) {
            return new Emitted('', $function->type, Prec::ATOM, 'method', member: $function);
        }
        $constant = $this->scope->constant($name);
        if ($constant !== null && $type->isInt()) {
            return new Emitted('$' . $name, $type, Prec::ATOM, intValue: $constant);
        }

        return Emitted::value('$' . $name, $type, Prec::ATOM, $name);
    }

    /**
     * A member of the current class (or one it inherits) named without a receiver: a field or property
     * `$this->name` or `self::$name`, a const or enum case `self::Name`, a static property with accessors
     * `self::get_Name()`, a method `$this->` or `self::` for the call to complete. Checks access, events (SP0070)
     * and that an instance member is not used in a static context (SP0120).
     */
    private function ownMember(MemberSymbol $member, Node $at): Emitted
    {
        $this->requireAccessible($member, $at);
        $this->requireEventAccess($member, $at);
        if ($member->kind === 'method') {
            if (!$member->isStatic) {
                // F("a") in a static method, of an instance F(int) and a static F(string).
                $member = $this->fn === null || $this->fn->isStatic ? $this->anyOverload($member, static: true) : $member;
            }
            if (!$member->isStatic) {
                $this->requireInstance($member, $at);
            }

            return new Emitted($member->isStatic ? 'self::' : '$this->', $member->type, Prec::ATOM, 'method', member: $member);
        }
        if (($member->kind === 'const' || $member->kind === 'case') && $this->symbolForType($member->type)?->isFlags === true) {
            return Emitted::value($this->classRef((string) $member->type->class) . '::from(self::' . $member->emittedName() . ')', $member->type);
        }
        if ($member->kind === 'const' && $member->type->isDecimal() && !$member->owner->external) {
            return new Emitted($this->classRef(Type::DECIMAL_CLASS) . '::lit(self::' . $member->emittedName() . ')', $member->type, member: $member);
        }
        if ($member->kind === 'const' || $member->kind === 'case') {
            return new Emitted('self::' . $member->emittedName(), $member->type, intValue: $this->constantInt($member));
        }
        if ($member->isStaticAccessor) {
            return new Emitted('self::' . $member->accessorName('get') . '()', $member->type, member: $member, setter: 'self::' . $member->accessorName('set') . '(');
        }
        if ($member->isStatic) {
            return new Emitted('self::$' . $member->name, $member->type, member: $member);
        }
        $this->requireInstance($member, $at);

        return new Emitted('$this->' . $member->name, $member->type, member: $member);
    }

    /** What the documentation of the method being compiled says about its parameter. */
    private function parameterDoc(string $name): ?string
    {
        $doc = $this->fn?->root()->doc;
        $description = $doc !== null ? DocComment::parse($doc)->params[$name] ?? '' : '';

        return $description !== '' ? $description : null;
    }

    /** @return list<MemberSymbol> the methods of $member's name, for the editor */
    private function overloadsOf(MemberSymbol $member, ?TypeSymbol $in): array
    {
        if ($this->model !== null && $member->owner->external) {
            return $member->overloads === [] ? [] : [$member, ...$member->overloads];
        }

        return $this->model === null
            ? []
            : $this->signatures->methods($in !== null && $this->symbols->isSubtypeOf($in->fqn, $member->owner->fqn) ? $in : $member->owner, $member->name);
    }

    /** The value of an integral constant (byte b = Max; needs it), when it is written with literals. */
    private function constantInt(MemberSymbol $member): ?int
    {
        // int.MaxValue, long.MinValue: constants of the runtime library.
        if ($member->kind === 'const' && $member->type->isInt() && $member->owner->external && self::isRuntimeLibrary($member->owner)) {
            $name = $member->owner->fqn . '::' . $member->name;
            $value = defined($name) ? constant($name) : null;

            return is_int($value) ? $value : null;
        }
        if ($member->kind !== 'const' || $member->constantValue === null || !$member->type->isInt()) {
            return null;
        }
        $value = $this->evaluateConstant($member->constantValue);

        return is_int($value) ? $value : null;
    }

    /** Turns a lookup result into a usable value (or reports why it is not one). */
    private function valueOf(Emitted $result, Node $at): Emitted
    {
        // list.ForEach(Print): the method, for find usages and rename.
        if ($result->kind === 'method' && $result->member !== null && ($at instanceof NameExpr || $at instanceof MemberAccessExpr)) {
            $this->model?->reference($this->file, $at, $at->name, 'method', $result->member->type, $result->member);
        }

        return match ($result->kind) {
            'value' => $result,
            'method' => $this->methodGroup($result, $at instanceof NameExpr || $at instanceof MemberAccessExpr ? $at->typeArgs : []),
            'function' => Emitted::value($result->code . '(...)', Type::closure()),
            'type' => throw $this->error('SP0119', "'" . ($result->symbol?->displayName() ?? $result->code) . "' is a type, which is not valid in the given context", $at),
            'namespace' => throw $this->namespaceError((string) $result->namespace, $at),
            default => throw $this->error('SP0175', "Use of keyword 'base' is not valid in this context", $at),
        };
    }

    /**
     * The error for a name that is a namespace, or nothing, where a value is needed: SP0103 at the leftmost name when
     * it is not a namespace, SP0234 when the last part of a dotted name is not in its namespace, SP0118 for a namespace
     * used like a variable. Returned for the caller to throw.
     */
    private function namespaceError(string $dotted, Node $at): CompileError
    {
        $parts = explode('.', $dotted);
        if (!$this->symbols->namespaceExists(Names::phpNamespace($parts[0]))) {
            // Point at the unknown leftmost name, not at the member being accessed.
            $root = $at;
            while ($root instanceof MemberAccessExpr || $root instanceof InvocationExpr) {
                $root = $root instanceof MemberAccessExpr ? $root->target : $root->callee;
            }

            return $this->error('SP0103', "The name '{$parts[0]}' does not exist in the current context", $root);
        }
        if (count($parts) > 1) {
            $last = array_pop($parts);

            return $this->error('SP0234', "The type or namespace name '$last' does not exist in the namespace '" . implode('.', $parts) . "'", $at);
        }

        return $this->error('SP0118', "'$dotted' is a namespace but is used like a variable", $at);
    }

    /** Like expr(), but also allows type and namespace names (left side of a member access). */
    private function target(Expr $e): Emitted
    {
        return match (true) {
            $e instanceof NameExpr => $this->name($e, 'target'),
            $e instanceof MemberAccessExpr => $this->memberAccess($e, 'target'),
            $e instanceof PredefinedTypeExpr => $this->predefinedType($e),
            $e instanceof BaseExpr => $this->baseTarget($e),
            default => $this->expr($e),
        };
    }

    /** @param list<TypeRef> $typeArgs */
    private function typeResult(TypeSymbol $symbol, array $typeArgs): Emitted
    {
        $args = array_map(fn(TypeRef $r): Type => $this->resolveType($r), $typeArgs);

        return new Emitted($this->classRef($symbol->fqn), Type::class($symbol->fqn, $args), Prec::ATOM, 'type', $symbol);
    }

    /**
     * C# "Color Color" rule: in "public Category Category => Category.Tech;" the name denotes both
     * a property and its type; a static member (enum case, const, static method) means the type.
     */
    private function colorColorType(Expr $target, string $memberName): ?Emitted
    {
        if (!$target instanceof NameExpr || $target->typeArgs !== []) {
            return null;
        }
        $local = $this->scope->lookup($target->name);
        $valueType = $local !== null
            ? $local[0]
            : ($this->class !== null ? $this->symbols->findMember($this->class, $target->name)?->type : null);
        if ($valueType === null || !$valueType->isClass()) {
            return null;
        }
        $symbol = $this->resolver->findClass($target->name, $this->ctx);
        if ($symbol === null || strcasecmp($symbol->fqn, (string) $valueType->class) !== 0) {
            return null;
        }
        $member = $this->symbols->findMember($symbol, $memberName) ?? $this->symbols->findMember($symbol, $memberName . '()');

        return $member !== null && $member->isStatic ? $this->typeResult($symbol, []) : null;
    }

    private function predefinedType(PredefinedTypeExpr $e): Emitted
    {
        $dotted = TypeResolver::KEYWORD_RUNTIME_CLASSES[$e->keyword] ?? null;
        $symbol = $dotted !== null ? $this->symbols->find(Names::phpClass($dotted)) : null;
        if ($symbol === null) {
            throw $this->error('SP0119', "'{$e->keyword}' is a type, which is not valid in the given context", $e);
        }

        return $this->typeResult($symbol, []);
    }

    private function baseTarget(BaseExpr $e): Emitted
    {
        if ($this->class === null || $this->class->baseClass === null) {
            throw $this->error('SP0175', "Use of keyword 'base' is not valid in this context", $e);
        }
        if ($this->fn === null || $this->fn->isStatic) {
            throw $this->error('SP1511', "Keyword 'base' is not available in a static method", $e);
        }

        return new Emitted('parent::', Type::class($this->class->baseClass), Prec::ATOM, 'base', $this->symbols->find($this->class->baseClass));
    }

    /** A static member or a constant of a type around the one the code is in, named without a qualifier. */
    private function outerMember(string $name, NameExpr $e): ?Emitted
    {
        for ($outer = $this->class?->container; $outer !== null; $outer = $symbol->container) {
            $symbol = $this->symbols->find($outer);
            if ($symbol === null) {
                return null;
            }
            $member = $this->symbols->findMember($symbol, $name);
            if ($member !== null && !$member->owner->external) {
                if (!$this->anyOverload($member, static: true)->isStatic) {
                    throw $this->error('SP0120', "An object reference is required for the non-static field, method, or property '{$symbol->displayName()}.$name'", $e);
                }
                $this->model?->reference($this->file, $e, $name, $member->kind, $member->type, $member);

                return $this->staticMember($this->typeResult($symbol, []), (new MemberAccessExpr(new NameExpr($symbol->shortName(), []), $name, false, []))->at($e));
            }
        }

        return null;
    }

    /** A member of a class in "using static", named without a qualifier. */
    private function usingStaticMember(string $name, NameExpr $e): ?Emitted
    {
        foreach ($this->ctx->statics as $class) {
            $symbol = $this->resolver->findClass($class, $this->ctx, $e);
            $member = $symbol !== null ? $this->symbols->findMember($symbol, $name) ?? $this->symbols->findMember($symbol, $name . '()') : null;
            if ($symbol !== null && $member !== null && $this->anyOverload($member, static: true)->isStatic) {
                $this->model?->reference($this->file, $e, $name, $member->kind, $member->type, $member);

                return $this->staticMember($this->typeResult($symbol, []), (new MemberAccessExpr(new NameExpr($symbol->shortName(), []), $name, false, []))->at($e));
            }
        }

        return null;
    }

    /** A type argument as code passes it on: Person::class, 'int', or what a type parameter stands for here. */
    private function typeArgument(Type $type): ?string
    {
        if ($type->kind === 'typeparam') {
            return $this->reifiedParam((string) $type->param);
        }
        if ($type->isClass() && !$type->isTuple() && !$type->isAnonymous()) {
            return $this->classRef((string) $type->class) . '::class';
        }
        $spec = $type->kind === 'mixed' ? 'mixed' : ($type->elementSpec() ?? ($type->isArray() ? $type->runtimeSpec() : null));

        return $spec !== null ? PhpLiteral::string($spec) : null;
    }

    /** T.Name: a static abstract member of T's constraint, of the class that T stands for. */
    private function typeParamStatic(MemberAccessExpr $e): ?Emitted
    {
        if (!$e->target instanceof NameExpr || $this->scope->lookup($e->target->name) !== null) {
            return null;
        }
        $param = $this->typeParamsInScope()[$e->target->name] ?? null;
        $isNumber = $param?->kind === 'typeparam' && array_filter($this->constraintsOfParam($e->target->name), static fn(string|Type $c): bool => $c instanceof Type && \SharpPhp\Semantics\Conversions::numericInterface($c) !== null) !== [];
        $numbers = $isNumber ? $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\Numbers') : null;
        $member = $numbers !== null ? $this->symbols->findMember($numbers, $e->name) : null;
        if ($numbers !== null && $member !== null) {
            $code = $this->runtime('Numbers') . '::type(' . ($this->reifiedParam($e->target->name) ?? 'null') . ')';
            $type = Type::class($numbers->fqn, [$param]);
            if ($member->kind === 'method') {
                return new Emitted("$code->", $type, Prec::ATOM, 'method', member: $member);
            }

            return Emitted::value("$code->{$member->name}", $member->type->substitute($numbers->substitutionFor($type)));
        }
        $constraint = $param?->class !== null ? $this->symbols->find($param->class) : null;
        if ($param === null || $param->kind !== 'typeparam' || $constraint === null) {
            return null;
        }
        $member = $this->symbols->findMember($constraint, $e->name);
        $code = $this->reifiedParam($e->target->name);
        if ($member === null || !$member->isStatic || $code === null) {
            return null;
        }
        // interface IParse<T> where T : IParse<T>: the T of the constraint.
        $type = $member->type->substitute(array_fill_keys($constraint->typeParams, $param));
        if ($member->kind === 'method') {
            return new Emitted($code . '::', $type, Prec::ATOM, 'method', member: $member);
        }

        return $member->isStaticAccessor || $member->isAbstract
            ? Emitted::value("$code::" . $member->accessorName('get') . '()', $type)
            : Emitted::value("$code::\${$member->name}", $type);
    }

    /** The code of what a type parameter stands for, where it is known (see Declarator::findReified()). */
    private function reifiedParam(string $param): ?string
    {
        $variable = 'type' . $param;
        $local = $this->scope->lookup($variable);
        if ($local !== null) {
            foreach ($local[1] as $lambda) {
                $lambda->capture($variable, false);
            }

            return '$' . $variable;
        }
        if ($this->class !== null && in_array($param, $this->class->reified, true) && $this->fn !== null && !$this->fn->isStatic) {
            return '$this->' . $variable;
        }

        return null;
    }

    /** Order.Line: the type Line nested in Order, or in a base class of it. */
    private function nestedType(TypeSymbol $symbol, string $name): ?TypeSymbol
    {
        for ($current = $symbol; $current !== null && !$current->external; $current = $current->baseClass !== null ? $this->symbols->find($current->baseClass) : null) {
            $nested = $this->symbols->find($current->fqn . '\\' . Names::mangle($name));
            if ($nested !== null && $nested->container !== null) {
                return $nested;
            }
        }

        return null;
    }
}
