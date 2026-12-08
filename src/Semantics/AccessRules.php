<?php

declare(strict_types=1);

namespace SharpPhp\Semantics;

/**
 * Accessibility (private/protected) and writability (get-only, init-only, readonly) of members
 * of project types. PHP would only fail at runtime; C# rejects these at compile time.
 * Members of PHP classes (runtime library, vendor packages) are not checked.
 */
final class AccessRules
{
    public function __construct(private readonly SymbolTable $symbols) {}

    /** Whether code inside $from (null: outside any class) may use something with $visibility declared in $owner. */
    public function canAccess(?TypeSymbol $from, TypeSymbol $owner, string $visibility): bool
    {
        $allowed = match ($visibility) {
            'private' => $from !== null && strcasecmp($from->fqn, $owner->fqn) === 0,
            'protected' => $from !== null && $this->symbols->isSubtypeOf($from->fqn, $owner->fqn),
            default => true,
        };
        if ($allowed || $from?->container === null) {
            return $allowed;
        }

        // A nested type may use what the type around it may.
        return $this->canAccess($this->symbols->find($from->container), $owner, $visibility);
    }

    public function accessViolation(MemberSymbol $member, ?TypeSymbol $from): ?Violation
    {
        if (($member->owner->external && $member->visibility === 'public') || $this->canAccess($from, $this->declaringType($member), $member->visibility)) {
            return null;
        }

        return new Violation('SP0122', "'{$member->displayName()}' is inaccessible due to its protection level");
    }

    /**
     * The class that first declared the member: an override is as accessible as the member it
     * overrides (Base code may call a protected method that Derived overrides).
     */
    private function declaringType(MemberSymbol $member): TypeSymbol
    {
        $declaring = $member->owner;
        // A member that overrides nothing is its own class's (a private x of Derived is not Base's private x).
        if (!$member->isOverride) {
            return $declaring;
        }
        for ($base = $this->baseOf($declaring); $base !== null; $base = $this->baseOf($base)) {
            if (isset($base->members[$member->name])) {
                $declaring = $base;
            }
        }

        return $declaring;
    }

    private function baseOf(TypeSymbol $type): ?TypeSymbol
    {
        return $type->baseClass !== null ? $this->symbols->find($type->baseClass) : null;
    }

    /**
     * other.X of a protected instance member, in a class that may use it only by deriving from the class that declares
     * it: the qualifier must be of that class or derived from it (C#'s CS1540).
     */
    public function qualifierViolation(MemberSymbol $member, ?TypeSymbol $from, TypeSymbol $qualifier): ?Violation
    {
        if ($member->isStatic || $member->visibility !== 'protected' || $member->isInternal || $member->owner->external || $from === null) {
            return null;
        }
        $declaring = $this->declaringType($member);
        $derived = null;
        for ($class = $from; $class !== null; $class = $class->container !== null ? $this->symbols->find($class->container) : null) {
            if (strcasecmp($class->fqn, $declaring->fqn) === 0) {
                return null;
            }
            if ($this->symbols->isSubtypeOf($class->fqn, $declaring->fqn)) {
                if ($this->symbols->isSubtypeOf($qualifier->fqn, $class->fqn)) {
                    return null;
                }
                $derived ??= $class;
            }
        }
        if ($derived === null) {
            return null;
        }

        // (C# names the type whose code accesses it, also when it is nested in the derived one: 'D.N'.)
        return new Violation('SP1540', "Cannot access protected member '{$member->displayName()}' via a qualifier of type '{$qualifier->displayName()}'; the qualifier must be of type '{$from->displayName()}' (or derived from it)");
    }

    public function constructorViolation(TypeSymbol $type, ?TypeSymbol $from): ?Violation
    {
        if ($type->constructorVisibility === null || $this->canAccess($from, $type, $type->constructorVisibility)) {
            return null;
        }
        return new Violation('SP0122', "'{$type->displayName()}.{$type->shortName()}()' is inaccessible due to its protection level");
    }

    /**
     * @param ?TypeSymbol $constructorOf the class whose constructor the assignment is in, if any
     * @param bool $inInitializer the assignment is part of an object initializer or a "with" expression
     * @param ?Type $receiver the value whose member it is, for the type arguments messages show
     */
    public function writeViolation(MemberSymbol $member, ?TypeSymbol $from, ?TypeSymbol $constructorOf, bool $inInitializer = false, ?Type $receiver = null): ?Violation
    {
        $name = $member->displayName($receiver);
        if ($member->owner->external) {
            return $member->isGetOnly ? new Violation('SP0200', "Property or indexer '$name' cannot be assigned to -- it is read only") : null;
        }
        // Get-only properties and readonly fields: only the declaring class's constructor.
        // Init accessors: derived classes' constructors too (on this/base).
        $inOwnConstructor = $constructorOf !== null && strcasecmp($constructorOf->fqn, $member->owner->fqn) === 0;
        $inDerivedConstructor = $constructorOf !== null && $this->symbols->isSubtypeOf($constructorOf->fqn, $member->owner->fqn);

        if ($member->kind === 'field') {
            return $member->isReadonly && !$inOwnConstructor
                ? new Violation('SP0191', 'A readonly field cannot be assigned to (except in a constructor or init-only setter of the type in which the field is defined or a variable initializer)')
                : null;
        }
        if ($member->kind !== 'property') {
            return null;
        }
        if ($member->setter === null) {
            return $member->isAutoProperty && $inOwnConstructor
                ? null
                : new Violation('SP0200', "Property or indexer '$name' cannot be assigned to -- it is read only");
        }
        if ($member->setter === 'init') {
            return $inDerivedConstructor || $inInitializer
                ? null
                : new Violation('SP8852', "Init-only property or indexer '$name' can only be assigned in an object initializer, or on 'this' or 'base' in an instance constructor or an 'init' accessor.");
        }

        return $this->canAccess($from, $this->declaringType($member), $member->setter)
            ? null
            : new Violation('SP0272', "The property or indexer '$name' cannot be used in this context because the set accessor is inaccessible");
    }
}
