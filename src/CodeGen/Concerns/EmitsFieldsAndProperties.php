<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\CaptureAnalysis;
use SharpPhp\CodeGen\FunctionContext;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\Compiler\Declarator;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\Accessor;
use SharpPhp\Syntax\ArrayCreationExpr;
use SharpPhp\Syntax\AssignExpr;
use SharpPhp\Syntax\DefaultExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\FieldDecl;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\NodeFinder;
use SharpPhp\Syntax\PropertyDecl;

/**
 * Fields and properties: their PHP types and storage, accessors as property hooks (static properties as methods),
 * PHP's rules on redeclared properties, and indexers as ArrayAccess.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsFieldsAndProperties
{
    /** @var array<string, true> "Class::$this->field": fields that hold PHP arrays (MemberSymbol::$phpArrayOf) */
    private array $phpArrayFields = [];

    /**
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $instanceInits
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $staticInits
     */
    private function emitField(FieldDecl $field, array &$instanceInits, array &$staticInits): void
    {
        $this->w->sourceLine = $field->line;
        $visibility = Declarator::visibility($field->modifiers);
        $declaredVisibility = $visibility;
        $static = in_array('static', $field->modifiers, true);
        $readonly = in_array('readonly', $field->modifiers, true) && !$static;
        // A C# readonly array field still has assignable elements, which PHP's readonly forbids;
        // the compiler already rejects assignments to the field itself.
        if ($readonly && $this->resolveType($field->type)->isPhpArray()) {
            $readonly = false;
        }

        foreach ($field->declarators as $declarator) {
            $this->w->sourceLine = $declarator->line;
            $member = $this->currentClass()->members[$declarator->name];
            $visibility = $member->phpPublic ? 'public' : $declaredVisibility;
            $this->emitDoc($field);
            $this->model?->reference($this->file, $declarator, $declarator->name, $member->kind, $member->type, $member);
            $type = $member->type;

            if ($field->isConst && $this->symbolForType($type)?->isFlags === true && $declarator->init !== null) {
                // Its number: the compiler makes the value where the constant is used.
                $value = $this->flagsConstant($declarator->init);
                $this->w->line("$visibility const int " . $member->emittedName() . " = $value;");
                continue;
            }
            if ($field->isConst) {
                if ($declarator->init === null) {
                    throw $this->error('SP0145', 'A const field requires a value to be provided', $declarator);
                }
                if ($type->isDecimal()) {
                    // Its digits (a PHP constant holds no object): the compiler makes the decimal where the constant is used.
                    $decimal = $this->decimalConstant($declarator->init, false)
                        ?? throw $this->startError('SP0133', "The expression being assigned to '{$this->currentClass()->displayName()}.{$declarator->name}' must be constant", $declarator->init);
                    $this->w->line("$visibility const string " . $member->emittedName() . ' = ' . PhpLiteral::string($decimal->invariantText()) . ';');
                    continue;
                }
                if (!$this->isCSharpConstant($declarator->init)) {
                    throw $this->startError('SP0133', "The expression being assigned to '{$this->currentClass()->displayName()}.{$declarator->name}' must be constant", $declarator->init);
                }
                $value = $this->constantValue($declarator->init, $type);
                $decl = $type->isUnknown() ? '' : $this->typeDecl($type) . ' ';
                $this->w->line("$visibility const {$decl}" . $member->emittedName() . " = $value;");
                continue;
            }

            $inherited = $this->inheritedPhpProperty($declarator->name);
            $fieldReadonly = $readonly && ($inherited === null || $inherited->isReadOnly());
            // Model::$casts = new() { ... }: built as the Dictionary it is declared as, stored as a PHP array.
            [$phpType, $default] = $this->storageFor($member->phpArrayOf?->isArray() === true ? $type : $member->phpArrayOf ?? $type, $declarator->init, $fieldReadonly, $static, '$this->' . $declarator->name, 'self::$' . $declarator->name, $instanceInits, $staticInits, $declarator->line);
            if ($member->phpArrayOf !== null && !$member->phpArrayOf->isArray()) {
                $this->phpArrayFields[$this->currentClass()->fqn . '::$this->' . $declarator->name] = true;
            }
            if ($inherited !== null) {
                // A field that redeclares a PHP base class's property (Laravel's Model::$fillable,
                // Command::$signature) must keep its PHP type: none for Laravel's properties.
                $this->checkRedeclaredProperty($inherited, $visibility, $static, $declarator);
                $phpType = $inherited->hasType() ? self::phpTypeOf($inherited->getType()) : '';
                $fieldReadonly = $fieldReadonly && $phpType !== '';
            }
            $line = $visibility . ($static ? ' static' : '') . ($fieldReadonly ? ' readonly' : '') . ($phpType !== '' ? " $phpType" : '') . " \${$declarator->name}";
            $this->w->line($line . ($default !== null ? " = $default" : '') . ';');
        }
    }

    /**
     * The non-private property of the nearest PHP base class that a field named $name redeclares
     * (Laravel's Model::$fillable, Command::$signature), or null.
     */
    private function inheritedPhpProperty(string $name): ?\ReflectionProperty
    {
        $base = $this->currentClass()->baseClass;
        while ($base !== null) {
            $symbol = $this->symbols->find($base);
            if ($symbol === null) {
                return null;
            }
            if ($symbol->external) {
                if (!class_exists($symbol->fqn)) {
                    return null;
                }
                $class = new \ReflectionClass($symbol->fqn);
                if (!$class->hasProperty($name)) {
                    return null;
                }
                $property = $class->getProperty($name);

                return $property->isPrivate() ? null : $property;
            }
            $base = $symbol->baseClass;
        }

        return null;
    }

    /** PHP's rules for redeclaring an inherited property: the same static-ness, no stricter visibility. */
    private function checkRedeclaredProperty(\ReflectionProperty $inherited, string $visibility, bool $static, Node $at): void
    {
        $owner = Type::class($inherited->getDeclaringClass()->getName())->display() . '.' . $inherited->getName();
        $theirs = $inherited->isPublic() ? 'public' : 'protected';
        if ($inherited->isStatic() !== $static) {
            throw $this->error('SP0108', "'{$this->currentClass()->displayName()}.{$inherited->getName()}' must be " . ($inherited->isStatic() ? 'static' : 'an instance field') . " like the inherited member '$owner'", $at);
        }
        if ($visibility === 'private' || ($visibility === 'protected' && $theirs === 'public')) {
            throw $this->error('SP0507', "'{$this->currentClass()->displayName()}.{$inherited->getName()}': cannot change access modifiers of the inherited '$theirs' member '$owner'", $at);
        }
    }

    /** A PHP type declaration as written in code: "?string", "array", "\\Foo\\Bar", "int|string". */
    private static function phpTypeOf(\ReflectionType $type, bool $inUnion = false): string
    {
        if ($type instanceof \ReflectionNamedType) {
            $name = $type->getName();
            $code = $type->isBuiltin() || in_array(strtolower($name), ['self', 'static', 'parent'], true) ? $name : '\\' . $name;

            return !$inUnion && $type->allowsNull() && !in_array($name, ['mixed', 'null'], true) ? '?' . $code : $code;
        }
        if ($type instanceof \ReflectionUnionType) {
            return implode('|', array_map(
                static fn(\ReflectionType $t): string => $t instanceof \ReflectionIntersectionType ? '(' . self::phpTypeOf($t, true) . ')' : self::phpTypeOf($t, true),
                $type->getTypes(),
            ));
        }
        if ($type instanceof \ReflectionIntersectionType) {
            return implode('&', array_map(static fn(\ReflectionType $t): string => self::phpTypeOf($t, true), $type->getTypes()));
        }

        return '';
    }

    /**
     * Decides the PHP type and default value of a field or auto-property and queues
     * non-constant initializers for the constructor / static initializer.
     *
     * @return array{0: string, 1: ?string}
     *
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $instanceInits
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $staticInits
     */
    private function storageFor(Type $type, ?Expr $init, bool $readonly, bool $static, string $instanceTarget, string $staticTarget, array &$instanceInits, array &$staticInits, int $line): array
    {
        // string Name = "x"; may be assigned null later.
        $phpType = (string) ($readonly ? $this->typeDecl($type) : $this->signatureTypeDecl($type));

        if ($init !== null) {
            // protected string[] fillable = { "name" };  a PHP array (Laravel's), which can be the default value.
            if ($type->isPhpArray() && $init instanceof ArrayCreationExpr && $init->elements !== null
                && array_reduce($init->elements, fn(bool $c, Expr $e): bool => $c && $this->isConstantExpression($e), true)) {
                return [$phpType, '[' . implode(', ', array_map(fn(Expr $e): string => $this->constantValue($e, $type->element()), $init->elements)) . ']'];
            }
            if (!$readonly && $this->isConstantExpression($init)) {
                $value = $this->constantValue($init, $type);
                // Only what PHP accepts as a constant expression: no calls ("v" + Pi, typeof(A), default(Color)).
                if (preg_match('/[\w\\\\]\s*\(|->|\bnew\b/', (string) preg_replace('/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s', '', $value)) !== 1) {
                    return [$phpType, $value];
                }
            }
            if ($static) {
                $staticInits[] = [$staticTarget, $init, $type, $line];
            } else {
                $instanceInits[] = [$instanceTarget, $init, $type, $line];
            }

            return [$phpType, null];
        }

        if ($readonly) {
            return [$phpType, null];
        }
        if (!$type->nullable && $this->symbolForType($type)?->isStruct === true) {
            // A field of a struct type holds the struct's default value, never null.
            if ($static) {
                $staticInits[] = [$staticTarget, new DefaultExpr(null), $type, $line];
            } else {
                $instanceInits[] = [$instanceTarget, new DefaultExpr(null), $type, $line];
            }

            return [$phpType, null];
        }

        // An enum field holds the member of value 0 (Color::Red), or 0 of an enum without one and of a [Flags] enum, as in
        // C#; never null.
        $enum = !$type->nullable ? $this->symbolForType($type) : null;
        if ($enum !== null && $enum->isEnum() && ($zero = $this->enumZero($enum)) !== null) {
            return [$phpType, $zero];
        }
        if ($enum !== null && $enum->isEnum() && ($enum->isFlags || $this->canHoldNumbers($enum))) {
            if ($static) {
                $staticInits[] = [$staticTarget, new DefaultExpr(null), $type, $line];
            } else {
                $instanceInits[] = [$instanceTarget, new DefaultExpr(null), $type, $line];
            }

            return [$phpType, null];
        }

        return match (true) {
            $type->isInt() && !$type->nullable => [$phpType, '0'],
            $type->isFloat() && !$type->nullable => [$phpType, '0.0'],
            $type->isBool() && !$type->nullable => [$phpType, 'false'],
            default => [(string) $this->typeDecl($type->withNullable()), 'null'],
        };
    }

    /**
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $instanceInits
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $staticInits
     */
    private function emitProperty(PropertyDecl $property, array &$instanceInits, array &$staticInits): void
    {
        $this->w->sourceLine = $property->line;
        $member = $this->declarator->propertyOf($property) ?? $this->currentClass()->members[$property->name];
        $this->emitDoc($property);
        $this->recordDeclaration($property, $property->name, $member);
        $type = $member->type;
        $visibility = $property->explicitInterface !== null || $member->default !== null || $member->phpPublic ? 'public' : Declarator::visibility($property->modifiers);
        $static = in_array('static', $property->modifiers, true);
        $abstract = in_array('abstract', $property->modifiers, true);
        $name = $property->name;

        $get = $set = null;
        foreach ($property->accessors as $accessor) {
            if ($accessor->kind === 'get') {
                $get = $accessor;
            } else {
                $set = $accessor;
            }
        }
        $isAuto = $property->exprBody === null && array_reduce(
            $property->accessors,
            static fn(bool $carry, Accessor $a): bool => $carry && $a->body === null && $a->exprBody === null,
            true,
        );
        // get-only auto-properties are settable only inside the class (like C# constructor assignment).
        $setVisibility = $member->phpPublic && $set !== null ? 'public' : ($set !== null ? Declarator::visibility($set->modifiers, $visibility) : ($isAuto ? 'private' : $visibility));
        $asymmetric = $this->asymmetricVisibility($visibility, $setVisibility);
        $inherited = $static ? null : $this->propertyPhpType($member);
        // (A property of the runtime library's interface, IEnumerator<int>'s Current, as before: PHP declares it.)
        $phpType = is_string($inherited) ? $inherited : (string) ($inherited === false ? $this->typeDecl($type) : $this->signatureTypeDecl($type));

        if ($abstract) {
            if (!$isAuto) {
                throw $this->error('SP0500', "'$name' cannot declare a body because it is marked abstract", $property);
            }
            $hooks = ($get !== null ? ' get;' : '') . ($set !== null ? ' set;' : '');
            $this->w->line("abstract $visibility $phpType \$$name {{$hooks} }");

            return;
        }

        if ($isAuto) {
            if ($static) {
                [$phpType, $default] = $this->storageFor($type, $property->init, false, true, '', 'self::$' . $name, $instanceInits, $staticInits, $property->line);
                $this->w->line("$visibility static $phpType \$$name" . ($default !== null ? " = $default" : '') . ';');

                return;
            }
            [$phpType, $default] = $this->storageFor($type, $property->init, false, false, '$this->' . $name, '', $instanceInits, $staticInits, $property->line);
            $phpType = is_string($inherited) ? $inherited : $phpType;
            $this->w->line("$visibility$asymmetric $phpType \$$name" . ($default !== null ? " = $default" : '') . ';');

            return;
        }

        $backed = $this->usesField($property);
        if ($property->init !== null && !$backed) {
            throw $this->error('SP8050', "Only auto-implemented properties can have initializers ('$name')", $property);
        }
        if ($static) {
            if ($backed) {
                [$phpType, $default] = $this->storageFor($type, $property->init, false, true, '', 'self::$' . $name, $instanceInits, $staticInits, $property->line);
                $this->w->line("private static $phpType \$$name" . ($default !== null ? " = $default" : '') . ';');
                $this->w->blank();
            }
            $this->emitStaticAccessors($property, $member, $visibility, $setVisibility);

            return;
        }
        $initial = '';
        if ($backed) {
            [$phpType, $default] = $this->storageFor($type, $property->init, false, false, '$this->' . $name, '', $instanceInits, $staticInits, $property->line);
            $phpType = is_string($inherited) ? $inherited : $phpType;
            $initial = $default !== null ? " = $default" : '';
        }

        $this->w->line("$visibility$asymmetric $phpType \$$name$initial {");
        $this->w->indent();

        foreach ($this->accessorsOf($property) as $accessor) {
            $this->w->sourceLine = $accessor->line;
            $this->emitAccessor($accessor, $type, $name, static: false);
        }

        $this->w->outdent();
        $this->w->line('}');
    }

    /**
     * The PHP type of a property that implements or overrides one of a class of the program: that property's, the
     * first one's of the chain, as PHP requires (T Item { get; set; } of IHas<T> where T : Entity is ?Entity in a
     * class of IHas<Dog> too). False for one of the runtime library or PHP code, null for another property.
     */
    private function propertyPhpType(MemberSymbol $member): string|false|null
    {
        $root = null;
        $owner = $member->owner;
        $seen = [];
        // (Not a property that hides a base class's: new string Name.)
        while (($up = $this->inheritedProperty($owner, $member->name)) !== null && !isset($seen[$up->owner->fqn])
            && ($up->owner->isInterface() || ($root ?? $member)->isOverride)) {
            $seen[$up->owner->fqn] = true;
            [$root, $owner] = [$up, $up->owner];
        }

        return $root === null ? null : ($root->owner->external ? false : (string) $this->signatureTypeDecl($root->type));
    }

    /** The instance property of a base class or an interface that a class's property of that name overrides or implements. */
    private function inheritedProperty(TypeSymbol $class, string $name): ?MemberSymbol
    {
        for ($base = $class->baseClass !== null ? $this->symbols->find($class->baseClass) : null; $base !== null; $base = $base->baseClass !== null ? $this->symbols->find($base->baseClass) : null) {
            $property = $base->members[$name] ?? null;
            if ($property !== null && $property->kind === 'property' && !$property->isStatic) {
                return $property;
            }
        }
        foreach ($this->symbols->interfacesOf($class) as $interface) {
            $property = $interface !== $class ? $interface->members[$name] ?? null : null;
            if ($property !== null && $property->kind === 'property' && !$property->isStatic) {
                return $property;
            }
        }

        return null;
    }

    /**
     * A property's accessors; "=> expr" is a get accessor.
     *
     * @return list<Accessor>
     */
    private function accessorsOf(PropertyDecl $property): array
    {
        if ($property->exprBody !== null) {
            return [(new Accessor('get', [], null, $property->exprBody))->at($property->exprBody)];
        }
        // get; next to set { ... }: the automatic one reads or sets the field.
        return array_map(static function (Accessor $a): Accessor {
            if ($a->body !== null || $a->exprBody !== null) {
                return $a;
            }
            $field = (new NameExpr('field', []))->at($a);

            return (new Accessor($a->kind, $a->modifiers, null, $a->kind === 'get' ? $field : (new AssignExpr('=', $field, (new NameExpr('value', []))->at($a)))->at($a)))->at($a);
        }, $property->accessors);
    }

    /** Whether an accessor uses "field", or one is automatic and another is not: the property has storage. */
    private function usesField(PropertyDecl $property): bool
    {
        $custom = array_filter($property->accessors, static fn(Accessor $a): bool => $a->body !== null || $a->exprBody !== null);
        if ($custom !== [] && count($custom) < count($property->accessors)) {
            return true;
        }
        if (isset($this->currentClass()->members['field'])) {
            return false;
        }
        $isField = static fn(Node $n): bool => $n instanceof NameExpr && $n->name === 'field';

        return NodeFinder::all([$property->exprBody, ...$property->accessors], $isField) !== [];
    }

    /**
     * A get/set/init accessor: a PHP property hook for an instance property, the body of the
     * get_X()/set_X() method for a static one.
     */
    private function emitAccessor(Accessor $accessor, Type $type, string $property, bool $static): void
    {
        $isGet = $accessor->kind === 'get';
        $context = new FunctionContext($static, $isGet ? $type : Type::void(), $this->class->typeParamTypes ?? []);
        $context->memberName = $property;
        $context->backingField = [($static ? 'self::$' : '$this->') . $property, $type];
        CaptureAnalysis::analyze($context, [$accessor]);
        $this->inFunction($context, function () use ($accessor, $isGet, $type, $property, $static): void {
            $this->inScope(function () use ($accessor, $isGet, $type, $property, $static): void {
                if (!$isGet) {
                    $this->scope->declare('value', $type, 'parameter');
                }
                if ($accessor->exprBody !== null) {
                    $code = $isGet ? $this->convert($accessor->exprBody, $type)->code : $this->effect($accessor->exprBody);
                    match (true) {
                        $static => $this->w->line($isGet ? "return $code;" : "$code;"),
                        $isGet => $this->w->line("get => $code;"),
                        default => array_map($this->w->line(...), ['set {', "    $code;", '}']),
                    };

                    return;
                }
                if (!$static) {
                    $this->w->line($isGet ? 'get {' : 'set {');
                    $this->w->indent();
                }
                $this->statements($accessor->body->statements ?? []);
                if ($isGet && $accessor->body !== null) {
                    $this->requireReturnOnAllPaths($accessor->body, "'{$this->class?->displayName()}.$property.get'", $accessor);
                }
                if (!$static) {
                    $this->w->outdent();
                    $this->w->line('}');
                }
            });
        });
    }

    /**
     * PHP's asymmetric visibility for a property whose set accessor is less visible than the property:
     * " private(set)" for `public int X { get; private set; }`, nothing when the setter is as visible.
     */
    private function asymmetricVisibility(string $visibility, string $setVisibility): string
    {
        $rank = ['public' => 3, 'protected' => 2, 'private' => 1];

        return $rank[$setVisibility] < $rank[$visibility] ? " $setVisibility(set)" : '';
    }

    /**
     * A static property with accessors as a pair of static methods, as PHP has no hooks on static properties:
     * `static int Count => _items.Count;` => `public static function getCount(): int`, and a setter
     * `setCount(int $value): void` with the set accessor's visibility. Uses of the property call them.
     */
    private function emitStaticAccessors(PropertyDecl $property, \SharpPhp\Semantics\MemberSymbol $member, string $visibility, string $setVisibility): void
    {
        $phpType = (string) $this->signatureTypeDecl($member->type);
        foreach ($this->accessorsOf($property) as $i => $accessor) {
            if ($i > 0) {
                $this->w->blank();
            }
            $this->w->sourceLine = $accessor->line;
            $this->methodNames[$member->owner->fqn . '::' . $member->accessorName($accessor->kind)] = $accessor->kind . '_' . $property->name;
            $this->w->line($accessor->kind === 'get'
                ? "$visibility static function " . $member->accessorName('get') . "(): $phpType"
                : "$setVisibility static function " . $member->accessorName('set') . "($phpType \$value): void");
            $this->w->line('{');
            $this->w->indent();
            $this->emitAccessor($accessor, $member->type, $property->name, static: true);
            $this->w->outdent();
            $this->w->line('}');
        }
    }

    /**
     * The indexers with one parameter that the class declares, as ArrayAccess gives them to PHP code ($grid[0]).
     *
     * @return list<array{member: MemberSymbol, get: ?MemberSymbol, set: ?MemberSymbol}>
     */
    private function arrayAccessIndexers(TypeSymbol $symbol): array
    {
        if (!isset($symbol->members['get_Item']) && !isset($symbol->members['set_Item'])) {
            return [];
        }
        // A collection of the runtime library keeps its own.
        for ($base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null; $base !== null; $base = $base->baseClass !== null ? $this->symbols->find($base->baseClass) : null) {
            if ($base->external && $this->symbols->isSubtypeOf($base->fqn, \ArrayAccess::class)) {
                return [];
            }
        }

        return array_values(array_filter($this->indexersOf($symbol), static fn(array $i): bool => count($i['member']->params) === 1));
    }

    /** @param list<array{member: MemberSymbol, get: ?MemberSymbol, set: ?MemberSymbol}> $indexers */
    private function emitArrayAccess(array $indexers): void
    {
        /** @return list<string> the lines of "$before<the indexer's call>$after;" */
        $call = function (string $accessor, string $arguments, string $before, string $after) use ($indexers): array {
            $usable = array_values(array_filter($indexers, static fn(array $i): bool => $i[$accessor] !== null));
            if ($usable === []) {
                return ['throw new ' . $this->runtime('System\\NotSupportedException') . '();'];
            }
            $calls = array_map(static fn(array $i): string => '$this->' . $i[$accessor]?->emittedName() . "($arguments)", $usable);
            if (count($calls) === 1) {
                return ["$before{$calls[0]}$after;"];
            }
            $specs = array_map(static fn(array $i): string => '[' . PhpLiteral::string($i['member']->params[0]->type->runtimeSpec()) . ']', $usable);

            return [
                $before . 'match (' . $this->runtime('Op') . '::overload([$offset], [' . implode(', ', $specs) . '])) {',
                ...array_map(static fn(string $c, int $n): string => "    $n => $c,", $calls, array_keys($calls)),
                "}$after;",
            ];
        };
        $exists = $call('get', '$offset', '$value = ', '');
        foreach ([
            ['offsetExists(mixed $offset): bool', str_starts_with($exists[0], 'throw') ? ['return false;'] : ['try {', ...array_map(static fn(string $line): string => '    ' . $line, $exists), '', '    return $value !== null;', '} catch (\\Throwable) {', '    return false;', '}']],
            ['offsetGet(mixed $offset): mixed', $call('get', '$offset', 'return ', '')],
            ['offsetSet(mixed $offset, mixed $value): void', $call('set', '$offset, $value', '', '')],
            ['offsetUnset(mixed $offset): void', ['throw new ' . $this->runtime('System\\NotSupportedException') . '();']],
        ] as [$signature, $body]) {
            $this->w->blank();
            $this->w->line("public function $signature");
            $this->w->line('{');
            foreach ($body as $line) {
                $this->w->line($line === '' ? '' : '    ' . $line);
            }
            $this->w->line('}');
        }
    }
}
