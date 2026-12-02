<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Compiler\CompileError;
use SharpPhp\Compiler\SemanticModel;
use SharpPhp\Semantics\ExtensionMethods;
use SharpPhp\Semantics\DocComment;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeResolver;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\BaseExpr;
use SharpPhp\Syntax\DeclarationExpr;
use SharpPhp\Syntax\ElementAccessExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\LambdaExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\PredefinedTypeExpr;
use SharpPhp\Syntax\ThisExpr;
use SharpPhp\Syntax\TypeOfExpr;
use SharpPhp\Syntax\TypeRef;
use SharpPhp\Syntax\UnaryExpr;
use SharpPhp\Syntax\RangeExpr;

/**
 * Name lookup, member access and invocation.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsMembers
{
    /** The member being resolved is the target of += or -=, which an event allows from anywhere. */
    private bool $eventTargetOfAddOrRemove = false;

    /** Members that are resolved at runtime when the receiver's type is unknown. */
    private const DYNAMIC_MEMBERS = ['Length', 'Count', 'Message', 'Key', 'Value', 'Keys', 'Values'];

    /** The methods of ICollection<T> and IList<T> (the others are LINQ's). */
    private const COLLECTION_METHODS = [
        'ICollection' => ['Add', 'Remove', 'Clear', 'Contains', 'CopyTo'],
        'IList' => ['Add', 'Remove', 'Clear', 'Contains', 'CopyTo', 'IndexOf', 'Insert', 'RemoveAt'],
    ];

    private const DYNAMIC_METHODS = [
        'ToString', 'Equals', 'CompareTo', 'GetHashCode', 'ToUpper', 'ToLower', 'Trim', 'TrimStart', 'TrimEnd',
        'Contains', 'StartsWith', 'EndsWith', 'IndexOf', 'LastIndexOf', 'Substring', 'Replace', 'Split',
        'PadLeft', 'PadRight', 'Insert', 'Remove', 'ToCharArray', 'Where', 'Select', 'Any', 'All', 'First',
        'FirstOrDefault', 'Last', 'LastOrDefault', 'Sum', 'Min', 'Max', 'Average', 'OrderBy',
        'OrderByDescending', 'ToList', 'ToArray', 'Reverse', 'Take', 'Skip', 'Distinct', 'Count', 'Aggregate',
        'ForEach',
    ];

    /** System.Object methods: without a receiver they mean this.X(), never a PHP function (gettype()). */
    private const OBJECT_METHODS = ['GetType', 'ToString', 'Equals', 'GetHashCode'];

    private const THROWABLE_GETTERS = ['Message' => 'getMessage', 'StackTrace' => 'getTraceAsString', 'InnerException' => 'getPrevious'];

    /**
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
            [$type, $crossed] = $local;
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
        // A local's scope is its whole block: before its declaration the name is not a field's or a type's.
        if ($this->scope->isDeclaredLater($name) && $mode !== 'target') {
            $field = $this->class !== null ? $this->symbols->findMember($this->class, $name) : null;
            if ($field !== null && in_array($field->kind, ['field', 'property'], true)) {
                throw $this->error('SP0844', "Cannot use local variable '$name' before it is declared. The declaration of the local variable hides the field '{$field->owner->csharpName()}.$name'.", $e);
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
        if ($mode === 'target' || $mode === 'nameof') {
            return new Emitted('', Type::mixed(), Prec::ATOM, 'namespace', namespace: $name);
        }
        $function = $this->fn?->root()->localFunction;
        if ($function !== null && in_array($name, $function->enclosingLocals, true)) {
            throw $this->error('SP8421', "A static local function cannot contain a reference to '$name'.", $e);
        }

        throw $this->error('SP0103', "The name '$name' does not exist in the current context", $e);
    }

    /**
     * C#'s CS0070: outside the class that declares it (also in a derived class), an event may only be
     * the target of += or -=; only the class itself invokes, reads or assigns it.
     */
    private function requireEventAccess(MemberSymbol $member, Node $at): void
    {
        if (!$member->isEvent || $this->eventTargetOfAddOrRemove || ($this->class !== null && $this->class->fqn === $member->owner->fqn)) {
            return;
        }
        $owner = $member->owner->csharpName();
        if ($member->owner->external) {
            throw $this->error('SP0079', "The event '$owner.{$member->name}' can only appear on the left hand side of += or -=", $at);
        }
        throw $this->error('SP0070', "The event '$owner.{$member->name}' can only appear on the left hand side of += or -= (except when used from within the type '$owner')", $at);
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

    /** other.X of a protected member: other must be of the class using it, or derived from it (CS1540). */
    private function requireQualifier(MemberSymbol $member, Emitted $target, TypeSymbol $qualifier, Node $at): void
    {
        if ($target->code === '$this') {
            return;
        }
        $violation = $this->access->qualifierViolation($member, $this->class, $qualifier);
        if ($violation !== null) {
            throw $this->violation($violation, $at);
        }
    }

    /** private/protected members of project classes (PHP would only fail at runtime). */
    private function requireAccessible(MemberSymbol $member, Node $at): void
    {
        $violation = $this->access->accessViolation($member, $this->class);
        if ($violation !== null) {
            throw $this->violation($violation, $at);
        }
        $inObsolete = array_filter($this->fn?->root()->member->attributes ?? [], static fn ($a): bool => $a->is('Obsolete')) !== [];
        if ($member->obsolete !== null && !$inObsolete) {
            $shown = $member->owner->csharpName() . '.' . ($member->kind === 'method' ? $member->name . '(' . ParameterSymbol::describeTypes($member->params) . ')' : $member->name);
            throw $this->error('SP0619', "'$shown' is obsolete" . ($member->obsolete !== '' ? ": '{$member->obsolete}'" : ''), $at);
        }
    }

    /**
     * Rejects assignments C# does not allow: get-only and init-only properties outside the
     * constructor, inaccessible setters, readonly fields.
     */
    private function requireWritable(MemberSymbol $member, Node $at, bool $initializer = false): void
    {
        $constructorOf = $this->fn !== null && $this->fn->isConstructor ? $this->class : null;
        $violation = $this->access->writeViolation($member, $this->class, $constructorOf, $initializer);
        if ($violation !== null) {
            throw $this->violation($violation, $at);
        }
    }


    private function requireInstance(MemberSymbol $member, Node $at): void
    {
        if ($this->fn === null || $this->fn->isStatic) {
            throw $this->error('SP0120', "An object reference is required for the non-static field, method, or property '{$member->owner->csharpName()}.{$member->name}'", $at);
        }
    }

    /** @param list<TypeRef> $typeArgs */
    private function typeResult(TypeSymbol $symbol, array $typeArgs): Emitted
    {
        $args = array_map(fn (TypeRef $r): Type => $this->resolveType($r), $typeArgs);

        return new Emitted($this->classRef($symbol->fqn), Type::class($symbol->fqn, $args), Prec::ATOM, 'type', $symbol);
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
            'type' => throw $this->error('SP0119', "'" . ($result->symbol?->csharpName() ?? $result->code) . "' is a type, which is not valid in the given context", $at),
            'namespace' => throw $this->namespaceError((string) $result->namespace, $at),
            default => throw $this->error('SP0175', "Use of keyword 'base' is not valid in this context", $at),
        };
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

    /**
     * @param 'value'|'target'|'assign' $mode
     */
    private function memberAccess(MemberAccessExpr $e, string $mode): Emitted
    {
        $result = $this->resolveMemberAccess($e, $mode);
        // (A struct of the project stays a variable where a member of it may be assigned: box.Point.X = 1.)
        $read = $mode === 'value' || ($mode === 'target' && !$this->isMutableStruct($result->type));
        if ($read && $result->member !== null && $result->member->isValue() && !$e->nullConditional) {
            $result = $this->erasedDefault($result->member, $result);
        }
        $this->recordReference($e, $e->name, $result);

        return $result;
    }

    /**
     * @param 'value'|'target'|'assign' $mode
     */
    private function resolveMemberAccess(MemberAccessExpr $e, string $mode): Emitted
    {
        $static = $this->typeParamStatic($e);
        if ($static !== null) {
            return $static;
        }
        $colorColor = $this->colorColorType($e->target, $e->name);
        if ($colorColor !== null) {
            $this->recordReceiver($e, $colorColor);

            return $this->staticMember($colorColor, $e);
        }
        $target = $this->target($e->target);
        $this->memberReceiver = $target;
        $this->recordReceiver($e, $target);

        switch ($target->kind) {
            case 'namespace':
                $dotted = $target->namespace . '.' . $e->name;
                $symbol = $this->resolver->findClass($dotted, $this->ctx, $e);
                if ($symbol !== null) {
                    return $this->typeResult($symbol, $e->typeArgs);
                }
                if ($mode === 'target') {
                    return new Emitted('', Type::mixed(), Prec::ATOM, 'namespace', namespace: $dotted);
                }
                throw $this->namespaceError($dotted, $e);
            case 'type':
                return $this->staticMember($target, $e);
            case 'base':
                $member = $target->symbol !== null ? $this->symbols->findMember($target->symbol, $e->name) : null;
                if ($member === null) {
                    throw $this->error('SP0117', "'{$target->type->describe()}' does not contain a definition for '{$e->name}'", $e);
                }
                $this->requireAccessible($member, $e);
                if ($member->kind === 'method') {
                    return new Emitted('parent::', $member->type, Prec::ATOM, 'method', member: $member);
                }

                return new Emitted('$this->' . $e->name, $member->type, member: $member);
            case 'method':
            case 'function':
                $target = $this->valueOf($target, $e->target);
                break;
        }
        if ($mode !== 'assign') {
            $nullable = $this->nullableMember($target, $e);
            if ($nullable !== null) {
                return $nullable;
            }
        }

        return $this->instanceMember($target, $e);
    }

    /**
     * Nullable<T>'s properties on a nullable value type (int?, bool?, an enum?, a DateTime?): PHP keeps
     * such a value as the value or null, so x.HasValue is $x !== null, and x.Value the value, or C#'s
     * InvalidOperationException when there is none. Null for other members and types.
     */
    private function nullableMember(Emitted $target, MemberAccessExpr $e): ?Emitted
    {
        $type = $target->type;
        if (($e->name !== 'HasValue' && $e->name !== 'Value') || $e->nullConditional || !$type->nullable || !$this->isValueType($type->withNullable(false))) {
            return null;
        }
        if ($e->name === 'HasValue') {
            return Emitted::value($this->wrap($target, Prec::EQ + 1) . ' !== null', Type::bool(), Prec::EQ);
        }
        $exception = $this->runtime('System\\InvalidOperationException');

        return Emitted::value('(' . $this->wrap($target, Prec::COALESCE + 1) . " ?? throw new $exception('Nullable object must have a value.'))", $type->withNullable(false));
    }

    /**
     * nullable.GetValueOrDefault() and GetValueOrDefault(value) on a nullable value type: the value, or
     * the type's default (0, false, DateTime.MinValue), or the given value. Null for anything else.
     *
     * @param list<Argument> $args
     */
    private function nullableGetValueOrDefault(Emitted $target, MemberAccessExpr $callee, array $args): ?Emitted
    {
        $type = $target->type;
        if ($callee->name !== 'GetValueOrDefault' || count($args) > 1 || !$type->nullable || !$this->isValueType($type->withNullable(false))) {
            return null;
        }
        $valueType = $type->withNullable(false);
        $fallback = $args !== [] ? $this->convert($args[0]->value, $valueType) : $this->defaultValue($valueType);

        return Emitted::value($this->wrap($target, Prec::COALESCE + 1) . ' ?? ' . $this->wrap($fallback, Prec::COALESCE), $valueType, Prec::COALESCE);
    }

    /** A C# value type: a number, bool, char, an enum, or a struct (the runtime's DateTime and TimeSpan too). */
    private function isValueType(Type $type): bool
    {
        if ($type->isValueType()) {
            return true;
        }
        $symbol = $type->isClass() ? $this->symbolForType($type) : null;

        return $symbol !== null && ($symbol->isEnum() || $symbol->isStruct);
    }

    /**
     * receiver.Name as a property of an extension block in scope (C# 14): StringExtensions::get_Name($receiver).
     * Null when none applies, so that the caller reports the missing member as C# does.
     */
    private function extensionPropertyAccess(Emitted $target, MemberAccessExpr $e): ?Emitted
    {
        $found = $this->extensions->bestProperty($this->receiverType($target, $e), $this->ctx, $e->name);
        if ($found === []) {
            return null;
        }
        if (count($found) > 1) {
            throw $this->error('SP0121', "The call is ambiguous between the following methods or properties: '{$found[0]->owner->csharpName()}.{$e->name}' and '{$found[1]->owner->csharpName()}.{$e->name}'", $e);
        }
        $getter = $found[0];
        $this->requireAccessible($getter, $e);
        $subst = [];
        if ($getter->typeParams !== [] && isset($getter->params[0])) {
            $this->inferTypeArguments($getter->params[0]->type, $target->type, $getter->typeParams, $subst);
        }
        $type = $getter->type->substitute($subst);
        $class = $this->classRef($getter->owner->fqn);
        $this->model?->reference($this->file, $e, $e->name, 'property', $type, $getter);
        $value = $this->nullSafe($target, $e->nullConditional, static fn (string $c): string => "$class::{$getter->emittedName()}($c)", $type);

        return new Emitted($value->code, $value->type, $value->prec, member: $getter);
    }

    /** Type.Name as a static member of an extension block in scope (C# 14), or null. */
    private function staticExtension(Type $type, string $name, bool $property, Node $at): ?MemberSymbol
    {
        $found = $this->extensions->staticMembers($type, $this->ctx, $name, $property);
        if ($found === []) {
            return null;
        }
        if (count($found) > 1) {
            throw $this->error('SP0121', "The call is ambiguous between the following methods or properties: '{$found[0]->owner->csharpName()}.$name' and '{$found[1]->owner->csharpName()}.$name'", $at);
        }
        $this->requireAccessible($found[0], $at);

        return $found[0];
    }

    /**
     * Arguments of a call PHP answers through __call / __callStatic, whose parameters nobody declares:
     * a List, Dictionary or HashSet goes as a PHP array, what PHP code expects
     * (Post.create(new Dictionary<string, object> { ["title"] = t }) is Post::create(['title' => $t])).
     *
     * @param list<Argument> $args
     */
    private function untypedPhpArguments(array $args): string
    {
        // arguments() passes List/Dictionary/HashSet values (and System.Type) the way PHP code takes them.
        return $this->arguments($args, [], runtime: true, phpCode: true)[0];
    }

    /**
     * The class has, or inherits from a PHP class, the magic method $magic (__call, __callStatic,
     * __get, __set) that answers names it does not declare: Eloquent's Model, Laravel's facades.
     */
    private function answersAnyName(TypeSymbol $symbol, string $magic): bool
    {
        return $this->symbols->findMember($symbol, $magic) !== null;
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
                    throw $this->error('SP0120', "An object reference is required for the non-static field, method, or property '{$symbol->csharpName()}.$name'", $e);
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

        return $spec !== null ? self::phpString($spec) : null;
    }

    /** T.Name: a static abstract member of T's constraint, of the class that T stands for. */
    private function typeParamStatic(MemberAccessExpr $e): ?Emitted
    {
        if (!$e->target instanceof NameExpr || $this->scope->lookup($e->target->name) !== null) {
            return null;
        }
        $param = $this->typeParamsInScope()[$e->target->name] ?? null;
        $isNumber = $param?->kind === 'typeparam' && array_filter($this->constraintsOfParam($e->target->name), static fn (string|Type $c): bool => $c instanceof Type && \SharpPhp\Semantics\Conversions::numericInterface($c) !== null) !== [];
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

    /**
     * Type.Name: a static member of the type, or a static extension property of it (C# 14): `Color.Red` =>
     * `Color::Red`, a static field `Config::$Count`, a property with accessors `Config::get_Count()`, a method
     * `Config::` for the call to complete; the member's type with the type's arguments substituted. SP0117 when there
     * is no such member, SP0120 for an instance member.
     */
    private function staticMember(Emitted $type, MemberAccessExpr $e): Emitted
    {
        $symbol = $type->symbol ?? throw new \LogicException('A type result has a symbol');
        $name = $e->name;
        $member = $this->symbols->findMember($symbol, $name) ?? $this->symbols->findMember($symbol, $name . '()');
        if ($member === null) {
            $nested = $this->nestedType($symbol, $name);
            if ($nested !== null) {
                return $this->typeResult($nested, $e->typeArgs);
            }
            $getter = $this->staticExtension($type->type, $name, true, $e);
            if ($getter !== null) {
                $this->model?->reference($this->file, $e, $name, 'property', $getter->type, $getter);

                return new Emitted($this->classRef($getter->owner->fqn) . "::{$getter->emittedName()}()", $getter->type, Prec::ATOM, member: $getter);
            }
            throw $this->error('SP0117', "'{$symbol->csharpName()}' does not contain a definition for '$name'", $e);
        }
        if (!$member->isStatic) {
            throw $this->error('SP0120', "An object reference is required for the non-static field, method, or property '{$symbol->csharpName()}.$name'", $e);
        }
        $this->requireAccessible($member, $e);
        $this->requireEventAccess($member, $e);
        $memberType = $member->type->substitute($member->owner->substitutionFor($type->type));
        if ($member->kind !== 'method') {
            // Person.Max, Color.Red, Config.Path: for hover, go to definition and find usages (a method, where it is called).
            $this->model?->reference($this->file, $e, $name, $member->kind, $memberType, $member);
        }

        if (in_array($member->kind, ['const', 'case'], true) && $this->symbolForType($memberType)?->isFlags === true) {
            return Emitted::value($this->classRef((string) $memberType->class) . "::from({$type->code}::" . $member->emittedName() . ')', $memberType);
        }

        if ($member->kind === 'const' && $memberType->isDecimal() && !$member->owner->external) {
            return new Emitted($this->classRef(Type::DECIMAL_CLASS) . "::lit({$type->code}::" . $member->emittedName() . ')', $memberType, member: $member);
        }

        return match ($member->kind) {
            'method' => new Emitted($type->code . '::', $memberType, Prec::ATOM, 'method', member: $member),
            'const', 'case' => new Emitted("{$type->code}::" . $member->emittedName(), $memberType, intValue: $this->constantInt($member)),
            default => $member->isStaticAccessor
                ? new Emitted("{$type->code}::" . $member->accessorName('get') . '()', $memberType, member: $member, setter: "{$type->code}::" . $member->accessorName('set') . '(')
                : new Emitted("{$type->code}::\$$name", $memberType, member: $member),
        };
    }

    /**
     * value.Name: a string's Length (`\mb_strlen()`), an array's Length and a collection's Count (`\count()`), an
     * exception's Message, StackTrace and InnerException (getMessage(), ...), a field or property (`$x->Name`, `?->`
     * for ?.), a method as a first-class callable, an extension property (C# 14), and on a value of unknown type
     * Dyn::get() for common names. SP1061 when there is no such member (unless the class answers any name through
     * __get or __set), SP0176 for a static member.
     */
    private function instanceMember(Emitted $target, MemberAccessExpr $e): Emitted
    {
        $name = $e->name;
        $nc = $e->nullConditional;
        $t = $target->type;
        $arrow = $nc ? '?->' : '->';

        if ($t->isString()) {
            if ($name === 'Length') {
                return $this->nullSafe($target, $nc, static fn (string $c): string => "\\mb_strlen($c)", Type::int());
            }

            return $this->extensionPropertyAccess($target, $e)
                ?? throw $this->error('SP1061', "'string' does not contain a definition for '$name'", $e);
        }
        if ($t->kind === 'array') {
            if ($name === 'Length' || $name === 'LongLength') {
                return $this->nullSafe($target, $nc, fn (string $c): string => '\\count(' . ($c === $target->code ? $this->itemsOf($target) : ($t->isArray() ? "{$c}->items" : $c)) . ')', $name === 'Length' ? Type::int() : Type::integral('long'));
            }
            if ($t->isArray() && in_array($name, ['Rank', 'IsReadOnly', 'IsFixedSize', 'IsSynchronized'], true)) {
                return $this->nullSafe($target, $nc, fn (string $c): string => ($c === $target->code ? $this->wrap($target, Prec::ATOM) : $c) . "->$name", $name === 'Rank' ? Type::int() : Type::bool());
            }

            return $this->extensionPropertyAccess($target, $e)
                ?? throw $this->error('SP1061', "'{$t->describe()}' does not contain a definition for '$name'", $e);
        }
        if ($t->kind === 'iterable') {
            // ICollection<T>, IReadOnlyCollection<T> and the lists have a Count; an IEnumerable<T> has
            // only LINQ's Count().
            if ($name === 'Count' && ($t->isCollection('ICollection') || $t->isCollection('IReadOnlyCollection'))) {
                return $this->nullSafe($target, $nc, static fn (string $c): string => "\\count($c)", Type::int());
            }
            if ($name === 'IsReadOnly' && $t->isCollection('ICollection')) {
                return $this->nullSafe($target, $nc, fn (string $c): string => $this->runtime('System\\Collections\\Generic\\CollectionMethods') . "::isReadOnly($c)", Type::bool());
            }

            return $this->extensionPropertyAccess($target, $e)
                ?? throw $this->error('SP1061', "'{$t->describe()}' does not contain a definition for '$name'", $e);
        }
        // handler.Method, handler.Target, handler.HasSingleTarget of a delegate.
        if ($t->kind === 'closure' && in_array($name, ['Method', 'Target', 'HasSingleTarget'], true)) {
            $delegate = $this->runtime('System\\Delegate');
            $type = match ($name) {
                'Method' => Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Reflection\\MethodInfo'),
                'Target' => Type::mixed(),
                default => Type::bool(),
            };

            return $this->nullSafe($target, $nc, static fn (string $c): string => "$delegate::" . lcfirst($name) . "($c)", $type);
        }
        if ($t->isNumeric() || $t->isBool() || $t->isChar() || $t->kind === 'closure' || $t->isNull()) {
            return $this->extensionPropertyAccess($target, $e)
                ?? throw $this->error('SP1061', "'{$t->describe()}' does not contain a definition for '$name'", $e);
        }

        if ($t->isTuple() && ($index = $t->tupleIndex($name)) !== null && !$t->nullable) {
            return $this->nullSafe($target, $nc, fn (string $c): string => ($c === $target->code ? $this->tupleItems($target) : "{$c}->items") . "[$index]", $t->args[$index]);
        }
        if ($t->isTuple() && $nc && ($index = $t->tupleIndex($name)) !== null) {
            return $this->nullSafe($target, true, static fn (string $c): string => "{$c}->items[$index]", $t->args[$index]);
        }
        if ($t->isTuple() && !in_array($name, ['HasValue', 'Value'], true) && $this->extensionPropertyAccess($target, $e) === null) {
            throw $this->error('SP1061', "'{$t->describe()}' does not contain a definition for '$name' and no accessible extension method '$name' accepting a first argument of type '{$t->describe()}' could be found", $e);
        }
        $symbol = $this->symbolForType($t);
        if ($symbol !== null) {
            if (isset(self::THROWABLE_GETTERS[$name]) && $this->symbols->isThrowable($symbol->fqn)) {
                $getter = self::THROWABLE_GETTERS[$name];
                $type = $name === 'InnerException' ? Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Exception', [], true) : Type::string();

                return Emitted::value($this->wrap($target, Prec::ATOM) . "$arrow$getter()", $type);
            }

            $this->requireNotNullableStruct($t, $symbol, $name, $nc, $e);
            $member = $this->symbols->findMember($symbol, $name);
            if ($member !== null && $this->onlyInInterface($member, $symbol, $t)) {
                throw $this->error('SP1061', "'{$symbol->csharpName()}' does not contain a definition for '$name' and no accessible extension method '$name' accepting a first argument of type '{$symbol->csharpName()}' could be found", $e);
            }
            if ($member !== null && $member->isValue()) {
                if ($member->isStatic) {
                    throw $this->error('SP0176', "Member '{$symbol->csharpName()}.$name' cannot be accessed with an instance reference; qualify it with a type name instead", $e);
                }
                $this->requireAccessible($member, $e);
                $this->requireQualifier($member, $target, $symbol, $e);
                $this->requireEventAccess($member, $e);
                $type = $member->type->substitute($this->symbols->typeArguments($member->owner, $t));
                if (!$nc && self::isDefaultable($member) && $this->isValueType($type)) {
                    // set.Min of a SortedSet<int> without items: 0.
                    $type = $member->type->withNullable(false)->substitute($this->symbols->typeArguments($member->owner, $t));
                    $default = $type->nullable ? null : $this->defaultValue($type)->code;

                    return new Emitted($this->wrap($target, Prec::ATOM) . "->$name" . ($default !== null ? " ?? $default" : ''), $type, $default !== null ? Prec::COALESCE : Prec::ATOM, member: $member);
                }

                return new Emitted($this->wrap($target, Prec::ATOM) . "$arrow$name", $nc ? $type->withNullable() : $type, member: $member);
            }
            $method = $this->findMethod($symbol, $name);
            if ($method !== null) {
                $method = $this->overloadForDelegate($method, $symbol);
                $this->requireAccessible($method, $e);
                $this->requireQualifier($method, $target, $symbol, $e);
                $this->model?->reference($this->file, $e, $name, 'method', $method->type, $method);

                return Emitted::value($this->wrap($target, Prec::ATOM) . '->' . $method->emittedName() . '(...)', Type::closure());
            }
            if ($member !== null) {
                throw $this->error('SP0176', "Member '{$symbol->csharpName()}.$name' cannot be accessed with an instance reference; qualify it with a type name instead", $e);
            }
            $extension = $this->extensionPropertyAccess($target, $e);
            if ($extension !== null) {
                return $extension;
            }
            // A PHP class may answer any name (__get); so does a SharpPHP class derived from one that
            // does, such as a model's attributes: post.title.
            if ((!$symbol->external || self::isRuntimeLibrary($symbol)) && !$this->answersAnyName($symbol, '__get') && !$this->answersAnyName($symbol, '__set')) {
                throw $this->error('SP1061', "'{$symbol->csharpName()}' does not contain a definition for '$name'", $e);
            }

            return Emitted::value($this->wrap($target, Prec::ATOM) . "$arrow$name", Type::mixed());
        }

        if (in_array($name, self::DYNAMIC_MEMBERS, true)) {
            $dyn = $this->runtime('Dyn');

            return $this->nullSafe($target, $nc, static fn (string $c): string => "$dyn::get($c, '$name')", Type::mixed());
        }

        return Emitted::value($this->wrap($target, Prec::ATOM) . "$arrow$name", Type::mixed());
    }

    private function findMethod(TypeSymbol $symbol, string $name): ?MemberSymbol
    {
        $member = $this->symbols->findMember($symbol, $name);
        if ($member !== null && $member->kind === 'method') {
            return $member;
        }
        $member = $this->symbols->findMember($symbol, $name . '()');

        return $member !== null && $member->kind === 'method' ? $member : null;
    }

    private function symbolForType(Type $type): ?TypeSymbol
    {
        return $this->symbols->symbolForType($type);
    }

    /**
     * Applies $build to the target, guarding with a null check for "?." access.
     *
     * @param callable(string): string $build
     */
    private function nullSafe(Emitted $target, bool $nullConditional, callable $build, Type $type): Emitted
    {
        if (!$nullConditional) {
            return Emitted::value($build($target->code), $type);
        }
        if ($target->isSimple()) {
            return Emitted::value("{$target->code} === null ? null : " . $build($target->code), $type->withNullable(), Prec::TERNARY);
        }
        $temp = $this->temp($target);

        return Emitted::value("($temp = {$target->code}) === null ? null : " . $build($temp), $type->withNullable(), Prec::TERNARY);
    }

    private function temp(Node|Emitted $at): string
    {
        if ($this->fn === null) {
            throw $this->error('SP0133', 'The expression being assigned must be constant', $at instanceof Node ? $at : ($this->classDecl ?? throw new \LogicException('Outside a function and a class')));
        }

        return $this->currentFunction()->temp();
    }

    // ------------------------------------------------------------------
    // Invocation
    // ------------------------------------------------------------------

    private const string GLOBALIZATION = Names::RUNTIME_NAMESPACE . '\\System\\Globalization\\';

    /** The classes of the number types. */
    private const array NUMBER_CLASSES = ['Byte', 'SByte', 'Int16', 'UInt16', 'Int32', 'UInt32', 'Int64', 'UInt64', 'Double', 'Single', 'Decimal'];

    private function isFormatProvider(Expr $e): bool
    {
        if (!$e instanceof NameExpr && !$e instanceof MemberAccessExpr && !$e instanceof InvocationExpr && !$e instanceof \SharpPhp\Syntax\NewExpr) {
            return false;
        }
        $type = $this->trial(fn (): Emitted => $this->expr($e))->type;

        return $type->isClass() && (in_array($type->class, [self::GLOBALIZATION . 'CultureInfo', self::GLOBALIZATION . 'NumberFormatInfo', self::GLOBALIZATION . 'DateTimeFormatInfo'], true)
            || $type->class === Names::RUNTIME_NAMESPACE . '\\System\\IFormatProvider');
    }

    /**
     * A call of the runtime library with a culture, x.ToString("F2", CultureInfo.InvariantCulture), and with a
     * NumberStyles, int.Parse(text, NumberStyles.HexNumber): the call without it, with that culture as the current one.
     */
    private function callWithCulture(InvocationExpr $e, MemberAccessExpr $callee): ?Emitted
    {
        if ($e->args === [] || preg_match('/Culture|FormatInfo|FormatProvider|NumberStyles/', $this->file->text) !== 1) {
            return null;
        }
        if (array_filter($e->args, static fn (Argument $a): bool => $a->name !== null) !== []) {
            return null;
        }
        $receiver = $this->trial(fn (): Emitted => $this->colorColorType($callee->target, $callee->name) ?? $this->target($callee->target));
        $type = $receiver->type;
        $class = $receiver->kind === 'type' ? (string) $receiver->symbol?->fqn : (string) $type->class;
        $prefix = Names::RUNTIME_NAMESPACE . '\\System\\';
        $simple = $type->isNumeric() || $type->isString() || $type->isChar() || $type->isBool();
        if ($receiver->kind === 'namespace' || (!$simple && !(str_starts_with($class, $prefix) && !str_starts_with($class, self::GLOBALIZATION)))) {
            return null;
        }
        // A method that takes the culture itself (StringComparer.Create(culture, ignoreCase)) is called as it is.
        $owner = $receiver->kind === 'type' ? $receiver->symbol : $this->symbolForType($type);
        $method = $owner !== null ? $this->findMethod($owner, $callee->name) : null;
        foreach ($method->params ?? [] as $param) {
            if ($param->type->isClass() && (str_starts_with((string) $param->type->class, self::GLOBALIZATION) || $param->type->class === Names::RUNTIME_NAMESPACE . '\\System\\IFormatProvider')) {
                return null;
            }
        }
        $short = substr($class, strlen($prefix));
        $isNumber = ($receiver->kind === 'type' && in_array($short, self::NUMBER_CLASSES, true)) || ($receiver->kind !== 'type' && $type->isNumeric());
        $parses = $isNumber && in_array($callee->name, ['Parse', 'TryParse'], true);
        $args = [];
        $provider = $style = null;
        foreach ($e->args as $i => $argument) {
            $isNull = $argument->value instanceof \SharpPhp\Syntax\LiteralExpr && $argument->value->kind === 'null';
            if ($provider === null && $argument->modifier === null && (($isNull && $i > 0 && $isNumber) || $this->isFormatProvider($argument->value))) {
                $provider = $argument->value;
            } elseif ($i > 0 && $argument->modifier === null && !$argument->value instanceof \SharpPhp\Syntax\LiteralExpr && $this->trial(fn (): Emitted => $this->expr($argument->value))->type->class === self::GLOBALIZATION . 'DateTimeStyles') {
                continue; // DateTimeStyles: dates are read one way
            } elseif ($parses && $style === null && $i > 0 && $argument->modifier === null && !$argument->value instanceof \SharpPhp\Syntax\LiteralExpr
                && $this->trial(fn (): Emitted => $this->expr($argument->value))->type->class === self::GLOBALIZATION . 'NumberStyles') {
                $style = $argument;
            } else {
                $args[] = $argument;
            }
        }
        if ($provider === null && $style === null) {
            return null;
        }
        $name = $callee->name;
        if ($receiver->kind === 'type' && $short === 'String_' && $name === 'Create' && count($args) === 1 && $provider !== null) {
            return $this->inCulture($provider, fn (): Emitted => $this->converted($this->expr($args[0]->value), Type::string(), $args[0]), false);
        }
        $isInvariant = $provider === null || $provider instanceof \SharpPhp\Syntax\LiteralExpr
            || ($provider instanceof MemberAccessExpr && in_array($provider->name, ['InvariantCulture', 'InvariantInfo'], true));
        if ($isNumber && $name === 'ToString' && $args === [] && !$isInvariant && $type->isFloat()) {
            $args = [(new Argument(null, null, (new \SharpPhp\Syntax\LiteralExpr('string', $type->floatingName() === 'decimal' ? 'G' : 'R'))->at($e)))->at($e)];
        }
        if ($parses && ($style !== null || !$isInvariant)) {
            // int.TryParse(text, styles, culture, out n): the styles come last in PHP.
            $args = $style !== null ? [...$args, $style] : $args;
            $name .= 'Style';
            $class = $this->classRef($class);
            $member = $receiver->symbol !== null ? $this->symbols->findMember($receiver->symbol, lcfirst($name)) : null;
            $call = fn (): Emitted => $member === null
                ? throw new \LogicException('Number types parse with styles')
                : $this->callMember("$class::", $member, (new InvocationExpr($callee, $args))->at($e), null, [], null, $callee);
        } else {
            $call = fn (): Emitted => $this->invocation((new InvocationExpr($callee, $args))->at($e));
        }
        // (CultureInfo.InvariantCulture too: the current culture may be another one. TryParse and TryFormat assign
        // their out arguments, so they are not called in a closure.)
        return $provider === null || $provider instanceof \SharpPhp\Syntax\LiteralExpr ? $call() : $this->inCulture($provider, $call, str_starts_with($name, 'Try'));
    }

    /** @param \Closure(): Emitted $call */
    private function inCulture(Expr $provider, \Closure $call, bool $assigns): Emitted
    {
        $culture = $this->classRef(self::GLOBALIZATION . 'CultureInfo');
        $value = $this->expr($provider);
        $result = $call();

        return Emitted::value($assigns ? "$culture::scoped($culture::enter({$value->code}), {$result->code})" : "$culture::using({$value->code}, fn () => {$result->code})", $result->type);
    }

    private function invocation(InvocationExpr $e): Emitted
    {
        $callee = $e->callee;

        // ReferenceEquals(a, b) and Equals(a, b): System.Object's static methods, which every class (also the
        // one of top-level statements) inherits, so C# finds them without "object.".
        if ($callee instanceof NameExpr && $callee->typeArgs === [] && $this->scope->lookup($callee->name) === null
            && ($callee->name === 'ReferenceEquals' || ($callee->name === 'Equals' && count($e->args) === 2))
            && ($this->class === null || $this->symbols->findMember($this->class, $callee->name) === null)) {
            $object = (new PredefinedTypeExpr('object'))->at($callee);
            $receiver = (new MemberAccessExpr($object, $callee->name, false, []))->at($callee);

            return $this->invocation((new InvocationExpr($receiver, $e->args))->at($e));
        }
        if ($callee instanceof NameExpr && in_array($callee->name, self::OBJECT_METHODS, true) && $this->class !== null
            && $this->scope->lookup($callee->name) === null && $this->symbols->findMember($this->class, $callee->name) === null) {
            $receiver = (new MemberAccessExpr((new ThisExpr())->at($callee), $callee->name, false, $callee->typeArgs))->at($callee);

            return $this->invocation((new InvocationExpr($receiver, $e->args))->at($e));
        }
        if ($callee instanceof NameExpr) {
            $result = $this->name($callee, 'invoke');

            return match ($result->kind) {
                'method' => $this->callMember($result->code, $result->member ?? throw new \LogicException('A method group has a member'), $e, null, $callee->typeArgs, null, $callee),
                'function' => Emitted::value($result->code . '(' . $this->arguments($e->args, $this->symbols->functionParams($callee->name), runtime: true, phpCode: true)[0] . ')', $result->type),
                'value' => $this->callClosure($result, $e->args, $callee),
                default => throw $this->error('SP1955', "Non-invocable member '{$callee->name}' cannot be used like a method", $callee),
            };
        }

        // Math.Round(price, 2), Math.Abs(d) of a decimal: decimal's own.
        if ($callee instanceof MemberAccessExpr && $e->args !== [] && in_array($callee->name, ['Abs', 'Round', 'Floor', 'Ceiling', 'Truncate', 'Max', 'Min', 'Sign', 'Clamp'], true)
            && $callee->target instanceof NameExpr && $callee->target->name === 'Math' && $this->scope->lookup('Math') === null
            && $this->trial(fn (): Emitted => $this->expr($e->args[0]->value))->type->withNullable(false)->isDecimal()) {
            $decimal = (new PredefinedTypeExpr('decimal'))->at($callee->target);
            $callee = (new MemberAccessExpr($decimal, $callee->name, false, []))->at($callee);
            $e = (new InvocationExpr($callee, $e->args))->at($e);
        }
        // Enum.TryParse<E>(text, ignoreCase, out e): the PHP method takes the result second.
        if ($callee instanceof MemberAccessExpr && $callee->name === 'TryParse' && count($e->args) === 3 && $e->args[2]->modifier === 'out' && $e->args[1]->modifier === null
            && $this->trial(fn (): Emitted => $this->target($callee->target))->symbol?->fqn === Names::RUNTIME_NAMESPACE . '\\System\\Enum_') {
            $e = (new InvocationExpr($callee, [$e->args[0], $e->args[2], $e->args[1]]))->at($e);
        }
        if ($callee instanceof MemberAccessExpr) {
            $localized = $this->callWithCulture($e, $callee);
            if ($localized !== null) {
                return $localized;
            }
            $static = $this->typeParamStatic($callee);
            if ($static !== null && $static->kind === 'method') {
                return $this->callMember($static->code, $static->member ?? throw new \LogicException('A method group has a member'), $e, null, $callee->typeArgs, null, $callee);
            }
            $target = $this->colorColorType($callee->target, $callee->name) ?? $this->target($callee->target);
            $this->recordReceiver($callee, $target);

            if ($target->kind === 'namespace') {
                throw $this->namespaceError($target->namespace . '.' . $callee->name, $callee);
            }
            if ($target->kind === 'type') {
                $symbol = $target->symbol ?? throw new \LogicException('A type result has a symbol');
                $member = $this->findMethod($symbol, $callee->name);
                // PHP classes with __callStatic (Laravel's facades and models: Route::get, User::where)
                // answer static calls to any name, and so do SharpPHP classes derived from them
                // (a model written in SharpPHP: Post.create(...), Post.where(...)).
                $magic = $this->answersAnyName($symbol, '__callStatic');
                if ($member === null && $magic) {
                    $code = $this->untypedPhpArguments($e->args);

                    return Emitted::value("{$target->code}::{$callee->name}($code)", Type::mixed());
                }
                $extension = $member === null ? $this->staticExtension($target->type, $callee->name, false, $callee) : null;
                if ($extension !== null) {
                    return $this->callMember($this->classRef($extension->owner->fqn) . '::', $extension, $e, null, $callee->typeArgs, null, $callee);
                }
                if ($member === null) {
                    $other = $this->symbols->findMember($symbol, $callee->name);
                    throw $other !== null
                        ? $this->error('SP1955', "Non-invocable member '{$symbol->csharpName()}.{$callee->name}' cannot be used like a method", $callee)
                        : $this->error('SP0117', "'{$symbol->csharpName()}' does not contain a definition for '{$callee->name}'", $callee);
                }
                $member = $this->anyOverload($member, static: true);
                if (!$member->isStatic && !$magic) {
                    throw $this->error('SP0120', "An object reference is required for the non-static field, method, or property '{$symbol->csharpName()}.{$callee->name}'", $callee);
                }
                $this->requireAccessible($member, $callee);

                return $this->callMember($target->code . '::', $member, $e, $target->type, $callee->typeArgs, null, $callee);
            }
            if ($target->kind === 'base') {
                $member = $target->symbol !== null ? $this->findMethod($target->symbol, $callee->name) : null;
                if ($member === null) {
                    throw $this->error('SP0117', "'{$target->type->describe()}' does not contain a definition for '{$callee->name}'", $callee);
                }
                $this->requireAccessible($member, $callee);

                return $this->callMember('parent::', $member, $e, null, $callee->typeArgs, null, $callee);
            }
            if ($target->kind !== 'value') {
                $target = $this->valueOf($target, $callee->target);
            }

            // points[0].Move() of a list: a method called on what an indexer, property or method returns changes a copy.
            if (!$callee->nullConditional && $this->isMutableStruct($target->type) && !$target->type->nullable && !$this->isStructVariable($callee->target, $target)) {
                $target = $this->copied($target);
            }

            $result = $this->callInstance($target, $callee, $e);
            // list.ToArray(): the elements of the new array are copies of the structs in the list.
            if (in_array($callee->name, ['ToArray', 'FindAll'], true) && $result->type->kind === 'array' && $this->isMutableStruct($result->type->element())) {
                return $this->newArray($this->runtime('Op') . '::copyElements(' . $this->itemsOf($result) . ')', $result->type->element());
            }

            return $result;
        }

        return $this->callClosure($this->expr($callee), $e->args, $callee);
    }

    /** The type that JsonSerializer.Deserialize reads, with the type arguments of the method or class around the call put in. */
    private function jsonSpecCode(Type $type): string
    {
        $parts = [];
        foreach (preg_split('/!(\w+)/', $type->jsonSpec(), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $part) {
            if ($i % 2 === 1) {
                $reified = $this->reifiedParam($part);
                $parts[] = $reified !== null ? "($reified ?? 'mixed')" : "'mixed'";
            } elseif ($part !== '') {
                $parts[] = self::phpString($part);
            }
        }

        return implode(' . ', $parts);
    }

    /**
     * Calls whose .NET result depends on the C# types of the arguments, which PHP values do not know: Math.Abs of an
     * int, object.ReferenceEquals and object.Equals of value types, Convert of a char.
     *
     * @param array<int, Emitted> $values
     */
    private function typedRuntimeCall(MemberSymbol $member, string $code, array $values): ?Emitted
    {
        $first = $values[0]->type ?? null;
        if ($first === null || !self::isRuntimeLibrary($member->owner)) {
            return null;
        }
        $class = strtolower(substr($member->owner->fqn, strlen(Names::RUNTIME_NAMESPACE . '\\System\\')));
        if ($class === 'math' && $member->name === 'Abs' && $first->isInt() && !$first->nullable) {
            [$min] = Type::INTEGRAL_RANGES[$first->integralName()] ?? [PHP_INT_MIN];
            if ($min < 0 && $min > PHP_INT_MIN) {
                return Emitted::value($this->classRef($member->owner->fqn) . "::absOf($code, $min)", $first);
            }
        }
        // Math.Round(2.345m, 2): a decimal rounds its decimal digits, not the double's.
        if ($class === 'math' && $member->name === 'Round' && $first->kind === 'float' && $first->floatingName() === 'decimal') {
            return Emitted::value($this->classRef($member->owner->fqn) . "::round($code, decimal: true)", $member->type);
        }
        if ($class === 'object_' && count($values) === 2 && isset($values[1]) && in_array($member->name, ['ReferenceEquals', 'Equals'], true)) {
            $second = $values[1]->type;
            $simple = static fn (Type $t): bool => ($t->isNumeric() || $t->isBool() || $t->isChar()) && !$t->nullable;
            // Boxed separately, or boxes of different types: never the same object, nor equal.
            $different = $member->name === 'ReferenceEquals'
                ? $simple($first) || $simple($second)
                : $simple($first) && $simple($second) && $first->describe() !== $second->describe();
            if ($different) {
                return Emitted::value("\\count([$code]) < 0", Type::bool(), Prec::REL); // the arguments are still evaluated
            }
        }
        if ($class === 'convert' && $first->isChar() && in_array($member->name, ['ToDouble', 'ToSingle', 'ToDecimal', 'ToBoolean', 'ToDateTime'], true)) {
            return Emitted::value($this->classRef($member->owner->fqn) . "::invalidCast('Char', '" . substr($member->name, 2) . "')", $member->type);
        }

        return null;
    }

    /**
     * @param InvocationExpr $call the call: its arguments, and its position (the "(")
     * @param list<TypeRef> $typeArgs
     */
    private function callMember(string $prefix, MemberSymbol $member, InvocationExpr $call, ?Type $receiver, array $typeArgs, ?Type $elementHint, Node $at): Emitted
    {
        $args = $call->args;
        $subst = $receiver !== null ? $this->symbols->typeArguments($member->owner, $receiver) : [];
        $in = $receiver !== null ? $this->symbolForType($receiver) : $this->class;
        if ($prefix === 'parent::' && $in?->baseClass !== null) {
            $in = $this->symbols->find($in->baseClass);
        }
        try {
            $chosen = $this->overload($member, $args, $in, $typeArgs, $subst, $at);
        } catch (CompileError $error) {
            // Arguments being typed: the editor still shows the signatures.
            $overloads = $this->overloadsOf($member, $in);
            $likely = array_values(array_filter($overloads, static fn (MemberSymbol $m): bool => count($m->params) >= count($args)))[0] ?? $member;
            $this->recordCall($call->line, $call->column, $args, $member->owner->shortName() . '.' . $member->name, $likely->params, $likely->type, $subst, $likely, $overloads);
            throw $error;
        }
        if ($chosen !== $member) {
            $this->requireAccessible($chosen, $at);
            if ($chosen->isStatic !== $member->isStatic && !in_array($prefix, ['self::', '$this->', 'parent::'], true)) {
                throw $chosen->isStatic
                    ? $this->error('SP0176', "Member '{$chosen->displayName()}' cannot be accessed with an instance reference; qualify it with a type name instead", $at)
                    : $this->error('SP0120', "An object reference is required for the non-static field, method, or property '{$chosen->displayName()}'", $at);
            }
            if ($prefix === 'self::' && !$chosen->isStatic) {
                $this->requireInstance($chosen, $at);
                $prefix = '$this->';
            } elseif ($prefix === '$this->' && $chosen->isStatic) {
                $prefix = 'self::';
            }
            $member = $chosen;
            $subst = $receiver !== null ? $this->symbols->typeArguments($member->owner, $receiver) : [];
        }
        $this->model?->reference($this->file, $at, $member->name, 'method', $member->type, $member);
        $runtime = $member->owner->external;
        $this->recordCall($call->line, $call->column, $args, $member->owner->shortName() . '.' . $member->name, $member->params, $member->type, $subst, $member, $this->overloadsOf($member, $in));
        // The note about missing .NET overloads is for the SharpPHP runtime library, not for other PHP code.
        $this->checkArguments($args, $member->params, $member->name, $member->displayName(), $at, runtime: self::isRuntimeLibrary($member->owner));
        foreach ($member->typeParams as $i => $param) {
            if (isset($typeArgs[$i])) {
                $subst[$param] = $this->resolveType($typeArgs[$i]);
            }
        }

        $this->callerLine = $call->line;
        [$code, $values] = $this->arguments($args, $member->params, $subst, $elementHint, $runtime, phpCode: self::isPhpCode($member->owner), infer: array_values(array_diff($member->typeParams, array_keys($subst))));
        // Array.Resize(ref numbers, 10): the new elements of an int[] are 0, as C#'s default(int).
        if ($member->name === 'Resize' && strcasecmp($member->owner->fqn, Names::RUNTIME_NAMESPACE . '\\System\\Array_') === 0
            && isset($values[0]) && $values[0]->type->kind === 'array' && count($args) === 2) {
            $element = $values[0]->type->element();
            if (!$element->nullable && $this->isValueType($element)) {
                $code .= ', fill: ' . $this->defaultValue($element)->code;
            }
        }
        // Console.Write(chars) writes the chars (C#'s char[] overload); another array, its type's name.
        if (count($values) === 1 && in_array($member->name, ['Write', 'WriteLine'], true) && isset($values[0])
            && strcasecmp($member->owner->fqn, Names::RUNTIME_NAMESPACE . '\\System\\Console') === 0
            && $values[0]->type->isArray()) {
            $code = $values[0]->type->element()->isChar()
                ? "\\implode('', " . $this->itemsOf($values[0]) . ' ?? [])'
                : $this->runtime('Op') . "::arrayName({$values[0]->code}, " . self::phpString($this->netTypeName($values[0]->type)) . ')';
        }
        // Console.WriteLine(x) of a double or a float: written as its type writes it (see asString()).
        if (count($values) === 1 && in_array($member->name, ['Write', 'WriteLine'], true) && isset($values[0])
            && strcasecmp($member->owner->fqn, Names::RUNTIME_NAMESPACE . '\\System\\Console') === 0
            && $values[0]->type->kind === 'float' && $values[0]->type->floatingName() !== 'decimal') {
            $code = $this->asString($values[0])->code;
        }

        foreach ($member->params as $i => $param) {
            if (isset($values[$i])) {
                $this->inferTypeArguments($param->type, $values[$i]->type, $member->typeParams, $subst);
            }
        }
        $this->requireConstraints($member->constraints, $subst, $member->name . '<' . implode(', ', $member->typeParams) . '>(' . ParameterSymbol::describeTypes($member->params) . ')', $at);
        $code .= $this->typeDefault($member, $subst, $code) . $this->typeSpecs($member, $subst, $code);
        // Generic arguments are erased in PHP; a runtime method that needs one gets its class.
        foreach ($member->reified as $typeParam => $paramName) {
            $argument = $subst[$typeParam] ?? null;
            if ($argument === null && !$runtime && $member->owner === $this->class && in_array($typeParam, $member->owner->typeParams, true) && !in_array($typeParam, $member->typeParams, true)) {
                $argument = Type::typeParam($typeParam); // Make() in C<T>: the same T
            }
            if (!$runtime) {
                $spec = $argument !== null ? $this->typeArgument($argument) : null;
                if ($spec !== null) {
                    $code .= ($code !== '' ? ', ' : '') . "$paramName: $spec";
                }
                continue;
            }
            if ($argument !== null && $member->name === 'Deserialize') {
                $code .= ($code !== '' ? ', ' : '') . "$paramName: " . $this->jsonSpecCode($argument);
                continue;
            }
            $spec = $argument !== null && ($argument->kind === 'class' || $argument->kind === 'typeparam') ? $this->typeArgument($argument) : null;
            if ($spec !== null) {
                $code .= ($code !== '' ? ', ' : '') . "$paramName: $spec";
            }
        }

        $special = $this->typedRuntimeCall($member, $code, $values);
        if ($special !== null) {
            return $special;
        }
        $outDefaults = $this->lastOutDefaults;
        $result = $this->arrayResult($member, Emitted::value($prefix . $member->emittedName() . '(' . $code . ')', $this->resultType($member, $subst, $values, $elementHint)));
        $this->lastOutDefaults = $outDefaults;
        $result = $this->linqAggregate($member, $this->withOutDefaults($result), $elementHint, $values);
        // list.Find(...) and dict.GetValueOrDefault(key) return T (declared T|null for PHP): for a value
        // type T its default, not null.
        if (self::isDefaultable($member) && !in_array($member->name, ['MinBy', 'MaxBy'], true) && isset($subst[(string) $member->type->param])) {
            $element = $subst[(string) $member->type->param];
            if (!$element->nullable && $this->isValueType($element)) {
                $result = Emitted::value($this->wrap($result, Prec::COALESCE + 1) . ' ?? ' . $this->defaultValue($element)->code, $element, Prec::COALESCE);
            }
        }
        $result = $this->erasedDefault($member, $result);
        if ($member->phpArrayOf !== null) {
            // rules() returns a PHP array, for Laravel; SharpPHP code gets the Dictionary it declares.
            $result = $this->convertedAtPhpBoundary(Emitted::value($result->code, Type::phpArray()), $result->type);
        }

        if ($member->returnsRef) {
            return new Emitted($result->code, $result->type, $result->prec, member: $member);
        }

        return $this->valueTypeDefault($member->name, $result, $elementHint);
    }

    /** A member of the runtime library that is declared T|null: where it is null, it is C#'s default(T). */
    private static function isDefaultable(MemberSymbol $member): bool
    {
        return self::isRuntimeLibrary($member->owner) && $member->type->kind === 'typeparam' && $member->type->nullable;
    }

    /**
     * A value of a project class's type parameter T where T is a value type: generic code has no types at run time,
     * so its default(T) is null, and 0, false or the struct's default here.
     */
    private function erasedDefault(MemberSymbol $member, Emitted $result): Emitted
    {
        if ($member->owner->external || $member->type->kind !== 'typeparam' || $result->type->kind === 'typeparam'
            || $result->type->nullable || !$this->isValueType($result->type)) {
            return $result;
        }

        return new Emitted($this->wrap($result, Prec::COALESCE + 1) . ' ?? ' . $this->defaultValue($result->type)->code, $result->type, Prec::COALESCE, member: $result->member);
    }

    /**
     * FirstOrDefault() and friends return default(T): 0 for a List<int>, not null. The runtime
     * does not know T (generics are erased), so the compiler supplies the value-type default.
     */
    private function valueTypeDefault(string $method, Emitted $call, ?Type $element): Emitted
    {
        if (!in_array($method, ['FirstOrDefault', 'LastOrDefault', 'SingleOrDefault', 'ElementAtOrDefault'], true)
            || $element === null || $element->nullable || !$this->isValueType($element)) {
            return $call;
        }

        return Emitted::value($this->wrap($call, Prec::COALESCE + 1) . ' ?? ' . $this->defaultValue($element)->code, $element, Prec::COALESCE);
    }

    /**
     * Binds method type parameters by matching a parameter type against an argument type:
     * T ~ int, List<T> ~ List<string>, Func<T, TResult> ~ closure(int, string).
     *
     * @param list<string> $names
     * @param array<string, Type> $subst
     */
    private function inferTypeArguments(Type $param, Type $arg, array $names, array &$subst): void
    {
        if ($param->kind === 'typeparam') {
            if (in_array($param->param, $names, true) && !isset($subst[$param->param]) && !$arg->isNull() && $arg->kind !== 'void') {
                $subst[$param->param] = $this->isValueType($arg->withNullable(false)) ? $arg : $arg->withNullable(false);
            }

            return;
        }
        if ($param->kind === 'closure' && $arg->kind === 'closure' && $param->args !== [] && count($param->args) < count($arg->args)) {
            // A method with more (optional) parameters than the delegate.
            $this->inferTypeArguments($param->closureReturn(), $arg->closureReturn(), $names, $subst);
        } elseif ($param->kind === 'class' && $arg->kind === 'class' && strcasecmp((string) $param->class, (string) $arg->class) !== 0) {
            // IDictionary<K, V> from a Dictionary<string, int>.
            $symbol = $this->symbolForType($arg);
            foreach ($symbol !== null ? $this->symbols->supertypeArgs($symbol, $arg->args, (string) $param->class) ?? [] : [] as $i => $inner) {
                $this->inferTypeArguments($param->args[$i] ?? Type::mixed(), $inner, $names, $subst);
            }
        } elseif ($param->kind === $arg->kind && $param->args !== [] && count($param->args) === count($arg->args)) {
            foreach ($param->args as $i => $inner) {
                $this->inferTypeArguments($inner, $arg->args[$i], $names, $subst);
            }
        } elseif ($param->kind === 'iterable' && $arg->kind !== 'iterable') {
            $this->inferTypeArguments($param->element(), $this->elementTypeOf($arg), $names, $subst);
        }
    }

    /**
     * @param array<string, Type> $subst
     * @param array<int, Emitted> $values
     */
    private function resultType(MemberSymbol $member, array $subst, array $values, ?Type $element = null): Type
    {
        $type = $member->type->substitute($subst);

        // Math.Abs, Max, Min and Clamp: of the arguments' type (int for ints, double when one is a double).
        if (in_array($member->name, ['Abs', 'Max', 'Min', 'Clamp'], true) && strcasecmp($member->owner->fqn, Names::RUNTIME_NAMESPACE . '\\System\\Math') === 0
            && $values !== [] && ($type->isUnknown() || $type->kind === 'float')) {
            $types = array_map(static fn (Emitted $v): Type => $v->type, array_values($values));
            if (array_filter($types, static fn (Type $t): bool => !$t->isNumeric() || $t->nullable) === []) {
                $ints = array_filter($types, static fn (Type $t): bool => $t->isInt());
                if (count($ints) === count($types)) {
                    return array_reduce($types, fn (?Type $carry, Type $t): Type => $carry === null ? $t->withNullable(false) : $this->unify($carry, $t->withNullable(false))) ?? Type::int();
                }

                return Type::float();
            }
        }

        // LINQ's Sum, Min and Max: of the elements, or of what the selector returns (int for
        // words.Max(w => w.Length)); Aggregate: of the seed, or of the elements.
        if (in_array($member->name, ['Sum', 'Min', 'Max', 'Aggregate'], true) && self::isRuntimeLibrary($member->owner)
            && ($type->isUnknown() || $type->kind === 'float')) {
            $last = end($values);
            $selected = match (true) {
                $member->name === 'Aggregate' => count($values) >= 2 ? reset($values)->type : $element,
                $last !== false && $last->type->kind === 'closure' => $last->type->closureReturn(),
                default => $element,
            };
            if ($selected !== null && !$selected->isUnknown() && $selected->kind !== 'void' && $selected->kind !== 'typeparam') {
                return $selected;
            }
        }

        // Task.WhenAll(tasks) of Task<T>s (or of a collection of them) has the result T[].
        if ($member->name === 'WhenAll' && strcasecmp($member->owner->fqn, self::TASK_CLASS) === 0) {
            $first = reset($values);
            $task = $first === false ? null : ($first->type->kind === 'class' && strcasecmp((string) $first->type->class, self::TASK_CLASS) === 0
                ? $first->type
                : $this->elementTypeOf($first->type));
            $element = $task !== null && $task->kind === 'class' && strcasecmp((string) $task->class, self::TASK_CLASS) === 0 ? ($task->args[0] ?? null) : null;

            return $element === null ? Type::class(self::TASK_CLASS) : Type::class(self::TASK_CLASS, [Type::array($element)]);
        }

        // Select(x => ...) and Zip(other, (a, b) => ...) produce a sequence of whatever the lambda returns;
        // SelectMany(x => ...) one of the elements of what it returns.
        // first.Zip(second): a sequence of (First, Second) tuples.
        if ($member->name === 'Zip' && self::isRuntimeLibrary($member->owner) && count($values) === 2 && end($values)->type->kind !== 'closure') {
            $second = end($values)->type;

            return Type::iterable(Type::tuple([$element ?? Type::mixed(), $second->isString() ? Type::char() : $this->elementTypeOf($second)], ['First', 'Second']));
        }
        if (in_array($member->name, ['Select', 'Zip', 'SelectMany'], true) && ($type->isClass() || $type->kind === 'iterable')) {
            $selector = end($values);
            if ($selector !== false && $selector->type->kind === 'closure') {
                $element = $selector->type->closureReturn();
                if ($member->name === 'SelectMany') {
                    $element = $element->isString() ? Type::char() : $this->elementTypeOf($element);
                }

                return $type->kind === 'iterable' ? Type::iterable($element) : Type::class((string) $type->class, [$element]);
            }
        }

        return $type;
    }

    /**
     * Whether a method of the runtime library has an overload for a call, by its type arguments and the number and names
     * of its arguments. If not, an extension method may be meant: list.Contains(x, comparer) is LINQ's.
     *
     * @param list<Argument> $args
     */
    private function accepts(MemberSymbol $member, MemberAccessExpr $callee, array $args): bool
    {
        foreach ([$member, ...$member->overloads] as $overload) {
            $typeArgs = $callee->typeArgs === [] || count($callee->typeArgs) === count($overload->typeParams);
            if ($typeArgs && ($this->parametersFor($overload, $args, false, 0) !== null || $this->parametersFor($overload, $args, true, 0) !== null)) {
                return true;
            }
        }

        return false;
    }

    /** Whether there is an extension method, or one of LINQ, of that name for the receiver. */
    private function extends(Emitted $target, MemberAccessExpr $callee, TypeSymbol $symbol): bool
    {
        $enumerable = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\Linq\\Enumerable');

        return ($enumerable !== null && $this->symbols->elementType($target->type) !== null && $this->findMethod($enumerable, $callee->name) !== null)
            || $this->extensions->best($this->receiverType($target, $callee), $this->ctx, $callee->name, $this->explicitTypeArgs($callee)) !== [];
    }

    /** target.Method(...): $call is the whole call, $callee its "target.Method" part. */
    private function callInstance(Emitted $target, MemberAccessExpr $callee, InvocationExpr $call): Emitted
    {
        $args = $call->args;
        $name = $callee->name;
        $nc = $callee->nullConditional;
        $t = $target->type;
        $recv = $this->wrap($target, Prec::ATOM);
        $arrow = $nc ? '?->' : '->';

        if (!$nc && ($orDefault = $this->nullableGetValueOrDefault($target, $callee, $args)) !== null) {
            return $orDefault;
        }

        // object.GetType(), for every value (numbers and strings too).
        if ($name === 'GetType' && $args === [] && $t->kind !== 'closure') {
            $typeClass = $this->runtime('System\\Type');
            // A value type is sealed, so its static type is its type at run time (5L is an Int64), and an
            // array's element type is known only here.
            $static = !$t->nullable && (($t->isInt() && $t->integralName() !== Type::UNSIZED) || $t->isChar() || $t->isBool() || $t->kind === 'float' || ($t->kind === 'array' && !$t->isPhpArray()));
            if ($static) {
                return Emitted::value("$typeClass::named(" . self::phpString($this->netTypeName($t)) . ')', Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Type'));
            }

            return $this->nullSafe($target, $nc, static fn (string $c): string => "$typeClass::fromValue($c)", Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Type'));
        }

        // text.Split(',', ';'): C#'s params char[] overload (a char second argument is neither a count nor options).
        if ($t->isString() && $name === 'Split' && count($args) > 1 && $args[1]->name === null && $args[1]->modifier === null && $this->expr($args[1]->value)->type->isChar()) {
            $separators = (new \SharpPhp\Syntax\ArrayCreationExpr((new TypeRef('char', [], false))->at($callee), [], array_map(static fn (Argument $a): Expr => $a->value, $args)))->at($callee);
            $args = [(new Argument(null, null, $separators))->at($callee)];
            $call = (new InvocationExpr($callee, $args))->at($call);
        }
        $indexed = $this->indexedLinq($target, $callee, $args);
        if ($indexed !== null) {
            return $indexed;
        }
        if ($name === 'GetEnumerator' && $args === [] && ($t->isString() || $t->kind === 'array' || $t->kind === 'iterable')) {
            return $this->nullSafe($target, $nc, fn (string $c): string => $this->runtime('Enumerator') . "::of($c)", Type::class(Type::ENUMERATOR_CLASS, [$this->elementTypeOf($t)]));
        }
        if ($t->isString()) {
            $linq = $this->stringAsSequence($target, $callee, $call);
            if ($linq !== null) {
                return $linq;
            }

            return $this->callHelper('System\\String_', $target, $callee, $call, 'string');
        }
        if ($t->kind === 'iterable' && in_array($name, self::COLLECTION_METHODS[$t->collectionInterface()] ?? [], true)) {
            return $this->callHelper('System\\Collections\\Generic\\CollectionMethods', $target, $callee, $call, $t->describe());
        }
        // Members of System.Array: numbers.CopyTo(other, 0), numbers.GetLength(0).
        $arrayMethod = $t->isArray() ? $this->arrayMethod($name) : null;
        if ($arrayMethod !== null) {
            return $this->nullSafe(
                $target,
                $nc,
                fn (string $c): string => $this->callMember(($c === $target->code ? $this->wrap($target, Prec::ATOM) : $c) . '->', $arrayMethod, $call, Type::class(Type::ARRAY_CLASS, [$t->element()]), [], null, $callee)->code,
                $arrayMethod->type->substitute(['T' => $t->element()]),
            );
        }
        if ($t->isArray() && in_array($name, self::OBJECT_METHODS, true)) {
            $method = $this->objectMethod(Emitted::value($target->code, Type::mixed()), $name, $args);
            if ($method !== null) {
                return $method;
            }
        }
        if ($t->isPhpArray() && $name === 'Clone' && $args === []) {
            return new Emitted($target->code, Type::mixed(), $target->prec);
        }
        if ($t->isPhpArray() && in_array($name, ['GetLength', 'GetLowerBound', 'GetUpperBound'], true) && count($args) === 1) {
            $this->convert($args[0]->value, Type::int());
            $length = "\\count({$target->code})";

            return match ($name) {
                'GetLength' => Emitted::value($length, Type::int()),
                'GetLowerBound' => Emitted::value('0', Type::int()),
                default => Emitted::value("$length - 1", Type::int(), Prec::ADD),
            };
        }
        if ($t->kind === 'array' || $t->kind === 'iterable') {
            return $this->callHelper('System\\Linq\\Enumerable', $target, $callee, $call, $t->describe());
        }
        if ($t->isNumeric() || $t->isBool() || $t->isChar()) {
            $op = $this->runtime('Op');
            if ($name === 'ToString') {
                [$code] = $this->arguments($args, []);

                if ($code !== '') {
                    $helper = $t->kind !== 'float' ? 'format' : match ($t->floatingName()) {
                        'decimal' => 'formatDecimal',
                        'float' => 'formatSingle',
                        default => 'format',
                    };
                    // X and B write the bits of an sbyte, a short, a long or a ulong ((sbyte)-1 is FF).
                    if ($t->isInt() && in_array($t->integralName(), ['sbyte', 'short', 'long', 'ulong'], true)) {
                        return Emitted::value("$op::formatInteger({$target->code}, '{$t->integralName()}', $code)", Type::string());
                    }

                    return Emitted::value("$op::$helper({$target->code}, $code)", Type::string());
                }
                $text = $this->asString(new Emitted($target->code, $t->withNullable(false), $target->prec));

                return $text->type->isString() ? $text : Emitted::value("$op::str({$target->code})", Type::string());
            }
            // value.GetTypeCode(), value.TryFormat(...): C#'s instance methods of a number, a bool or a char are
            // internal static methods of its type's runtime class (Int32) tagged "@sharp-receiver", which take the
            // value first.
            $own = ($t->nullable && !$nc) || $name === lcfirst($name) ? null : $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\' . str_replace('.', '\\', $this->netTypeName($t->withNullable(false))));
            $method = $own !== null ? $this->findMethod($own, lcfirst($name)) : null;
            if ($own !== null && $method !== null && $method->isStatic && str_contains((string) $method->doc, '@sharp-receiver')) {
                return $this->callWithReceiver($this->classRef($own->fqn), $method, $target, $callee, $call, $t->withNullable(false)->describe(), runtime: true);
            }
            $extension = $this->callExtension($target, $callee, $call);
            if ($extension !== null) {
                return $extension;
            }
            // Dyn::call() answers System.Object's methods of a number, a bool or a char; C# knows no other.
            if (!in_array($name, ['Equals', 'CompareTo', 'GetHashCode'], true)) {
                throw $this->noSuchMethod($target, $callee, $this->receiverType($target, $callee)->describe());
            }
            [$code] = $this->arguments($args, []);
            $dyn = $this->runtime('Dyn');

            return Emitted::value("$dyn::call({$target->code}, '$name'" . ($code !== '' ? ", $code" : '') . ')', Type::mixed());
        }
        if ($t->kind === 'closure') {
            if ($name === 'Invoke') {
                return $this->callClosure($target, $args, $callee);
            }
            if ($name === 'GetInvocationList' && $args === []) {
                $delegate = $this->runtime('System\\Delegate');

                return $this->newArray("$delegate::getInvocationList({$target->code})", $t->withNullable(false));
            }
            // handler.DynamicInvoke(1, "a"): the arguments as an object[], checked at run time; handler.Clone().
            if ($name === 'DynamicInvoke') {
                $delegate = $this->runtime('System\\Delegate');
                $values = array_map(fn (Argument $a): Emitted => $this->expr($a->value), $args);
                // params object[]: one object[] argument is the array itself, as in C#.
                $list = count($values) === 1 && $values[0]->type->kind === 'array'
                    ? $values[0]->code
                    : '[' . implode(', ', array_map(static fn (Emitted $v): string => $v->code, $values)) . ']';

                return Emitted::value("$delegate::dynamicInvoke({$target->code}, $list)", Type::mixed());
            }
            if ($name === 'Clone' && $args === []) {
                return Emitted::value($target->code, Type::mixed());
            }

            return $this->callExtension($target, $callee, $call)
                ?? throw $this->noSuchMethod($target, $callee, 'delegate');
        }

        if ($t->kind === 'typeparam' && in_array($name, self::DYNAMIC_METHODS, true)) {
            [$code] = $this->arguments($args, []);
            $dyn = $this->runtime('Dyn');

            return $this->nullSafe($target, $nc, static fn (string $c): string => "$dyn::call($c, '$name'" . ($code !== '' ? ", $code" : '') . ')', Type::mixed());
        }

        // LINQ of async sequences: ReadAsync().Where(...).ToListAsync().
        $async = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\Linq\\AsyncEnumerable');
        if ($async !== null && $t->isClass() && $this->symbols->isSubtypeOf((string) $t->class, Type::ASYNC_SEQUENCE_CLASS) && $this->findMethod($async, $name) !== null
            && ($this->symbolForType($t) === null || $this->findMethod($this->symbolForType($t), $name) === null)) {
            return $this->callHelper('System\\Linq\\AsyncEnumerable', $target, $callee, $call, $t->describe());
        }
        $symbol = $this->symbolForType($t);
        if ($symbol !== null) {
            if ($symbol->isEnum() && $name === 'ToString' && $args === []) {
                return Emitted::value("$recv{$arrow}name", Type::string());
            }
            if ($symbol->isEnum() && $name === 'ToString') {
                return $this->nullSafe($target, $nc, fn (string $c): string => $this->runtime('Op') . "::enumText($c, " . $this->convert($args[0]->value, Type::string())->code . ')', Type::string());
            }
            if ($symbol->isEnum() && in_array($name, ['CompareTo', 'Equals', 'GetHashCode'], true)) {
                if ($name === 'CompareTo' && count($args) === 1) {
                    $other = $this->convert($args[0]->value, $t->withNullable(false));

                    return $this->nullSafe($target, $nc, fn (string $c): string => "({$c}->value <=> " . $this->wrap($other, Prec::ATOM) . '->value)', Type::int());
                }
                $method = $this->objectMethod(Emitted::value($target->code, Type::mixed()), $name, $args);
                if ($method !== null && !$nc) {
                    return $method;
                }
            }
            if ($symbol->isEnum() && $name === 'HasFlag' && count($args) === 1) {
                $flag = $this->convert($args[0]->value, $t->withNullable(false));

                return Emitted::value($symbol->isFlags ? "$recv{$arrow}hasFlag({$flag->code})" : "($recv{$arrow}value & " . $this->wrap($flag, Prec::ATOM) . '->value) === ' . $this->wrap($flag, Prec::ATOM) . '->value', Type::bool(), $symbol->isFlags ? Prec::ATOM : Prec::EQ);
            }
            $this->requireNotNullableStruct($t, $symbol, $name, $callee->nullConditional, $callee);
            $member = $this->findMethod($symbol, $name);
            if ($member !== null && $member->isStatic && $member->instanceVariant !== null) {
                $member = $member->instanceVariant;
            }
            $applicable = $member !== null && !$member->isLinq && (!self::isRuntimeLibrary($member->owner) || $this->accepts($member, $callee, $args));
            if ($member !== null && ($applicable || (!$member->isLinq && !$this->extends($target, $callee, $symbol)))) {
                $member = $this->anyOverload($member, static: false);
                if ($this->onlyInInterface($member, $symbol, $t)) {
                    throw $this->error('SP1061', "'{$symbol->csharpName()}' does not contain a definition for '$name' and no accessible extension method '$name' accepting a first argument of type '{$symbol->csharpName()}' could be found", $callee);
                }
                if ($member->isStatic) {
                    throw $this->error('SP0176', "Member '{$symbol->csharpName()}.$name' cannot be accessed with an instance reference; qualify it with a type name instead", $callee);
                }
                $this->requireAccessible($member, $callee);
                $this->requireQualifier($member, $target, $symbol, $callee);

                return $this->callMember($recv . $arrow, $member, $call, $t, $callee->typeArgs, $this->elementTypeOf($t), $callee);
            }
            $property = $this->symbols->findMember($symbol, $name);
            if ($property !== null && $property->isValue() && $property->type->kind === 'closure') {
                $this->requireEventAccess($property, $callee);

                return $this->callClosure(Emitted::value("$recv$arrow$name", $property->type), $args, $callee);
            }
            $fallback = $this->objectMethod($target, $name, $args) ?? $this->callExtension($target, $callee, $call);
            if ($fallback !== null) {
                return $fallback;
            }
            // A collection of the program or the library: its enumerator, and LINQ.
            $element = $this->symbols->elementType($t);
            if ($name === 'GetEnumerator' && $args === [] && $element !== null) {
                return $this->nullSafe($target, $nc, fn (string $c): string => $this->runtime('Enumerator') . "::of($c)", Type::class(Type::ENUMERATOR_CLASS, [$element]));
            }
            $linq = $element !== null && (!$symbol->external || self::isRuntimeLibrary($symbol)) ? $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\Linq\\Enumerable') : null;
            if ($linq !== null && $this->findMethod($linq, $name) !== null) {
                return $this->callHelper('System\\Linq\\Enumerable', $target, $callee, $call, $t->describe());
            }
            // SharpPHP's own library is known in full: list.Foo() is an error, as in C#, not a PHP call.
            if ((!$symbol->external || self::isRuntimeLibrary($symbol)) && !$this->answersAnyName($symbol, '__call')) {
                throw $this->noSuchMethod($target, $callee, $symbol->csharpName());
            }
            // A PHP class answers any name through __call (a SharpPHP class too when it inherits __call).
            $code = $this->untypedPhpArguments($args);

            return Emitted::value("$recv$arrow$name($code)", Type::mixed());
        }

        $extension = $this->callExtension($target, $callee, $call);
        if ($extension !== null) {
            return $extension;
        }
        if (in_array($name, self::DYNAMIC_METHODS, true)) {
            [$code] = $this->arguments($args, []);
            $dyn = $this->runtime('Dyn');

            return $this->nullSafe($target, $nc, static fn (string $c): string => "$dyn::call($c, '$name'" . ($code !== '' ? ", $code" : '') . ')', Type::mixed());
        }
        // A method of a value of unknown type (dynamic, object): PHP code, as far as the compiler knows.
        $code = $this->untypedPhpArguments($args);

        return Emitted::value("$recv$arrow$name($code)", Type::mixed());
    }

    /**
     * LINQ's methods that take an index from the end or a range: numbers.ElementAt(^1), numbers.Take(1..^1).
     *
     * @param list<Argument> $args
     */
    private function indexedLinq(Emitted $target, MemberAccessExpr $callee, array $args): ?Emitted
    {
        $value = count($args) === 1 ? $args[0]->value : null;
        $fromEnd = static fn (?Expr $e): bool => $e instanceof UnaryExpr && $e->operator === '^';
        $take = $callee->name === 'Take' && $value instanceof RangeExpr;
        if (!$take && !(in_array($callee->name, ['ElementAt', 'ElementAtOrDefault'], true) && $fromEnd($value))) {
            return null;
        }
        $element = $this->elementTypeOf($target->type);
        $enumerable = $this->runtime('System\\Linq\\Enumerable');
        $source = $target->type->isString() ? $this->runtime('System\\String_') . '::chars(' . $target->code . ')' : $target->code;
        $index = fn (?Expr $e): string => $e === null ? '0' : $this->convert($e instanceof UnaryExpr && $fromEnd($e) ? $e->operand : $e, Type::int())->code;
        if ($value instanceof RangeExpr) {
            $bounds = [$index($value->start), $fromEnd($value->start) ? 'true' : 'false', $index($value->end), $value->end === null || $fromEnd($value->end) ? 'true' : 'false'];

            return Emitted::value("$enumerable::takeRange($source, " . implode(', ', $bounds) . ')', Type::iterable($element));
        }
        $method = lcfirst($callee->name);

        return $this->valueTypeDefault($callee->name, Emitted::value("$enumerable::$method($source, " . $index($value) . ', fromEnd: true)', $element), $element);
    }

    /**
     * System.Object methods every class has in C#.
     *
     * @param list<Argument> $args
     */
    private function objectMethod(Emitted $target, string $name, array $args): ?Emitted
    {
        $op = $this->runtime('Op');

        return match (true) {
            $name === 'ToString' && $args === [] => Emitted::value("$op::str({$target->code})", Type::string()),
            $name === 'Equals' && count($args) === 1 => Emitted::value("$op::equals({$target->code}, " . $this->arguments($args, [])[0] . ')', Type::bool()),
            $name === 'GetHashCode' && $args === [] => Emitted::value("$op::hashCode({$target->code})", Type::int()),
            default => null,
        };
    }

    /**
     * A string is an IEnumerable<char>: "text".Reverse(), .Count(char.IsDigit), .Distinct(), .Select(...)
     * are LINQ's, over the string's chars. As in C#, string's own methods (Contains, IndexOf, ...) and
     * extension methods for string win; null when one of those is meant.
     */
    private function stringAsSequence(Emitted $target, MemberAccessExpr $callee, InvocationExpr $call): ?Emitted
    {
        $string = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\String_');
        $own = $string !== null ? $this->findMethod($string, $callee->name) : null;
        if ($own !== null && $own->isStatic) {
            return null;
        }
        $enumerable = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\Linq\\Enumerable');
        $linq = $enumerable !== null ? $this->findMethod($enumerable, $callee->name) : null;
        if ($linq === null || !$linq->isStatic || $this->extensions->best($target->type, $this->ctx, $callee->name, $this->explicitTypeArgs($callee)) !== []) {
            return null;
        }
        $chars = Emitted::value($this->runtime('System\\String_') . '::chars(' . $target->code . ')', Type::iterable(Type::char())->withNullable($target->type->nullable));

        return $this->callWithReceiver($this->runtime('System\\Linq\\Enumerable'), $linq, $chars, $callee, $call, 'string', runtime: true);
    }

    /**
     * A method of a string, an array or a sequence, which the runtime library implements as a static
     * helper taking the receiver first: text.ToUpper() => String_::toUpper($text). Without such a
     * helper, an extension method in scope is called. $call is the whole call, $callee its
     * "text.ToUpper" part; $what names the receiver's type in messages ("string").
     */
    private function callHelper(string $class, Emitted $target, MemberAccessExpr $callee, InvocationExpr $call, string $what): Emitted
    {
        $symbol = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\' . $class);
        $member = $symbol !== null ? $this->findMethod($symbol, $callee->name) : null;
        if ($member === null || !$member->isStatic) {
            return $this->callExtension($target, $callee, $call)
                ?? throw $this->noSuchMethod($target, $callee, $what);
        }

        return $this->callWithReceiver($this->runtime($class), $member, $target, $callee, $call, $what, runtime: true);
    }

    /**
     * receiver.Method(...) as an extension method in scope (see ExtensionMethods):
     * StringExtensions::Shout($text). Null when none of that name applies to the receiver, so that the
     * caller reports the missing member as C# does. Callers try it only after the receiver's own
     * methods, which win.
     */
    private function callExtension(Emitted $target, MemberAccessExpr $callee, InvocationExpr $call): ?Emitted
    {
        $found = $this->extensions->best($this->receiverType($target, $callee), $this->ctx, $callee->name, $this->explicitTypeArgs($callee));
        if ($found === []) {
            return null;
        }
        $member = count($found) > 1 ? $this->bestOverload($found, $call->args, count($callee->typeArgs), [], $callee->name, $callee, skip: 1) : $found[0];
        $this->requireAccessible($member, $callee);

        return $this->callWithReceiver($this->classRef($member->owner->fqn), $member, $target, $callee, $call, $member->owner->shortName(), runtime: self::isRuntimeLibrary($member->owner));
    }

    /**
     * The receiver's type as C# binds receiver.Name to it: under "?." not null, x?.Twice() of an int? x passing
     * an int. (A ?. further down the chain, as in s?.Length.Twice(), is split off before: see conditionalAccess().)
     */
    private function receiverType(Emitted $target, MemberAccessExpr $access): Type
    {
        return $access->nullConditional ? $target->type->withNullable(false) : $target->type;
    }

    /**
     * The type arguments written in receiver.Method<bool>(...); null when there are none.
     *
     * @return list<Type>|null
     */
    private function explicitTypeArgs(MemberAccessExpr $callee): ?array
    {
        return $callee->typeArgs === [] ? null : array_map(fn (TypeRef $t): Type => $this->resolveType($t), $callee->typeArgs);
    }

    /**
     * C#'s error for receiver.Method(...) that neither the receiver's type nor an extension method
     * answers; $what names the receiver's type. See rejectingExtension().
     */
    private function noSuchMethod(Emitted $target, MemberAccessExpr $callee, string $what): CompileError
    {
        return $this->rejectingExtension($target, $callee, $what)
            ?? $this->error('SP1061', "'$what' does not contain a definition for '{$callee->name}'", $callee);
    }

    /**
     * CS1929 when an extension method of that name is in scope but takes another receiver: "x".Print<bool>()
     * for Print<T>(this T arg), whose receiver is then a bool, or 5.Twice() for Twice(this long x), which an
     * int is not passed to (see Conversions::isReceiverConversion()). Null when there is none.
     */
    private function rejectingExtension(Emitted $target, MemberAccessExpr $callee, string $what): ?CompileError
    {
        $typeArgs = $this->explicitTypeArgs($callee);
        $method = $this->extensions->rejecting($this->receiverType($target, $callee), $this->ctx, $callee->name, $typeArgs);
        if ($method === null) {
            return null;
        }
        $subst = [];
        foreach ($method->typeParams as $i => $param) {
            if (isset($typeArgs[$i])) {
                $subst[$param] = $typeArgs[$i];
            }
        }
        $params = array_map(static fn (ParameterSymbol $p): string => $p->type->substitute($subst)->describe(), $method->params);
        $generic = $typeArgs !== null ? '<' . implode(', ', array_map(static fn (Type $t): string => $t->describe(), $typeArgs)) . '>' : '';
        $overload = $method->owner->csharpName() . '.' . $method->name . $generic . '(' . implode(', ', $params) . ')';
        $receiver = ExtensionMethods::thisType($method, $typeArgs)->describe();

        return $this->error('SP1929', "'$what' does not contain a definition for '{$callee->name}' and the best extension method overload '$overload' requires a receiver of type '$receiver'", $callee);
    }

    /**
     * Calls a static method that takes the receiver as its first parameter, as runtime helpers and
     * extension methods do: Class::Method($receiver, ...$arguments). A null receiver of ?. gives null.
     *
     * Type parameters are bound by the receiver (Enumerable::Where<TSource>(iterable<TSource> $source, ...)), by
     * explicit type arguments and by the other arguments, as callMember() does. Of a runtime helper's overloads, the
     * one that fits the arguments is called.
     *
     * @param string $classRef the class as the generated code names it
     * @param string $what what C# shows before the method's name: the receiver's type for a helper
     *                     ("string"), the class for an extension method ("StringExtensions")
     * @param bool $runtime whether the method belongs to the SharpPHP runtime library
     */
    private function callWithReceiver(string $classRef, MemberSymbol $member, Emitted $target, MemberAccessExpr $callee, InvocationExpr $call, string $what, bool $runtime): Emitted
    {
        $args = $call->args;
        $name = $member->name;
        $overloads = $runtime && $member->overloads !== [] ? [$member, ...$member->overloads] : [];
        if ($overloads !== []) {
            $member = $this->bestOverload($overloads, $args, count($callee->typeArgs), [], $name, $callee, skip: 1, receiver: $target->type);
        }
        $phpName = $member->emittedName();
        $this->model?->reference($this->file, $callee, $callee->name, 'method', $member->type, $member);

        // The receiver is the first parameter, so C# code passes the others (a struct by value, unless "this ref").
        if (!$runtime && !in_array($member->params[0]->modifier ?? null, ['ref', 'in', 'out'], true)) {
            $target = $this->copied($target);
        }
        if ($runtime && $target->type->isString() && ($member->params[0] ?? null)?->type->kind === 'iterable') {
            // "text".ToImmutableHashSet(): of its chars.
            $target = Emitted::value($this->runtime('System\\String_') . '::chars(' . $target->code . ')', Type::iterable(Type::char())->withNullable($target->type->nullable));
        }
        $params = array_slice($member->params, 1);
        $subst = [];
        if ($member->typeParams !== [] && isset($member->params[0])) {
            $this->inferTypeArguments($member->params[0]->type, $target->type, $member->typeParams, $subst);
        }
        foreach ($member->typeParams as $i => $param) {
            if (isset($callee->typeArgs[$i])) {
                $subst[$param] = $this->resolveType($callee->typeArgs[$i]);
            }
        }
        $this->recordCall($call->line, $call->column, $args, "$what.$name", $params, $member->type, $subst, $member, $this->model !== null ? array_map(self::withoutReceiver(...), $overloads) : []);
        $this->checkArguments($args, $params, $name, $this->signature("$what.$name", $params), $callee, runtime: $runtime);
        $elementType = $this->elementTypeOf($target->type);
        [$code, $values] = $this->arguments($args, $params, $subst, $elementType, runtime: $runtime, infer: array_values(array_diff($member->typeParams, array_keys($subst))));
        foreach ($params as $i => $param) {
            if (isset($values[$i])) {
                $this->inferTypeArguments($param->type, $values[$i]->type, $member->typeParams, $subst);
            }
        }
        foreach ($runtime ? [] : $member->reified as $typeParam => $paramName) {
            $spec = isset($subst[$typeParam]) ? $this->typeArgument($subst[$typeParam]) : null;
            if ($spec !== null) {
                $code .= ($code !== '' ? ', ' : '') . "$paramName: $spec";
            }
        }
        $type = $this->resultType($member, $subst, $values, $elementType);
        $code .= $this->typeDefault($member, $subst, $code) . $this->typeSpecs($member, $subst, $code);
        if ($runtime && in_array($name, ['Min', 'Max'], true) && ($values === [] || $values[0]->type->kind === 'closure')
            && ($values === [] ? $elementType : $values[0]->type->closureReturn())->isChar()) {
            $code .= ($code !== '' ? ', ' : '') . 'comparer: ' . $this->runtime('System\\StringComparer') . '::getOrdinal()'; // chars by their codes
        }
        // text.Split(',').Length, text.Split(',').First(): the PHP array itself is enough.
        $receiver = $runtime && $target->items !== null ? $target->items : $target->code;
        // A collection of the library has the common LINQ methods itself: $list->where(...).
        $own = $runtime && $target->type->isClass() ? $this->symbolForType($target->type)?->members[ucfirst($phpName)] ?? null : null;
        $emit = $own?->isLinq === true && $own->emittedName() === $phpName
            ? fn (string $c): string => ($c === $target->code ? $this->wrap($target, Prec::ATOM) : $c) . "->$phpName($code)"
            : static fn (string $c): string => "$classRef::$phpName(" . ($c === $target->code ? $receiver : $c) . ($code !== '' ? ", $code" : '') . ')';
        if ($member->rawArray && $type->isArray() && !$callee->nullConditional) {
            return $this->arrayResult($member, Emitted::value($emit($target->code), $type));
        }
        if (in_array($name, ['Min', 'Max', 'MinBy', 'MaxBy', 'Average', 'Sum'], true) && !$callee->nullConditional) {
            return $this->linqAggregate($member, Emitted::value($emit($target->code), $type), $elementType, $values);
        }
        if ($this->lastOutDefaults !== []) {
            return $this->withOutDefaults(Emitted::value($emit($target->code), $type));
        }

        return $this->valueTypeDefault($name, $this->nullSafe(
            $target,
            $callee->nullConditional,
            fn (string $c): string => $this->arrayResult($member, Emitted::value($emit($c), $type))->code,
            $type,
        ), $callee->nullConditional ? null : $elementType);
    }

    /** The overload as a call shows it: without the receiver. */
    private static function withoutReceiver(MemberSymbol $method): MemberSymbol
    {
        $shown = clone $method;
        $shown->params = array_slice($method->params, 1);

        return $shown;
    }

    /**
     * ", defaultValue: 0" for a runtime method that needs default(T) (DefaultIfEmpty()), which only the compiler knows,
     * when T is a value type and the call does not give another value. See "@sharp-default".
     *
     * @param array<string, Type> $subst
     */
    private function typeDefault(MemberSymbol $member, array $subst, string $code): string
    {
        if ($member->defaultOf === null) {
            return '';
        }
        [$typeParam, $name] = $member->defaultOf;
        $type = $subst[$typeParam] ?? null;
        $given = array_filter($member->params, static fn (ParameterSymbol $p): bool => ($p->phpName ?? $p->name) === $name) !== [];

        return $given || $type === null || $type->nullable || !$this->isValueType($type) ? '' : ($code !== '' ? ', ' : '') . "$name: " . $this->defaultValue($type)->code;
    }

    /**
     * What else a runtime method needs to know about its type arguments: ", type: 'int'" for Cast<int>()
     * (@sharp-type), and a comparer for chars, which are compared by their codes (@sharp-ordinal).
     *
     * @param array<string, Type> $subst
     */
    private function typeSpecs(MemberSymbol $member, array $subst, string $code): string
    {
        $specs = '';
        $type = $subst[$member->typeSpecOf[0] ?? ''] ?? null;
        if ($member->typeSpecOf !== null && $type !== null && $type->runtimeSpec() !== 'mixed') {
            $specs .= ", {$member->typeSpecOf[1]}: " . self::phpString($type->runtimeSpec());
        }
        $type = $subst[$member->ordinalOf[0] ?? ''] ?? null;
        $given = array_filter($member->params, static fn (ParameterSymbol $p): bool => ($p->phpName ?? $p->name) === ($member->ordinalOf[1] ?? '') && !$p->optional) !== [];
        if ($member->ordinalOf !== null && $type?->isChar() === true && !$given) {
            $specs .= ", {$member->ordinalOf[1]}: " . $this->runtime('System\\StringComparer') . '::getOrdinal()';
        }

        return $code === '' ? ltrim($specs, ', ') : $specs;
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

    /**
     * Rejects calls that C# would not compile: too many arguments, a missing required argument,
     * or an unknown parameter name. (PHP would silently drop extra arguments.)
     *
     * @param list<Argument> $args
     * @param list<ParameterSymbol> $params
     */
    private function checkArguments(array $args, array $params, string $name, string $signature, Node $at, bool $constructor = false, bool $runtime = false): void
    {
        $violation = $this->argumentMatcher->violation($args, $params, $name, $signature, $constructor, $runtime);
        if ($violation !== null) {
            throw $this->violation($violation, $at);
        }
    }

    /**
     * Records a call for parameter info in editors (only when analyzing for the language server).
     * It is recorded before its arguments are checked or emitted, so that a call being typed, whose
     * arguments are still wrong or missing, is known too.
     *
     * @param int $line line of the "(" that starts the arguments
     * @param int $column column of that "("
     * @param list<Argument> $args the arguments written so far
     * @param string $name the callee as C# shows it ("Console.WriteLine", or "Random" for a constructor)
     * @param list<ParameterSymbol> $params
     * @param ?Type $returns the result type; null for a constructor
     * @param array<string, Type> $subst type arguments known at the call (T is int for a List<int>)
     * @param list<MemberSymbol> $overloads
     */
    private function recordCall(int $line, int $column, array $args, string $name, array $params, ?Type $returns, array $subst = [], ?MemberSymbol $member = null, array $overloads = []): void
    {
        if ($this->model === null) {
            return;
        }
        $known = static fn (array $params): array => array_map(
            static fn (mixed $p): ParameterSymbol => !$p instanceof ParameterSymbol ? throw new \LogicException('A parameter is expected') : new ParameterSymbol($p->name, $p->type->substitute($subst), $p->modifier, $p->optional, $p->numeric, $p->callerInfo, $p->typedNumbers),
            array_values($params),
        );
        $arguments = array_map(static fn (Argument $a): array => ['line' => $a->line, 'column' => $a->column, 'name' => $a->name], $args);
        $active = $member !== null ? array_search($member, $overloads, true) : false;
        $this->model->call(
            $this->file,
            $line,
            $column,
            $name,
            $known($params),
            $returns?->substitute($subst),
            $arguments,
            $member?->doc,
            array_map(static fn (MemberSymbol $m): array => ['params' => $known($m->params), 'returns' => $returns === null ? null : $m->type->substitute($subst), 'doc' => $m->doc], count($overloads) > 1 ? $overloads : []),
            $active === false ? 0 : (int) $active,
        );
    }

    private static function isRuntimeLibrary(TypeSymbol $symbol): bool
    {
        return $symbol->external && str_starts_with($symbol->fqn, Names::RUNTIME_NAMESPACE . '\\');
    }

    /** A PHP class (or Laravel's, a Composer package's), not SharpPHP code or its runtime library. */
    private static function isPhpCode(TypeSymbol $symbol): bool
    {
        return $symbol->external && !self::isRuntimeLibrary($symbol);
    }

    private function isSystemType(Type $type): bool
    {
        return $type->isClass() && strcasecmp((string) $type->class, Names::RUNTIME_NAMESPACE . '\\System\\Type') === 0;
    }

    /** The PHP class name of a System.Type: Comment::class for typeof(Comment). */
    private function phpClassName(Emitted $type, Expr $expr): Emitted
    {
        if ($expr instanceof TypeOfExpr) {
            $resolved = $this->resolveType($expr->type);
            if ($resolved->isClass()) {
                return Emitted::value($this->classRef((string) $resolved->class) . '::class', Type::string());
            }
        }

        return Emitted::value($this->wrap($type, Prec::ATOM) . '->phpName()', Type::string()->withNullable($type->type->nullable));
    }

    /** @param list<ParameterSymbol> $params "Program.Sq(int)" */
    private function signature(string $name, array $params): string
    {
        return $name . '(' . ParameterSymbol::describeTypes($params) . ')';
    }

    /** Func<int, string> / Action<int> for a closure type. */
    private function delegateName(Type $closure): string
    {
        return $closure->args === [] ? 'Action' : $closure->delegateName();
    }

    /**
     * string.Join(separator: ",", values: words): a named argument of a params parameter, which PHP cannot pass by name,
     * puts the arguments in the order of the parameters (when that changes nothing: they have no side effects).
     *
     * @param list<Argument> $args
     * @param list<ParameterSymbol> $params
     * @return list<Argument>
     */
    private function positionalForParams(array $args, array $params): array
    {
        $last = $params === [] ? null : $params[count($params) - 1];
        if ($last?->modifier !== 'params' || array_filter($args, static fn (Argument $a): bool => $a->name === $last->name) === []) {
            return $args;
        }
        $simple = static function (Expr $e) use (&$simple): bool {
            return match (true) {
                $e instanceof \SharpPhp\Syntax\LiteralExpr, $e instanceof NameExpr, $e instanceof LambdaExpr => true,
                $e instanceof MemberAccessExpr => $simple($e->target),
                $e instanceof \SharpPhp\Syntax\ArrayCreationExpr => array_filter($e->elements ?? [], static fn (Expr $x): bool => !$simple($x)) === [],
                $e instanceof \SharpPhp\Syntax\CollectionExpr => array_filter($e->elements, static fn (Expr $x): bool => !$simple($x)) === [],
                default => false,
            };
        };
        $byPosition = [];
        foreach ($args as $i => $arg) {
            $position = $i;
            if ($arg->name !== null) {
                $position = null;
                foreach ($params as $p => $param) {
                    $position = $param->name === $arg->name ? $p : $position;
                }
            }
            if ($position === null || isset($byPosition[$position]) || !$simple($arg->value)) {
                return $args;
            }
            $byPosition[$position] = (new Argument(null, $arg->modifier, $arg->value, $arg->text))->at($arg);
        }
        ksort($byPosition);

        return array_keys($byPosition) === range(0, count($byPosition) - 1) ? array_values($byPosition) : $args;
    }

    /**
     * @param list<Argument> $args
     * @param list<ParameterSymbol> $params
     * @param array<string, Type> $subst
     * @param bool $phpCode the callee is PHP code (not SharpPHP's): a System.Type for an untyped parameter
     *                      goes as the PHP class name too (Laravel's hasMany(Comment::class), app(...))
     * @param list<string> $infer type parameters that each argument may tell, for the lambdas after it
     * @return array{0: string, 1: array<int, Emitted>}
     */
    private function arguments(array $args, array $params, array $subst = [], ?Type $elementHint = null, bool $runtime = false, bool $phpCode = false, array $infer = []): array
    {
        $args = $this->positionalForParams($args, $params);
        $codes = [];
        $values = [];
        $outDefaults = [];
        $last = $params !== [] ? $params[array_key_last($params)] : null;
        $inferred = $subst;

        foreach ($args as $i => $arg) {
            $param = null;
            if ($arg->name !== null) {
                foreach ($params as $candidate) {
                    if ($candidate->name === $arg->name) {
                        $param = $candidate;
                    }
                }
            } else {
                $param = $params[$i] ?? ($last?->modifier === 'params' ? $last : null);
            }

            // C#'s CS1620 and CS1615: ref and out are written at the call as the parameter declares them
            // (see SymbolTable::csharpModifier() for the runtime's parameters).
            if ($param !== null && !$phpCode) {
                $byReference = in_array($param->modifier, ['ref', 'out'], true);
                $passed = in_array($arg->modifier, ['ref', 'out'], true);
                if ($byReference && (!$passed || $arg->modifier !== $param->modifier)) {
                    throw $this->error('SP1620', 'Argument ' . ($i + 1) . " must be passed with the '{$param->modifier}' keyword", $arg->value);
                }
                if (!$byReference && $passed) {
                    throw $this->error('SP1615', 'Argument ' . ($i + 1) . " may not be passed with the '{$arg->modifier}' keyword", $arg->value);
                }
            }
            $expected = $param === null ? null : $param->type->substitute($param->type->kind === 'closure' ? $inferred : $subst);
            $declared = $param === null ? null : ($param->modifier === 'params' ? $param->type->element() : $param->type);
            $collection = $expected;
            if ($param?->modifier === 'params' && $expected !== null && !$runtime && ($expected->kind === 'array' || $expected->kind === 'iterable' || $this->conversions->collectionName($expected) !== null)) {
                $expected = $this->elementTypeOf($expected);
            } elseif ($param?->modifier === 'params' && $expected?->kind === 'array') {
                $expected = $expected->element();
            }
            if ($arg->value instanceof LambdaExpr && $elementHint !== null && count($arg->value->params) === 1
                && ($expected === null || $expected->kind !== 'closure' || $expected->args === [] || $expected->args[0]->isUnknown())) {
                $expected = Type::closure([$elementHint, $expected?->closureReturn() ?? Type::mixed()]);
            }

            if ($arg->value instanceof DeclarationExpr) {
                $declType = $arg->value->type !== null
                    ? $this->resolveType($arg->value->type)
                    : ($expected?->withNullable(false) ?? Type::mixed());
                $this->declareLocal($arg->value->name, $declType, $arg->value);
                $value = Emitted::value('$' . $arg->value->name, $declType);
            } elseif ($arg->modifier === 'out' && $arg->value instanceof NameExpr && $arg->value->name === '_' && $this->scope->lookup('_') === null) {
                // out _: a discard; PHP passes a variable by reference, so a fresh one nobody reads.
                $value = Emitted::value($this->currentFunction()->temp('discard'), $expected ?? Type::mixed());
            } elseif ($arg->modifier === 'ref' || $arg->modifier === 'out') {
                $value = $this->place($arg->value, reference: true);
                if ($value->setter !== null) {
                    throw $this->error('SP0206', 'A property or indexer may not be passed as an out or ref parameter', $arg->value);
                }
                if ($arg->modifier === 'out') {
                    $this->markAssigned($arg->value);
                } elseif ($arg->value instanceof NameExpr) {
                    $this->requireAssigned($arg->value->name, $arg->value);
                }
            } else {
                $hint = $this->delegateHint;
                $this->delegateHint = match (true) {
                    $expected?->kind === 'closure' && $expected->args !== [] && !$expected->args[0]->isUnknown() => $expected,
                    $elementHint !== null && ($arg->value instanceof NameExpr || $arg->value instanceof MemberAccessExpr) => Type::closure([$elementHint, Type::mixed()]),
                    default => $expected?->kind === 'closure' && $expected->args !== [] ? $expected : null,
                };
                try {
                    $value = $this->expr($arg->value, $expected);
                } finally {
                    $this->delegateHint = $hint;
                }
                // typeof(Comment) where PHP takes a class name: C# has no conversion from Type to string, so
                // a string parameter can only mean that; an untyped one of PHP code too.
                if ($this->isSystemType($value->type) && ($expected?->isString() === true || ($phpCode && ($expected === null || $expected->isUnknown())))) {
                    $value = $this->phpClassName($value, $arg->value);
                }
                // view("posts", new Dictionary<...> { ... }): an untyped parameter of PHP code takes a PHP array.
                if ($phpCode && ($expected === null || $expected->isUnknown()) && $arg->modifier === null
                    && $this->conversions->collectionName($value->type) !== null) {
                    $value = Emitted::value($this->runtime('Interop') . '::toArray(' . $value->code . ')', Type::phpArray($this->elementTypeOf($value->type)));
                }
                // string.Format("{0}", 0.1 + 0.2), sb.Append(price): a number the method writes as text keeps
                // its C# type, which a PHP float does not know.
                if ($runtime && $param?->typedNumbers !== null) {
                    $value = $this->typedNumbers($value, $param->typedNumbers === 'elements', $param->modifier === 'params');
                }
                // Sum(numbers) for Sum(params int[] xs): an array passed alone is the params array itself.
                $isParamsArray = $param?->modifier === 'params' && $arg->name === null && $value->type->kind === 'array'
                    && count($args) === count($params) && $i === count($params) - 1;
                // Total(list) of Total(params List<int> xs).
                $isParamsCollection = !$isParamsArray && !$runtime && $param?->modifier === 'params' && $arg->name === null && $collection !== null && !$collection->isArray()
                    && count($args) === count($params) && $i === count($params) - 1 && $this->conversions->isStandardImplicit($value->type, $collection) && !$value->type->isNull();
                if ($isParamsCollection) {
                    $value = Emitted::value('...' . $this->wrap($value, Prec::UNARY), Type::phpArray($expected));
                } elseif ($isParamsArray) {
                    // text.Trim(chars): the runtime library takes chars as one-character strings.
                    $element = $runtime && $expected?->isString() === true && $value->type->element()->isChar() ? Type::char() : ($expected ?? Type::mixed());
                    $array = $this->converted($value, $value->type->isPhpArray() ? Type::phpArray($element) : Type::array($element), $arg->value, $i + 1, $runtime);
                    $value = Emitted::value('...' . $this->itemsOf($array), Type::phpArray($element));
                } elseif ($expected !== null) {
                    // A delegate's type arguments come from a lambda or a method, not from a number: C#'s CS0411.
                    if ($declared?->kind === 'closure' && $this->mentions($declared, $infer) && !$value->type->isUnknown() && !in_array($value->type->kind, ['closure', 'null', 'typeparam'], true)) {
                        throw $this->error('SP0411', 'The type arguments for the method cannot be inferred from the usage. Try specifying the type arguments explicitly.', $arg->value);
                    }
                    if ($infer !== [] && $declared !== null && $declared->args !== [] && $declared->kind !== 'closure') {
                        // IEnumerable<KeyValuePair<K, V>>: K and V are what the argument says.
                        $known = $subst;
                        $this->inferTypeArguments($declared, $value->type, $infer, $known);
                        $expected = $declared->substitute($known);
                    }
                    $value = $this->converted($value, $expected, $arg->value, $i + 1, $runtime);
                }
                if ($param?->numeric) {
                    $value = $this->charToInt($value);
                }
                if ($expected === null) {
                    $value = $this->copied($value);
                }
            }
            if (!$phpCode && $expected !== null && in_array($arg->modifier, ['out', 'ref'], true) && !$this->mentions($expected, $infer) && !$this->samePlace($value->type, $expected)) {
                throw $this->error('SP1503', 'Argument ' . ($i + 1) . ": cannot convert from '{$arg->modifier} {$value->type->describe()}' to '{$arg->modifier} {$expected->describe()}'", $arg->value);
            }
            // d.TryGetValue(key, out p): p is a copy of the struct in the dictionary.
            if ($runtime && $arg->modifier === 'out' && !$value->type->nullable && $this->isMutableStruct($value->type) && str_starts_with($value->code, '$')) {
                $outDefaults[] = [$value->code, 'copy:' . $this->defaultValue($value->type)->code];
            }

            // A value-type out variable of a runtime method gets its default when the method leaves it
            // null (TryGetValue of a missing key gives 0, as in C#).
            if ($runtime && $arg->modifier === 'out' && !$value->type->nullable && $this->isValueType($value->type) && !$this->isMutableStruct($value->type) && str_starts_with($value->code, '$')) {
                $outDefaults[] = [$value->code, $this->defaultValue($value->type->withNullable(false))->code];
            }

            // A method of the runtime library takes the PHP array in a C# array, or any sequence.
            $code = match (true) {
                !$runtime || !$value->type->isArray() || $arg->modifier !== null => $value->code,
                $param?->rawArray === true => $this->itemsOf($value),
                $value->items !== null && $expected?->kind === 'iterable' => $value->items,
                default => $value->code,
            };
            $values[$i] = $value;
            $codes[] = ($arg->name !== null ? ($param->phpName ?? $arg->name) . ': ' : '') . $code;
            if ($infer !== [] && $param !== null) {
                $this->inferTypeArguments($param->modifier === 'params' && $value->type->kind !== 'array' ? $param->type->element() : $param->type, $value->type, $infer, $inferred);
            }
        }
        // [CallerMemberName], [CallerLineNumber], [CallerFilePath], [CallerArgumentExpression("x")] of
        // the parameters the call leaves out: what C# passes there.
        $positional = count(array_filter($args, static fn ($a): bool => $a->name === null));
        $named = array_values(array_filter(array_map(static fn ($a): ?string => $a->name, $args)));
        foreach ($params as $j => $param) {
            if ($param->callerInfo === null || $j < $positional || in_array($param->name, $named, true)) {
                continue; // no caller info, or the call passes the parameter
            }
            [$kind, $of] = $param->callerInfo;
            $value = match ($kind) {
                'MemberName' => self::phpString($this->fn?->root()->memberName ?? ''),
                'LineNumber' => (string) $this->callerLine,
                'FilePath' => self::phpString($this->file->path),
                default => null,
            };
            if ($kind === 'ArgumentExpression' && $of !== null) {
                foreach ($params as $k => $candidate) {
                    if ($candidate->name === $of) {
                        $given = array_values(array_filter($args, static fn ($a): bool => $a->name === $of))[0] ?? ($args[$k] ?? null);
                        $value = $given?->text !== null ? self::phpString($given->text) : null;
                    }
                }
            }
            if ($value !== null) {
                $codes[] = $param->name . ': ' . $value;
            }
        }
        $this->lastOutDefaults = $outDefaults;

        return [implode(', ', $codes), $values];
    }

    /** Whether a variable of one type can be passed to a ref or out parameter of another: only of the same. */
    private function samePlace(Type $variable, Type $parameter): bool
    {
        if ($variable->kind === $parameter->kind && $variable->isNumeric() && in_array(Type::UNSIZED, [$variable->param, $parameter->param], true)) {
            return true; // a number of PHP code
        }
        if (in_array($variable->kind, ['string', 'char'], true) && in_array($parameter->kind, ['string', 'char'], true)) {
            return $variable->kind === $parameter->kind || $parameter->kind === 'string';
        }
        $same = static fn (Type $t): Type => $t->withNullable(false);

        return $this->conversions->argumentConverts($same($variable), $same($parameter), null);
    }

    /**
     * C#'s constraints of type parameters, for the type arguments of a call or a constructed type:
     * CS0452 (class), CS0453 (struct), CS0310 (new()), CS0311 and CS0315 (a type to convert to).
     * Arguments whose types are not known (object, type parameters, PHP values) are not checked.
     *
     * @param array<string, list<string|Type>> $constraints
     * @param array<string, Type> $subst the type arguments by type parameter
     */
    private function requireConstraints(array $constraints, array $subst, string $what, Node $at): void
    {
        foreach ($constraints as $param => $list) {
            $argument = $subst[$param] ?? null;
            if ($argument === null || $argument->isUnknown() || $argument->kind === 'typeparam') {
                continue;
            }
            $kind = $this->operandKind($argument);
            $valueType = in_array($kind, ['number', 'bool', 'char', 'enum', 'struct'], true);
            $name = $argument->describe();
            foreach ($list as $constraint) {
                if ($constraint === 'class' && ($valueType || ($argument->nullable && $argument->isValueType()))) {
                    throw $this->error('SP0452', "The type '$name' must be a reference type in order to use it as parameter '$param' in the generic type or method '$what'", $at);
                }
                if ($constraint === 'struct' && $kind !== null && (!$valueType || $argument->nullable)) {
                    throw $this->error('SP0453', "The type '$name' must be a non-nullable value type in order to use it as parameter '$param' in the generic type or method '$what'", $at);
                }
                if ($constraint === 'new()' && !$valueType && $kind !== null) {
                    $symbol = $kind === 'class' ? $this->symbolForType($argument) : null;
                    $parameterless = $symbol !== null && !$symbol->isAbstract && !$symbol->isInterface()
                        && (($symbol->constructorParams ?? []) === []) && in_array($symbol->constructorVisibility ?? 'public', ['public'], true);
                    if (!$parameterless && !($symbol !== null && $symbol->external && !self::isRuntimeLibrary($symbol))) {
                        throw $this->error('SP0310', "'$name' must be a non-abstract type with a public parameterless constructor in order to use it as parameter '$param' in the generic type or method '$what'", $at);
                    }
                }
                if ($constraint instanceof Type && $kind !== null) {
                    $target = $constraint->substitute($subst);
                    if (!$target->isUnknown() && $target->kind !== 'typeparam' && !$this->conversions->isImplicit($argument, $target) && !$this->conversions->meetsNumeric($argument, $target)) {
                        $conversion = $valueType ? 'boxing conversion' : 'implicit reference conversion';
                        throw $this->error($valueType ? 'SP0315' : 'SP0311', "The type '$name' cannot be used as type parameter '$param' in the generic type or method '$what'. There is no $conversion from '$name' to '{$target->describe()}'.", $at);
                    }
                }
            }
        }
    }

    /** The line of the call whose arguments are being compiled, for [CallerLineNumber]. */
    private int $callerLine = 0;

    /**
     * A double, float or decimal argument of a parameter that writes it as text (see
     * ParameterSymbol::$typedNumbers): its text, or for composite format arguments ($formatArguments)
     * a TypedNumber; with $elements, a sequence of them as a list of their texts.
     */
    private function typedNumbers(Emitted $value, bool $elements, bool $formatArguments): Emitted
    {
        $type = static fn (Type $t): ?string => $t->kind !== 'float' ? null : match ($t->floatingName()) {
            'float' => 'float',
            'decimal' => 'decimal',
            default => 'double',
        };
        $class = $this->runtime('TypedNumber');
        $own = $type($value->type);
        // "{0:X}" of an sbyte, a short, a long or a ulong writes the bits of its type ((sbyte)-1 is FF).
        if ($formatArguments && !$elements && $value->type->isInt() && in_array($value->type->integralName(), ['sbyte', 'short', 'long', 'ulong'], true)) {
            return Emitted::value("new $class({$value->code}, '{$value->type->integralName()}')", Type::mixed());
        }
        if ($own !== null) {
            return $formatArguments && !$elements
                ? Emitted::value("new $class({$value->code}, '$own')", Type::mixed())
                : $this->asString($value);
        }
        if ($elements && $value->type->kind !== 'string' && ($value->type->kind === 'array' || $value->type->kind === 'iterable' || $this->conversions->collectionName($value->type) !== null)) {
            $of = $type($this->elementTypeOf($value->type));
            if ($of !== null) {
                return new Emitted("$class::texts(" . ($value->items ?? $value->code) . ", '$of')", Type::iterable(Type::string()));
            }
        }

        return $value;
    }

    /** @var list<array{0: string, 1: string}> the out variables of the last arguments() and their defaults */
    private array $lastOutDefaults = [];

    /**
     * LINQ's Min, Max, MinBy, MaxBy, Average and Sum, as .NET computes them: of a non-nullable value type they throw
     * for no elements (the runtime gives null), and a Sum of ints or longs is checked for overflow.
     *
     * @param array<int, Emitted> $values
     */
    private function linqAggregate(MemberSymbol $member, Emitted $call, ?Type $element, array $values): Emitted
    {
        $byKey = in_array($member->name, ['MinBy', 'MaxBy'], true);
        if ((!$byKey && !in_array($member->name, ['Min', 'Max', 'Average', 'Sum'], true)) || $member->owner->fqn !== Names::RUNTIME_NAMESPACE . '\\System\\Linq\\Enumerable') {
            return $call;
        }
        $last = end($values);
        $aggregated = !$byKey && $last !== false && $last->type->kind === 'closure' ? $last->type->closureReturn() : $element;
        if ($aggregated === null || $aggregated->isUnknown()) {
            return $call;
        }
        $enumerable = $this->runtime('System\\Linq\\Enumerable');
        if ($aggregated->isDecimal() && in_array($member->name, ['Sum', 'Average'], true)) {
            // (An empty sum is the number 0 to the runtime library.)
            $decimal = $this->classRef(Type::DECIMAL_CLASS);

            return $member->name === 'Sum'
                ? Emitted::value("$decimal::from({$call->code})", Type::decimal())
                : ($aggregated->nullable ? Emitted::value($call->code, Type::decimal()->withNullable()) : Emitted::value("$enumerable::required({$call->code})", Type::decimal()));
        }
        if ($member->name === 'Sum') {
            $integral = $aggregated->isInt() && in_array($aggregated->integralName(), ['int', 'long'], true) ? $aggregated->integralName() : null;

            return $integral === null ? $call : Emitted::value("$enumerable::checkedSum({$call->code}, '$integral')", Type::integral($integral));
        }
        // The average of floats is a float, of decimals a decimal, of everything else a double.
        $type = $member->name === 'Average' && $aggregated->kind !== 'float' ? Type::float() : $aggregated;
        if ($aggregated->nullable || !$this->isValueType($aggregated)) {
            return Emitted::value($call->code, $type->withNullable());
        }

        return Emitted::value("$enumerable::required({$call->code})", $type->withNullable(false));
    }

    /** The call, then each value-type out variable it left null set to its default (see arguments()). */
    private function withOutDefaults(Emitted $call): Emitted
    {
        $outs = $this->lastOutDefaults;
        $this->lastOutDefaults = [];
        if ($outs === []) {
            return $call;
        }
        $code = $call->code;
        foreach ($outs as [$variable, $default]) {
            $code = str_starts_with($default, 'copy:')
                ? $this->runtime('Op') . "::outCopy($code, $variable, " . substr($default, 5) . ')'
                : $this->runtime('Op') . "::outDefault($code, $variable, $default)";
        }

        return Emitted::value($code, $call->type);
    }

    // ------------------------------------------------------------------
    // Indexers
    // ------------------------------------------------------------------

    /**
     * Writing an element of a local array (names[0] = x, grid[i][j]++, out counts[i]) changes the
     * variable itself, as PHP arrays are values. A lambda that does it captures the variable by
     * reference, like one that assigns it; otherwise it would change its own copy, while a C# array
     * is one object that the lambda and the method share.
     */
    private function captureWrittenArray(ElementAccessExpr $e): void
    {
        $root = $e->target;
        while ($root instanceof ElementAccessExpr) {
            $root = $root->target;
        }
        if (!$root instanceof NameExpr) {
            return; // an element of a property or of a call result: an object holds it, nothing to capture
        }
        $local = $this->scope->lookup($root->name);
        if ($local === null || $local[0]->kind !== 'array') {
            return; // collections (List<T>, Dictionary) are objects, shared by the lambda already
        }
        foreach ($local[1] as $lambda) {
            $lambda->capture($root->name, true);
        }
    }

    private function isList(Type $type): bool
    {
        return ($type->kind === 'class' && strcasecmp((string) $type->class, Names::RUNTIME_NAMESPACE . '\\System\\Collections\\Generic\\List_') === 0)
            || ($type->kind === 'iterable' && $type->isCollection('IList'));
    }

    /** a[range]: part of an array, a string, a list, a span, or of a class with a length and Slice(start, length). */
    private function partOf(ElementAccessExpr $e, Emitted $target, Emitted $range): Emitted
    {
        $t = $target->type;
        $symbol = $t->isClass() ? $this->symbolForType($t) : null;
        $slice = $symbol !== null ? $this->findMethod($symbol, 'Slice') ?? $this->findMethod($symbol, 'GetRange') : null;
        if (!$t->isString() && (!$t->isArray() || $t->rank() > 1) && ($slice === null || $this->lengthMember($symbol) === null)) {
            throw $this->error('SP1503', "Argument 1: cannot convert from 'System.Range' to 'int'", $e);
        }
        $type = $slice === null ? $t->withNullable(false) : $slice->type->substitute($symbol->substitutionFor($t));

        return $this->nullSafe($target, $e->nullConditional, fn (string $c): string => $this->runtime('Op') . "::part($c, {$range->code})", $type);
    }

    /** The property that says how many elements objects of the class have: an index from the end is counted with it. */
    private function lengthMember(?TypeSymbol $symbol): ?MemberSymbol
    {
        if ($symbol === null) {
            return null;
        }
        foreach (['Length', 'Count'] as $name) {
            $member = $this->symbols->findMember($symbol, $name);
            if ($member !== null && !$member->isStatic && $member->kind !== 'method' && $member->type->isInt()) {
                return $member;
            }
        }

        return null;
    }

    /** x[^1] and x[i] of an Index: x[x.Length - 1] of what has a length, when no indexer takes an Index. */
    private function countedIndex(ElementAccessExpr $e, Emitted $target): ?ElementAccessExpr
    {
        $index = $e->indexes[0];
        $fromEnd = $index instanceof UnaryExpr && $index->operator === '^';
        $symbol = $target->type->isClass() ? $this->symbolForType($target->type) : null;
        $length = $this->lengthMember($symbol);
        $isIndex = static fn (Type $t): bool => $t->isClass() && $t->class === Names::RUNTIME_NAMESPACE . '\\System\\Index';
        if ($fromEnd && ($symbol === null || $length === null || $this->isList($target->type))) {
            return null;
        }
        foreach ($symbol !== null && $length !== null ? $this->indexersOf($symbol) : [] as $indexer) {
            if ($isIndex($indexer['member']->params[0]->type)) {
                return null;
            }
        }
        if (!$fromEnd && ($index instanceof \SharpPhp\Syntax\LiteralExpr || $index instanceof \SharpPhp\CodeGen\EmittedExpr || !$isIndex($this->trial(fn (): Emitted => $this->expr($index))->type))) {
            return null;
        }
        // arr.AsSpan()[^1]: the value is taken once, into a temporary, which the count reads.
        $taken = null;
        if (!$target->isRepeatablePath()) {
            if ($this->fn === null) {
                throw $this->error('SP1010', 'An element counted from the end (^1) is taken of a variable, field or property only', $e);
            }
            $temp = $this->fn->temp('end');
            $taken = Emitted::value("($temp = {$target->code})", $target->type);
            $target = Emitted::value($temp, $target->type);
        }
        if ($target->type->isString() || $target->type->kind === 'array' || $this->isList($target->type)) {
            $count = ($target->type->isString() ? '\\mb_strlen(' : '\\count(') . ($target->type->isArray() ? $this->itemsOf($target) : $target->code) . ')';
        } elseif ($length !== null) {
            $count = $this->wrap($target, Prec::ATOM) . '->' . $length->name;
        } else {
            return null;
        }
        $code = $fromEnd ? "$count - " . $this->wrap($this->convert($index->operand, Type::int()), Prec::ADD + 1) : $this->wrap($this->expr($index), Prec::ATOM) . "->getOffset($count)";
        $value = Emitted::value($code, Type::int(), $fromEnd ? Prec::ADD : Prec::ATOM);
        $source = $taken !== null ? (new \SharpPhp\CodeGen\EmittedExpr($taken))->at($e->target) : $e->target;

        return (new ElementAccessExpr($source, [(new \SharpPhp\CodeGen\EmittedExpr($value))->at($index)], $e->nullConditional))->at($e);
    }

    /** a[1..^1] of an array or a string (a copy of the part), as Op::slice(). */
    private function rangeAccess(ElementAccessExpr $e, RangeExpr $range, Emitted $target, bool $write): Emitted
    {
        $t = $target->type;
        $direct = !$write && ($t->isString() || $t->kind === 'array');
        foreach ($direct ? [$range->start, $range->end] : [] as $bound) {
            $isIndex = $bound !== null && !($bound instanceof UnaryExpr && $bound->operator === '^') && $this->trial(fn (): Emitted => $this->expr($bound))->type->class === Names::RUNTIME_NAMESPACE . '\\System\\Index';
            $direct = $direct && !$isIndex;
        }
        if (!$write && !$direct) {
            return $this->partOf($e, $target, $this->rangeValue($range));
        }
        if ($write || (!$t->isString() && $t->kind !== 'array')) {
            throw $this->error($write ? 'SP0131' : 'SP1503', $write ? 'The left-hand side of an assignment must be a variable, property or indexer' : "Argument 1: cannot convert from 'System.Range' to 'int'", $e);
        }
        $bounds = [];
        foreach ([$range->start, $range->end] as $bound) {
            $fromEnd = $bound instanceof UnaryExpr && $bound->operator === '^';
            $bounds[] = $bound === null ? 'null' : $this->convert($fromEnd ? $bound->operand : $bound, Type::int())->code;
            $bounds[] = $fromEnd ? 'true' : 'false';
        }
        if ($t->isArray() && $t->rank() > 1) {
            throw $this->error('SP0022', 'Wrong number of indices inside []; expected ' . $t->rank(), $e);
        }
        $code = fn (string $c): string => $this->runtime('Op') . '::slice(' . ($c === $target->code ? $this->itemsOf($target) : ($t->isArray() ? "{$c}->items" : $c)) . ', ' . implode(', ', $bounds) . ')';
        if ($t->isArray() && !$e->nullConditional) {
            return $this->newArray($code($target->code), $t->element());
        }
        if ($t->isArray()) {
            return $this->nullSafe($target, true, fn (string $c): string => $this->newArray($code($c), $t->element())->code, $t->withNullable(false));
        }

        return $this->nullSafe($target, $e->nullConditional, $code, $t->withNullable(false));
    }

    /**
     * The indexers a type of the project declares (or inherits), as overloads: the getter and the setter of each.
     *
     * @return list<array{member: MemberSymbol, get: ?MemberSymbol, set: ?MemberSymbol}>
     */
    private function indexersOf(?TypeSymbol $symbol): array
    {
        if ($symbol === null) {
            return [];
        }
        $indexers = [];
        foreach (['get_Item', 'set_Item'] as $name) {
            foreach ($this->signatures->methods($symbol, $name) as $method) {
                $params = $name === 'get_Item' ? $method->params : array_slice($method->params, 0, -1);
                $type = $name === 'get_Item' ? $method->type : $method->params[count($method->params) - 1]->type;
                $member = new MemberSymbol('method', 'this[]', false, $type, $method->owner, $params);
                $key = $this->signatures->of($member);
                $indexers[$key] ??= ['member' => $member, 'get' => null, 'set' => null];
                $indexers[$key][$name === 'get_Item' ? 'get' : 'set'] = $method;
            }
        }

        return array_values($indexers);
    }

    /** A member of an interface that the class implements explicitly, or not at all (a default implementation): CS1061. */
    private function onlyInInterface(MemberSymbol $member, TypeSymbol $symbol, Type $type): bool
    {
        return $member->owner->isInterface() && !$member->owner->external && !$symbol->isInterface() && $type->kind !== 'typeparam' && !$symbol->external;
    }

    private function arrayMethod(string $name): ?MemberSymbol
    {
        $array = $this->symbols->find(Type::ARRAY_CLASS);
        $method = $array !== null ? $this->findMethod($array, $name) : null;

        return $method !== null && !$method->isStatic && in_array($name, ['Clone', 'CopyTo', 'GetLength', 'GetLongLength', 'GetLowerBound', 'GetUpperBound', 'GetValue', 'SetValue', 'AsSpan', 'AsMemory'], true) ? $method : null;
    }

    /** A C# array that a method of the runtime library returns as a PHP array. */
    private function arrayResult(MemberSymbol $member, Emitted $result): Emitted
    {
        if (!$member->rawArray || !$result->type->isArray()) {
            return $result;
        }
        if (!$result->type->nullable) {
            return $this->newArray($result->code, $result->type->element());
        }
        $spec = $this->arraySpec($result->type->element());

        return Emitted::value($this->classRef(Type::ARRAY_CLASS) . "::of({$result->code}" . ($spec !== null ? ", $spec" : '') . ')', $result->type);
    }

    /**
     * An element of a C# array: $a->items[$i], grid[x, y] as $grid->items[$grid->at($x, $y)]. A C# array has a fixed
     * length, so writing outside it throws IndexOutOfRangeException, while PHP would add the element (a read outside
     * it already throws, through the error handler): the index is checked, $a->items[Op::index($a->items, $i)] = ...
     *
     * @param list<Emitted> $indexes
     */
    private function arrayElement(ElementAccessExpr $e, Emitted $target, array $indexes, bool $write): Emitted
    {
        $this->elementReceiver = $target->type;
        $type = $target->type->element();
        $multi = $target->type->rank() > 1;
        $codes = implode(', ', array_map(static fn (Emitted $i): string => $i->code, $indexes));
        if ($e->nullConditional) {
            return $this->nullSafe($target, true, fn (string $c): string => $multi ? "{$c}->items[{$c}->at($codes)]" : "{$c}->items[$codes]", $type);
        }
        if (!$multi && (!$write || isset($this->safeIndexes[$target->code . "[$codes]"]))) {
            return Emitted::value($this->itemsOf($target) . "[$codes]", $type);
        }
        $array = $this->wrap($target, Prec::ATOM);
        $again = $array;
        if (!$target->isRepeatablePath()) {
            $again = $this->temp($e);
            // (PHP writes through a call's result, not through an assignment's.)
            $array = $this->runtime('Op') . "::first($again = {$target->code})";
        }

        // object[] o = new string[1]; o[0] = 5: an ArrayTypeMismatchException, as an array of a reference type may be
        // one of a more derived type.
        $symbol = $type->isClass() ? $this->symbolForType($type) : null;
        $covariant = !$multi && ($type->kind === 'mixed' || ($symbol !== null && !$symbol->isSealed && !$symbol->isStruct && !$symbol->isEnum() && !$type->isTuple()));
        if ($covariant) {
            return new Emitted("{$array}->items[" . $this->runtime('Op') . "::index({$again}->items, $codes)]", $type, setter: "{$array}->store($codes, ");
        }

        return Emitted::value($multi ? "{$array}->items[{$again}->at($codes)]" : "{$array}->items[" . $this->runtime('Op') . "::index({$again}->items, $codes)]", $type);
    }

    private function requireAccessor(MemberSymbol $accessor, ?MemberSymbol $other, string $shown, string $kind, Node $at): void
    {
        if (!$this->access->canAccess($this->class, $accessor->owner, $accessor->visibility)) {
            throw $other !== null && $this->access->canAccess($this->class, $other->owner, $other->visibility)
                ? $this->error($kind === 'get' ? 'SP0271' : 'SP0272', "The property or indexer '$shown' cannot be used in this context because the $kind accessor is inaccessible", $at)
                : $this->error('SP0122', "'$shown' is inaccessible due to its protection level", $at);
        }
    }

    /** p.X of a Point? p: CS1061, the value is p.Value.X. */
    private function requireNotNullableStruct(Type $type, TypeSymbol $symbol, string $name, bool $nullConditional, Node $at): void
    {
        if ($type->nullable && !$nullConditional && $symbol->isStruct && !$symbol->external && !in_array($name, [...self::OBJECT_METHODS, 'GetValueOrDefault', 'HasValue', 'Value'], true)) {
            throw $this->error('SP1061', "'{$type->describe()}' does not contain a definition for '$name' and no accessible extension method '$name' accepting a first argument of type '{$type->describe()}' could be found", $at);
        }
    }

    /** grid[x, y] of a type with indexers: getItem($x, $y), and setItem($x, $y, value) for what is assigned. */
    private function indexerAccess(ElementAccessExpr $e, Emitted $target, bool $write): ?Emitted
    {
        $symbol = $this->symbolForType($target->type);
        $indexers = $this->indexersOf($symbol);
        if ($symbol === null || $indexers === []) {
            return null;
        }
        $args = array_map(static fn (Expr $index): Argument => (new Argument(null, null, $index))->at($index), $e->indexes);
        if (count($args) === 1 && $this->findMethod($symbol, 'offsetGet') !== null) {
            // class Names : List<string> with this[int, string] of its own: names[0] is the list's.
            $index = $this->trial(fn (): ?Emitted => $this->argumentValue($args[0]));
            if ($index !== null && array_filter($indexers, fn (array $i): bool => isset($i['member']->params[0]) && $this->conversions->isImplicit($index->type, $i['member']->params[0]->type)) === []) {
                return null;
            }
        }
        $member = count($indexers) > 1
            ? $this->bestOverload(array_column($indexers, 'member'), $args, 0, $symbol->substitutionFor($target->type), 'this', $e)
            : $indexers[0]['member'];
        $chosen = $indexers[(int) array_search($member, array_column($indexers, 'member'), true)];
        $subst = [];
        foreach ($this->symbols->supertypeArgs($symbol, $target->type->args, $member->owner->fqn) ?? [] as $i => $argument) {
            $subst[$member->owner->typeParams[$i] ?? ''] = $argument;
        }
        $shown = $member->owner->csharpName() . '.this[' . ParameterSymbol::describeTypes($member->params) . ']';
        $this->checkArguments($args, $member->params, 'this', $shown, $e);
        [$code, $values] = $this->arguments($args, $member->params, $subst);
        $type = $member->type->substitute($subst);
        $this->elementReceiver = $target->type;
        $receiver = $target->code === 'parent' ? 'parent' : $this->wrap($target, Prec::ATOM);
        $arrow = $target->code === 'parent' ? '::' : '->';
        if (!$write) {
            $get = $chosen['get'] ?? throw $this->error('SP0154', "The property or indexer '$shown' cannot be used in this context because it lacks the get accessor", $e);
            $this->requireAccessor($get, $chosen['set'], $shown, 'get', $e);

            return $this->nullSafe($target, $e->nullConditional, fn (string $c): string => ($c === $target->code ? $receiver : $c) . $arrow . $get->emittedName() . "($code)", $type);
        }
        $set = $chosen['set'] ?? throw $this->error('SP0200', "Property or indexer '$shown' cannot be assigned to -- it is read only", $e);
        $this->requireAccessor($set, $chosen['get'], $shown, 'set', $e);
        $read = $receiver;
        $readCode = $code;
        if ($this->compoundPlace) {
            // grid[F()] += 1: the setter's call comes first and evaluates the receiver and the indexes, once.
            if ($receiver !== 'parent' && !$target->isSimple()) {
                $read = $this->temp($e);
                $receiver = "($read = {$target->code})";
            }
            $once = [];
            $again = [];
            foreach ($values as $value) {
                $simple = $value->isSimple() || is_numeric($value->code) || preg_match('/^\'[^\'\\\\]*\'$/', $value->code) === 1;
                $temp = $simple ? $value->code : $this->temp($e);
                $once[] = $simple ? $value->code : "$temp = {$value->code}";
                $again[] = $temp;
            }
            $code = implode(', ', $once);
            $readCode = implode(', ', $again);
        }

        return new Emitted(
            $read . $arrow . ($chosen['get']?->emittedName() ?? 'getItem') . "($readCode)",
            $type,
            member: $set,
            setter: $receiver . $arrow . $set->emittedName() . "($code, ",
        );
    }

    /**
     * target[index]: a string's char (`s[i]` => `\mb_substr($s, $i, 1)`, read-only: SP0200), an array or list element
     * (`$a[$i]`), or a class's indexer through ArrayAccess, keyed by its offsetGet() parameter type. Writing ($write)
     * an array element checks the index first (Op::index()), as a C# array does not grow, and makes lambdas capture
     * the array by reference. SP0022 (several indexes), SP0021 (no indexer), SP0200 (read-only), SP0131 (?[] written).
     */
    private function mayBeRange(Expr $index): bool
    {
        $simple = $index instanceof NameExpr || $index instanceof MemberAccessExpr || $index instanceof InvocationExpr;

        return $simple && $this->trial(fn (): Emitted => $this->expr($index))->type->class === Names::RUNTIME_NAMESPACE . '\\System\\Range';
    }

    private function elementAccess(ElementAccessExpr $e, bool $write = false): Emitted
    {
        if ($write && $e->nullConditional) {
            throw $this->error('SP0131', 'The left-hand side of an assignment must be a variable, property or indexer', $e);
        }
        if ($e->target instanceof BaseExpr && $this->class?->baseClass !== null && ($base = $this->symbols->find($this->class->baseClass)) !== null) {
            $inherited = $this->indexerAccess($e, Emitted::value('parent', Type::class($base->fqn, $this->class->supertypeArgs[strtolower($base->fqn)] ?? [])), $write);
            if ($inherited !== null) {
                return $inherited;
            }
        }
        $target = $this->expr($e->target);
        if ($write && $target->type->isPhpArray()) {
            $this->captureWrittenArray($e);
        }
        if (count($e->indexes) === 1) {
            $counted = $this->countedIndex($e, $target);
            if ($counted !== null) {
                return $this->elementAccess($counted, $write);
            }
            $takesRange = array_filter($target->type->isClass() ? $this->indexersOf($this->symbolForType($target->type)) : [], static fn (array $i): bool => $i['member']->params[0]->type->class === Names::RUNTIME_NAMESPACE . '\\System\\Range') !== [];
            if ($e->indexes[0] instanceof RangeExpr && !$takesRange && !($target->type->isArray() && $target->type->rank() > 1)) {
                return $this->rangeAccess($e, $e->indexes[0], $target, $write);
            }
            if (!$write && !$takesRange && $this->mayBeRange($e->indexes[0])) {
                return $this->partOf($e, $target, $this->expr($e->indexes[0]));
            }
        }
        $indexer = $this->indexerAccess($e, $target, $write);
        if ($indexer !== null) {
            return $indexer;
        }
        $t = $target->type;
        if ($t->isArray() && ($t->rank() > 1 || count($e->indexes) !== 1)) {
            if (count($e->indexes) !== $t->rank()) {
                throw $this->error('SP0022', 'Wrong number of indices inside []; expected ' . $t->rank(), $e);
            }

            return $this->arrayElement($e, $target, array_map(fn (Expr $i): Emitted => $this->convert($i, Type::int()), $e->indexes), $write);
        }
        if (count($e->indexes) !== 1) {
            throw $this->error('SP0022', 'Wrong number of indices inside []; expected 1', $e);
        }
        $symbol = $this->symbolForType($t);
        $offsetGet = $symbol !== null ? $this->findMethod($symbol, 'offsetGet') : null;
        $keyType = $offsetGet !== null && isset($offsetGet->params[0])
            ? $offsetGet->params[0]->type->substitute($this->symbols->typeArguments($offsetGet->owner, $t))
            : Type::int();
        if ($symbol !== null && $offsetGet === null && self::isRuntimeLibrary($symbol) && !$this->symbols->isSubtypeOf($symbol->fqn, \ArrayAccess::class)) {
            throw $this->error('SP0021', "Cannot apply indexing with [] to an expression of type '{$t->describe()}'", $e);
        }
        $ending = $e->indexes[0];
        if ($ending instanceof RangeExpr) {
            return $this->rangeAccess($e, $ending, $target, $write);
        }
        if ($ending instanceof UnaryExpr && $ending->operator === '^') {
            // a[^1]: counted from the end.
            $from = $this->convert($ending->operand, Type::int());
            if (!$t->isString() && $t->kind !== 'array' && !$this->isList($t)) {
                throw $this->error('SP1503', "Argument 1: cannot convert from 'System.Index' to '{$keyType->describe()}'", $ending);
            }
            if (!$target->isRepeatablePath()) {
                if ($write) {
                    throw $this->error('SP1010', 'An element counted from the end (^1) can be assigned only in a variable, field or property', $e);
                }

                return Emitted::value($this->runtime('Op') . "::fromEnd({$target->code}, {$from->code})", $t->isString() ? Type::char() : $this->elementTypeOf($t));
            }
            $length = ($t->isString() ? '\\mb_strlen(' : '\\count(') . ($t->isArray() ? $this->itemsOf($target) : $target->code) . ')';
            $index = Emitted::value("$length - " . $this->wrap($from, Prec::ADD + 1), Type::int(), Prec::ADD);
        } else {
            $index = $symbol !== null && self::isRuntimeLibrary($symbol) ? $this->convert($ending, $keyType, 1, true) : $this->expr($ending, $keyType);
            // a[i + 1]: an index that overflowed is outside the array wrapped or not, so it is not wrapped.
            if ($index->lazy !== null && $index->lazy[2] === null && ($t->isString() || $t->kind === 'array')) {
                $index = $index->lazy[0];
            }
        }
        $this->elementReceiver = $t;
        if ($write && $symbol !== null && $this->findMethod($symbol, 'offsetSet')?->isGetOnly === true) {
            throw $this->error('SP0200', "Property or indexer '{$t->describe()}.this[{$keyType->describe()}]' cannot be assigned to -- it is read only", $e);
        }

        if ($t->isString()) {
            if ($write) {
                throw $this->error('SP0200', "Property or indexer 'string.this[int]' cannot be assigned to -- it is read only", $e);
            }

            return $this->nullSafe($target, $e->nullConditional, fn (string $c): string => $this->runtime('System\\String_') . "::at($c, {$index->code})", Type::char());
        }
        if ($t->isNumeric() || $t->isBool() || $t->isChar() || $t->kind === 'closure') {
            throw $this->error('SP0021', "Cannot apply indexing with [] to an expression of type '{$t->describe()}'", $e);
        }

        if ($t->kind === 'iterable') {
            // Only the lists have an indexer; IReadOnlyList's is read-only.
            if (!$t->isCollection('IList') && !$t->isCollection('IReadOnlyList')) {
                throw $this->error('SP0021', "Cannot apply indexing with [] to an expression of type '{$t->describe()}'", $e);
            }
            if ($write && !$t->isCollection('IList')) {
                throw $this->error('SP0200', "Property or indexer '{$t->describe()}.this[int]' cannot be assigned to -- it is read only", $e);
            }
        }

        if ($t->isArray()) {
            return $this->arrayElement($e, $target, [$index], $write);
        }
        if ($write && $t->isClass() && $t->class === Names::RUNTIME_NAMESPACE . '\\System\\ReadOnlySpan') {
            throw $this->error('SP8331', "Cannot assign to property 'this[]' or use it as the right hand side of a ref assignment because it is a readonly variable", $e);
        }
        $type = match (true) {
            $t->kind === 'array', $t->kind === 'iterable' => $t->element(),
            $offsetGet !== null => $offsetGet->type->substitute($this->symbols->typeArguments($offsetGet->owner, $t)),
            default => Type::mixed(),
        };

        return $this->nullSafe(
            $target,
            $e->nullConditional,
            fn (string $c): string => ($c === $target->code ? $this->wrap($target, Prec::ATOM) : $c) . '[' . $index->code . ']',
            $type,
        );
    }
}
