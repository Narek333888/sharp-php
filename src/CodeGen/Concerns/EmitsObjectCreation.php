<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\AnonymousObjectExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\InitializerItem;
use SharpPhp\Syntax\LambdaExpr;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\NewExpr;
use SharpPhp\Syntax\WithExpr;

/**
 * Object creation: new of classes, structs and type parameters, object and collection initializers, required
 * members (CS9035), with expressions of records and anonymous objects.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsObjectCreation
{
    /**
     * new T(...) { ... }: C#'s string constructors, new object(), a completed ValueTask, a delegate made from a
     * method or a lambda, new T() of a type parameter, and an object of a class or struct (creatableClass()) with the
     * constructor overload the arguments choose, the type arguments it keeps, and its initializer; a collection
     * that is made of its elements gets them at once (new List_([1, 2, 3], of: 'int')).
     */
    private function newExpr(NewExpr $e, ?Type $expected): Emitted
    {
        // new string('-', 5), new string(chars): C#'s string constructors.
        if ($e->type !== null && in_array($e->type->name, ['string', 'String', 'System.String'], true) && $e->initializer === null) {
            return $this->newString($e);
        }
        // new object(): a plain object (a lock, a sentinel, a key of a ConditionalWeakTable).
        if ($e->type !== null && in_array($e->type->name, ['object', 'Object', 'System.Object'], true) && $e->type->args === []) {
            if ($e->args !== [] || $e->initializer !== null) {
                throw $this->error('SP1729', "'object' does not contain a constructor that takes " . count($e->args) . ' arguments', $e->type);
            }

            return Emitted::value('new \\stdClass()', Type::object());
        }
        $type = $e->type !== null ? $this->resolveType($e->type) : $expected?->withNullable(false);
        // new ValueTask<int>(5): a completed task.
        if ($e->type !== null && preg_match('/(^|\.)ValueTask$/', $e->type->name) === 1 && $type->class === self::TASK_CLASS) {
            $type = Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Threading\\Tasks\\ValueTask', $type->args);
        }
        // new Transform(Twice), new Action(() => ...): a delegate made from a method or a lambda.
        if ($type !== null && $type->kind === 'closure' && $e->initializer === null) {
            if (count($e->args) !== 1 || $e->args[0]->name !== null || $e->args[0]->modifier !== null) {
                throw $this->error('SP0149', 'Method name expected', $e);
            }

            return $this->convert($e->args[0]->value, $type);
        }
        if ($type !== null && $type->kind === 'typeparam') {
            return $this->newTypeParam($e, $type);
        }
        if ($type === null || !$type->isClass()) {
            throw $this->error('SP8754', $type === null
                ? "There is no target type for 'new()'"
                : "Cannot create an instance of '{$type->display()}'", $e);
        }
        $symbol = $this->creatableClass($e, $type);
        // (C# reports what the constructor call breaks at the type: "Q" of new Q(1, 2).)
        $named = $e->type ?? $e;

        $class = $this->classRef($symbol->fqn);
        $inaccessible = $this->access->constructorViolation($symbol, $this->class);
        if ($inaccessible !== null) {
            throw $this->violation($inaccessible, $named);
        }
        $ctorParams = $this->symbols->constructorParams($symbol);
        $parameterless = array_filter($symbol->constructors, static fn(MemberSymbol $c): bool => $c->params === []) !== [];
        $overload = $symbol->isStruct && $e->args === [] && !$parameterless ? null : $this->constructorOverload($symbol, $e->args, $named, $type);
        if ($overload !== null) {
            $ctorParams = $overload[0]->params;
        }
        if ($ctorParams !== null) {
            $this->recordCall($e->argumentsLine, $e->argumentsColumn, $e->args, $symbol->shortName(), $ctorParams, null, $symbol->substitutionFor($type), $overload[0] ?? $symbol->constructors[0] ?? null, $symbol->constructors);
        }
        if ($symbol->isStruct && $e->args === [] && $ctorParams !== null && $ctorParams !== [] && !$ctorParams[0]->optional) {
            // A struct always has new P(): every field at its default, whatever constructors it declares.
            $this->requireMembers($symbol, null, $e);
            $default = $this->defaultValue($type->withNullable(false));

            return ($e->initializer->items ?? []) === [] || $e->initializer === null
                ? $default
                : $this->initialized($default->code, $type, $symbol, $e->initializer);
        }
        if ($ctorParams !== null) {
            $name = $symbol->displayName();
            $this->checkArguments($e->args, $ctorParams, $name, $this->signature("$name.{$symbol->shortName()}", $ctorParams), $named, constructor: true, runtime: self::isRuntimeLibrary($symbol));
        }
        $this->requireMembers($symbol, $overload[0] ?? $symbol->constructors[0] ?? null, $e);
        $args = $this->constructorArguments($e, $symbol, $type, $ctorParams ?? [], $overload);
        $of = $this->collectionElementSpec($type, $symbol);
        $items = $e->initializer->items ?? [];
        $elementType = $this->elementTypeOf($type);

        // new List<int> { 1, 2, 3 }  =>  new List_([1, 2, 3], of: 'int')
        if ($items !== [] && $args === '' && $of !== null && self::isMadeOfElements($symbol)
            && array_reduce($items, static fn(bool $c, InitializerItem $i): bool => $c && $i->kind === 'element', true)) {
            $elements = array_map(fn(InitializerItem $i): string => $this->convert($i->values[0], $elementType)->code, $items);

            return Emitted::value("new $class([" . implode(', ', $elements) . "], of: $of)", $type);
        }

        // (A callback: array_filter() alone would drop the argument list "0", new Num(0).)
        $argList = implode(', ', array_filter([$args, $of !== null ? "of: $of" : ''], static fn(string $part): bool => $part !== ''));
        $code = "new $class($argList)";
        if ($items === [] || $e->initializer === null) {
            return Emitted::value($code, $type);
        }

        return $this->initialized($code, $type, $symbol, $e->initializer);
    }

    /** new string('-', 5), new string(chars), new string(chars, start, length): C#'s string constructors (SP1729 for others). */
    private function newString(NewExpr $e): Emitted
    {
        $string = $this->runtime('System\\String_');
        [$code, $values] = $this->arguments($e->args, [], runtime: true);
        // new string(span) too: a Span<char> or a ReadOnlySpan<char>.
        $spans = [Names::RUNTIME_NAMESPACE . '\\System\\Span', Names::RUNTIME_NAMESPACE . '\\System\\ReadOnlySpan'];
        $shapes = array_map(static fn(Emitted $v): string => $v->type->isChar() || $v->type->isString() ? 'char' : ($v->type->kind === 'array' ? 'array' : ($v->type->isInt() ? 'int' : (in_array($v->type->class, $spans, true) ? 'span' : '?'))), $values);
        if (!in_array(implode(',', $shapes), ['char,int', 'array', 'array,int,int', 'span'], true)) {
            throw $this->error('SP1729', "'string' does not contain a constructor that takes these arguments (use new string(char c, int count) or new string(char[] value))", $e);
        }

        // An array is passed as it is (the runtime reads a null one as .NET does).
        $code = implode(', ', array_map(static fn(Emitted $v): string => $v->code, $values));

        return Emitted::value("$string::__new($code)", Type::string());
    }

    /**
     * The class that new creates, which must be known (CS0246) and not an interface, an abstract class (CS0144),
     * an enum (CS0144) or a static class (CS0712).
     */
    private function creatableClass(NewExpr $e, Type $type): TypeSymbol
    {
        $symbol = $this->symbols->find((string) $type->class);
        if ($symbol === null) {
            throw $this->error('SP0246', "The type '{$type->display()}' could not be found", $e);
        }
        if ($symbol->isInterface() || $symbol->isAbstract) {
            throw $this->error('SP0144', "Cannot create an instance of the abstract type or interface '{$type->withNullable(false)->display()}'", $e);
        }
        if ($symbol->isEnum()) {
            throw $this->error('SP0144', "Cannot create an instance of the enum type '{$type->withNullable(false)->display()}'", $e);
        }
        if ($symbol->isStatic) {
            throw $this->error('SP0712', "Cannot create an instance of the static class '{$symbol->displayName()}'", $e);
        }

        return $symbol;
    }

    /**
     * The arguments of a constructor call: the arguments, the overload that several constructors of a project class
     * choose (see emitConstructors()), and the type arguments that the class keeps (its reified type parameters).
     *
     * @param list<ParameterSymbol> $ctorParams
     * @param array{0: MemberSymbol, 1: int}|null $overload
     */
    private function constructorArguments(NewExpr $e, TypeSymbol $symbol, Type $type, array $ctorParams, ?array $overload): string
    {
        [$args] = $this->arguments($e->args, $ctorParams, $symbol->substitutionFor($type), runtime: $symbol->external, phpCode: self::isPhpCode($symbol));
        if ($overload !== null && $overload[0]->owner->external) {
            $args .= $this->typeDefault($overload[0], $symbol->substitutionFor($type), $args);
        }
        if ($overload !== null && !$overload[0]->owner->external) {
            $args .= ($args !== '' ? ', ' : '') . "overload: {$overload[1]}";
        }
        foreach ($symbol->external ? [] : $symbol->reified as $param) {
            $index = (int) array_search($param, $symbol->typeParams, true);
            $spec = isset($type->args[$index]) ? $this->typeArgument($type->args[$index]) : null;
            if ($spec !== null) {
                $args .= ($args !== '' ? ', ' : '') . "type$param: $spec";
            }
        }

        return $args;
    }

    /** new T(): the class that T stands for. */
    private function newTypeParam(NewExpr $e, Type $type): Emitted
    {
        $code = $this->reifiedParam((string) $type->param);
        $constraints = $this->class->constraints[(string) $type->param] ?? [];
        for ($fn = $this->fn; $fn !== null; $fn = $fn->parent) {
            array_push($constraints, ...($fn->member->constraints[(string) $type->param] ?? []));
        }
        if (!in_array('new()', $constraints, true) && !in_array('struct', $constraints, true) && !in_array('unmanaged', $constraints, true)) {
            throw $this->error('SP0304', "Cannot create an instance of the variable type '{$type->param}' because it does not have the new() constraint", $e);
        }
        if ($e->args !== []) {
            throw $this->error('SP0417', "'{$type->param}': cannot provide arguments when creating an instance of a variable type", $e);
        }
        if ($code === null) {
            throw $this->error('SP1010', "'new {$type->param}()' is not supported here: what {$type->param} stands for is not known at run time", $e);
        }
        $created = $this->runtime('Op') . "::create($code)";
        $symbol = $this->symbolForType($type);
        if ($e->initializer === null || $e->initializer->items === [] || $symbol === null) {
            return Emitted::value($created, $type);
        }

        return $this->initialized($created, $type, $symbol, $e->initializer);
    }

    /** CS9035: a member declared required that neither the object initializer nor the constructor sets. */
    private function requireMembers(\SharpPhp\Semantics\TypeSymbol $symbol, ?MemberSymbol $constructor, NewExpr $e): void
    {
        foreach ($constructor->attributes ?? [] as $attribute) {
            if ($attribute->is('SetsRequiredMembers')) {
                return;
            }
        }
        $set = array_map(static fn(InitializerItem $item): ?string => $item->kind === 'member' && $item->nested === null ? $item->name : null, $e->initializer->items ?? []);
        foreach ($this->symbols->requiredMembers($symbol) as $member) {
            if (!in_array($member->name, $set, true)) {
                throw $this->error('SP9035', "Required member '{$member->owner->displayName()}.{$member->name}' must be set in the object initializer or attribute constructor.", $e->type ?? $e);
            }
        }
    }

    /**
     * $code (a new object, or a member's value for a nested initializer) with the initializer applied:
     * Op::init(obj, [members]), Op::collect(list, [elements]), Op::addPairs / Op::setIndexes (dictionaries).
     */
    private function initialized(string $code, Type $type, \SharpPhp\Semantics\TypeSymbol $symbol, \SharpPhp\Syntax\Initializer $initializer): Emitted
    {
        $items = $initializer->items;
        $elementType = $this->elementTypeOf($type);
        // new Person { |: the editor completes the members to set there.
        foreach ($items as $i => $item) {
            $value = $item->values[0] ?? null;
            if ($this->model !== null && $item->kind === 'element' && $value instanceof NameExpr && $value->name === \SharpPhp\Compiler\SemanticModel::PLACEHOLDER
                && $type->kind === 'class' && $this->symbols->elementType($type) === null) {
                $this->model->receiver($this->file, $value, 'initializer', $type, $symbol, null, $this->class, $this->ctx);
                unset($items[$i]);
            }
        }
        $items = array_values($items);
        if ($items === []) {
            return Emitted::value($code, $type);
        }
        $kinds = array_unique(array_map(static fn(InitializerItem $i): string => $i->kind, $items));
        if (count($kinds) > 1) {
            // { 1, Capacity = 2 }: with an assignment it is an object initializer, and C# reports its first element.
            $assigns = array_filter($items, static fn(InitializerItem $i): bool => in_array($i->kind, ['member', 'index'], true));
            $element = array_filter($items, static fn(InitializerItem $i): bool => !in_array($i->kind, ['member', 'index'], true));
            throw $this->error('SP0747', 'Invalid initializer member declarator', $assigns !== [] && $element !== [] ? reset($element) : $initializer);
        }
        $op = $this->runtime('Op');
        $kind = $kinds[0];

        if ($kind === 'member') {
            $pairs = [];
            $nested = [];
            foreach ($items as $item) {
                $member = $this->symbols->findMember($symbol, (string) $item->name);
                // (A PHP class may answer any name through __set, a class of the runtime library does not.)
                if ($member === null && (!$symbol->external || self::isRuntimeLibrary($symbol)) && !$this->answersAnyName($symbol, '__set')) {
                    throw $this->error('SP0117', "'{$symbol->displayName()}' does not contain a definition for '{$item->name}'", $item);
                }
                if ($member !== null) {
                    // new Person { Name = name }: Name, for find usages and rename.
                    $this->model?->reference($this->file, $item, (string) $item->name, $member->kind, $member->type, $member);
                    $this->requireAccessible($member, $item);
                    if ($item->nested === null) {
                        $this->requireWritable($member, $item, initializer: true);
                    }
                }
                $memberType = $member !== null ? $member->type->substitute($this->symbols->typeArguments($member->owner, $type)) : Type::mixed();
                if ($item->nested !== null) {
                    // Items = { "a", "b" } adds to the list the member already holds; Address = { City = "X" }
                    // sets members of the object it holds. The member is read, not assigned.
                    $memberSymbol = $this->symbolForType($memberType);
                    if ($memberSymbol === null && $member !== null && $memberType->isValueType()) {
                        $kind = $member->kind === 'field' ? 'field' : 'property';
                        throw $this->error('SP1918', "Members of $kind '{$member->owner->displayName()}.{$member->name}' of type '{$memberType->display()}' cannot be assigned with an object initializer because it is of a value type", $item);
                    }
                    if ($memberSymbol === null) {
                        throw $this->error('SP1918', "Members of '{$item->name}' cannot be initialized with an object or collection initializer: its type '{$memberType->display()}' is not a class", $item);
                    }
                    if ($item->nested->items === []) {
                        continue; // Items = { } does nothing
                    }
                    $value = $this->fn !== null ? $this->fn->temp('member') : '$__member';
                    $applied = $this->initialized($value, $memberType, $memberSymbol, $item->nested);
                    $nested[] = PhpLiteral::string((string) $item->name) . " => fn ($value) => {$applied->code}";
                    continue;
                }
                $pairs[] = PhpLiteral::string((string) $item->name) . ' => ' . $this->convert($item->values[0], $memberType)->code;
            }

            return Emitted::value("$op::init($code, [" . implode(', ', $pairs) . ']' . ($nested !== [] ? ', [' . implode(', ', $nested) . ']' : '') . ')', $type);
        }

        if ($kind !== 'index' && self::isRuntimeLibrary($symbol) && $this->findMethod($symbol, 'Add') === null && $this->extensions->best($type, $this->ctx, 'Add') === []) {
            throw $this->noDefinition($type->display(), 'Add', $items[0]);
        }
        $keyType = $type->args[0] ?? Type::mixed();
        $valueType = $type->args[1] ?? Type::mixed();
        $indexers = $this->indexersOf($symbol);
        if ($kind === 'index' && count($indexers) === 1) {
            $subst = $symbol->substitutionFor($type);
            $keyType = $indexers[0]['member']->params[0]->type->substitute($subst);
            $valueType = $indexers[0]['member']->type->substitute($subst);
        }
        $entries = [];
        foreach ($items as $item) {
            $entries[] = match ($kind) {
                'element' => $this->convert($item->values[0], $elementType)->code,
                'pair' => '[' . implode(', ', array_map(
                    fn(Expr $v, int $i): string => $this->copied($this->expr($v, $i === 0 ? $keyType : $valueType))->code,
                    $item->values,
                    array_keys($item->values),
                )) . ']',
                'index' => '[' . $this->convert($item->key ?? throw new \LogicException('An index initializer has a key'), $keyType)->code . ', ' . $this->convert($item->values[0], $valueType)->code . ']',
                default => throw new \LogicException("Unexpected initializer kind '$kind'"),
            };
        }
        $helper = ['element' => 'collect', 'pair' => 'addPairs', 'index' => 'setIndexes'][$kind];

        return Emitted::value("$op::$helper($code, [" . implode(', ', $entries) . '])', $type);
    }

    /** Runtime collections that are made of the elements of a collection initializer, not filled with Add(). */
    private const MADE_OF_ELEMENTS = ['List_', 'HashSet', 'SortedSet'];

    private static function isMadeOfElements(TypeSymbol $symbol): bool
    {
        $prefix = Names::RUNTIME_NAMESPACE . '\\System\\Collections\\Generic\\';

        return str_starts_with($symbol->fqn, $prefix) && in_array(substr($symbol->fqn, strlen($prefix)), self::MADE_OF_ELEMENTS, true);
    }

    /** "of:" argument for runtime-checked generic collections, or null. */
    private function collectionElementSpec(Type $type, \SharpPhp\Semantics\TypeSymbol $symbol): ?string
    {
        if (!$symbol->takesTypeArguments || $type->args === []) {
            return null;
        }
        $specs = array_map(static fn(Type $t): string => PhpLiteral::string($t->runtimeSpec()), $type->args);

        return count($specs) === 1 ? $specs[0] : '[' . implode(', ', $specs) . ']';
    }

    /** record with { Name = value }: a copy with some members changed (the constructor does not run). */
    private function withExpr(WithExpr $e): Emitted
    {
        $target = $this->expr($e->target);
        if ($target->type->isTuple()) {
            return $this->tupleWith($target, $e);
        }
        $symbol = $this->symbolForType($target->type);
        $anonymous = $target->type->isAnonymous();
        if ($symbol === null && !$target->type->isUnknown() || $symbol !== null && !$symbol->isRecord && !$symbol->isStruct && !$anonymous) {
            throw $this->error('SP8858', "The receiver type '{$target->type->display()}' is not a valid record type and is not a struct type.", $e);
        }

        $pairs = [];
        foreach ($e->initializer->items as $item) {
            $memberType = Type::mixed();
            if ($symbol !== null) {
                $member = $this->symbols->findMember($symbol, (string) $item->name);
                if ($member === null || !$member->isValue()) {
                    throw $this->error('SP0117', "'{$symbol->displayName()}' does not contain a definition for '{$item->name}'", $item);
                }
                $this->requireAccessible($member, $item);
                if (!$anonymous) {
                    $this->requireWritable($member, $item, initializer: true);
                }
                $memberType = $member->type->substitute($member->owner->substitutionFor($target->type));
            }
            $pairs[] = PhpLiteral::string((string) $item->name) . ' => ' . $this->convert($item->values[0], $memberType)->code;
        }

        if ($anonymous) {
            return Emitted::value($this->wrap($target, Prec::ATOM) . '->with([' . implode(', ', $pairs) . '])', $target->type->withNullable(false));
        }

        return Emitted::value($this->runtime('Op') . "::with({$target->code}, [" . implode(', ', $pairs) . '])', $target->type->withNullable(false));
    }

    /** new { Id = 1, name }: a runtime AnonymousObject; its static type knows the properties and their types. */
    private function anonymousObject(AnonymousObjectExpr $e): Emitted
    {
        $properties = [];
        $items = [];
        $numbers = [];
        foreach ($e->names as $i => $name) {
            $node = $e->values[$i];
            // (C# reports a member at its start: "X" of "X = null".)
            $member = $node;
            if (isset($e->starts[$i])) {
                $member = new \SharpPhp\Syntax\EmptyStmt();
                [$member->line, $member->column] = $e->starts[$i];
            }
            if ($node instanceof LambdaExpr) {
                throw $this->error('SP0828', "Cannot assign 'lambda expression' to anonymous type property", $member);
            }
            $value = $this->expr($node);
            if ($value->type->isNull() || $value->type->kind === 'void') {
                $what = $value->type->isNull() ? '<null>' : 'void';
                throw $this->error('SP0828', "Cannot assign '$what' to anonymous type property", $member);
            }
            $properties[$name] = $value->type;
            $items[] = PhpLiteral::string($name) . ' => ' . $value->code;
            if ($value->type->kind === 'float') {
                // ToString() writes a double, float or decimal as its type does: the runtime is told which.
                $numbers[] = PhpLiteral::string($name) . ' => ' . PhpLiteral::string(match ($value->type->floatingName()) {
                    'float' => 'float',
                    'decimal' => 'decimal',
                    default => 'double',
                });
            }
        }

        return Emitted::value(
            'new ' . $this->runtime('AnonymousObject') . '([' . implode(', ', $items) . ']' . ($numbers === [] ? '' : ', [' . implode(', ', $numbers) . ']') . ')',
            $this->symbols->anonymousType($properties),
        );
    }
}
