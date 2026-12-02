<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\Node;

/**
 * C#'s rules on using a member, which PHP would only report at run time or not at all: accessibility (CS0122,
 * CS1540, also of accessors), obsolete members (CS0619), events outside their class (CS0070), assignments to
 * read-only members, instance members without an instance (CS0120) and members of a nullable struct (CS1061).
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait ChecksMemberAccess
{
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

    /** A member of an interface that the class implements explicitly, or not at all (a default implementation): CS1061. */
    private function onlyInInterface(MemberSymbol $member, TypeSymbol $symbol, Type $type): bool
    {
        return $member->owner->isInterface() && !$member->owner->external && !$symbol->isInterface() && $type->kind !== 'typeparam' && !$symbol->external;
    }
}
