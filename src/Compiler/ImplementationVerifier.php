<?php

declare(strict_types=1);

namespace SharpPhp\Compiler;

use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Signatures;
use SharpPhp\Semantics\SymbolTable;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\CompilationUnit;
use SharpPhp\Syntax\TypeDecl;
use SharpPhp\Syntax\TypeRef;

/**
 * Checks that every class implements its interfaces and inherited abstract members, and has
 * no abstract members unless it is abstract itself. PHP would only report these as a fatal
 * error when the class is loaded (or not at all: PHP's int is C#'s int and long); C# rejects them
 * at compile time. A member of a SharpPHP interface is implemented as C# requires: by a public
 * member of the same kind, parameters and return type (the interface's type arguments put in).
 *
 * Runs after the Declarator has defined the members of every type in the project.
 *
 * @phpstan-type Missing array{member: ?MemberSymbol, interface: ?TypeSymbol, subst: array<string, Type>, abstract: bool, sequence: ?Type, required: ?string}
 */
final class ImplementationVerifier
{
    /**
     * What each of C#'s collection interfaces declares, in the order C# reports what is missing (the methods, then the
     * properties, each by name, as .NET's reference assemblies list them), and the interface it extends.
     */
    private const SEQUENCE_MEMBERS = [
        'IList' => [['IndexOf', 'Insert', 'RemoveAt', 'get_Item', 'set_Item'], 'ICollection'],
        'ICollection' => [['Add', 'Clear', 'Contains', 'CopyTo', 'Remove', 'Count', 'IsReadOnly'], 'IEnumerable'],
        'IReadOnlyList' => [['get_Item'], 'IReadOnlyCollection'],
        'IReadOnlyCollection' => [['Count'], 'IEnumerable'],
        'IEnumerable' => [['GetEnumerator'], null],
    ];

    /** The same of System.Collections' non-generic IList, ICollection and IEnumerable. */
    private const NON_GENERIC_MEMBERS = [
        'IList' => [['Add', 'Clear', 'Contains', 'IndexOf', 'Insert', 'Remove', 'RemoveAt', 'IsFixedSize', 'IsReadOnly', 'get_Item', 'set_Item'], 'ICollection'],
        'ICollection' => [['CopyTo', 'Count', 'IsSynchronized', 'SyncRoot'], 'IEnumerable'],
        'IEnumerable' => [['GetEnumerator'], null],
    ];

    /** Runtime interfaces that do not declare their method in PHP (see IComparable), with the method C# requires. */
    private const IMPLIED_INTERFACE_METHODS = [
        Names::RUNTIME_NAMESPACE . '\\System\\IComparable' => 'CompareTo',
        Names::RUNTIME_NAMESPACE . '\\System\\IEquatable' => 'Equals',
    ];

    /**
     * System.Object members: every C# object has them, so an interface that redeclares one
     * (string ToString();) is satisfied without a declaration; the emitter then generates it.
     */
    private const OBJECT_MEMBERS = ['ToString', 'Equals', 'GetHashCode'];

    private readonly Signatures $signatures;

    public function __construct(
        private readonly SymbolTable $symbols,
        private readonly Declarator $declarator,
    ) {
        $this->signatures = new Signatures($symbols);
    }

    /**
     * What a class leaves out, for the editor's "Implement interface" and "Implement abstract class": the members of
     * its interfaces and the abstract members of its base classes it has no implementation of, with the type
     * arguments it gives their types. Errors of other kinds end the list where they are met.
     *
     * @var list<Missing>|null
     */
    private ?array $collected = null;

    /** @return list<Missing> */
    public function missingMembers(TypeDecl $decl, TypeSymbol $symbol, SourceFile $file): array
    {
        $this->collected = [];
        try {
            if (!$symbol->isInterface() && !$symbol->isEnum() && $symbol->kind !== 'delegate') {
                $this->verifyType($decl, $symbol, $file);
            }
        } catch (CompileError) {
            // (what it found before)
        } finally {
            $collected = $this->collected ?? [];
            $this->collected = null;
        }

        return $collected;
    }

    /**
     * Records a missing member while collecting (true), or says to report it (false).
     *
     * @param array<string, Type> $subst
     */
    private function collect(?MemberSymbol $member, ?TypeSymbol $interface, array $subst, bool $abstract = false, ?Type $sequence = null, ?string $required = null): bool
    {
        if ($this->collected === null) {
            return false;
        }
        $this->collected[] = ['member' => $member, 'interface' => $interface, 'subst' => $subst, 'abstract' => $abstract, 'sequence' => $sequence, 'required' => $required];

        return true;
    }

    /**
     * The type arguments $symbol gives $supertype's type parameters.
     *
     * @return array<string, Type>
     */
    private function argumentsFor(TypeSymbol $symbol, TypeSymbol $supertype): array
    {
        $arguments = $this->symbols->supertypeArgs($symbol, self::ownTypeParams($symbol), $supertype->fqn) ?? [];
        $subst = [];
        foreach ($supertype->typeParams as $i => $param) {
            $subst[$param] = $arguments[$i] ?? Type::mixed();
        }

        return $subst;
    }

    /**
     * Checks the types of a file; their errors are all reported, each member a class leaves out, as C# reports them.
     *
     * @throws CompileError
     */
    public function verify(CompilationUnit $unit): void
    {
        $this->found = [];
        try {
            foreach ($unit->namespaces as $ns) {
                foreach ($ns->types as $decl) {
                    $symbol = $this->declarator->symbolOf($decl);
                    $this->attempt(fn() => $this->verifyAccessibility($decl, $symbol, $unit->file));
                    if (!$symbol->isInterface() && !$symbol->isEnum() && $symbol->kind !== 'delegate') {
                        $this->attempt(fn() => $this->verifyType($decl, $symbol, $unit->file));
                    }
                }
            }
            $found = $this->found;
        } finally {
            $this->found = null;
        }
        if ($found !== null && $found !== []) {
            throw CompileError::all($found);
        }
    }

    /** @var list<CompileError>|null the errors verify() found so far; null when the first one ends the check */
    private ?array $found = null;

    /**
     * An error: verify() records it and goes on with the next member, other checks stop at it.
     *
     * @throws CompileError
     */
    private function report(CompileError $error): void
    {
        if ($this->found === null) {
            throw $error;
        }
        $this->found[] = $error;
    }

    /**
     * Runs a check; verify() records its error and goes on.
     *
     * @param callable(): void $check
     */
    private function attempt(callable $check): void
    {
        try {
            $check();
        } catch (CompileError $e) {
            $this->report($e);
        }
    }

    /** @var array<string, true> classes whose hiding methods are resolved */
    private array $hidingResolved = [];

    /**
     * Methods that hide a method of a SharpPHP base class get a PHP name of their own (see
     * MemberSymbol::$phpName); an override takes the name of the method it overrides, and overriding a
     * method that is not virtual is CS0506. Base classes first.
     */
    private function resolveHiding(TypeSymbol $symbol, SourceFile $file, TypeDecl $decl): void
    {
        if (isset($this->hidingResolved[$symbol->fqn])) {
            return;
        }
        $this->hidingResolved[$symbol->fqn] = true;
        $base = $this->baseOf($symbol);
        if ($base === null || $base->external) {
            return;
        }
        $this->resolveHiding($base, $file, $decl);
        $interfaceMembers = [];
        foreach ($this->symbols->interfacesOf($symbol) as $interface) {
            foreach ($interface->members as $m) {
                $interfaceMembers[strtolower($m->name)] = true;
            }
        }
        // An overriding property keeps the access of the one it overrides (CS0507).
        foreach ($symbol->allMembers() as $member) {
            if ($member->kind !== 'property' || !$member->isOverride || $member->access === '') {
                continue;
            }
            for ($up = $base; $up !== null && !$up->external; $up = $this->baseOf($up)) {
                $hidden = $up->members[$member->name] ?? null;
                if ($hidden !== null && $hidden->kind === 'property') {
                    if ($hidden->access !== '' && $hidden->access !== $member->access) {
                        $this->report($this->atMember('SP0507', "'{$member->displayName()}': cannot change access modifiers when overriding '{$hidden->access}' inherited member '{$this->inherited($hidden, $symbol)}'", $file, $decl, $member));
                        continue;
                    }
                    break;
                }
            }
        }
        foreach ($symbol->allMembers() as $member) {
            if ($member->kind !== 'method' || $member->explicitOf !== null || $member->isStatic || $member->isLocalFunction || $member->name === '__construct') {
                continue;
            }
            $hidden = $this->signatures->inherited($symbol, $member);
            if ($hidden === null || $hidden->kind !== 'method' || $hidden->isStatic || $hidden->owner->external) {
                continue;
            }
            if ($member->isOverride) {
                if (!$hidden->isVirtual) {
                    $this->report($this->atMember('SP0506', "'{$member->displayName()}': cannot override inherited member '{$this->inherited($hidden, $symbol)}' because it is not marked virtual, abstract, or override", $file, $decl, $member));
                    continue;
                }
                // An override keeps the access of what it overrides (CS0507).
                if ($member->access !== '' && $hidden->access !== '' && $member->access !== $hidden->access) {
                    $this->report($this->atMember('SP0507', "'{$member->displayName()}': cannot change access modifiers when overriding '{$hidden->access}' inherited member '{$this->inherited($hidden, $symbol)}'", $file, $decl, $member));
                    continue;
                }
                $member->phpName = $hidden->phpName;
            } elseif ($hidden->isAbstract && !$symbol->isAbstract) {
                // Without override the method hides the abstract one, which stays unimplemented (CS0534).
                if ($this->collected !== null) {
                    continue;
                }
                foreach ($this->accessorsOf($hidden, $this->inherited($hidden, $symbol)) as $shown) {
                    $this->report($this->error('SP0534', "'{$symbol->displayName()}' does not implement inherited abstract member '$shown'", $file, $decl));
                }
                continue;
            } elseif (!isset($interfaceMembers[strtolower($member->name)])) {
                $member->phpName = $member->emittedName() . 'In' . $symbol->shortName();
            }
        }
    }

    /**
     * Checks one class, struct or record after resolveHiding(): unless it is abstract, SP0513 for an abstract member
     * and SP0534 for an inherited abstract member it does not implement; then the members of all its interfaces,
     * inherited ones too: SP0535 when one is missing (CompareTo of IComparable<T> and Equals of IEquatable<T> too),
     * SP0736 for a static and SP0737 for a non-public implementation, and verifyImplementation() for a SharpPHP
     * interface.
     */
    private function verifyType(TypeDecl $decl, TypeSymbol $symbol, SourceFile $file): void
    {
        $this->resolveHiding($symbol, $file, $decl);
        if (!$symbol->isAbstract) {
            $this->verifyAbstractMembers($decl, $symbol, $file);
        }
        $base = $this->externalBase($symbol);
        // (An IDictionary<K, V>'s own members before those of the ICollection<KeyValuePair<K, V>> it is, as C# reports them.)
        $interfaces = $this->symbols->interfacesOf($symbol);
        foreach ($interfaces as $interface) {
            if ($interface->collections !== []) {
                $this->verifyInterface($decl, $symbol, $file, $interface, $base);
            }
        }
        $this->verifySequenceMembers($decl, $symbol, $file, $base);
        foreach ($interfaces as $interface) {
            if ($interface->collections === []) {
                $this->verifyInterface($decl, $symbol, $file, $interface, $base);
            }
        }
        $this->verifyEnumerator($decl, $symbol, $file, $base);
    }

    /**
     * A class that is not abstract: SP0513 for an abstract member of its own, SP0534 for an inherited abstract member
     * it does not implement.
     */
    private function verifyAbstractMembers(TypeDecl $decl, TypeSymbol $symbol, SourceFile $file): void
    {
        $name = $symbol->displayName();
        foreach ($symbol->allMembers() as $member) {
            if ($member->isAbstract) {
                $this->report($this->atMember('SP0513', "'{$member->displayName()}' is abstract but it is contained in non-abstract type '$name'", $file, $decl, $member));
                continue;
            }
        }
        for ($base = $this->baseOf($symbol); $base !== null; $base = $this->baseOf($base)) {
            foreach ($base->allMembers() as $member) {
                $implementation = $member->isAbstract ? $this->implementationOf($symbol, $member) : $member;
                if ($implementation === null || $implementation->isAbstract) {
                    if ($this->collect($member, null, $this->argumentsFor($symbol, $base), abstract: true)) {
                        continue;
                    }
                    foreach ($this->accessorsOf($member, $this->inherited($member, $symbol)) as $shown) {
                        $this->report($this->error('SP0534', "'$name' does not implement inherited abstract member '$shown'", $file, $decl));
                    }
                    continue;
                }
            }
        }
    }

    /**
     * The members C#'s collection interfaces require of a class that implements IEnumerable<T>, ICollection<T>,
     * IList<T>, ... or System.Collections' IEnumerable, ICollection, IList (SP0535), unless a PHP base class makes it
     * Traversable already. An IEnumerable<T> is an IEnumerable: it has both GetEnumerator() methods (verifyGetEnumerator()).
     */
    private function verifySequenceMembers(TypeDecl $decl, TypeSymbol $symbol, SourceFile $file, ?TypeSymbol $base): void
    {
        $name = $symbol->displayName();
        $done = [];
        foreach ($base !== null && $this->symbols->isSubtypeOf($base->fqn, 'Traversable') ? [] : $this->symbols->sequencesOf($symbol) as $sequence) {
            $nonGeneric = $sequence->isNonGeneric();
            $table = $nonGeneric ? self::NON_GENERIC_MEMBERS : self::SEQUENCE_MEMBERS;
            // The interface, then those it extends (IList<T>, ICollection<T>, IEnumerable<T>), each member once.
            for ($interface = $sequence->collectionInterface(); $interface !== null && isset($table[$interface]); $interface = $table[$interface][1]) {
                $owner = $nonGeneric ? Type::nonGeneric($interface) : Type::iterable($sequence->element(), $interface);
                foreach ($table[$interface][0] as $required) {
                    $label = $this->sequenceMemberLabel($owner, $required);
                    if (isset($done[$label])) {
                        continue;
                    }
                    $done[$label] = true;
                    if ($required === 'GetEnumerator') {
                        $this->attempt(fn() => $this->verifyGetEnumerator($decl, $symbol, $file, $owner, $sequence));
                        continue;
                    }
                    $explicit = array_filter(Type::COLLECTION_INTERFACES[$sequence->collectionInterface()], fn(string $i): bool => $this->hasExplicit($symbol, $i . ($nonGeneric ? '' : '<>') . '.' . $required));
                    $found = $this->mostDerived($symbol, $required);
                    if ($found !== null && $explicit === [] && $this->collected === null) {
                        $this->attempt(fn() => $this->verifySequenceMember($decl, $symbol, $file, $sequence, $owner, $required, $found));
                    }
                    if ($found === null && $this->mostDerived($symbol, 'IEnumerable::' . $required) === null && $explicit === []) {
                        if ($this->collect(null, null, [], sequence: $sequence, required: $required)) {
                            continue;
                        }
                        // (An indexer without a getter is missing as a whole: "IList<int>.this[int]", once.)
                        if ($required === 'set_Item' && isset($done[$this->sequenceMemberLabel($owner, 'get_Item') . '!'])) {
                            continue;
                        }
                        $done[$label . '!'] = true;
                        $this->report($this->ofInterface('SP0535', "'$name' does not implement interface member '$label'", $file, $decl, $symbol, $sequence));
                    }
                }
            }
            $enumerable = Type::nonGeneric();
            if (!$nonGeneric && !isset($done[$this->sequenceMemberLabel($enumerable, 'GetEnumerator')])) {
                $done[$this->sequenceMemberLabel($enumerable, 'GetEnumerator')] = true;
                $this->attempt(fn() => $this->verifyGetEnumerator($decl, $symbol, $file, $enumerable, $sequence));
            }
        }
    }

    /**
     * The type of a member of a collection interface, as C# compares it (SP0738): int Count, bool Remove(T) of an
     * ICollection<T>, int Add(object) and void Remove(object) of a non-generic IList. Of the methods of that name, the
     * one with the interface's parameters counts; without one, the member is missing (SP0535).
     */
    private function verifySequenceMember(TypeDecl $decl, TypeSymbol $symbol, SourceFile $file, Type $sequence, Type $owner, string $required, MemberSymbol $found): void
    {
        [$params, $type] = $this->sequenceMember($owner, $required);
        if ($type === null) {
            return;
        }
        $same = fn(Type $have, MemberSymbol $m, Type $want): bool => $this->sameType($have, $want) || $this->sameType($have->substitute($this->ownArguments($symbol, $m)), $want)
            || self::hasTypeParam($have) || self::hasTypeParam($want) || $have->isUnknown() && $want->isUnknown();
        $candidates = $params === null ? [$found] : array_values(array_filter([$found, ...$found->overloads], static fn(MemberSymbol $m): bool => $m->kind === 'method' && count($m->params) === count($params)));
        $candidates = $params === null ? $candidates : array_values(array_filter($candidates, static function (MemberSymbol $m) use ($params, $same): bool {
            foreach ($params as $i => $param) {
                if (!$same($m->params[$i]->type, $m, $param)) {
                    return false;
                }
            }

            return true;
        }));
        $label = $this->sequenceMemberLabel($owner, $required);
        $missing = "'{$symbol->displayName()}' does not implement interface member '$label'";
        if ($candidates === []) {
            throw $this->ofInterface('SP0535', $missing, $file, $decl, $symbol, $sequence);
        }
        foreach ($candidates as $candidate) {
            if ($same($candidate->type, $candidate, $type)) {
                return;
            }
        }

        throw $this->ofInterface('SP0738', "$missing. '{$candidates[0]->displayName()}' cannot implement '$label' because it does not have the matching return type of '{$type->display()}'.", $file, $decl, $symbol, $sequence);
    }

    /** A member of a collection interface as C# names it: "IList.Add(object?)", "ICollection<int>.Count", "IList<int>.this[int]". */
    private function sequenceMemberLabel(Type $sequence, string $required): string
    {
        [$params] = $this->sequenceMember($sequence, $required);

        return $sequence->display() . '.' . match (true) {
            $required === 'get_Item' => 'this[int]',
            $required === 'set_Item' => 'this[int].set',
            $params === null => $required,
            default => $required . '(' . implode(', ', array_map(static fn(Type $t): string => $t->display(), $params)) . ')',
        };
    }

    /**
     * The parameters (null for a property) and the type of a member of a collection interface: int Count, bool
     * Remove(T) of an ICollection<T>, int Add(object?) and void Remove(object?) of a non-generic IList.
     *
     * @return array{0: list<Type>|null, 1: ?Type}
     */
    private function sequenceMember(Type $sequence, string $required): array
    {
        $nonGeneric = $sequence->isNonGeneric();
        // (System.Collections' interfaces take object?.)
        $element = $nonGeneric ? Type::mixed()->withNullable(true) : $sequence->element();

        return match ($required) {
            'Count' => [null, Type::int()],
            'IsReadOnly', 'IsSynchronized', 'IsFixedSize' => [null, Type::bool()],
            'SyncRoot' => [null, Type::mixed()],
            'get_Item' => [[Type::int()], $element],
            'Add' => [[$element], $nonGeneric ? Type::int() : Type::void()],
            'Remove' => [[$element], $nonGeneric ? Type::void() : Type::bool()],
            'Contains' => [[$element], Type::bool()],
            'IndexOf' => [[$element], Type::int()],
            'Insert' => [[Type::int(), $element], Type::void()],
            'RemoveAt' => [[Type::int()], Type::void()],
            'Clear' => [[], Type::void()],
            'CopyTo' => [[$nonGeneric ? Type::class(Type::ARRAY_CLASS) : Type::array($element), Type::int()], Type::void()],
            default => [null, null],
        };
    }

    /**
     * GetEnumerator() of IEnumerable<T> (an IEnumerator<T>) or of the non-generic IEnumerable (an IEnumerator): the
     * public method with that result type, or an explicit implementation; SP0738 for a public one of another type
     * (IEnumerator<object> GetEnumerator() is no IEnumerable.GetEnumerator()), SP0535 without one. A class has one
     * public GetEnumerator(): an IEnumerable<T> implements the other explicitly.
     *
     * @param Type $sequence the interface whose method this is
     * @param Type $of the interface the class declares (IEnumerable<T> for IEnumerable.GetEnumerator)
     */
    private function verifyGetEnumerator(TypeDecl $decl, TypeSymbol $symbol, SourceFile $file, Type $sequence, Type $of): void
    {
        $nonGeneric = $sequence->isNonGeneric();
        if ($this->hasExplicit($symbol, $nonGeneric ? 'IEnumerable.GetEnumerator' : 'IEnumerable<>.GetEnumerator')) {
            return;
        }
        $public = $this->mostDerived($symbol, 'GetEnumerator');
        $public = $public !== null && $public->kind === 'method' && $public->params === [] && !$public->isStatic ? $public : null;
        $wanted = $nonGeneric ? Type::class(Type::NONGENERIC_ENUMERATOR_CLASS) : Type::class(Type::ENUMERATOR_CLASS, [$sequence->element()]);
        $type = $public?->type->substitute($this->ownArguments($symbol, $public));
        if ($type !== null && $type->isClass() && $type->class === $wanted->class && ($nonGeneric || $this->sameType($type, $wanted) || self::hasTypeParam($type) || self::hasTypeParam($wanted))) {
            return;
        }
        // (A class of the program left out the explicit IEnumerable.GetEnumerator() before 0.21: one is written.)
        if ($this->collect(null, null, [], sequence: $of, required: $nonGeneric && !$of->isNonGeneric() ? 'IEnumerable.GetEnumerator' : 'GetEnumerator')) {
            return;
        }
        $wantedName = ($nonGeneric ? 'IEnumerable' : "IEnumerable<{$sequence->element()->display()}>") . '.GetEnumerator()';
        $missing = "'{$symbol->displayName()}' does not implement interface member '$wantedName'";
        if ($public !== null && $type !== null) {
            throw $this->ofInterface('SP0738', "$missing. '{$public->displayName()}' cannot implement '$wantedName' because it does not have the matching return type of '{$wanted->display()}'.", $file, $decl, $symbol, $of);
        }

        throw $this->ofInterface('SP0535', $missing, $file, $decl, $symbol, $of);
    }

    /**
     * An IEnumerator's Current is an object, an IEnumerator<T>'s a T: an enumerator of ints has "public int Current"
     * and "object IEnumerator.Current" (SP0738 for a Current of another type, as PHP would allow it).
     */
    private function verifyEnumerator(TypeDecl $decl, TypeSymbol $symbol, SourceFile $file, ?TypeSymbol $base): void
    {
        if (!$this->symbols->isSubtypeOf($symbol->fqn, Type::NONGENERIC_ENUMERATOR_CLASS) || ($base !== null && $this->symbols->isSubtypeOf($base->fqn, Type::NONGENERIC_ENUMERATOR_CLASS))) {
            return;
        }
        $generic = $this->symbols->find(Type::ENUMERATOR_CLASS);
        $element = $generic !== null && $this->symbols->isSubtypeOf($symbol->fqn, $generic->fqn) ? ($this->argumentsFor($symbol, $generic)['T'] ?? Type::mixed()) : null;
        $current = $this->mostDerived($symbol, 'Current');
        $current = $current !== null && $current->kind === 'property' && !$current->isStatic ? $current : null;
        $type = $current?->type->substitute($this->ownArguments($symbol, $current));
        $wanted = ['IEnumerator' => Type::mixed()] + ($element !== null ? ["IEnumerator<{$element->display()}>" => $element] : []);
        foreach ($wanted as $interface => $currentType) {
            if ($this->hasExplicit($symbol, ($interface === 'IEnumerator' ? 'IEnumerator' : 'IEnumerator<>') . '.Current') || ($type !== null && $this->sameType($type, $currentType))) {
                continue;
            }
            if ($this->collected !== null) {
                // object IEnumerator.Current next to the T Current that the editor writes.
                if ($interface === 'IEnumerator' && $element !== null) {
                    $this->collect(null, $generic, ['T' => $element], required: 'IEnumerator.Current');
                }
                continue;
            }
            $missing = "'{$symbol->displayName()}' does not implement interface member '$interface.Current'";
            if ($current !== null && $type !== null) {
                $this->report($this->ofInterface('SP0738', "$missing. '{$current->displayName()}' cannot implement '$interface.Current' because it does not have the matching return type of '{$currentType->display()}'.", $file, $decl, $symbol, $interface === 'IEnumerator' ? $this->symbols->find(Type::NONGENERIC_ENUMERATOR_CLASS) : $generic));
                continue;
            }

            $this->report($this->ofInterface('SP0535', $missing, $file, $decl, $symbol, $interface === 'IEnumerator' ? $this->symbols->find(Type::NONGENERIC_ENUMERATOR_CLASS) : $generic));
            continue;
        }
    }

    /** Whether the class or a base class implements a member of a collection interface explicitly ("IEnumerable.GetEnumerator"). */
    private function hasExplicit(TypeSymbol $symbol, string $member): bool
    {
        for ($current = $symbol; $current !== null; $current = $this->baseOf($current)) {
            if (isset($current->explicitSequenceMembers[$member])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The type arguments that $symbol gives the class declaring $member: B<T>.GetEnumerator() of a class C : B<int>
     * gives an IEnumerator<int>.
     *
     * @return array<string, Type>
     */
    private function ownArguments(TypeSymbol $symbol, ?MemberSymbol $member): array
    {
        if ($member === null || $member->owner === $symbol) {
            return [];
        }
        $arguments = $this->symbols->supertypeArgs($symbol, self::ownTypeParams($symbol), $member->owner->fqn) ?? [];
        $own = [];
        foreach ($member->owner->typeParams as $i => $param) {
            $own[$param] = $arguments[$i] ?? Type::mixed();
        }

        return $own;
    }

    private static function hasTypeParam(Type $type): bool
    {
        return $type->kind === 'typeparam' || array_filter($type->args, self::hasTypeParam(...)) !== [];
    }

    /**
     * The members of one of its interfaces (inherited ones too): SP0535 when one is missing (CompareTo of
     * IComparable<T> and Equals of IEquatable<T> too), SP0736 for a static and SP0737 for a non-public implementation,
     * and verifyImplementation() for a SharpPHP interface.
     */
    private function verifyInterface(TypeDecl $decl, TypeSymbol $symbol, SourceFile $file, TypeSymbol $interface, ?TypeSymbol $base): void
    {
        $name = $symbol->displayName();
        $implied = self::IMPLIED_INTERFACE_METHODS[$interface->fqn] ?? null;
        // object.Equals(object) is not IEquatable<T>.Equals(T): the class (not a record) declares it.
        // (The non-generic IComparable: CompareTo(object? obj).)
        $declared = $implied !== null ? $this->symbols->supertypeArgs($symbol, self::ownTypeParams($symbol), $interface->fqn) ?? [] : [];
        if ($implied !== null && !$symbol->isRecord && $this->mostDerived($symbol, $implied) === null
            && !$this->collect(null, $interface, $declared === [] ? [] : $this->argumentsFor($symbol, $interface), required: $implied)) {
            // IComparable<Money>.CompareTo(Money?), IComparable<int>.CompareTo(int), IComparable.CompareTo(object?).
            $other = $declared === [] ? 'object?' : Type::typeParam('T')->withNullable()->substitute(['T' => $declared[0]])->display();
            $owner = $declared === [] ? $interface->displayName() : self::genericName($interface, ['T' => $declared[0]]);
            $this->report($this->ofInterface('SP0535', "'$name' does not implement interface member '$owner.$implied($other)'", $file, $decl, $symbol, $interface));
        }
        $indexer = false;
        foreach ($base !== null && $this->symbols->isSubtypeOf($base->fqn, $interface->fqn) ? [] : $this->inReportOrder($interface) as $member) {
            // (Count, IsReadOnly and Clear() of an IDictionary<K, V> are its ICollection<KeyValuePair<K, V>>'s: verifySequenceMembers().)
            if ($interface->collections !== [] && $interface->external && in_array($member->name, ['Count', 'IsReadOnly', 'Clear', 'Contains', 'CopyTo'], true)) {
                continue;
            }
            if ($member->isStatic && $member->isAbstract && !$interface->external && $member->default === null) {
                $own = $symbol->members[$member->name] ?? null;
                $found = $member->kind === 'method' ? array_filter(Signatures::own($symbol, $member->name), static fn(MemberSymbol $m): bool => $m->isStatic && count($m->params) === count($member->params)) !== [] : $own !== null && $own->isStatic;
                if (!$found && !$symbol->isAbstract && !$this->collect($member, $interface, $this->argumentsFor($symbol, $interface))) {
                    $this->report($this->ofInterface('SP0535', "'$name' does not implement interface member '{$this->inherited($member, $symbol)}'", $file, $decl, $symbol, $interface));
                    continue;
                }
            }
            // (Events are not checked; the editor writes the missing ones.)
            if ($this->collected !== null && $member->isEvent && !$member->isStatic && !$interface->external && $this->mostDerived($symbol, $member->name) === null) {
                $this->collect($member, $interface, $this->argumentsFor($symbol, $interface));
                continue;
            }
            if ($member->isStatic || !in_array($member->kind, ['method', 'property'], true)) {
                continue;
            }
            // IEnumerator.Current of an IEnumerator<T>: verifyEnumerator().
            if ($interface->fqn === Type::NONGENERIC_ENUMERATOR_CLASS && $member->name === 'Current' && $this->symbols->isSubtypeOf($symbol->fqn, Type::ENUMERATOR_CLASS)) {
                continue;
            }
            if ($this->isGenerated($symbol, $member) || $member->default !== null || $member->explicitOf !== null) {
                continue;
            }
            if (in_array($interface->fqn, ['IteratorAggregate', 'Traversable', 'Countable', 'ArrayAccess'], true) && $this->symbols->sequencesOf($symbol) !== []) {
                continue; // what the compiler adds for IEnumerable<T>
            }
            // What IDictionary<K, V> has for PHP code: the indexer of the class, and what the compiler adds.
            if (in_array($member->name, ['offsetExists', 'offsetGet', 'offsetSet', 'offsetUnset', 'getIterator'], true)) {
                // (IReadOnlyDictionary's indexer has no setter: the compiler's offsetSet throws NotSupportedException.)
                $accessor = $member->name === 'offsetSet' && $member->isGetOnly ? null : ['offsetGet' => 'get_Item', 'offsetSet' => 'set_Item'][$member->name] ?? null;
                // (The editor writes the indexer: get_Item for offsetGet, set_Item for offsetSet.)
                if ($accessor !== null && $this->mostDerived($symbol, $accessor) === null && $this->mostDerived($symbol, $member->name) === null && $this->collected !== null) {
                    $this->collect($member, $interface, $this->argumentsFor($symbol, $interface), required: $accessor);
                    continue;
                }
                if ($accessor !== null && $this->mostDerived($symbol, $accessor) === null && $this->mostDerived($symbol, $member->name) === null && $this->collected === null) {
                    // (The indexer is missing once, not per accessor.)
                    if ($indexer) {
                        continue;
                    }
                    $indexer = true;
                    $arguments = $this->argumentsFor($symbol, $interface);
                    $key = ($member->params[0] ?? null)?->type->substitute($arguments)->display() ?? 'object';
                    $this->report($this->ofInterface('SP0535', "'$name' does not implement interface member '" . self::genericName($interface, $arguments) . ".this[$key]'", $file, $decl, $symbol, $interface));
                    continue;
                }
                continue;
            }
            $implementation = $interface->external ? $this->explicitOf($symbol, $interface, $member) ?? $this->mostDerived($symbol, $member->name, caseInsensitive: true) : $this->implementationOf($symbol, $member);
            foreach ($interface->external ? $implementation->overloads ?? [] : [] as $overload) {
                $implementation = $implementation !== null && $this->takes($symbol, $interface, $implementation, $member) ? $implementation : $overload;
            }
            if ($interface->external && $implementation !== null && $member->kind === 'method' && !$this->takes($symbol, $interface, $implementation, $member)) {
                $implementation = null;
            }
            if ($implementation !== null && $implementation->isStatic) {
                $this->report($this->ofInterface('SP0736', "'{$symbol->displayName()}' does not implement instance interface member '{$this->inherited($member, $symbol)}'. '{$implementation->displayName()}' cannot implement the interface member because it is static.", $file, $decl, $symbol, $interface));
                continue;
            }
            $arguments = $interface->external ? null : $this->symbols->supertypeArgs($symbol, self::ownTypeParams($symbol), $interface->fqn);
            if ($arguments === null || ($implementation !== null && $implementation->owner->external)) {
                // A PHP interface (Countable), or one implemented by a PHP or runtime base class: as PHP checks it.
                if ($implementation === null || !$this->matches($implementation, $member, phpInterface: $interface->external)) {
                    if ($this->collect($member, $interface, $this->argumentsFor($symbol, $interface))) {
                        continue;
                    }
                    $this->report($this->ofInterface('SP0535', "'$name' does not implement interface member '{$this->inherited($member, $symbol)}'", $file, $decl, $symbol, $interface));
                    continue;
                }
                if (!$implementation->owner->external && $implementation->visibility !== 'public') {
                    $this->report($this->ofInterface('SP0737', "'$name' does not implement interface member '{$this->inherited($member, $symbol)}'. '{$implementation->displayName()}' cannot implement an interface member because it is not public.", $file, $decl, $symbol, $interface));
                    continue;
                }
                continue;
            }
            $subst = [];
            foreach ($interface->typeParams as $i => $param) {
                $subst[$param] = $arguments[$i] ?? Type::mixed();
            }
            $this->attempt(fn() => $this->verifyImplementation($symbol, $interface, $member, $implementation, $subst, $file, $decl));
        }
    }

    /**
     * C#'s rules for the member implementing $member of a SharpPHP interface: CS0535 without one of the same
     * kind and parameters (types and ref/out), CS0737 when it is not public, CS0738 when its type differs,
     * and for a property with a set (init) accessor, a public set (init) accessor (CS0535, CS8854, CS0277).
     *
     * @param array<string, Type> $subst the interface's type parameters => what $class implements it with
     */
    private function verifyImplementation(TypeSymbol $class, TypeSymbol $interface, MemberSymbol $member, ?MemberSymbol $implementation, array $subst, SourceFile $file, TypeDecl $decl): void
    {
        $subst = array_diff_key($subst, array_flip($member->typeParams));
        $wanted = $this->describe($member, self::genericName($interface, $subst), $subst);
        $className = self::genericName($class);
        $missing = "'$className' does not implement interface member '$wanted'";
        // The implementation in the class's terms: B<T>.Add(T) of a class C : B<int> takes an int.
        $own = [];
        if ($implementation !== null && $implementation->owner !== $class) {
            $arguments = $this->symbols->supertypeArgs($class, self::ownTypeParams($class), $implementation->owner->fqn);
            foreach ($implementation->owner->typeParams as $i => $param) {
                $own[$param] = $arguments[$i] ?? Type::mixed();
            }
        }
        // A generic method's type parameters are matched by position: U Get<U>(U x) implements T Get<T>(T x).
        if ($implementation !== null && count($implementation->typeParams) === count($member->typeParams)) {
            foreach ($implementation->typeParams as $i => $param) {
                $own[$param] = Type::typeParam($member->typeParams[$i]);
            }
        }
        if ($implementation === null || $implementation->kind !== $member->kind || !$this->sameParameters($implementation, $member, $own, $subst)) {
            if ($this->collect($member, $interface, $subst)) {
                return;
            }
            throw $this->ofInterface('SP0535', $missing, $file, $decl, $class, $interface);
        }
        $implementing = $this->describe($implementation, self::genericName($implementation->owner), []);
        if ($implementation->visibility !== 'public' || $implementation->isInternal) {
            throw $this->ofInterface('SP0737', "$missing. '$implementing' cannot implement an interface member because it is not public.", $file, $decl, $class, $interface);
        }
        $type = $member->type->substitute($subst);
        if (!$this->sameType($implementation->type->substitute($own), $type)) {
            throw $this->ofInterface('SP0738', "$missing. '$implementing' cannot implement '$wanted' because it does not have the matching return type of '{$type->display()}'.", $file, $decl, $class, $interface);
        }
        if ($member->kind === 'property' && $member->setter !== null) {
            $accessor = $member->setter === 'init' ? 'init' : 'set';
            if ($implementation->setter === null) {
                throw $this->ofInterface('SP0535', "'$className' does not implement interface member '$wanted.$accessor'", $file, $decl, $class, $interface);
            }
            $own = $implementation->setter === 'init' ? 'init' : 'set';
            if ($own !== $accessor) {
                throw $this->ofInterface('SP8854', "'$className' does not implement interface member '$wanted.$accessor'. '$implementing.$own' cannot implement '$wanted.$accessor'.", $file, $decl, $class, $interface);
            }
            if ($own === 'set' && $implementation->setter !== 'public') {
                throw $this->ofInterface('SP0277', "'$className' does not implement interface member '$wanted.set'. '$implementing.set' is not public.", $file, $decl, $class, $interface);
            }
        }
    }

    /**
     * The same parameters: as many type parameters, and parameters of the same types with the same ref,
     * out or in (names, default values and params may differ).
     *
     * @param array<string, Type> $own the implementation's type parameters => the class's view of them
     * @param array<string, Type> $subst the interface's type parameters => the class's arguments
     */
    private function sameParameters(MemberSymbol $implementation, MemberSymbol $member, array $own, array $subst): bool
    {
        if (count($implementation->typeParams) !== count($member->typeParams) || count($implementation->params) !== count($member->params)) {
            return false;
        }
        foreach ($member->params as $i => $param) {
            $other = $implementation->params[$i];
            if (self::passing($param) !== self::passing($other) || !$this->sameType($other->type->substitute($own), $param->type->substitute($subst))) {
                return false;
            }
        }

        return true;
    }

    /** ref, out or in; null for a parameter passed by value (params included). */
    private static function passing(ParameterSymbol $param): ?string
    {
        return in_array($param->modifier, ['ref', 'out', 'in'], true) ? $param->modifier : null;
    }

    /**
     * The same type, as C# matches signatures: string? is string (an annotation), but int? is not int,
     * List<string?> is List<string>, and object is dynamic.
     */
    private function sameType(Type $a, Type $b): bool
    {
        return $this->identity($a) === $this->identity($b);
    }

    private function identity(Type $type): string
    {
        $head = match ($type->kind) {
            'int' => 'int:' . $type->integralName(),
            'float' => 'float:' . $type->floatingName(),
            'typeparam' => 'typeparam:' . $type->param,
            'class' => 'class:' . strtolower(ltrim((string) $type->class, '\\')),
            default => $type->kind,
        };
        $symbol = $type->kind === 'class' ? $this->symbols->symbolForType($type) : null;
        $valueType = $type->isValueType() || ($symbol !== null && ($symbol->isEnum() || $symbol->isStruct));
        $args = array_map(fn(Type $t): string => $this->identity($t), $type->args);

        return $head . ($args !== [] ? '<' . implode(',', $args) . '>' : '') . ($type->nullable && $valueType ? '?' : '');
    }

    /**
     * A member as C# names it in these errors: "BaseRepository<int>.Add(int)", "IG.Get<T>(T)", "IP.Count".
     *
     * @param array<string, Type> $subst
     */
    private function describe(MemberSymbol $member, string $owner, array $subst): string
    {
        if (in_array($member->name, ['get_Item', 'set_Item'], true)) {
            return $owner . '.this[' . self::parameterTypes($member->name === 'get_Item' ? $member->params : array_slice($member->params, 0, -1), $subst) . ']';
        }
        $name = $owner . '.' . $member->shownName();
        if ($member->kind !== 'method') {
            return $name;
        }

        return $name . ($member->typeParams !== [] ? '<' . implode(', ', $member->typeParams) . '>' : '') . '(' . self::parameterTypes($member->params, $subst) . ')';
    }

    /**
     * "string, out int": the types of parameters, with the type arguments put in.
     *
     * @param list<ParameterSymbol> $params
     * @param array<string, Type> $subst
     */
    private static function parameterTypes(array $params, array $subst): string
    {
        return implode(', ', array_map(
            static fn(ParameterSymbol $p): string => ($p->modifier !== null ? $p->modifier . ' ' : '') . $p->type->substitute($subst)->display(),
            $params,
        ));
    }

    /**
     * A member of a base class or interface as the class has it, as C# names it in these errors:
     * "Comparer<int>.Compare(int, int)", "IComparer<string>.Compare(string?, string?)",
     * "IDictionary<string, int>.TryGetValue(string, out int)".
     */
    /**
     * An abstract member as C# names what is missing of it: a property's accessors ("A.Size.get", "A.Size.set"), an
     * indexer's ("A.this[int].get"), else the member.
     *
     * @return list<string>
     */
    private function accessorsOf(MemberSymbol $member, string $shown): array
    {
        return match (true) {
            $member->name === 'get_Item' => ["$shown.get"],
            $member->name === 'set_Item' => ["$shown.set"],
            $member->kind === 'property' && !$member->owner->external => $member->setter !== null ? ["$shown.get", "$shown." . ($member->setter === 'init' ? 'init' : 'set')] : ["$shown.get"],
            $member->kind === 'property' => $member->isGetOnly ? ["$shown.get"] : ["$shown.get", "$shown.set"],
            default => [$shown],
        };
    }

    private function inherited(MemberSymbol $member, TypeSymbol $class): string
    {
        $arguments = $member->owner === $class ? [] : $this->argumentsFor($class, $member->owner);

        return $this->describe($member, self::genericName($member->owner, $arguments), $arguments);
    }

    /**
     * "BaseRepository<int>" for the interface as a class implements it, "R<U>" for a generic class.
     *
     * @param array<string, Type> $subst
     */
    private static function genericName(TypeSymbol $symbol, array $subst = []): string
    {
        if ($symbol->typeParams === []) {
            return $symbol->displayName();
        }
        $args = array_map(static fn(string $p): string => ($subst[$p] ?? Type::typeParam($p))->display(), $symbol->typeParams);

        return $symbol->displayName(typeParams: false) . '<' . implode(', ', $args) . '>';
    }

    /** @return list<Type> a generic type's own type parameters, as its members' types name them */
    private static function ownTypeParams(TypeSymbol $symbol): array
    {
        return array_map(static fn(string $p): Type => Type::typeParam($p), $symbol->typeParams);
    }

    private function baseOf(TypeSymbol $symbol): ?TypeSymbol
    {
        return $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null;
    }

    private function explicitOf(TypeSymbol $symbol, TypeSymbol $interface, MemberSymbol $member): ?MemberSymbol
    {
        if ($member->kind === 'method' && !$interface->external) {
            return null; // by its parameters: Signatures::implementation()
        }
        for ($current = $symbol; $current !== null; $current = $this->baseOf($current)) {
            foreach ($current->allMembers() as $candidate) {
                if ($candidate->explicitOf === $interface && strcasecmp($candidate->name, $member->name) === 0) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /** The member of $symbol that stands for $member of its base or interface: a method with the same parameters, if it has one. */
    private function implementationOf(TypeSymbol $symbol, MemberSymbol $member): ?MemberSymbol
    {
        return $this->explicitOf($symbol, $member->owner, $member) ?? ($member->kind === 'method' ? $this->signatures->implementation($symbol, $member) : null) ?? $this->mostDerived($symbol, $member->name);
    }

    /**
     * The member a call on $symbol reaches: declared on the class itself or on the nearest base class.
     *
     * @param bool $caseInsensitive match like PHP does (implementing a PHP interface such as Countable)
     */
    private function mostDerived(TypeSymbol $symbol, string $name, bool $caseInsensitive = false): ?MemberSymbol
    {
        for ($current = $symbol; $current !== null; $current = $this->baseOf($current)) {
            $member = $current->members[$name] ?? $current->members[$name . '()'] ?? null;
            if ($member === null && $caseInsensitive) {
                foreach ($current->members as $candidate) {
                    if ($candidate->kind === 'method' && strcasecmp($candidate->name, $name) === 0) {
                        $member = $candidate;
                    }
                }
            }
            if ($member !== null) {
                return $member;
            }
        }

        return null;
    }

    /**
     * A method for a method with as many parameters, a property or field for a property. (PHP would refuse the class otherwise.)
     * A PHP interface's method may also be implemented with more parameters when they are optional,
     * as PHP allows: List<T>.count(predicate = null) implements Countable::count().
     */
    private function matches(MemberSymbol $implementation, MemberSymbol $interfaceMember, bool $phpInterface = false): bool
    {
        if ($interfaceMember->kind === 'method') {
            if ($implementation->kind !== 'method') {
                return false;
            }
            $extra = array_slice($implementation->params, count($interfaceMember->params));
            if ($phpInterface && count($implementation->params) > count($interfaceMember->params)) {
                return array_filter($extra, static fn(ParameterSymbol $p): bool => !$p->optional) === [];
            }

            return count($implementation->params) === count($interfaceMember->params);
        }

        return $implementation->isValue();
    }

    /** The PHP class (or one of the runtime library) that a class derives from: it implements its interfaces. */
    private function externalBase(TypeSymbol $symbol): ?TypeSymbol
    {
        for ($base = $this->baseOf($symbol); $base !== null && !$base->external; $base = $this->baseOf($base));

        return $base;
    }

    /**
     * Whether a method takes the parameters of one of a PHP interface: as many, and of the types that the type arguments
     * say, for an interface of the runtime library (Compare(string, string) of an IComparer<string>).
     */
    private function takes(TypeSymbol $symbol, TypeSymbol $interface, MemberSymbol $implementation, MemberSymbol $member): bool
    {
        if (!$this->matches($implementation, $member, phpInterface: true)) {
            return false;
        }
        $arguments = $implementation->owner->external ? null : $this->symbols->supertypeArgs($symbol, self::ownTypeParams($symbol), $interface->fqn);
        foreach ($arguments !== null ? $member->params : [] as $i => $param) {
            $type = $param->type->kind === 'typeparam' && in_array($param->type->param, $interface->typeParams, true)
                ? $arguments[(int) array_search($param->type->param, $interface->typeParams, true)] ?? null
                : null;
            if ($type !== null && $implementation->owner === $symbol && !$this->sameType($implementation->params[$i]->type->withNullable($param->type->nullable ? false : $implementation->params[$i]->type->nullable), $type)) {
                return false;
            }
        }

        return true;
    }

    /** System.Object members the compiler generates for records (and for classes, see Emitter). */
    private function isGenerated(TypeSymbol $symbol, MemberSymbol $member): bool
    {
        // (Not Equals(a, b) and GetHashCode(x) of IEqualityComparer<T>.)
        return in_array($member->name, self::OBJECT_MEMBERS, true) && count($member->params) === ($member->name === 'Equals' ? 1 : 0)
            && ($symbol->isRecord || $this->mostDerived($symbol, $member->name) === null);
    }


    /** Who may use something of each access: [outside the project, inside it], 0 nobody, 1 derived types, 2 all. */
    private const DOMAINS = [
        'public' => [2, 2], 'protected internal' => [1, 2], 'internal' => [0, 2],
        'protected' => [1, 1], 'private protected' => [0, 1], 'private' => [0, 0],
    ];

    /**
     * C#'s inconsistent accessibility: a member may not use, in its signature, a type that fewer places may use than
     * the member (CS0050 return type, CS0051 parameter, CS0052 field, CS0053 property), nor a class have a less
     * accessible base class (CS0060), nor an interface a less accessible base interface (CS0061).
     */
    private function verifyAccessibility(TypeDecl $decl, TypeSymbol $symbol, SourceFile $file): void
    {
        $domain = $this->typeDomain($symbol);
        if ($symbol->kind !== 'delegate' && !$symbol->isEnum()) {
            $base = $this->baseOf($symbol);
            if ($base !== null && !$base->external && !$symbol->isInterface() && !self::within($domain, $this->typeDomain($base))) {
                $this->report($this->error('SP0060', "Inconsistent accessibility: base class '{$base->displayName()}' is less accessible than class '{$symbol->displayName()}'", $file, $decl));
            }
            if ($symbol->isInterface()) {
                foreach ($symbol->interfaces as $name) {
                    $interface = $this->symbols->find($name);
                    if ($interface !== null && !$interface->external && !self::within($domain, $this->typeDomain($interface))) {
                        $this->report($this->error('SP0061', "Inconsistent accessibility: base interface '{$interface->displayName()}' is less accessible than interface '{$symbol->displayName()}'", $file, $decl));
                        continue;
                    }
                }
            }
        }
        // The constructors' parameters (a primary constructor is public), CS0051.
        $constructors = $symbol->constructors !== [] ? $symbol->constructors : [];
        if ($constructors === [] && $symbol->constructorParams !== null && $symbol->constructorParams !== []) {
            $primary = new MemberSymbol('constructor', $symbol->shortName(), false, Type::void(), $symbol, $symbol->constructorParams);
            $primary->access = 'public';
            $constructors = [$primary];
        }
        foreach ($constructors as $constructor) {
            $own = self::meet(self::DOMAINS[$constructor->access !== '' ? $constructor->access : 'public'] ?? [2, 2], $domain);
            foreach ($constructor->params as $param) {
                foreach ($this->projectTypesIn($param->type) as $used) {
                    if (!self::within($own, $this->typeDomain($used))) {
                        $shown = $symbol->displayName() . '.' . $symbol->shortName() . '(' . ParameterSymbol::describeTypes($constructor->params) . ')';
                        $this->report($this->atMember('SP0051', "Inconsistent accessibility: parameter type '{$param->type->display()}' is less accessible than method '$shown'", $file, $decl, $constructor));
                        continue 2;
                    }
                }
            }
        }
        foreach ($symbol->members as $first) {
            foreach ([$first, ...$first->overloads] as $member) {
                if ($member->access === '' && $member->kind !== 'field') {
                    continue;
                }
                $access = $member->access !== '' ? $member->access : ($symbol->isInterface() ? 'public' : 'private');
                $own = self::meet(self::DOMAINS[$access] ?? [2, 2], $domain);
                $checks = match (true) {
                    $member->kind === 'method' && !$member->isLocalFunction => [
                        ...($member->name !== '__construct' ? [['SP0050', 'return type', $member->type]] : []),
                        ...array_map(static fn(\SharpPhp\Semantics\ParameterSymbol $p): array => ['SP0051', 'parameter type', $p->type], $member->params),
                    ],
                    $member->kind === 'property' && !$member->isEvent => [['SP0053', 'property type', $member->type]],
                    $member->kind === 'field' && !$member->isEvent => [['SP0052', 'field type', $member->type]],
                    default => [],
                };
                foreach ($checks as [$code, $what, $type]) {
                    foreach ($this->projectTypesIn($type) as $used) {
                        if (!self::within($own, $this->typeDomain($used))) {
                            $kind = $member->kind === 'method' ? 'method' : $member->kind;
                            $shown = $member->name === '__construct' ? $symbol->displayName() . '.' . $symbol->shortName() . '(' . \SharpPhp\Semantics\ParameterSymbol::describeTypes($member->params) . ')' : $member->displayName();
                            // (A reference type without its "?": C# compares the types, not their annotations.)
                            $shownType = ($type->isValueType() ? $type : $type->withNullable(false))->display();
                            $this->report($this->atMember($code, "Inconsistent accessibility: $what '$shownType' is less accessible than $kind '$shown'", $file, $decl, $member));
                            continue 2;
                        }
                    }
                }
            }
        }
    }

    /**
     * Where a project type may be used: its own access, narrowed by the types around it.
     *
     * @return array{0: int, 1: int}
     */
    private function typeDomain(TypeSymbol $type): array
    {
        $domain = self::DOMAINS[$type->access !== '' ? $type->access : ($type->container !== null ? 'private' : 'internal')] ?? [2, 2];
        $container = $type->container !== null ? $this->symbols->find($type->container) : null;

        return $container !== null && !$container->external ? self::meet($domain, $this->typeDomain($container)) : $domain;
    }

    /**
     * @param array{0: int, 1: int} $a
     * @param array{0: int, 1: int} $b
     * @return array{0: int, 1: int}
     */
    private static function meet(array $a, array $b): array
    {
        return [min($a[0], $b[0]), min($a[1], $b[1])];
    }

    /**
     * Whether everywhere $inner may be used, $outer may be too.
     *
     * @param array{0: int, 1: int} $inner
     * @param array{0: int, 1: int} $outer
     */
    private static function within(array $inner, array $outer): bool
    {
        return $inner[0] <= $outer[0] && $inner[1] <= $outer[1];
    }

    /**
     * The project types a type names: Hidden of List<Hidden>, Hidden[] or (Hidden, int).
     *
     * @return list<TypeSymbol>
     */
    private function projectTypesIn(\SharpPhp\Semantics\Type $type): array
    {
        $found = [];
        if ($type->kind === 'array' || $type->kind === 'iterable') {
            return $this->projectTypesIn($type->element());
        }
        if ($type->isClass() && $type->class !== null && !$type->isTuple()) {
            $symbol = $this->symbols->find($type->class);
            if ($symbol !== null && !$symbol->external) {
                $found[] = $symbol;
            }
        }
        foreach ($type->args as $arg) {
            array_push($found, ...$this->projectTypesIn($arg));
        }

        return $found;
    }

    /** An error at the member's name when it is in this file, else at its type. */
    private function atMember(string $code, string $message, SourceFile $file, TypeDecl $decl, MemberSymbol $member): CompileError
    {
        $location = $member->location;

        return $location !== null && $location[0] === $file->path
            ? CompileError::at($code, $message, $file, $location[1], $location[2])
            : $this->error($code, $message, $file, $decl);
    }

    /** An error of a type, at its name, as C# reports it ("class C : A", CS0534 at C). */
    private function error(string $code, string $message, SourceFile $file, TypeDecl $at): CompileError
    {
        return $at->nameLine > 0
            ? CompileError::at($code, $message, $file, $at->nameLine, $at->nameColumn)
            : CompileError::at($code, $message, $file, $at->line, $at->column);
    }

    /**
     * An interface member the class does not implement, where C# reports it: at the type of its base list that
     * brings the interface in ("class C : B, IDisposable" at IDisposable; IB for a member of IA, interface IB : IA),
     * else at the class's name (an interface of its base class).
     */
    private function ofInterface(string $code, string $message, SourceFile $file, TypeDecl $decl, TypeSymbol $symbol, TypeSymbol|Type|null $interface): CompileError
    {
        $at = $interface !== null ? $this->baseTypeOf($decl, $symbol, $interface) : null;

        if ($at === null) {
            return $this->error($code, $message, $file, $decl);
        }
        // The whole type, as C# marks it: "System.IDisposable", "IEnumerable<int>".
        $text = mb_substr($file->line($at->line), $at->column - 1);
        $length = preg_match('/^(?:global::)?\w+(?:\s*\.\s*\w+)*(?:\s*<(?:[^<>]|<(?:[^<>]|<[^<>]*>)*>)*>)?/u', $text, $m) === 1 ? mb_strlen(rtrim($m[0])) : 0;

        return CompileError::at($code, $message, $file, $at->line, $at->column, $length);
    }

    /**
     * The members of an interface in the order C# reports the missing ones: as declared, or for one of the runtime's
     * the methods and then the properties (its indexer as "Item"), each by name, as .NET's reference assemblies list them.
     *
     * @return list<MemberSymbol>
     */
    private function inReportOrder(TypeSymbol $interface): array
    {
        $members = $interface->allMembers();
        if (!$interface->external) {
            return $members;
        }
        $indexer = ['offsetGet' => 'Item', 'offsetSet' => 'Item~', 'offsetExists' => 'Item~', 'offsetUnset' => 'Item~', 'getIterator' => 'GetEnumerator'];
        $key = static fn(MemberSymbol $m): array => [$m->kind === 'method' && !isset($indexer[$m->name]) || $m->name === 'getIterator' ? 0 : 1, $indexer[$m->name] ?? $m->name];
        $order = array_keys($members);
        usort($order, static fn(int $a, int $b): int => [$key($members[$a]), $a] <=> [$key($members[$b]), $b]);

        return array_map(static fn(int $i): MemberSymbol => $members[$i], $order);
    }

    /** The type of the base list that is the interface, or an interface that derives from it. */
    private function baseTypeOf(TypeDecl $decl, TypeSymbol $symbol, TypeSymbol|Type $interface): ?TypeRef
    {
        $name = $interface instanceof TypeSymbol ? $interface->shortName() : $interface->collectionInterface();
        $simple = static fn(TypeRef $ref): string => substr((string) strrchr('.' . $ref->name, '.'), 1);
        foreach ($decl->baseTypes as $ref) {
            if ($simple($ref) === $name) {
                return $ref;
            }
        }
        foreach ($decl->baseTypes as $ref) {
            foreach ($symbol->interfaces as $fqn) {
                $listed = $this->symbols->find($fqn);
                if ($listed === null || $listed->shortName() !== $simple($ref)) {
                    continue;
                }
                if ($interface instanceof TypeSymbol ? $this->symbols->isSubtypeOf($listed->fqn, $interface->fqn) : $this->symbols->sequencesOf($listed) !== [] || $listed->collections !== []) {
                    return $ref;
                }
            }
        }

        return null;
    }
}
