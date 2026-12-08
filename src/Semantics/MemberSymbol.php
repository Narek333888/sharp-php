<?php

declare(strict_types=1);

namespace SharpPhp\Semantics;

use SharpPhp\Syntax\MethodDecl;
use SharpPhp\Syntax\PropertyDecl;

/**
 * A member of a type: field, property, method, const, enum case or constructor.
 */
final class MemberSymbol
{
    /** Declared "abstract" (members of project classes only; interface members are not flagged). */
    public bool $isAbstract = false;

    /** Declared virtual, abstract or override: a derived class may override it. */
    public bool $isVirtual = false;

    /** Declared override. */
    public bool $isOverride = false;

    /**
     * The PHP name of a method that hides one of a base class (public new void M(), or M() without
     * override): PHP's methods are all virtual, so the hiding one has a name of its own (M__Derived) and
     * calls choose by the static type, as in C#.
     */
    public ?string $phpName = null;

    /** @var list<MemberSymbol> the other methods of this name in the class; the first one declared holds them */
    public array $overloads = [];

    /** The interface whose member it implements explicitly (void IShape.Draw()): called through that interface only. */
    public ?TypeSymbol $explicitOf = null;

    /** An event with add and remove accessors: += and -= call them. */
    public bool $hasEventAccessors = false;

    /** ref int Find(): its result is a variable. */
    public bool $returnsRef = false;

    /** A private or protected member that a nested type uses: public in PHP. */
    public bool $phpPublic = false;

    /** A member of an interface with a body (a default implementation), and where that was written. */
    public MethodDecl|PropertyDecl|null $default = null;
    public ?ResolutionContext $defaultContext = null;

    /** A runtime method that returns a PHP array for a C# array. */
    public bool $rawArray = false;

    /** The documentation as written (see DocComment::parse()): an XML comment, or the docblock of PHP code. */
    public ?string $doc = null;

    /** An accessor (static or extension property) whose getName() or setName() is a method of some class of the project. */
    public bool $accessorNameTaken = false;

    /** Project properties: visibility of the set accessor, 'init', or null when there is none. */
    public ?string $setter = null;

    /** Project properties without accessor bodies: a get-only one can be assigned in a constructor. */
    public bool $isAutoProperty = false;

    /**
     * Declared internal or protected internal: public within the project (one assembly), but not for
     * implementing an interface member, which takes a public one only (CS0737).
     */
    public bool $isInternal = false;

    /** The C# access as written (public, protected internal, private protected, ...), for C#'s messages; '' if unknown. */
    public string $access = '';

    /** A property of the runtime library that cannot be assigned, or the setter of an indexer that has none in C#. */
    public bool $isGetOnly = false;

    /** Project fields declared readonly. */
    public bool $isReadonly = false;

    /**
     * An extension method: a static method of a non-generic static class whose first parameter is
     * declared "this", so that text.Shout() calls StringExtensions.Shout(text).
     */
    public bool $isExtension = false;

    /** The getter of a property of an extension block (C# 14), lowered to get_Name(): the property's name. */
    public ?string $extensionProperty = null;

    /** A static member of an extension block: the type it extends (string.Repeat(...) for extension(string)). */
    public ?Type $staticExtensionOf = null;

    /** A LINQ method that the runtime collections have for PHP code (see EnumerableMethods); to C# it is an extension method. */
    public bool $isLinq = false;

    /** @var array{0: string, 1: string}|null a type parameter, and the PHP parameter that receives its default(T) (@sharp-default) */
    public ?array $defaultOf = null;

    /** @var array{0: string, 1: string}|null a type parameter, and the PHP parameter that receives its type spec (@sharp-type) */
    public ?array $typeSpecOf = null;

    /** @var array{0: string, 1: string}|null a type parameter, and the PHP parameter that receives a comparer for chars (@sharp-ordinal) */
    public ?array $ordinalOf = null;

    /** @var array<string, string> runtime methods: type parameter => PHP parameter that receives its class (@sharp-reified) */
    public array $reified = [];

    /** A local function, compiled to a private method of the type around it. */
    public bool $isLocalFunction = false;

    /**
     * Runtime library: the instance method that "obj.Name(...)" calls when the static method Name
     * has a twin for instances (Regex.IsMatch(input, pattern) and regex.IsMatch(input)), see
     * "@sharp-instance Name". Its own name is the PHP one; $csharpName is "Name".
     */
    public ?MemberSymbol $instanceVariant = null;

    /**
     * A field or method that PHP code reads (in a class derived from a PHP class: Laravel's $casts,
     * rules()): the List/Dictionary/HashSet type it was declared with. A field holds a PHP array ($type
     * is that); a method returns one to PHP and keeps $type, as calls from SharpPHP convert it back.
     * Null for other members.
     */
    public ?Type $phpArrayOf = null;

    /** A positional record's property that the compiler makes of a parameter. */
    public bool $isPositional = false;

    /** Declared required: an object initializer must set it, unless the constructor does ([SetsRequiredMembers]). */
    public bool $isRequired = false;

    /** The text of [Obsolete("text", true)]: using it is an error (CS0619). */
    public ?string $obsolete = null;

    /** @var list<\SharpPhp\Syntax\AttributeNode> */
    public array $attributes = [];

    /** A field-like event: outside its class only += and -= may be applied to it (CS0070). */
    public bool $isEvent = false;

    /** @var array<string, list<string|Type>> a generic method's constraints (see TypeSymbol::$constraints) */
    public array $constraints = [];

    public ?string $csharpName = null;

    /**
     * A runtime method's C# overloads ("@sharp-overload") have the PHP method itself here: what a call with a dynamic
     * argument binds to, as C# binds such a call at run time (Math.Round(d) of a dynamic d is Round(double) when d is
     * a double), its result dynamic.
     */
    public ?MemberSymbol $dynamic = null;

    /**
     * A static method of the runtime library that implements a C# operator, from its "@sharp-operator"
     * tag: "+" or "-" (date + span, end - start; a one-parameter "-" is the negation -span), or
     * "compare" for <, >, <=, >=, == and != (the method returns negative, zero or positive).
     */
    public ?string $operator = null;

    /** Project constants: the initializer expression (const bool Verbose = true;). */
    public ?\SharpPhp\Syntax\Expr $constantValue = null;

    /**
     * Static property with accessor bodies. PHP has no static property hooks, so it is
     * compiled to get_Name()/set_Name($value) methods (the names C# uses internally).
     */
    public bool $isStaticAccessor = false;

    /** @var array{0: string, 1: int, 2: int}|null where it is declared: file, line, column */
    public ?array $location = null;

    /**
     * @param list<ParameterSymbol> $params
     * @param list<string> $typeParams
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly bool $isStatic,
        public Type $type,
        public readonly TypeSymbol $owner,
        public array $params = [],
        public array $typeParams = [],
        public string $visibility = 'public',
    ) {}

    public function isValue(): bool
    {
        return $this->kind === 'field' || $this->kind === 'property';
    }

    /**
     * "Item.Price" or, for a method, "Item.Buy(int, string)", as C# names members in diagnostics (no namespace); with
     * the type arguments of $receiver, a value of its type: "List<int>.Add(int)".
     */
    /** The operator a method of a user-defined operator stands for. */
    private const OPERATOR_SYMBOLS = [
        'op_UnaryPlus' => '+', 'op_UnaryNegation' => '-', 'op_LogicalNot' => '!', 'op_OnesComplement' => '~', 'op_Increment' => '++',
        'op_Decrement' => '--', 'op_True' => 'true', 'op_False' => 'false', 'op_Addition' => '+', 'op_Subtraction' => '-',
        'op_Multiply' => '*', 'op_Division' => '/', 'op_Modulus' => '%', 'op_BitwiseAnd' => '&', 'op_BitwiseOr' => '|',
        'op_ExclusiveOr' => '^', 'op_LeftShift' => '<<', 'op_RightShift' => '>>', 'op_UnsignedRightShift' => '>>>',
        'op_Equality' => '==', 'op_Inequality' => '!=', 'op_LessThan' => '<', 'op_GreaterThan' => '>', 'op_LessThanOrEqual' => '<=',
        'op_GreaterThanOrEqual' => '>=',
    ];

    /** The member's name as C# writes it: "Add", "operator +" of op_Addition, "implicit operator decimal" of op_Implicit. */
    public function shownName(): string
    {
        return match (true) {
            isset(self::OPERATOR_SYMBOLS[$this->name]) => 'operator ' . self::OPERATOR_SYMBOLS[$this->name],
            $this->name === 'op_Implicit' || $this->name === 'op_Explicit' => strtolower(substr($this->name, 3)) . ' operator ' . $this->type->display(),
            default => $this->csharpName ?? $this->name,
        };
    }

    public function displayName(?Type $receiver = null): string
    {
        $owner = $this->owner->displayName();
        $subst = [];
        if ($receiver !== null && $receiver->kind === 'class' && $receiver->args !== [] && strcasecmp((string) $receiver->class, $this->owner->fqn) === 0) {
            $owner = $receiver->withNullable(false)->display();
            foreach ($this->owner->typeParams as $i => $param) {
                if (isset($receiver->args[$i])) {
                    $subst[$param] = $receiver->args[$i];
                }
            }
        }
        if (in_array($this->name, ['get_Item', 'set_Item'], true)) {
            $params = $this->name === 'get_Item' ? $this->params : array_slice($this->params, 0, -1);

            return $owner . '.this[' . ParameterSymbol::describeTypes($params, $subst) . ']';
        }
        $constructor = $this->kind === 'constructor' || $this->name === '__construct';
        if ($this->kind !== 'method' && !$constructor) {
            return $owner . '.' . ($this->csharpName ?? $this->name);
        }
        // A constructor is "Order.Order(int)", a local function "Total(int)", a generic method "Map<T>(T)", an operator
        // "Money.operator +(Money, Money)", a conversion "Money.implicit operator decimal(Money)".
        $name = match (true) {
            $constructor => $owner . '.' . $this->owner->displayName(typeParams: false),
            $this->isLocalFunction => $this->name,
            default => $owner . '.' . $this->shownName(),
        };
        $typeParams = !$constructor && $this->typeParams !== [] ? '<' . implode(', ', $this->typeParams) . '>' : '';

        return $name . $typeParams . '(' . ParameterSymbol::describeTypes($this->params, $subst) . ')';
    }

    /**
     * The member's name in the generated PHP: methods and constants of the project follow PSR-1 (getTotal, MAX_ITEMS),
     * PHP's own members keep theirs.
     */
    public function emittedName(): string
    {
        if ($this->phpName !== null || $this->owner->external) {
            return $this->phpName ?? $this->name;
        }
        if ($this->kind === 'method') {
            // The getter of an extension property (get_Name) is getName.
            return match (true) {
                $this->extensionProperty !== null && str_starts_with($this->name, 'get_') => $this->accessorNamed('get', $this->extensionProperty),
                // Indexers and operators: getItem(), opAddition().
                preg_match('/^(get|set|op|add|remove)_(\w+)$/', $this->name, $m) === 1 && ($m[1] !== 'get' && $m[1] !== 'set' || $m[2] === 'Item') => $m[1] . ucfirst($m[2]),
                default => Names::phpMethod($this->name),
            };
        }
        if ($this->kind === 'const' && !$this->owner->isEnum()) {
            $name = Names::phpConstant($this->name);

            // const int MaxItems and const int MAX_ITEMS in one class: the first keeps its name.
            return $name === $this->name || !isset($this->owner->members[$name]) ? $name : $this->name;
        }

        return $this->name;
    }

    /** The PHP method of a static property's accessor: getTitle, or getTitleProperty when a method is called that. */
    public function accessorName(string $kind): string
    {
        return $this->accessorNamed($kind, $this->name);
    }

    private function accessorNamed(string $kind, string $property): string
    {
        $name = $kind . ucfirst($property);

        return $this->accessorNameTaken && !$this->owner->external ? $name . 'Property' : $name;
    }
}
