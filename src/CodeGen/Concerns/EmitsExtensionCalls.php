<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\Compiler\CompileError;
use SharpPhp\Semantics\ExtensionMethods;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\InvocationExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\Node;

/**
 * Extension members: extension methods in scope (and LINQ's) called as instance methods, and the properties and
 * static members of C# 14's extension blocks.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsExtensionCalls
{
    /** Whether there is an extension method, or one of LINQ, of that name for the receiver. */
    private function extends(Emitted $target, MemberAccessExpr $callee, TypeSymbol $symbol): bool
    {
        $enumerable = $this->symbols->find(Names::RUNTIME_NAMESPACE . '\\System\\Linq\\Enumerable');

        return ($enumerable !== null && $this->symbols->elementType($target->type) !== null && $this->findMethod($enumerable, $callee->name) !== null)
            || $this->extensions->best($this->receiverType($target, $callee), $this->ctx, $callee->name, $this->explicitTypeArgs($callee)) !== [];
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
        $params = array_map(static fn(ParameterSymbol $p): string => $p->type->substitute($subst)->display(), $method->params);
        $generic = $typeArgs !== null ? '<' . implode(', ', array_map(static fn(Type $t): string => $t->display(), $typeArgs)) . '>' : '';
        $overload = $method->owner->displayName() . '.' . $method->name . $generic . '(' . implode(', ', $params) . ')';
        $receiver = ExtensionMethods::thisType($method, $typeArgs)->qualified();

        return $this->startError('SP1929', "'$what' does not contain a definition for '{$callee->name}' and the best extension method overload '$overload' requires a receiver of type '$receiver'", $callee);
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
            throw $this->error('SP0121', "The call is ambiguous between the following methods or properties: '{$found[0]->owner->displayName()}.{$e->name}' and '{$found[1]->owner->displayName()}.{$e->name}'", $e);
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
        $value = $this->nullSafe($target, $e->nullConditional, static fn(string $c): string => "$class::{$getter->emittedName()}($c)", $type);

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
            throw $this->error('SP0121', "The call is ambiguous between the following methods or properties: '{$found[0]->owner->displayName()}.$name' and '{$found[1]->owner->displayName()}.$name'", $at);
        }
        $this->requireAccessible($found[0], $at);

        return $found[0];
    }
}
