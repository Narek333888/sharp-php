<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\Prec;
use SharpPhp\Compiler\CompileError;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\MemberAccessExpr;

/**
 * Member access: target.Name of a type (static members, constants, enum members) and of a value (fields,
 * properties, the runtime's Length and Count), Nullable<T>'s members, and ?. access.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsMemberAccess
{
    /** The member being resolved is the target of += or -=, which an event allows from anywhere. */
    private bool $eventTargetOfAddOrRemove = false;

    /** Members that are resolved at runtime when the receiver's type is unknown. */
    private const DYNAMIC_MEMBERS = ['Length', 'Count', 'Message', 'Key', 'Value', 'Keys', 'Values'];

    private const THROWABLE_GETTERS = ['Message' => 'getMessage', 'StackTrace' => 'getTraceAsString', 'InnerException' => 'getPrevious'];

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
                    throw $this->error('SP0117', "'{$target->type->display()}' does not contain a definition for '{$e->name}'", $e);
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
            throw $this->error('SP0117', "'{$symbol->displayName()}' does not contain a definition for '$name'", $e);
        }
        if (!$member->isStatic) {
            throw $this->error('SP0120', "An object reference is required for the non-static field, method, or property '{$symbol->displayName()}.$name'", $e);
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

        $builtIn = $this->memberOfBuiltInType($target, $e);
        if ($builtIn !== null) {
            return $builtIn;
        }
        if ($t->isTuple() && ($index = $t->tupleIndex($name)) !== null && !$t->nullable) {
            return $this->nullSafe($target, $nc, fn(string $c): string => ($c === $target->code ? $this->tupleItems($target) : "{$c}->items") . "[$index]", $t->args[$index]);
        }
        if ($t->isTuple() && $nc && ($index = $t->tupleIndex($name)) !== null) {
            return $this->nullSafe($target, true, static fn(string $c): string => "{$c}->items[$index]", $t->args[$index]);
        }
        if ($t->isTuple() && !in_array($name, ['HasValue', 'Value'], true) && $this->extensionPropertyAccess($target, $e) === null) {
            throw $this->noDefinition($t->display(), $name, $e);
        }
        $symbol = $this->symbolForType($t);
        if ($symbol !== null) {
            return $this->memberOfClass($target, $e, $symbol);
        }
        // object (and T without constraints) has no properties: an extension property of it, or SP1061 (dynamic binds any
        // name when it runs).
        if ($this->hasObjectMembersOnly($t)) {
            $what = $t->withNullable(false)->display();

            return $this->extensionPropertyAccess($target, $e)
                ?? throw $this->noDefinition($what, $name, $e);
        }

        if (in_array($name, self::DYNAMIC_MEMBERS, true)) {
            $dyn = $this->runtime('Dyn');

            return $this->nullSafe($target, $nc, static fn(string $c): string => "$dyn::get($c, '$name')", Type::mixed());
        }

        return Emitted::value($this->wrap($target, Prec::ATOM) . ($nc ? '?->' : '->') . $name, Type::mixed());
    }

    /**
     * value.Name of a string, an array, a sequence, a delegate, a number, a bool or a char: the members PHP has no
     * object for (Length, Count, IsReadOnly, a delegate's Method and Target), or an extension property; SP1061 for
     * the others. Null for a value of another type.
     */
    private function memberOfBuiltInType(Emitted $target, MemberAccessExpr $e): ?Emitted
    {
        $name = $e->name;
        $nc = $e->nullConditional;
        $t = $target->type;
        if ($t->isString()) {
            if ($name === 'Length') {
                return $this->nullSafe($target, $nc, static fn(string $c): string => "\\mb_strlen($c)", Type::int());
            }

            return $this->extensionPropertyAccess($target, $e)
                ?? throw $this->builtInGroup($target, $e) ?? $this->noDefinition('string', $name, $e);
        }
        if ($t->kind === 'array') {
            if ($name === 'Length' || $name === 'LongLength') {
                return $this->nullSafe($target, $nc, fn(string $c): string => '\\count(' . ($c === $target->code ? $this->itemsOf($target) : ($t->isArray() ? "{$c}->items" : $c)) . ')', $name === 'Length' ? Type::int() : Type::integral('long'));
            }
            if ($t->isArray() && in_array($name, ['Rank', 'IsReadOnly', 'IsFixedSize', 'IsSynchronized'], true)) {
                return $this->nullSafe($target, $nc, fn(string $c): string => ($c === $target->code ? $this->wrap($target, Prec::ATOM) : $c) . "->$name", $name === 'Rank' ? Type::int() : Type::bool());
            }

            return $this->extensionPropertyAccess($target, $e)
                ?? throw $this->builtInGroup($target, $e) ?? $this->noDefinition($t->display(), $name, $e);
        }
        if ($t->kind === 'iterable') {
            // ICollection<T>, IReadOnlyCollection<T> and the lists have a Count; an IEnumerable<T> has
            // only LINQ's Count().
            if ($name === 'Count' && ($t->isCollection('ICollection') || $t->isCollection('IReadOnlyCollection'))) {
                return $this->nullSafe($target, $nc, static fn(string $c): string => "\\count($c)", Type::int());
            }
            // System.Collections' ICollection: IsSynchronized and SyncRoot; its IList: IsFixedSize and IsReadOnly.
            // System.Collections' IDictionary: Keys, Values, IsFixedSize and IsReadOnly.
            $dictionary = $t->isNonGeneric() && $t->collectionInterface() === 'IDictionary';
            $nonGeneric = $t->isNonGeneric() ? match ($name) {
                'IsSynchronized' => Type::bool(),
                'SyncRoot' => Type::mixed(),
                'IsFixedSize', 'IsReadOnly' => $t->isCollection('IList') || $dictionary ? Type::bool() : null,
                'Keys', 'Values' => $dictionary ? Type::nonGeneric('ICollection') : null,
                default => null,
            } : null;
            if ($nonGeneric !== null) {
                $helper = $this->runtime($dictionary ? 'System\\Collections\\DictionaryMethods' : 'System\\Collections\\ListMethods');

                return $this->nullSafe($target, $nc, static fn(string $c): string => "$helper::" . lcfirst($name) . "($c)", $nonGeneric);
            }
            if ($name === 'IsReadOnly' && !$t->isNonGeneric() && $t->isCollection('ICollection')) {
                return $this->nullSafe($target, $nc, fn(string $c): string => $this->runtime('System\\Collections\\Generic\\CollectionMethods') . "::isReadOnly($c)", Type::bool());
            }

            return $this->extensionPropertyAccess($target, $e)
                ?? throw $this->builtInGroup($target, $e) ?? $this->noDefinition($t->display(), $name, $e);
        }
        // handler.Method, handler.Target, handler.HasSingleTarget of a delegate.
        if ($t->kind === 'closure' && in_array($name, ['Method', 'Target', 'HasSingleTarget'], true)) {
            $delegate = $this->runtime('System\\Delegate');
            $type = match ($name) {
                'Method' => Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Reflection\\MethodInfo'),
                'Target' => Type::mixed(),
                default => Type::bool(),
            };

            return $this->nullSafe($target, $nc, static fn(string $c): string => "$delegate::" . lcfirst($name) . "($c)", $type);
        }
        if ($t->isNumeric() || $t->isBool() || $t->isChar() || $t->kind === 'closure' || $t->isNull()) {
            return $this->extensionPropertyAccess($target, $e)
                ?? throw $this->builtInGroup($target, $e) ?? $this->noDefinition($t->display(), $name, $e);
        }

        return null;
    }

    /**
     * s.Trim, items.Count without a call: a method of a string, an array, a sequence (LINQ's) or a number, or an
     * extension method, used as a value. C#'s error for what it is converted to: CS0428 for a type that is no
     * delegate, CS8917 for "var" or object when there are several methods of the name; SP1010 otherwise (SharpPHP
     * makes no delegate of them: call them in a lambda). Null when there is no such method.
     */
    private function builtInGroup(Emitted $target, MemberAccessExpr $e): ?CompileError
    {
        $t = $target->type->withNullable(false);
        $methods = [];
        if ($t->isString()) {
            $string = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\String_');
            // (The runtime's helpers take the string first: String_::trim($s, ...$chars).)
            $own = $string !== null ? $this->findMethod($string, $e->name) : null;
            $methods = $own !== null ? [$own] : [];
        }
        if ($methods === [] && ($t->isString() || in_array($t->kind, ['array', 'iterable'], true))) {
            $enumerable = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\Linq\\Enumerable');
            $linq = $enumerable !== null ? $this->findMethod($enumerable, $e->name) : null;
            $methods = $linq !== null && $linq->isStatic ? [$linq] : [];
        }
        if ($methods === []) {
            $methods = array_values(array_filter($this->extensions->applicable($t, $this->ctx, $e->name), static fn(MemberSymbol $m): bool => $m->extensionProperty === null));
        }
        if ($methods === []) {
            return null;
        }
        // (A runtime method stands for .NET's overloads by its optional parameters, string.Trim(params char[]), or
        // declares them: Enumerable.Count(source) and Count(source, predicate).)
        $several = count($methods) > 1 || $methods[0]->overloads !== [] || array_filter($methods[0]->params, static fn(ParameterSymbol $p): bool => $p->optional || $p->modifier === 'params') !== [];
        [$node, $to] = $this->converting ?? [null, null];
        $natural = $node === $e && ($to === null || $to->isObject());
        if ($natural && $several) {
            return $to === null ? $this->startError('SP8917', 'The delegate type could not be inferred.', $e) : $this->error('SP8917', 'The delegate type could not be inferred.', $e);
        }
        if ($node === $e && $to !== null && !$natural && $to->kind !== 'closure' && !$to->isUnknown()) {
            return $this->error('SP0428', "Cannot convert method group '{$e->name}' to non-delegate type '{$to->display()}'. Did you intend to invoke the method?", $e);
        }

        return $this->error('SP1010', "A method of '{$t->display()}' used as a delegate ({$e->name} without a call) is not supported; call it in a lambda instead", $e);
    }

    /**
     * value.Name of a class, a struct or an enum: an exception's Message, StackTrace and InnerException, a field or
     * property with C#'s checks (accessibility, CS0176, events), a method as a first-class callable, an extension
     * property, or what a PHP class answers through __get; SP1061 when there is no such member.
     */
    private function memberOfClass(Emitted $target, MemberAccessExpr $e, TypeSymbol $symbol): Emitted
    {
        $name = $e->name;
        $nc = $e->nullConditional;
        $t = $target->type;
        $arrow = $nc ? '?->' : '->';
        if (isset(self::THROWABLE_GETTERS[$name]) && $this->symbols->isThrowable($symbol->fqn)) {
            $getter = self::THROWABLE_GETTERS[$name];
            $type = $name === 'InnerException' ? Type::class(Names::RUNTIME_NAMESPACE . '\\System\\Exception', [], true) : Type::string();

            return Emitted::value($this->wrap($target, Prec::ATOM) . "$arrow$getter()", $type);
        }

        $this->requireNotNullableStruct($t, $symbol, $name, $nc, $e);
        $member = $this->symbols->findMember($symbol, $name);
        if ($member !== null && $this->onlyInInterface($member, $symbol, $t)) {
            throw $this->noDefinition($t->withNullable(false)->display(), $name, $e);
        }
        if ($member !== null && $member->isValue()) {
            return $this->fieldOrProperty($target, $e, $symbol, $member);
        }
        $method = $this->findMethod($symbol, $name);
        if ($method !== null) {
            $method = $this->overloadForDelegate($method, $symbol);
            $this->requireAccessible($method, $e);
            $this->requireQualifier($method, $target, $symbol, $e);
            $this->model?->reference($this->file, $e, $name, 'method', $method->type, $method);

            return $this->grouped(Emitted::value($this->paramsDelegate($this->wrap($target, Prec::ATOM) . '->' . $method->emittedName() . '(...)', $method), Type::closure()), $method, $symbol);
        }
        if ($member !== null) {
            throw $this->startError('SP0176', "Member '{$symbol->displayName()}.$name' cannot be accessed with an instance reference; qualify it with a type name instead", $e);
        }
        $extension = $this->extensionPropertyAccess($target, $e);
        if ($extension !== null) {
            return $extension;
        }
        // A PHP class may answer any name (__get); so does a SharpPHP class derived from one that
        // does, such as a model's attributes: post.title.
        if ((!$symbol->external || self::isRuntimeLibrary($symbol)) && !$this->answersAnyName($symbol, '__get') && !$this->answersAnyName($symbol, '__set')) {
            throw $this->noDefinition($t->withNullable(false)->display(), $name, $e);
        }

        return Emitted::value($this->wrap($target, Prec::ATOM) . "$arrow$name", Type::mixed());
    }

    /**
     * value.Name of a field or property, accessible from here (also through a qualifier: CS1540) and not static
     * (CS0176); of a runtime collection whose member is declared T|null (set.Min of a SortedSet<int>), default(T)
     * where it is null.
     */
    private function fieldOrProperty(Emitted $target, MemberAccessExpr $e, TypeSymbol $symbol, MemberSymbol $member): Emitted
    {
        $name = $e->name;
        $nc = $e->nullConditional;
        $t = $target->type;
        if ($member->isStatic) {
            throw $this->startError('SP0176', "Member '{$symbol->displayName()}.$name' cannot be accessed with an instance reference; qualify it with a type name instead", $e);
        }
        $this->requireAccessible($member, $e);
        $this->requireQualifier($member, $target, $symbol, $e);
        $this->requireEventAccess($member, $e, $t);
        $type = $member->type->substitute($this->symbols->typeArguments($member->owner, $t));
        if (!$nc && self::isDefaultable($member) && $this->isValueType($type)) {
            // set.Min of a SortedSet<int> without items: 0.
            $type = $member->type->withNullable(false)->substitute($this->symbols->typeArguments($member->owner, $t));
            $default = $type->nullable ? null : $this->defaultValue($type)->code;

            return new Emitted($this->wrap($target, Prec::ATOM) . "->$name" . ($default !== null ? " ?? $default" : ''), $type, $default !== null ? Prec::COALESCE : Prec::ATOM, member: $member);
        }

        return new Emitted($this->wrap($target, Prec::ATOM) . ($nc ? '?->' : '->') . $name, $nc ? $type->withNullable() : $type, member: $member);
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
}
