<?php

declare(strict_types=1);

namespace SharpPhp\Semantics;

/**
 * A class, interface, enum or record known to the compiler: either declared in the
 * project or loaded through reflection from PHP (runtime library, vendor packages).
 */
final class TypeSymbol
{
    /** @var array<string, MemberSymbol> */
    public array $members = [];

    /**
     * C# names that the type has no member of, though its PHP class has one: a runtime class's explicit interface
     * implementations (HashSet<T>'s IsReadOnly), and members of its PHP base class that .NET's class lacks
     * (MatchCollection is a List<Match> in PHP). "@sharp-hidden" says so; a call through the interface still finds it.
     *
     * @var array<string, true>
     */
    public array $hidden = [];

    /**
     * A runtime class's public methods tagged "@internal" that the compiler calls (int.Parse(text, styles) through
     * parseStyle()): C# does not see them, as .NET's type has no such member.
     *
     * @var array<string, MemberSymbol>
     */
    public array $helpers = [];

    public ?string $baseClass = null;

    /** @var list<string> */
    public array $interfaces = [];

    /** @var list<string> */
    public array $typeParams = [];

    /** @var array<string, Type> */
    public array $typeParamTypes = [];

    public bool $isAbstract = false;

    public bool $isRecord = false;

    public bool $isStruct = false;

    /** A sealed class or record, or a struct: nothing derives from it (CS0509). */
    public bool $isSealed = false;

    /** A static class: no instances, no variables, no derived classes (CS0712, CS0723, CS0709). */
    public bool $isStatic = false;

    /**
     * The constraints of a generic type of the program, per type parameter: 'class', 'struct', 'new()',
     * 'notnull', 'unmanaged', or a type the argument must convert to.
     *
     * @var array<string, list<string|Type>>
     */
    public array $constraints = [];

    public bool $hasConstructor = false;
    /** Declares a finalizer (~Name()), compiled to __destruct. */
    public bool $hasFinalizer = false;

    /** @var list<ParameterSymbol>|null parameters of the declared constructor (null: none declared, or unknown) */
    public ?array $constructorParams = null;

    /** Visibility of the declared constructor (project classes). */
    public ?string $constructorVisibility = null;

    /** Element type when iterated (runtime collections declare it with @sharp-element). */
    public ?Type $elementType = null;

    /** @var list<string> the collection interfaces of a runtime class: IList, IReadOnlyCollection (@sharp-collection) */
    public array $collections = [];

    /** @var list<string> System.Collections' ICollection and IList, when a runtime class implements them (@sharp-nongeneric) */
    public array $nonGenericCollections = [];

    /**
     * The non-generic IComparable when the type implements it (lowercased name => true), also next to IComparable<T>:
     * one PHP interface stands for both.
     *
     * @var array<string, true>
     */
    public array $nonGenericInterfaces = [];

    /**
     * The members of the collection interfaces and enumerators that the class implements explicitly, kept also where
     * the compiler leaves the declaration out: "IEnumerable.GetEnumerator" (non-generic), "IEnumerable<>.GetEnumerator",
     * "IEnumerator.Current", "ICollection.CopyTo", ...
     *
     * @var array<string, true>
     */
    public array $explicitSequenceMembers = [];

    /** A runtime class whose constructor takes its type arguments, as "of". */
    public bool $takesTypeArguments = false;

    /** The static method of a runtime class that a collection expression calls: ImmutableList.CreateRange (@sharp-builder). */
    public ?string $collectionBuilder = null;

    /** @var array{0: string, 1: int, 2: int}|null where it is declared: file, line, column */
    public ?array $location = null;

    /**
     * A delegate type (kind "delegate"): its declaration, whose Invoke method is the signature, and
     * where it was declared. TypeResolver makes it the closure type of that signature.
     */
    public ?\SharpPhp\Syntax\TypeDecl $delegateDecl = null;

    public ?ResolutionContext $delegateContext = null;

    /** @var array<string, 'in'|'out'> variant type parameters (interface IBox<out T>), by name */
    public array $variance = [];

    /**
     * Generic arguments of the base class and interfaces, in terms of this type's own parameters:
     * for "class Box<T> : IBox<T>", ['ibox' => [T]]. Keyed by lowercase FQN.
     *
     * @var array<string, list<Type>>
     */
    public array $supertypeArgs = [];

    public function __construct(
        public readonly string $kind,
        public readonly string $fqn,
        public readonly bool $external,
    ) {}

    public function isInterface(): bool
    {
        return $this->kind === 'interface';
    }

    public function isEnum(): bool
    {
        return $this->kind === 'enum';
    }

    public function csharpName(): string
    {
        return Names::csharpName($this->fqn);
    }

    /** The namespace a type of the program is declared in ("App.Models"; "" for the global one): see displayName(). */
    public ?string $namespace = null;

    /**
     * The name C#'s messages give the type: without its namespace, with the types it is nested in and its type
     * parameters: "Person" for App.Models.Person, "Order.Line" for a nested type, "Box<T>", "Outer<T>.Inner".
     */
    public function displayName(bool $typeParams = true): string
    {
        $name = $this->csharpName();
        // System.String is "string" (int.Parse's System.Int32 "int").
        $keyword = array_search($name, TypeResolver::KEYWORD_RUNTIME_CLASSES, true);
        if ($keyword !== false) {
            return $keyword;
        }
        $namespace = $this->namespace ?? $this->csharpNamespace();
        if ($namespace !== '' && str_starts_with($name, $namespace . '.')) {
            $name = substr($name, strlen($namespace) + 1);
        }
        if (!$typeParams || $this->typeParams === []) {
            return $name;
        }
        $outer = array_slice($this->typeParams, 0, $this->outerTypeParams);
        $own = array_slice($this->typeParams, $this->outerTypeParams);
        $dot = strrpos($name, '.');
        if ($outer !== [] && $dot !== false) {
            $name = substr($name, 0, $dot) . '<' . implode(', ', $outer) . '>' . substr($name, $dot);
        }

        return $own === [] ? $name : $name . '<' . implode(', ', $own) . '>';
    }

    /** "Person" for App.Models.Person. */
    public function shortName(): string
    {
        return substr((string) strrchr('.' . $this->csharpName(), '.'), 1);
    }

    /** "App.Models" for App.Models.Person; "" in the global namespace. */
    public function csharpNamespace(): string
    {
        $name = $this->csharpName();
        $dot = strrpos($name, '.');

        return $dot === false ? '' : substr($name, 0, $dot);
    }

    /** The documentation as written (see DocComment::parse()). */
    public ?string $doc = null;

    /** @var list<string> the type parameters whose arguments its objects know (typeof(T), new T()) */
    public array $reified = [];

    /**
     * An enum that is a class, whose values are any numbers (see EnumValue): a [Flags] enum, or a library enum a value
     * of which may have no name (HttpStatusCode).
     */
    public bool $isFlags = false;

    /**
     * An enum of the program that the program gives values no member has ((Color)7, Color.Blue + 1): they are
     * EnumNumbers, and its type in PHP declarations is `Color|EnumNumber` (see CodeGen\EnumNumbers).
     */
    public bool $holdsNumbers = false;

    /** The PHP name of the type it is nested in. */
    public ?string $container = null;

    /** A private nested type: only the type around it uses it. */
    public bool $isPrivate = false;

    /** The C# access of a project type as written (public, internal, private, ...; a nested type's default is private). */
    public string $access = '';

    /** How many of its type parameters are those of the types around it. */
    public int $outerTypeParams = 0;

    /** A nested type calls the constructor, whatever its visibility. */
    public bool $phpPublicConstructor = false;

    /** @var list<string> the positional properties of a record, in order */
    public array $positional = [];

    /** @var list<Type> the collection interfaces a type of the project implements: IEnumerable<int>, IList<T> */
    public array $sequences = [];

    /** @var list<MemberSymbol> the constructors, when the class declares more than one */
    public array $constructors = [];

    /** @return list<MemberSymbol> the members with the overloads of each method */
    public function allMembers(): array
    {
        $all = [];
        foreach ($this->members as $member) {
            array_push($all, $member, ...$member->overloads);
        }

        return $all;
    }

    public function addMember(MemberSymbol $member): void
    {
        $this->members[$member->name] = $member;
    }

    /**
     * Generic arguments of a receiver type mapped onto this symbol's type parameters.
     *
     * @return array<string, Type>
     */
    public function substitutionFor(Type $receiver): array
    {
        if ($this->typeParams === [] || $receiver->kind !== 'class') {
            return [];
        }
        $map = [];
        foreach ($this->typeParams as $i => $name) {
            $map[$name] = $receiver->args[$i] ?? Type::mixed();
        }

        return $map;
    }
}
