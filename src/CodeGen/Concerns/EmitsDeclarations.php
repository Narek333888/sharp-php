<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\FunctionContext;
use SharpPhp\Compiler\Declarator;
use SharpPhp\Semantics\DocComment;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\Accessor;
use SharpPhp\Syntax\Argument;
use SharpPhp\Syntax\ArrayCreationExpr;
use SharpPhp\Syntax\AssignExpr;
use SharpPhp\Syntax\AwaitExpr;
use SharpPhp\Syntax\BinaryExpr;
use SharpPhp\Syntax\Block;
use SharpPhp\Syntax\CompilationUnit;
use SharpPhp\Syntax\ConditionalExpr;
use SharpPhp\Syntax\DefaultExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\FieldDecl;
use SharpPhp\Syntax\LambdaExpr;
use SharpPhp\Syntax\LiteralExpr;
use SharpPhp\Syntax\MemberAccessExpr;
use SharpPhp\Syntax\MethodDecl;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\NameOfExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\NodeFinder;
use SharpPhp\Syntax\Parameter;
use SharpPhp\Syntax\PropertyDecl;
use SharpPhp\Syntax\ReturnStmt;
use SharpPhp\Syntax\TupleExpr;
use SharpPhp\Syntax\TypeDecl;
use SharpPhp\Syntax\TypeOfExpr;
use SharpPhp\Syntax\UnaryExpr;
use SharpPhp\Syntax\YieldStmt;

/**
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsDeclarations
{
    /** @var array<string, true> "Class::$this->field": fields that hold PHP arrays (MemberSymbol::$phpArrayOf) */
    private array $phpArrayFields = [];

    /** @var array<int, true> the names of constants whose decimal value is being worked out */
    private array $decimalNames = [];

    private function emitType(TypeDecl $decl): void
    {
        $this->class = $this->declarator->symbolOf($decl);
        $this->classDecl = $decl;
        $this->w->sourceLine = $decl->line;

        if ($this->model !== null && $decl->nameLine > 0) {
            $at = new \SharpPhp\Syntax\EmptyStmt();
            [$at->line, $at->column] = [$decl->nameLine, $decl->nameColumn];
            $this->model->reference($this->file, $at, $decl->name, 'type', Type::class($this->class->fqn), symbol: $this->class);
        }
        try {
            match ($decl->kind) {
                'enum' => $this->emitEnum($decl, $this->class),
                'interface' => $this->emitInterface($decl, $this->class),
                default => $this->emitClass($decl, $this->class),
            };
        } finally {
            $this->class = null;
            $this->classDecl = null;
        }
    }

    /**
     * The docblock of a declaration: what its XML comment says (PHPDoc, as PSR-5 and PSR-19 have it), and its type
     * parameters.
     *
     * @param list<string> $typeParams
     * @param list<ParameterSymbol> $params
     */
    private function emitDoc(?Node $node, array $typeParams = [], array $params = [], ?Type $returns = null): void
    {
        $doc = $node?->doc !== null ? DocComment::parse($node->doc) : new DocComment();
        $lines = [];
        foreach ([$doc->summary, $doc->remarks, $doc->example] as $text) {
            if ($text !== '') {
                array_push($lines, ...($lines !== [] ? [''] : []), ...explode("\n", $text));
            }
        }
        $tags = [];
        foreach ($typeParams as $name) {
            $tags[] = rtrim("@template $name " . self::oneLine($doc->typeParams[$name] ?? ''));
        }
        foreach ($params as $param) {
            $description = $doc->params[$param->name] ?? '';
            if ($description !== '') {
                $tags[] = '@param ' . $this->docType($param->type) . ($param->modifier === 'params' ? ' ...' : ' ') . '$' . $param->name . ' ' . self::oneLine($description);
            }
        }
        if ($doc->returns !== '' && $returns !== null && $returns->kind !== 'void') {
            $tags[] = '@return ' . $this->docType($returns) . ' ' . self::oneLine($doc->returns);
        }
        foreach ($doc->exceptions as $type => $description) {
            $symbol = $this->resolver->findClass($type, $this->ctx);
            $tags[] = rtrim('@throws ' . ($symbol !== null ? $this->classRef($symbol->fqn) : $type) . ' ' . self::oneLine($description));
        }
        $obsolete = $node?->attribute('Obsolete');
        if ($obsolete !== null) {
            $tags[] = rtrim('@deprecated ' . self::oneLine($obsolete->text() ?? ''));
        }
        if ($lines !== [] && $tags !== []) {
            $lines[] = '';
        }
        $lines = array_map(static fn (string $line): string => str_replace(['*/', '@sharp-', '@internal'], ['* /', '@ sharp-', '@ internal'], $line), [...$lines, ...$tags]);
        if (count($lines) === 1 && !str_starts_with($lines[0], '@')) {
            $this->w->line("/** {$lines[0]} */");
        } elseif ($lines !== []) {
            $this->w->line('/**');
            foreach ($lines as $line) {
                $this->w->line(rtrim(" * $line"));
            }
            $this->w->line(' */');
        }
        foreach ($node !== null ? $this->attributes($node) : [] as $attribute) {
            $this->w->line($attribute);
        }
    }

    /** .NET's attributes that say something to the compiler, or to tools, only. */
    private const KNOWN_ATTRIBUTES = [
        'Flags', 'Obsolete', 'AttributeUsage', 'Serializable', 'NonSerialized', 'ThreadStatic', 'CLSCompliant', 'Conditional', 'MTAThread', 'STAThread',
        'CallerMemberName', 'CallerLineNumber', 'CallerFilePath', 'CallerArgumentExpression',
        'MethodImpl', 'InlineArray', 'SkipLocalsInit', 'ModuleInitializer', 'InternalsVisibleTo', 'CompilerGenerated', 'OverloadResolutionPriority', 'IndexerName', 'EnumeratorCancellation', 'AsyncMethodBuilder', 'CollectionBuilder', 'InterpolatedStringHandler',
        'SetsRequiredMembers', 'NotNull', 'MaybeNull', 'NotNullWhen', 'MaybeNullWhen', 'NotNullIfNotNull', 'AllowNull', 'DisallowNull', 'DoesNotReturn', 'DoesNotReturnIf', 'MemberNotNull', 'MemberNotNullWhen', 'StringSyntax', 'UnscopedRef', 'ConstantExpected', 'Experimental',
        'SuppressMessage', 'ExcludeFromCodeCoverage', 'RequiresUnreferencedCode', 'RequiresDynamicCode', 'DynamicDependency', 'DynamicallyAccessedMembers', 'UnconditionalSuppressMessage', 'GeneratedCode',
        'DebuggerDisplay', 'DebuggerStepThrough', 'DebuggerBrowsable', 'DebuggerHidden', 'DebuggerNonUserCode', 'DebuggerTypeProxy', 'StackTraceHidden',
        'StructLayout', 'FieldOffset', 'DllImport', 'MarshalAs', 'ComVisible', 'Guid', 'In', 'Out', 'Optional',
        'JsonPropertyName', 'JsonIgnore', 'JsonInclude', 'JsonRequired', 'JsonConstructor',
        'Description', 'DisplayName', 'Category', 'DefaultValue', 'Browsable', 'EditorBrowsable', 'DefaultMember',
    ];

    /**
     * The attributes of a declaration as PHP's: [Table("users")] of a PHP class or of an attribute of the program is
     * #[Table('users')], so that PHP code (a framework) reads them by reflection.
     *
     * @return list<string>
     */
    private function attributes(Node $node, ?string $target = null): array
    {
        $result = $seen = [];
        if ($node instanceof TypeDecl && $this->class !== null && $this->symbols->isSubtypeOf($this->class->fqn, Names::RUNTIME_NAMESPACE . '\\System\\Attribute')) {
            $result[] = '#[\\Attribute(\\Attribute::TARGET_ALL | \\Attribute::IS_REPEATABLE)]';
        }
        foreach ($node->attributes as $attribute) {
            $own = $node instanceof PropertyDecl ? 'property' : ($node instanceof FieldDecl ? 'field' : 'method');
            if ($attribute->target !== null && $attribute->target !== ($target ?? ($node instanceof TypeDecl ? 'type' : $own))) {
                continue;
            }
            $code = $this->attribute($attribute, $seen);
            if ($code !== null) {
                $result[] = $code;
            }
        }

        return $result;
    }

    /** @param array<string, true> $seen the attributes that the declaration has already */
    private function attribute(\SharpPhp\Syntax\AttributeNode $attribute, array &$seen): ?string
    {
        $name = $attribute->name->name;
        $symbol = $this->resolver->findClass($name . 'Attribute', $this->ctx) ?? $this->resolver->findClass($name, $this->ctx);
        if ($symbol === null || ($symbol->external && self::isRuntimeLibrary($symbol))) {
            foreach (self::KNOWN_ATTRIBUTES as $known) {
                if ($attribute->is($known)) {
                    return null;
                }
            }
            throw $this->error('SP0246', "The type or namespace name '{$name}Attribute' could not be found (are you missing a using directive or an assembly reference?)", $attribute);
        }
        $isAttribute = $symbol->external
            ? class_exists($symbol->fqn) && (new \ReflectionClass($symbol->fqn))->getAttributes(\Attribute::class) !== []
            : $this->symbols->isSubtypeOf($symbol->fqn, Names::RUNTIME_NAMESPACE . '\\System\\Attribute');
        if (!$isAttribute) {
            throw $this->error('SP0616', "'{$symbol->csharpName()}' is not an attribute class", $attribute);
        }
        if ($symbol->isAbstract) {
            throw $this->error('SP0653', "Cannot apply attribute class '{$symbol->csharpName()}' because it is abstract", $attribute);
        }
        $usage = $this->declarator->attributeUsage($symbol);
        if (isset($seen[$symbol->fqn]) && !$symbol->external && !($usage['AllowMultiple'] ?? false)) {
            throw $this->error('SP0579', "Duplicate '{$attribute->name->name}' attribute", $attribute);
        }
        $seen[$symbol->fqn] = true;
        $params = $this->symbols->constructorParams($symbol) ?? [];
        $name = $symbol->csharpName();
        $this->checkArguments($attribute->args, $params, $name, $this->signature("$name.{$symbol->shortName()}", $params), $attribute, constructor: true, runtime: false);
        $this->trial(fn (): array => $this->arguments($attribute->args, $params));
        $codes = [];
        foreach ($attribute->args as $i => $argument) {
            $param = $params[$i] ?? null;
            foreach ($argument->name !== null ? $params : [] as $named) {
                $param = $named->name === $argument->name ? $named : $param;
            }
            $codes[] = ($argument->name !== null ? "{$argument->name}: " : '') . $this->attributeValue($argument->value, $param->type ?? Type::mixed(), $symbol->external);
        }
        foreach ($attribute->properties as $property => $value) {
            $member = $this->symbols->findMember($symbol, $property);
            if ($member === null && !$symbol->external) {
                throw $this->error('SP0246', "The type or namespace name '$property' could not be found (are you missing a using directive or an assembly reference?)", $value);
            }
            if ($member !== null && !$symbol->external) {
                $this->requireWritable($member, $value, initializer: true);
            }
            $codes[] = "$property: " . $this->attributeValue($value, $member->type ?? Type::mixed(), $symbol->external);
        }

        return '#[' . $this->classRef($symbol->fqn) . ($codes !== [] ? '(' . implode(', ', $codes) . ')' : '') . ']';
    }

    /** An argument of an attribute: a constant, a type, or an array of these. */
    private function attributeValue(Expr $value, Type $expected, bool $phpCode): string
    {
        if ($value instanceof \SharpPhp\Syntax\TypeOfExpr) {
            $type = $this->resolveType($value->type);

            return $type->isClass() ? $this->classRef((string) $type->class) . '::class' : self::phpString($type->describe());
        }
        $items = match (true) {
            $value instanceof \SharpPhp\Syntax\ArrayCreationExpr => $value->elements,
            $value instanceof \SharpPhp\Syntax\CollectionExpr => $value->elements,
            default => null,
        };
        if ($items !== null) {
            $element = $expected->isArray() ? $expected->element() : Type::mixed();
            $codes = '[' . implode(', ', array_map(fn (Expr $item): string => $this->attributeValue($item, $element, $phpCode), $items)) . ']';
            $spec = $this->arraySpec($element);

            return $phpCode || !$expected->isArray() ? $codes : 'new ' . $this->runtime('System\\Array_') . "($codes" . ($spec !== null ? ", $spec" : '') . ')';
        }
        if (!$this->isCSharpConstant($value) || $this->symbolForType($expected)?->isFlags === true) {
            throw $this->error('SP0182', 'An attribute argument must be a constant expression, typeof expression or array creation expression of an attribute parameter type', $value);
        }
        $this->trial(fn (): Emitted => $this->convert($value, $expected));

        return $this->constantValue($value, $expected);
    }

    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /** A type as PHPDoc writes it: int, list<string>, array<string, int>, ?Person. */
    private function docType(Type $type): string
    {
        $code = match ($type->kind) {
            'int', 'float', 'bool', 'string', 'mixed', 'void' => $type->kind,
            'char' => 'string',
            'typeparam' => (string) $type->param,
            'array' => 'array<' . $this->docType($type->element()) . '>',
            'iterable' => 'iterable<' . $this->docType($type->element()) . '>',
            'closure' => '\\Closure',
            'class' => $type->isAnonymous() ? 'object' : $this->classRef((string) $type->class) . ($type->args !== [] ? '<' . implode(', ', array_map($this->docType(...), $type->args)) . '>' : ''),
            default => 'mixed',
        };

        return $type->nullable && $code !== 'mixed' ? $code . '|null' : $code;
    }

    /** Hovering a declaration's own name shows it, as hovering its uses does. */
    private function recordDeclaration(Node $node, string $name, MemberSymbol $member): void
    {
        if ($this->model !== null && $node->nameLine > 0) {
            $at = new \SharpPhp\Syntax\EmptyStmt();
            [$at->line, $at->column] = [$node->nameLine, $node->nameColumn];
            $this->model->reference($this->file, $at, $name, $member->kind, $member->type, $member);
        }
    }

    // ------------------------------------------------------------------
    // Classes, structs and records
    // ------------------------------------------------------------------

    private function emitClass(TypeDecl $decl, TypeSymbol $symbol): void
    {
        $modifiers = $decl->modifiers;
        $prefix = match (true) {
            in_array('abstract', $modifiers, true) => 'abstract ',
            in_array('sealed', $modifiers, true), in_array('static', $modifiers, true), $decl->kind === 'struct' => 'final ',
            default => '',
        };
        $header = $prefix . 'class ' . Names::shortName($symbol->fqn);
        if ($symbol->baseClass !== null) {
            $header .= ' extends ' . $this->classRef($symbol->baseClass);
        }
        $implements = array_map(fn (string $i): string => $this->classRef($i), $symbol->interfaces);
        if ($this->recordSerializesItself($symbol)) {
            $implements[] = '\\JsonSerializable';
        }
        if ($symbol->isStruct) {
            $implements[] = $this->runtime('ValueType');
        }
        $indexers = $this->arrayAccessIndexers($symbol);
        if ($indexers !== [] && !$this->symbols->isSubtypeOf($symbol->fqn, \ArrayAccess::class)) {
            $implements[] = '\\ArrayAccess';
        }
        if ($implements !== []) {
            $header .= ' implements ' . implode(', ', $implements);
        }

        $this->emitDoc($decl, $decl->typeParams);
        $this->w->line($header);
        $this->w->line('{');
        $this->w->indent();

        $consts = $fields = $properties = $methods = [];
        $constructor = null;
        $constructors = [];
        $staticConstructor = null;
        $finalizer = null;
        foreach ($decl->members as $member) {
            if ($this->declarator->isLeftOut($member)) {
                continue;
            }
            match (true) {
                $member instanceof FieldDecl => $member->isConst ? $consts[] = $member : $fields[] = $member,
                $member instanceof PropertyDecl => $properties[] = $member,
                $member instanceof MethodDecl && $member->kind === 'constructor' => $constructors[] = $constructor = $member,
                $member instanceof MethodDecl && $member->kind === 'static_constructor' => $staticConstructor = $member,
                $member instanceof MethodDecl && $member->kind === 'finalizer' => $finalizer = $member,
                $member instanceof MethodDecl => $methods[] = $member,
                default => null,
            };
        }

        /** @var list<array{0: string, 1: Expr, 2: Type, 3: int}> $instanceInits */
        $instanceInits = [];
        /** @var list<array{0: string, 1: Expr, 2: Type, 3: int}> $staticInits */
        $staticInits = [];

        $sections = 0;
        foreach ([$consts, $fields] as $group) {
            if ($group === []) {
                continue;
            }
            if ($sections++ > 0) {
                $this->w->blank();
            }
            foreach ($group as $field) {
                $this->inOrigin($field, function () use ($field, &$instanceInits, &$staticInits): void {
                    $this->emitField($field, $instanceInits, $staticInits);
                });
            }
        }

        foreach ($properties as $property) {
            if ($sections++ > 0) {
                $this->w->blank();
            }
            $this->inOrigin($property, function () use ($property, &$instanceInits, &$staticInits): void {
                $this->emitProperty($property, $instanceInits, $staticInits);
            });
        }

        if ($this->declarator->usesJson && !$symbol->isStatic) {
            $this->emitMemberTypes($symbol, $sections);
        }
        if ($this->declarator->usesReflection) {
            $this->emitMemberKinds($symbol, $sections);
        }
        $ownReified = $this->ownReified($symbol);
        foreach ($ownReified as $param) {
            if ($sections++ > 0) {
                $this->w->blank();
            }
            $this->w->line("/** @internal what $param stands for */");
            $this->w->line("protected ?string \$type$param = null;");
        }
        if ($constructor !== null || $instanceInits !== [] || $decl->recordParams !== [] || $symbol->reified !== [] || $this->passesTypes($symbol)) {
            if ($sections++ > 0) {
                $this->w->blank();
            }
            $this->inOrigin($constructor ?? $decl, fn () => count($symbol->constructors) > 1
                ? $this->emitConstructors($constructors, $decl, $symbol, $instanceInits)
                : $this->emitConstructor($constructor, $decl, $symbol, $instanceInits));
        }

        foreach ($methods as $method) {
            if ($sections++ > 0) {
                $this->w->blank();
            }
            $this->inOrigin($method, fn () => $this->emitMethod($method, false));
        }

        $this->emitDefaults($symbol, $sections);
        $getEnumerator = $this->ownGetEnumerator($symbol);
        if ($getEnumerator !== null) {
            $this->w->blank();
            $this->w->line('public function getIterator(): \\Iterator');
            $this->w->line('{');
            $this->w->line('    return ' . $this->runtime('Enumerator') . '::iterate($this->' . $getEnumerator->emittedName() . '());');
            $this->w->line('}');
        }
        if (isset($symbol->members['Count']) && $symbol->members['Count']->isValue() && array_filter($this->symbols->sequencesOf($symbol), static fn (Type $t): bool => $t->collectionInterface() !== 'IEnumerable') !== []) {
            $this->w->blank();
            $this->w->line('public function count(): int');
            $this->w->line('{');
            $this->w->line('    return $this->Count;');
            $this->w->line('}');
        }
        if ($finalizer !== null) {
            if ($sections++ > 0) {
                $this->w->blank();
            }
            $this->tolerating(fn () => $this->emitFinalizer($finalizer, $symbol));
        }

        if ($symbol->isRecord && !isset($symbol->members['ToString'])) {
            if ($sections++ > 0) {
                $this->w->blank();
            }
            $this->emitRecordToString($decl);
        }
        // Records and structs are equal when their fields are (C#'s record equality and ValueType.Equals),
        // with a hash code to match, so that they work as Dictionary keys and HashSet items.
        if ($symbol->isStruct) {
            $this->emitStructClone($symbol);
        }
        if (($symbol->isRecord || $symbol->isStruct) && !isset($symbol->members['Equals'])) {
            $this->w->blank();
            $this->emitObjectMember('Equals', 'return $other instanceof self && $other::class === static::class && ' . $this->runtime('Op') . '::fieldsEqual($this, $other);');
        }
        if (($symbol->isRecord || $symbol->isStruct) && !isset($symbol->members['GetHashCode'])) {
            $this->w->blank();
            $this->emitObjectMember('GetHashCode', 'return ' . $this->runtime('Op') . '::fieldsHash($this);');
        }
        if ($this->recordSerializesItself($symbol)) {
            // Records are data: as JSON (json_encode, a Laravel controller's result) they are their properties.
            $this->w->blank();
            $this->w->line('public function jsonSerialize(): \\stdClass');
            $this->w->line('{');
            $this->w->line('    return ' . $this->runtime('Json') . '::properties($this);');
            $this->w->line('}');
        }
        foreach ($this->objectMembersRequiredByInterfaces($symbol) as $name) {
            $this->w->blank();
            $this->emitObjectMember($name, match ($name) {
                'ToString' => 'return ' . $this->runtime('TypeName') . '::ofClass(static::class);',
                'Equals' => 'return $this === $other;',
                default => 'return \\spl_object_id($this);',
            });
        }

        if ($indexers !== []) {
            $this->emitArrayAccess($indexers);
        }
        if (isset($symbol->members['ToString']) || $symbol->isRecord) {
            $toString = null;
            foreach (\SharpPhp\Semantics\Signatures::own($symbol, 'ToString') as $candidate) {
                $toString = $toString === null || $candidate->params === [] ? $candidate : $toString;
            }
            if ($toString === null || ($toString->kind === 'method' && !$toString->isStatic && $toString->params === [])) {
                $this->w->blank();
                $this->w->line('public function __toString(): string');
                $this->w->line('{');
                $this->w->line('    return $this->toString();');
                $this->w->line('}');
            }
        }

        if ($staticInits !== [] || $staticConstructor !== null) {
            $this->w->blank();
            $this->emitStaticInitializer($staticInits, $staticConstructor);
            $this->staticInitCalls[] = Names::shortName($symbol->fqn) . '::sharpStaticConstructor();';
        }

        $this->w->outdent();
        $this->w->line('}');
    }

    /** A copy of a struct copies the structs in its fields too. */
    private function emitStructClone(TypeSymbol $symbol): void
    {
        $lines = [];
        foreach ($symbol->members as $member) {
            $stored = $member->kind === 'field' || ($member->kind === 'property' && $member->isAutoProperty);
            if ($stored && !$member->isStatic && $this->isMutableStruct($member->type)) {
                $lines[] = $member->type->nullable
                    ? "    \$this->{$member->name} = " . $this->runtime('Op') . "::copy(\$this->{$member->name});"
                    : "    \$this->{$member->name} = clone \$this->{$member->name};";
            }
        }
        if ($lines !== []) {
            $this->w->blank();
            foreach (['public function __clone(): void', '{', ...$lines, '}'] as $line) {
                $this->w->line($line);
            }
        }
    }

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
                        ?? throw $this->error('SP0133', "The expression being assigned to '{$this->currentClass()->csharpName()}.{$declarator->name}' must be constant", $declarator->init);
                    $this->w->line("$visibility const string " . $member->emittedName() . ' = ' . self::phpString($decimal->invariantText()) . ';');
                    continue;
                }
                if (!$this->isCSharpConstant($declarator->init)) {
                    throw $this->error('SP0133', "The expression being assigned to '{$this->currentClass()->csharpName()}.{$declarator->name}' must be constant", $declarator->init);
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
        $owner = \SharpPhp\Runtime\TypeName::ofClass($inherited->getDeclaringClass()->getName()) . '.' . $inherited->getName();
        $theirs = $inherited->isPublic() ? 'public' : 'protected';
        if ($inherited->isStatic() !== $static) {
            throw $this->error('SP0108', "'{$this->currentClass()->csharpName()}.{$inherited->getName()}' must be " . ($inherited->isStatic() ? 'static' : 'an instance field') . " like the inherited member '$owner'", $at);
        }
        if ($visibility === 'private' || ($visibility === 'protected' && $theirs === 'public')) {
            throw $this->error('SP0507', "'{$this->currentClass()->csharpName()}.{$inherited->getName()}': cannot change access modifiers of the inherited '$theirs' member '$owner'", $at);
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
                static fn (\ReflectionType $t): string => $t instanceof \ReflectionIntersectionType ? '(' . self::phpTypeOf($t, true) . ')' : self::phpTypeOf($t, true),
                $type->getTypes(),
            ));
        }
        if ($type instanceof \ReflectionIntersectionType) {
            return implode('&', array_map(static fn (\ReflectionType $t): string => self::phpTypeOf($t, true), $type->getTypes()));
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
                && array_reduce($init->elements, fn (bool $c, Expr $e): bool => $c && $this->isConstantExpression($e), true)) {
                return [$phpType, '[' . implode(', ', array_map(fn (Expr $e): string => $this->constantValue($e, $type->element()), $init->elements)) . ']'];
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
            static fn (bool $carry, Accessor $a): bool => $carry && $a->body === null && $a->exprBody === null,
            true,
        );
        // get-only auto-properties are settable only inside the class (like C# constructor assignment).
        $setVisibility = $member->phpPublic && $set !== null ? 'public' : ($set !== null ? Declarator::visibility($set->modifiers, $visibility) : ($isAuto ? 'private' : $visibility));
        $asymmetric = $this->asymmetricVisibility($visibility, $setVisibility);
        $phpType = (string) $this->typeDecl($type);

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
        $custom = array_filter($property->accessors, static fn (Accessor $a): bool => $a->body !== null || $a->exprBody !== null);
        if ($custom !== [] && count($custom) < count($property->accessors)) {
            return true;
        }
        if (isset($this->currentClass()->members['field'])) {
            return false;
        }
        $isField = static fn (Node $n): bool => $n instanceof NameExpr && $n->name === 'field';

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
        self::analyzeCaptures($context, [$accessor]);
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
                    $this->requireReturnOnAllPaths($accessor->body, "'{$this->class?->csharpName()}.$property.get'", $accessor);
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

        return array_values(array_filter($this->indexersOf($symbol), static fn (array $i): bool => count($i['member']->params) === 1));
    }

    /** @param list<array{member: MemberSymbol, get: ?MemberSymbol, set: ?MemberSymbol}> $indexers */
    private function emitArrayAccess(array $indexers): void
    {
        /** @return list<string> the lines of "$before<the indexer's call>$after;" */
        $call = function (string $accessor, string $arguments, string $before, string $after) use ($indexers): array {
            $usable = array_values(array_filter($indexers, static fn (array $i): bool => $i[$accessor] !== null));
            if ($usable === []) {
                return ['throw new ' . $this->runtime('System\\NotSupportedException') . '();'];
            }
            $calls = array_map(static fn (array $i): string => '$this->' . $i[$accessor]?->emittedName() . "($arguments)", $usable);
            if (count($calls) === 1) {
                return ["$before{$calls[0]}$after;"];
            }
            $specs = array_map(static fn (array $i): string => '[' . self::phpString($i['member']->params[0]->type->runtimeSpec()) . ']', $usable);

            return [
                $before . 'match (' . $this->runtime('Op') . '::overload([$offset], [' . implode(', ', $specs) . '])) {',
                ...array_map(static fn (string $c, int $n): string => "    $n => $c,", $calls, array_keys($calls)),
                "}$after;",
            ];
        };
        $exists = $call('get', '$offset', '$value = ', '');
        foreach ([
            ['offsetExists(mixed $offset): bool', str_starts_with($exists[0], 'throw') ? ['return false;'] : ['try {', ...array_map(static fn (string $line): string => '    ' . $line, $exists), '', '    return $value !== null;', '} catch (\\Throwable) {', '    return false;', '}']],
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

    private function isFlagsMember(Expr $e): bool
    {
        try {
            return $this->symbolForType($this->trial(fn (): Emitted => $this->expr($e))->type)?->isFlags === true;
        } catch (\SharpPhp\Compiler\CompileError) {
            return false;
        }
    }

    /**
     * The parameters of a method that needs to know its type arguments: "?string $typeT = null" after the others.
     *
     * @param array<string, string> $reified
     */
    private function withReified(string $params, array $reified): string
    {
        foreach ($reified as $variable) {
            $params .= ($params === '' ? '' : ', ') . "?string \$$variable = null";
            $this->scope->declare($variable, Type::string(), 'parameter');
        }

        return $params;
    }

    /**
     * The type parameters that objects of the class keep the arguments of (a base class keeps its own).
     *
     * @return list<string>
     */
    private function ownReified(TypeSymbol $symbol): array
    {
        $inherited = [];
        for ($base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null; $base !== null; $base = $base->baseClass !== null ? $this->symbols->find($base->baseClass) : null) {
            array_push($inherited, ...$base->reified);
        }

        return $symbol->isInterface() ? [] : array_values(array_diff($symbol->reified, $inherited));
    }

    /** Whether the base class's constructor takes type arguments. */
    private function passesTypes(TypeSymbol $symbol): bool
    {
        $base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null;

        return $base !== null && !$base->external && $base->reified !== [];
    }

    /** @return array<string, string> */
    private function constructorTypes(TypeSymbol $symbol, bool $overload): array
    {
        $types = [];
        foreach ($overload ? [] : $symbol->reified as $param) {
            $types[$param] = 'type' . $param;
        }

        return $types;
    }

    /** The type arguments for the base class's constructor: ", typeT: User::class". */
    private function baseTypeArguments(TypeSymbol $symbol): string
    {
        $base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null;
        $code = '';
        if ($base === null || $base->external) {
            return $code;
        }
        foreach ($base->reified as $param) {
            $index = (int) array_search($param, $base->typeParams, true);
            $argument = $symbol->supertypeArgs[strtolower($base->fqn)][$index] ?? null;
            $spec = $argument !== null ? $this->typeArgument($argument) : null;
            if ($spec !== null) {
                $code .= ", type$param: $spec";
            }
        }

        return $code;
    }

    /** For reflection: which members are fields and which properties, and their C# types. */
    private function emitMemberKinds(TypeSymbol $symbol, int &$sections): void
    {
        $members = [];
        // Members that PHP sees but C# does not show (internal ones are public in PHP): the lists then say which are.
        $hidden = false;
        $hiddenMethods = false;
        foreach ($symbol->members as $member) {
            $shown = $member->visibility === 'public' && !$member->isInternal;
            if (in_array($member->kind, ['field', 'property'], true) && !$shown && !$member->isEvent) {
                $hidden = true;
            }
            if (in_array($member->kind, ['field', 'property'], true) && $shown && !$member->isEvent && !$member->isStaticAccessor) {
                $spec = $member->type->isClass() && !$member->type->isTuple() ? (string) $member->type->class : $member->type->describe();
                $members[] = self::phpString($member->name) . ' => [' . self::phpString($member->kind) . ', ' . self::phpString($spec) . ']';
            }
        }
        $spec = static fn (\SharpPhp\Semantics\Type $type): string => self::phpString($type->isClass() && !$type->isTuple() ? (string) $type->class . ($type->nullable ? '?' : '') : $type->describe());
        $methods = [];
        foreach ($symbol->members as $member) {
            foreach ($member->kind === 'method' ? [$member, ...$member->overloads] : [] as $method) {
                if (($method->visibility !== 'public' || $method->isInternal) && !$method->isLocalFunction && $method->name !== '__construct') {
                    $hiddenMethods = true;
                }
                if ($method->visibility !== 'public' || $method->isInternal || $method->isLocalFunction || $method->operator !== null || $method->name === '__construct' || str_starts_with($method->name, 'op_')) {
                    continue;
                }
                $params = array_map(static fn (\SharpPhp\Semantics\ParameterSymbol $p): string => '[' . self::phpString($p->name) . ', ' . $spec($p->type) . ', ' . self::phpString((string) $p->modifier) . ']', $method->params);
                $methods[] = self::phpString($method->emittedName()) . ' => [' . self::phpString($method->csharpName ?? $method->name) . ', ' . $spec($method->type) . ', [' . implode(', ', $params) . ']]';
            }
        }
        if ($members === [] && $methods === [] && !$hidden && !$hiddenMethods) {
            return;
        }
        if ($sections++ > 0) {
            $this->w->blank();
        }
        if ($members !== [] || $hidden) {
            $this->w->line('/** @internal the kinds and types of the members, for reflection */');
            $this->w->line('public const array SHARP_MEMBERS = [' . implode(', ', $members) . '];');
        }
        if ($methods !== [] || $hiddenMethods) {
            $this->w->line('/** @internal the C# signatures of the methods, for reflection: name, return type, parameters */');
            $this->w->line('public const array SHARP_METHODS = [' . implode(', ', $methods) . '];');
        }
    }

    /** What JsonSerializer knows about the members: their types (PHP's reflection does not know List<Line>), names, which are left out. */
    private function emitMemberTypes(TypeSymbol $symbol, int &$sections): void
    {
        $types = $names = $ignored = $required = $fields = [];
        for ($current = $symbol; $current !== null && !$current->external; $current = $current->baseClass !== null ? $this->symbols->find($current->baseClass) : null) {
            $arguments = $this->symbols->supertypeArgs($symbol, array_map(Type::typeParam(...), $symbol->typeParams), $current->fqn) ?? [];
            $map = $current->substitutionFor(Type::class($current->fqn, $arguments));
            foreach ($current->members as $member) {
                if ($member->isStatic || $member->isEvent || !in_array($member->kind, ['property', 'field'], true)) {
                    continue;
                }
                $is = static fn (string $name): bool => array_filter($member->attributes, static fn ($a): bool => $a->is($name)) !== [];
                $included = $is('JsonInclude');
                // Left out as .NET does: public fields and internal members (public in PHP), unless [JsonInclude].
                if ($is('JsonIgnore') || ($member->kind === 'field' && $member->visibility === 'public' && !$included) || ($member->isInternal && !$included)) {
                    $ignored[$member->name] ??= self::phpString($member->name);
                    continue;
                }
                if ($member->visibility !== 'public') {
                    continue;
                }
                if ($member->kind === 'field') {
                    $fields[$member->name] ??= self::phpString($member->name);
                }
                if ($member->isRequired || $is('JsonRequired')) {
                    $required[$member->name] ??= self::phpString($member->name);
                }
                foreach ($member->attributes as $attribute) {
                    if ($attribute->is('JsonPropertyName')) {
                        $names[$member->name] ??= self::phpString($member->name) . ' => ' . self::phpString($attribute->text() ?? '');
                    }
                }
                if ($member->kind === 'field' || $member->setter !== null || $member->isAutoProperty) {
                    // "-": only a constructor sets it.
                    $fixed = $member->kind === 'field' || $included || in_array($member->setter, ['public', 'init'], true) ? '' : '-';
                    $types[$member->name] ??= self::phpString($member->name) . ' => ' . self::phpString($fixed . $member->type->substitute($map)->jsonSpec());
                }
            }
        }
        if (!$this->declarator->usesDeserialize) {
            $types = $required = [];
        }
        if ([...$types, ...$names, ...$ignored] === []) {
            return;
        }
        if ($sections++ > 0) {
            $this->w->blank();
        }
        if ($types !== []) {
            $this->w->line('/** @internal the types of the members, for JsonSerializer.Deserialize */');
            $this->w->line('public const array SHARP_TYPES = [' . implode(', ', $types) . '];');
        }
        foreach (['NAMES' => [$names, 'the names in JSON'], 'IGNORED' => [$ignored, 'the members that JSON leaves out'], 'FIELDS' => [$fields, 'the fields in JSON, after the properties'], 'REQUIRED' => [$required, 'the members that JSON must have']] as $const => [$values, $what]) {
            if ($values !== []) {
                $this->w->line("/** @internal $what */");
                $this->w->line("public const array SHARP_JSON_$const = [" . implode(', ', $values) . '];');
            }
        }
        if ($types !== [] && $symbol->typeParams !== []) {
            $this->w->line('/** @internal the names of the type parameters in SHARP_TYPES */');
            $this->w->line('public const array SHARP_TYPE_PARAMS = [' . implode(', ', array_map(self::phpString(...), $symbol->typeParams)) . '];');
        }
    }

    /** Access.Read | Access.Write as a number. */
    private function flagsConstant(Expr $e): string
    {
        if ($e instanceof BinaryExpr && in_array($e->operator, ['|', '&', '^'], true)) {
            return '(' . $this->flagsConstant($e->left) . " {$e->operator} " . $this->flagsConstant($e->right) . ')';
        }
        if ($e instanceof UnaryExpr && $e->operator === '~') {
            return '~' . $this->flagsConstant($e->operand);
        }
        $value = $this->expr($e);
        if (preg_match('/::from\(([\w\\\\:]+)\)$/', $value->code, $m) !== 1) {
            throw $this->error('SP0133', 'The expression being assigned must be constant', $e);
        }

        return $m[1];
    }

    /** The GetEnumerator() that a class implementing IEnumerable<T> declares. */
    private function ownGetEnumerator(TypeSymbol $symbol): ?MemberSymbol
    {
        $method = $symbol->members['GetEnumerator'] ?? $symbol->members['IEnumerable::GetEnumerator'] ?? null;

        return $method !== null && $method->kind === 'method' && !$method->isStatic && $method->params === [] && $this->symbols->sequencesOf($symbol) !== [] ? $method : null;
    }

    /**
     * The default implementations of interface members that neither the class nor its bases implement: PHP's
     * interfaces have no bodies, so the class gets them.
     */
    private function emitDefaults(TypeSymbol $symbol, int &$sections): void
    {
        $base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null;
        foreach ($this->symbols->interfacesOf($symbol) as $interface) {
            if ($interface->external || ($base !== null && $this->symbols->isSubtypeOf($base->fqn, $interface->fqn))) {
                continue;
            }
            foreach ($interface->allMembers() as $member) {
                $decl = $member->default;
                if ($decl === null || $member->defaultContext === null) {
                    continue;
                }
                $implemented = $member->kind === 'method' ? $this->signatures->implementation($symbol, $member) !== null : isset($symbol->members[$member->name]) || isset($symbol->members[$interface->fqn . '::' . $member->name]);
                if ($implemented) {
                    continue;
                }
                if ($sections++ > 0) {
                    $this->w->blank();
                }
                $added = !isset($symbol->members[$member->name]);
                try {
                    if ($decl instanceof MethodDecl) {
                        $this->tolerating(fn () => $this->inContext($member->defaultContext, fn () => $this->emitMethod($decl, false)));
                    } else {
                        $symbol->members[$member->name] ??= $member;
                        $none = [];
                        $this->tolerating(fn () => $this->inContext($member->defaultContext, function () use ($decl, &$none): void {
                            $this->emitProperty($decl, $none, $none);
                        }));
                    }
                } finally {
                    if ($added) {
                        unset($symbol->members[$member->name]);
                    }
                }
            }
        }
    }

    /**
     * Several constructors: PHP has one, which calls the method of the constructor that "overload" names (compiled code
     * passes it) or, for PHP code, that the arguments fit.
     *
     * @param list<MethodDecl> $constructors
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $instanceInits
     */
    private function emitConstructors(array $constructors, TypeDecl $decl, TypeSymbol $symbol, array $instanceInits): void
    {
        $specs = [];
        foreach ($symbol->constructors as $constructor) {
            $specs[] = '[' . implode(', ', array_map(
                fn (ParameterSymbol $p): string => self::phpString(($p->modifier === 'params' ? '...' : ($p->optional ? '=' : '')) . $p->type->runtimeSpec()),
                $constructor->params,
            )) . ']';
        }
        $this->w->line(($symbol->phpPublicConstructor ? 'public' : $symbol->constructorVisibility) . ' function __construct(mixed ...$args)');
        $this->w->line('{');
        $this->w->indent();
        $this->w->line('$overload = $args[\'overload\'] ?? ' . $this->runtime('Op') . '::overload($args, [' . implode(', ', $specs) . ']);');
        $this->w->line("unset(\$args['overload']);");
        foreach ($this->ownReified($symbol) as $param) {
            $this->w->line("\$this->type$param = \$args['type$param'] ?? null;");
        }
        foreach ($symbol->reified as $param) {
            $this->w->line("unset(\$args['type$param']);");
        }
        $this->w->line('match ($overload) {');
        if ($decl->recordParams !== []) {
            array_unshift($constructors, null);
        }
        foreach (array_keys($constructors) as $i) {
            $this->w->line("    $i => \$this->construct$i(...\$args),");
        }
        $this->w->line('};');
        $this->w->outdent();
        $this->w->line('}');
        $this->constructorCalls = [];
        foreach ($constructors as $i => $constructor) {
            foreach ($constructor->params ?? [] as $param) {
                if (in_array($param->modifier, ['ref', 'out'], true)) {
                    throw $this->error('SP1010', "ref and out parameters are not supported in a class with several constructors", $param);
                }
            }
            $this->w->blank();
            $this->emitConstructor($constructor, $decl, $symbol, $constructor?->initializer === 'this' ? [] : $instanceInits, "private function construct$i");
        }
        // : this(...) must end at a constructor without one.
        foreach ($constructors as $i => $constructor) {
            for ($next = $i, $steps = 0; isset($this->constructorCalls[$next]); $next = $this->constructorCalls[$next]) {
                if (++$steps > count($constructors)) {
                    throw $this->error('SP0768', "Constructor '{$decl->name}.{$decl->name}(" . ParameterSymbol::describeTypes($symbol->constructors[$i]->params) . ")' cannot call itself through another constructor", $constructor ?? $decl);
                }
            }
        }
    }

    /**
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $instanceInits
     * @param string|null $signature the method it is compiled to, for one of several constructors
     */
    private function emitConstructor(?MethodDecl $constructor, TypeDecl $decl, TypeSymbol $symbol, array $instanceInits, ?string $signature = null): void
    {
        $this->w->sourceLine = $constructor->line ?? $decl->line;
        $context = new FunctionContext(false, Type::void(), $symbol->typeParamTypes, isConstructor: true);
        $context->memberName = '.ctor';
        $context->doc = $constructor->doc ?? $decl->doc;
        self::analyzeCaptures($context, [$constructor]);

        $this->inFunction($context, function () use ($constructor, $decl, $symbol, $instanceInits, $signature): void {
            $this->inScope(function () use ($constructor, $decl, $symbol, $instanceInits, $signature): void {
                $visibility = $constructor !== null && !$symbol->phpPublicConstructor ? Declarator::visibility($constructor->modifiers) : 'public';
                $assignments = [];

                if ($decl->recordParams !== [] && $constructor === null) {
                    // Positional record: promoted readonly properties.
                    $params = [];
                    foreach ($decl->recordParams as $param) {
                        $own = $symbol->members[$param->name] ?? null;
                        $own = $own?->isPositional === true ? $own : null;
                        $type = $own !== null ? $own->type : $this->resolveType($param->type ?? throw new \LogicException('Record parameters are typed'));
                        $default = $param->default !== null ? ' = ' . $this->constantValue($param->default, $type) : '';
                        $property = $own !== null ? ($own->setter === 'public' ? 'public ' : 'public readonly ') : '';
                        if ($signature !== null && $own !== null) {
                            // Several constructors: a property is declared, and this one sets it.
                            $this->w->line($property . $this->signatureTypeDecl($type) . ' $' . $param->name . ';');
                            $assignments[] = "\$this->{$param->name} = \${$param->name};";
                            $property = '';
                        }
                        $attributes = implode(' ', [...$this->attributes($param, 'param'), ...$this->attributes($param, 'property')]);
                        $params[] = ($attributes !== '' ? $attributes . ' ' : '') . $property . $this->signatureTypeDecl($type) . ' $' . $param->name . $default;
                        $this->scope->declare($param->name, $type, 'parameter');
                    }
                    foreach ($signature === null ? $symbol->reified : [] as $param) {
                        $params[] = "?string \$type$param = null";
                        $this->scope->declare('type' . $param, Type::string(), 'parameter');
                        if (in_array($param, $this->ownReified($symbol), true)) {
                            $assignments[] = "\$this->type$param = \$type$param;";
                        }
                    }
                    $this->w->line(($signature ?? "$visibility function __construct") . '(');
                    foreach ($params as $param) {
                        $this->w->line("    $param,");
                    }
                    $this->w->line($signature !== null ? '): void {' : ') {');
                } else {
                    $this->emitDoc($constructor, [], $constructor !== null ? $this->declarator->memberOf($constructor)->params ?? [] : []);
                    $this->w->line(($signature ?? "$visibility function __construct") . '(' . $this->withReified($this->parameters($constructor->params ?? []), $this->constructorTypes($symbol, $signature !== null)) . ')' . ($signature !== null ? ': void' : ''));
                    $this->w->line('{');
                }

                $this->w->indent();
                $this->emitParamConversions();
                foreach ($assignments as $assignment) {
                    $this->w->line($assignment);
                }
                foreach ($signature === null && ($decl->recordParams === [] || $constructor !== null) ? $this->ownReified($symbol) : [] as $param) {
                    $this->w->line("\$this->type$param = \$type$param;");
                }
                $this->emitConstructorBody($constructor, $decl, $symbol, $instanceInits);
                $this->w->outdent();
                $this->w->line('}');
            });
        });
    }

    /**
     * Field initializers, then the base constructor call, then the body (C# order).
     *
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $instanceInits
     */
    private function emitConstructorBody(?MethodDecl $constructor, TypeDecl $decl, TypeSymbol $symbol, array $instanceInits): void
    {
        foreach ($instanceInits as [$target, $init, $type, $line]) {
            $this->w->sourceLine = $line;
            $code = $this->convert($init, $type)->code;
            // A field that PHP code reads (Laravel's $casts): a PHP array.
            $toArray = isset($this->phpArrayFields[$symbol->fqn . '::' . $target]);
            $this->w->line("$target = " . ($toArray ? $this->runtime('Interop') . "::toArray($code)" : $code) . ';');
        }

        $this->w->sourceLine = $constructor->line ?? $decl->line;
        if ($constructor?->initializer === 'this') {
            [$target, $number] = $this->constructorOverload($symbol, $constructor->initializerArgs, $constructor)
                ?? throw $this->error('SP0516', "Constructor '{$decl->name}' cannot call itself", $constructor);
            $own = (int) array_search($this->declarator->memberOf($constructor), $symbol->constructors, true);
            if ($number === $own) {
                throw $this->error('SP0516', "Constructor '{$decl->name}.{$decl->name}(" . ParameterSymbol::describeTypes($target->params) . ")' cannot call itself", $constructor);
            }
            $this->constructorCalls[$own] = $number;
            $this->checkArguments($constructor->initializerArgs, $target->params, $symbol->csharpName(), $this->signature($symbol->csharpName() . '.' . $decl->name, $target->params), $constructor, constructor: true);
            [$args] = $this->arguments($constructor->initializerArgs, $target->params);
            $this->w->line("\$this->construct$number($args);");
            $this->methodBody($constructor, Type::void());

            return;
        }
        $initializerArgs = $decl->baseArgs ?? $constructor->initializerArgs ?? [];
        if ($constructor?->initializer === 'base' || $decl->baseArgs !== null) {
            if ($symbol->baseClass === null) {
                throw $this->error('SP0516', "'{$decl->name}' has no base class", $constructor ?? $decl);
            }
            $baseParams = $this->baseConstructorParams($symbol);
            $baseSymbol = $this->symbols->find((string) $symbol->baseClass);
            $overload = $baseSymbol !== null ? $this->constructorOverload($baseSymbol, $initializerArgs, $constructor ?? $decl, $this->baseType($symbol)) : null;
            if ($overload !== null) {
                $baseParams = $overload[0]->params;
            }
            if ($baseParams !== null) {
                $this->checkArguments($initializerArgs, $baseParams, Names::csharpName((string) $symbol->baseClass), $this->baseConstructorSignature($symbol, $baseParams), $constructor ?? $decl, constructor: true);
            }
            $base = $this->symbols->find((string) $symbol->baseClass);
            [$args] = $this->arguments($initializerArgs, $baseParams ?? [], $base?->external === true ? $base->substitutionFor($this->baseType($symbol)) : [], runtime: $base->external ?? false, phpCode: $base !== null && self::isPhpCode($base));
            if ($overload !== null && !$overload[0]->owner->external) {
                $args .= ($args !== '' ? ', ' : '') . "overload: {$overload[1]}";
            }
            $this->w->line('parent::__construct(' . ltrim($args . $this->baseTypeArguments($symbol), ', ') . ');');
        } elseif ($symbol->baseClass !== null && ($this->symbols->hasConstructor($symbol->baseClass) || $this->passesTypes($symbol))) {
            $baseParams = $this->baseConstructorParams($symbol);
            $baseSymbol = $this->symbols->find($symbol->baseClass);
            $overload = $baseSymbol !== null ? $this->constructorOverload($baseSymbol, [], $constructor ?? $decl, $this->baseType($symbol)) : null;
            if ($overload !== null) {
                $baseParams = $overload[0]->params;
            }
            if ($baseParams !== null) {
                $this->checkArguments([], $baseParams, Names::csharpName((string) $symbol->baseClass), $this->baseConstructorSignature($symbol, $baseParams), $constructor ?? $decl, constructor: true);
            }
            $this->w->line('parent::__construct(' . ltrim(($overload !== null && !$overload[0]->owner->external ? "overload: {$overload[1]}" : '') . $this->baseTypeArguments($symbol), ', ') . ');');
        }

        if ($constructor !== null) {
            $this->methodBody($constructor, Type::void());
        }
    }

    private function baseType(TypeSymbol $symbol): Type
    {
        return Type::class((string) $symbol->baseClass, $symbol->supertypeArgs[strtolower((string) $symbol->baseClass)] ?? []);
    }

    /** @return list<\SharpPhp\Semantics\ParameterSymbol>|null */
    private function baseConstructorParams(TypeSymbol $symbol): ?array
    {
        $base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null;

        return $base !== null ? $this->symbols->constructorParams($base) : null;
    }

    /** @param list<\SharpPhp\Semantics\ParameterSymbol> $params */
    private function baseConstructorSignature(TypeSymbol $symbol, array $params): string
    {
        $base = $this->symbols->find((string) $symbol->baseClass);
        $name = Names::csharpName((string) $symbol->baseClass);

        return $this->signature($name . '.' . ($base?->shortName() ?? $name), $params);
    }

    /**
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $staticInits
     */
    private function emitStaticInitializer(array $staticInits, ?MethodDecl $staticConstructor): void
    {
        $this->w->line('/** @internal Runs static field initializers and the static constructor. */');
        $this->w->line('public static function sharpStaticConstructor(): void');
        $this->w->line('{');
        $this->w->indent();
        $staticContext = new FunctionContext(true, Type::void(), isConstructor: true);
        $staticContext->memberName = '.cctor';
        $this->inFunction($staticContext, function () use ($staticInits, $staticConstructor): void {
            $this->inScope(function () use ($staticInits, $staticConstructor): void {
                foreach ($staticInits as [$target, $init, $type, $line]) {
                    $this->w->sourceLine = $line;
                    $this->w->line("$target = " . $this->convert($init, $type)->code . ';');
                }
                if ($staticConstructor !== null) {
                    $this->methodBody($staticConstructor, Type::void());
                }
            });
        });
        $this->w->outdent();
        $this->w->line('}');
    }

    /**
     * A method (or a local function, compiled to a method) with its PHP signature and body: abstract, final for
     * sealed, #[\Override] when it overrides a base class method, a result type that allows null as in C# (not for
     * ToString or a method PHP code declared). An async body runs as a Task, an iterator's as a Sequence.
     * SP0501 (no body), SP8701 (default interface method), SP0115 (nothing to override), SP1983, SP1988, SP1994 and
     * SP1624 (async), SP1623 and SP1624 (iterators), SP0177 (out parameter unassigned), SP0161 (a path returns none).
     */
    private function emitMethod(MethodDecl $method, bool $inInterface): void
    {
        $this->w->sourceLine = $method->line;
        $member = $this->declarator->memberOf($method) ?? $this->currentClass()->members[$method->name];
        $modifiers = $method->modifiers;
        $static = in_array('static', $modifiers, true);
        $abstract = in_array('abstract', $modifiers, true);
        $typeParams = $this->declarator->typeParamsOf($method, $this->ctx, $this->currentClass()->typeParamTypes);
        $isGenerator = $method->body !== null && NodeFinder::contains($method->body, static fn (Node $n): bool => $n instanceof YieldStmt);

        if ($inInterface && ($method->body !== null || $method->exprBody !== null)) {
            // Its body goes to the classes that do not implement it (see emitDefaults()).
            $method = (new MethodDecl($method->modifiers, $method->returnType, $method->name, $method->typeParams, $method->params, null, null, 'method', null, [], $method->constraints))->at($method);
            $isGenerator = false;
            $modifiers = array_values(array_diff($modifiers, ['async']));
        }
        if (!$inInterface && !$abstract && $method->body === null && $method->exprBody === null) {
            throw $this->error('SP0501', "'{$method->name}' must declare a body because it is not marked abstract", $method);
        }

        $this->emitDoc($method, $method->typeParams, $member->params, $member->type);
        if (in_array('override', $modifiers, true)) {
            $base = $this->currentClass()->baseClass !== null ? $this->symbols->find($this->currentClass()->baseClass) : null;
            $overridden = $base !== null ? $this->signatures->inherited($this->currentClass(), $member) : null;
            if ($overridden !== null) {
                $this->w->line('#[\\Override]');
            } elseif (!in_array($method->name, ['ToString', 'Equals', 'GetHashCode'], true)) {
                // ToString/Equals/GetHashCode override System.Object, which has no PHP counterpart.
                throw $this->error('SP0115', "'{$this->currentClass()->csharpName()}.{$method->name}()': no suitable method found to override", $method);
            }
        }

        $async = in_array('async', $modifiers, true);
        // A method Laravel calls (rules()) is written with its List/Dictionary type and returns a PHP array.
        $bodyType = $member->phpArrayOf ?? $member->type;
        $asyncIterator = $isGenerator && $member->type->isAsyncSequence();
        if ($async && !$asyncIterator) {
            $bodyType = $this->asyncResultType($member->type)
                ?? throw $this->error('SP1983', "The return type of an async method must be void, Task or Task<T>", $method);
            foreach ($method->params as $param) {
                if (in_array($param->modifier, ['ref', 'out', 'in'], true)) {
                    throw $this->error('SP1988', 'Async methods cannot have ref, in or out parameters', $param);
                }
            }
            if ($isGenerator) {
                throw $this->error('SP1624', "The body of '{$this->currentClass()->csharpName()}.{$method->name}' cannot be an iterator block because 'Task' is not an iterator interface type", $method);
            }
            if ($abstract || $inInterface) {
                throw $this->error('SP1994', "The 'async' modifier can only be used in methods that have a body", $method);
            }
        }

        if ($isGenerator) {
            foreach ($method->params as $param) {
                if (in_array($param->modifier, ['ref', 'out', 'in'], true)) {
                    throw $this->error('SP1623', 'Iterators cannot have ref, in or out parameters', $param);
                }
            }
            // An iterator returns IEnumerable<T> or IEnumerator<T> (CS1624), not a List<T> or an int.
            $returns = $member->type;
            if (!$returns->isUnknown() && !($returns->kind === 'iterable' && $returns->collectionInterface() === 'IEnumerable') && !($returns->isClass() && $returns->class === Type::ENUMERATOR_CLASS) && !($returns->isAsyncSequence() && $async)) {
                throw $this->error('SP1624', "The body of '{$this->currentClass()->csharpName()}.{$method->name}()' cannot be an iterator block because '{$returns->describe()}' is not an iterator interface type", $method);
            }
        }

        $context = new FunctionContext($static, $bodyType, $typeParams);
        $context->isAsync = $async;
        $this->phpCallable = !$method->isLocalFunction && $member->visibility !== 'private';
        $context->memberName = $method->name;
        $context->doc = $member->doc;
        $context->member = $member;
        $this->recordDeclaration($method, $method->name, $member);
        $context->toPhpArray = $member->phpArrayOf !== null;
        $context->localFunction = $method->isLocalFunction ? $method : null;
        self::analyzeCaptures($context, [$method]);
        $this->inFunction($context, function () use ($method, $member, $modifiers, $static, $abstract, $inInterface, $isGenerator, $async, $bodyType, $asyncIterator): void {
            $this->inScope(function () use ($method, $member, $modifiers, $static, $abstract, $inInterface, $isGenerator, $async, $bodyType, $asyncIterator): void {
                $visibility = $inInterface ? 'public' : $member->visibility;
                $prefix = ($abstract && !$inInterface ? 'abstract ' : '')
                    . (in_array('sealed', $modifiers, true) ? 'final ' : '')
                    . ($member->explicitOf !== null || $method->explicitInterface !== null || $member->phpPublic ? 'public' : $visibility) . ($static ? ' static' : '');
                $inherited = $inInterface ? null : $this->inheritedMethod($member);
                $params = $this->withReified($this->parameters($method->params, $inherited), $member->reified);
                // A result may be null, as in C#; not where PHP code declared the method (a PHP parent's
                // "string" result cannot become "?string"), nor ToString (PHP's __toString returns it).
                $returnNullable = ($inherited === null || !$inherited->owner->external) && $method->name !== 'ToString';
                $return = $isGenerator && $member->type->kind === 'iterable' ? 'iterable' : ($member->phpArrayOf !== null ? ($member->type->nullable ? '?array' : 'array') : ($returnNullable ? $this->signatureTypeDecl($member->type) : $this->typeDecl($member->type)));
                if (ucfirst($member->emittedName()) !== $method->name) {
                    $this->methodNames[$member->owner->fqn . '::' . $member->emittedName()] = $method->name;
                }
                $signature = "$prefix function " . ($member->returnsRef ? '&' : '') . $member->emittedName() . "($params)" . ($return !== null ? ": $return" : '');

                if ($method->body === null && $method->exprBody === null) {
                    $this->w->line($signature . ';');

                    return;
                }

                $this->w->line($signature);
                $this->w->line('{');
                $this->w->indent();
                $this->emitParamConversions();
                if ($async && !$asyncIterator) {
                    $this->asyncBody($member->type, $static, array_map(static fn ($p): string => $p->name, $method->params), fn () => $this->methodBody($method, $bodyType));
                } elseif ($isGenerator) {
                    $this->iteratorBody($static, array_map(static fn ($p): string => $p->name, $method->params), fn () => $this->methodBody($method, $bodyType), match (true) {
                        $member->type->isAsyncSequence() => 'AsyncSequence',
                        $member->type->isClass() => 'Enumerator',
                        default => 'Sequence',
                    });
                } else {
                    $this->methodBody($method, $bodyType);
                }
                $this->requireOutParamsAssigned($method);
                if ($method->body !== null && $bodyType->kind !== 'void') {
                    $params = ParameterSymbol::describeTypes($member->params);
                    $this->requireReturnOnAllPaths($method->body, "'{$this->class?->csharpName()}.{$method->name}($params)'", $method);
                }
                $this->w->outdent();
                $this->w->line('}');
            });
        });
    }

    /** Before the method returns (or at its reachable end), every out parameter must be assigned. */
    private function requireOutParamsAssigned(Node $at): void
    {
        if (!$this->flow->isReachable() || $this->fn === null) {
            return;
        }
        foreach ($this->currentFunction()->outParams as $name) {
            if ($this->flow->isUnassigned($this->scope, $name)) {
                throw $this->error('SP0177', "The out parameter '$name' must be assigned to before control leaves the current method", $at);
            }
        }
    }

    /** After a non-void body: its end must be unreachable (iterators excepted), or C# reports CS0161. */
    private function requireReturnOnAllPaths(Block $body, string $what, Node $at): void
    {
        $isIterator = NodeFinder::contains($body, static fn (Node $n): bool => $n instanceof YieldStmt);
        if ($this->flow->isReachable() && !$isIterator) {
            throw $this->error('SP0161', "$what: not all code paths return a value", $at);
        }
    }

    /**
     * ~Name() as __destruct: PHP runs it as soon as the object is freed (when its last reference goes,
     * or when the cycle collector frees it), unless GC.SuppressFinalize(obj) was called. Like C#, the
     * base class's finalizer runs after it, even when it throws.
     */
    private function emitFinalizer(MethodDecl $finalizer, TypeSymbol $symbol): void
    {
        $this->w->sourceLine = $finalizer->line;
        $this->w->line('public function __destruct()');
        $this->w->line('{');
        $this->w->indent();
        $this->w->line('if (' . $this->runtime('System\\GC') . '::isFinalizerSuppressed($this)) {');
        $this->w->line('    return;');
        $this->w->line('}');
        $callsBase = $this->baseHasFinalizer($symbol);
        if ($callsBase) {
            $this->w->line('try {');
            $this->w->indent();
        }
        $this->inFunction(new FunctionContext(false, Type::void(), $symbol->typeParamTypes), function () use ($finalizer): void {
            $this->inScope(fn () => $this->methodBody($finalizer, Type::void()));
        });
        if ($callsBase) {
            $this->w->outdent();
            $this->w->line('} finally {');
            $this->w->line('    parent::__destruct();');
            $this->w->line('}');
        }
        $this->w->outdent();
        $this->w->line('}');
    }

    private function baseHasFinalizer(TypeSymbol $symbol): bool
    {
        for ($base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null; $base !== null; $base = $base->baseClass !== null ? $this->symbols->find($base->baseClass) : null) {
            if ($base->hasFinalizer || ($base->external && method_exists($base->fqn, '__destruct'))) {
                return true;
            }
        }

        return false;
    }

    /** A returned List/Dictionary as a PHP array, in a method that PHP code calls (FunctionContext::$toPhpArray). */
    private function returnedToPhp(string $code): string
    {
        return $this->currentFunction()->toPhpArray ? $this->runtime('Interop') . "::toArray($code)" : $code;
    }

    private function methodBody(MethodDecl $method, Type $returnType): void
    {
        if ($method->exprBody instanceof \SharpPhp\Syntax\RefExpr) {
            $this->w->line('return ' . $this->variable($method->exprBody)->code . ';');

            return;
        }
        if ($method->exprBody !== null) {
            $this->w->sourceLine = $method->exprBody->line;
            $value = $returnType->kind === 'void' ? $this->expr($method->exprBody) : $this->convert($method->exprBody, $returnType);
            $this->w->line(($returnType->kind === 'void' ? '' : 'return ') . $this->returnedToPhp($value->code) . ';');

            return;
        }
        if ($method->body !== null) {
            $this->statements($method->body->statements);
        }
    }

    /**
     * The T of an async method's Task<T> (void for Task and for async void), or null when the type is
     * not one an async method can return.
     */
    private function asyncResultType(Type $declared): ?Type
    {
        if ($declared->kind === 'void') {
            return Type::void();
        }
        if ($declared->kind === 'class' && strcasecmp((string) $declared->class, self::TASK_CLASS) === 0) {
            return $declared->args[0] ?? Type::void();
        }

        return null;
    }

    /**
     * The body of an async method, run as a Task on the event loop (until its first await it runs
     * right away, as in C#):
     *
     *   return Task::async(function () use ($id) { ... });
     *
     * @param list<string> $captures the method's parameters
     * @param callable(): void $emitBody
     */
    private function asyncBody(Type $declared, bool $static, array $captures, callable $emitBody): void
    {
        $task = $this->classRef(self::TASK_CLASS);
        $use = $captures === [] ? '' : ' use (' . implode(', ', array_map(static fn (string $n): string => '$' . $n, $captures)) . ')';
        $this->w->line(($declared->kind === 'void' ? '' : 'return ') . "$task::async(" . ($static ? 'static ' : '') . "function ()$use {");
        $this->w->indent();
        $emitBody();
        $this->w->outdent();
        $this->w->line('});');
    }

    /**
     * An iterator method returns a Sequence around its body, which runs again (with the arguments, as
     * captured here) on every enumeration, as C#'s iterator state machine does.
     *
     * @param list<string> $captures the parameter names
     */
    private function iteratorBody(bool $static, array $captures, callable $emitBody, string $as = 'Sequence'): void
    {
        $use = $captures === [] ? '' : ' use (' . implode(', ', array_map(static fn (string $n): string => '$' . $n, $captures)) . ')';
        $this->w->line('return ' . ($as === 'Enumerator' ? $this->runtime('Enumerator') . '::of(' : '') . 'new ' . $this->runtime($as === 'AsyncSequence' ? $as : 'Sequence') . '(' . ($static ? 'static ' : '') . "function ()$use: \\Generator {");
        $this->w->indent();
        $emitBody();
        $this->w->outdent();
        $this->w->line($as === 'Enumerator' ? '}));' : '});');
    }

    /** The base class or interface method that $name overrides or implements, if any. */
    private function inheritedMethod(MemberSymbol $member): ?MemberSymbol
    {
        $name = $member->name;
        if ($member->overloads !== [] || ($this->currentClass()->members[$name]->overloads ?? []) !== []) {
            $same = $this->signatures->inherited($this->currentClass(), $member);
            if ($same !== null) {
                return $same;
            }
            foreach ($this->symbols->interfacesOf($this->currentClass()) as $interface) {
                foreach (\SharpPhp\Semantics\Signatures::own($interface, $name) as $candidate) {
                    if ($this->signatures->implementation($this->currentClass(), $candidate, inherited: false) === $member) {
                        return $candidate;
                    }
                }
            }

            return null;
        }
        $candidates = [...($this->currentClass()->baseClass !== null ? [$this->currentClass()->baseClass] : []), ...$this->currentClass()->interfaces];
        foreach ($candidates as $fqn) {
            $symbol = $this->symbols->find($fqn);
            $method = $symbol !== null ? $this->findMethod($symbol, $name) : null;
            if ($method !== null) {
                return $method;
            }
        }

        return null;
    }

    /**
     * Emits a parameter list and declares the parameters in the current scope.
     *
     * When the method implements a generic declaration (Save(T item) implemented as
     * Save(User item)), the PHP type comes from the inherited declaration: PHP requires
     * parameter types to be at least as wide as the parent's.
     *
     * @param list<Parameter> $params
     */
    private function parameters(array $params, ?\SharpPhp\Semantics\MemberSymbol $inherited = null): string
    {
        $parts = [];
        $this->paramConversions = [];
        foreach ($params as $i => $param) {
            $type = $this->resolveType($param->type ?? throw new \LogicException('Method parameters are typed'));
            $localType = $type;
            $parentType = $inherited?->params[$i]->type ?? null;
            if ($parentType !== null && ($parentType->kind === 'typeparam' || $parentType->isUnknown())) {
                $type = $parentType;
            }
            $prefix = '';
            $default = '';

            if ($param->modifier === 'params') {
                $collection = $this->conversions->collectionName($type, exact: true);
                if ((!$type->isArray() || $type->rank() > 1) && $type->kind !== 'iterable' && !in_array($collection, ['List', 'HashSet'], true)) {
                    throw $this->error('SP0225', 'The params parameter must have a valid collection type', $param);
                }
                // The method's array (list, sequence) of the arguments.
                $element = $this->elementTypeOf($type);
                $this->paramConversions[] = "\${$param->name} = " . ($type->isArray() || $type->kind === 'iterable' ? $this->newArray('$' . $param->name, $element)->code : $this->convertedAtPhpBoundary(Emitted::value('$' . $param->name, Type::phpArray()), $type->withNullable(false))->code) . ';';
                $type = $element;
                $prefix = '...';
            } elseif ($param->modifier === 'ref') {
                $prefix = '&';
            } elseif ($param->modifier === 'out') {
                $prefix = '&';
                $type = $type->withNullable();
            }

            if ($param->default !== null) {
                if ($param->default instanceof LiteralExpr && $param->default->kind === 'null') {
                    $type = $type->withNullable();
                }
                $default = ' = ' . $this->constantValue($param->default, $type);
            }

            // A [Flags] value is made by a call, which PHP has no place for in a signature.
            if ($param->default !== null && $this->symbolForType($type)?->isFlags === true && !$type->nullable) {
                $value = $this->convert($param->default, $type);
                $this->paramConversions[] = "\${$param->name} ??= {$value->code};";
                $type = $type->withNullable();
                $default = ' = null';
            }
            $decl = $this->signatureTypeDecl($type);
            // PHP code may pass a plain array where a List, Dictionary or HashSet is expected.
            if ($prefix === '' && $this->phpCallable && $this->conversions->collectionName($type, exact: true) !== null) {
                $decl = $this->typeDecl($type->withNullable(false)) . '|array|null';
                $conversion = $this->convertedAtPhpBoundary(Emitted::value('$' . $param->name, Type::phpArray()), $type->withNullable(false));
                $this->paramConversions[] = "if (\\is_array(\${$param->name})) {\n    \${$param->name} = {$conversion->code};\n}";
            }
            $attributes = implode(' ', $this->attributes($param, 'param'));
            $parts[] = ($attributes !== '' ? $attributes . ' ' : '') . ($decl !== null ? $decl . ' ' : '') . $prefix . '$' . $param->name . $default;
            $this->declareLocal($param->name, $localType, $param, assigned: $param->modifier !== 'out', kind: 'parameter');
            if ($param->modifier === 'out') {
                $this->currentFunction()->outParams[] = $param->name;
            }
        }

        return implode(', ', $parts);
    }

    private function emitParamConversions(): void
    {
        foreach ($this->paramConversions as $statement) {
            foreach (explode("\n", $statement) as $line) {
                $this->w->line($line);
            }
        }
        $this->paramConversions = [];
    }

    /**
     * System.Object members (ToString, Equals, GetHashCode) that an interface of a non-record
     * class redeclares but the class does not: C# objects always have them, PHP classes must
     * define them to implement the interface.
     *
     * @return list<string>
     */
    private function objectMembersRequiredByInterfaces(TypeSymbol $symbol): array
    {
        if ($symbol->isRecord) {
            return [];
        }
        $required = [];
        foreach ($this->symbols->interfacesOf($symbol) as $interface) {
            // A struct has Equals and GetHashCode already (by its fields).
            foreach ($symbol->isStruct ? ['ToString'] : ['ToString', 'Equals', 'GetHashCode'] as $name) {
                // (Not Equals(a, b) and GetHashCode(x) of IEqualityComparer<T>.)
                $params = $name === 'Equals' ? 1 : 0;
                if (isset($interface->members[$name]) && count($interface->members[$name]->params) === $params && $this->symbols->findMember($symbol, $name)?->owner->isInterface() !== false) {
                    $required[$name] = true;
                }
            }
        }

        return array_keys($required);
    }

    /**
     * A record implements \\JsonSerializable, unless a record it derives from already does or it
     * declares jsonSerialize itself.
     */
    private function recordSerializesItself(TypeSymbol $symbol): bool
    {
        if (!$symbol->isRecord || isset($symbol->members['jsonSerialize'])) {
            return false;
        }
        $base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null;

        return $base === null || !$base->isRecord || $base->external;
    }

    /** A System.Object member with the given body (signatures as in Op::str/Op::equals). */
    private function emitObjectMember(string $name, string $body): void
    {
        $this->w->line(match ($name) {
            'ToString' => 'public function toString(): string',
            'Equals' => 'public function equals(mixed $other): bool',
            default => 'public function getHashCode(): int',
        });
        $this->w->line('{');
        $this->w->line('    ' . $body);
        $this->w->line('}');
    }

    /**
     * A record's ToString() when it declares none, as C#'s PrintMembers writes it: the public instance fields and
     * properties, base record members first, each as its type writes itself: `Person { Name = Bob, Age = 3 }`, and
     * `Person { }` without members.
     */
    private function emitRecordToString(TypeDecl $decl): void
    {
        $this->w->sourceLine = $decl->line;
        $op = $this->runtime('Op');

        // Like C#'s PrintMembers: public instance fields and properties, base record members first.
        $chain = [];
        for ($symbol = $this->class; $symbol !== null && !$symbol->external; $symbol = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null) {
            array_unshift($chain, $symbol);
        }
        $names = [];
        $types = [];
        foreach ($chain as $symbol) {
            foreach ($symbol->members as $member) {
                if ($member->isValue() && !$member->isStatic && $member->visibility === 'public' && !in_array($member->name, $names, true)) {
                    $names[] = $member->name;
                    $types[$member->name] = $member->type;
                }
            }
        }
        if ($names === []) {
            $code = self::phpString($decl->name . ' { }');
        } else {
            $code = '';
            $text = $decl->name . ' { ';
            foreach ($names as $i => $name) {
                $text .= ($i > 0 ? ', ' : '') . $name . ' = ';
                // Each member as its type writes itself (a double: 0.30000000000000004).
                $code .= self::phpString($text) . ' . ' . $this->wrap($this->asString(Emitted::value("\$this->$name", $types[$name])), \SharpPhp\CodeGen\Prec::CONCAT) . ' . ';
                $text = '';
            }
            $code .= self::phpString(' }');
        }
        $this->w->line('public function toString(): string');
        $this->w->line('{');
        $this->w->line("    return $code;");
        $this->w->line('}');
    }

    // ------------------------------------------------------------------
    // Interfaces and enums
    // ------------------------------------------------------------------

    private function emitInterface(TypeDecl $decl, TypeSymbol $symbol): void
    {
        $header = 'interface ' . Names::shortName($symbol->fqn);
        if ($symbol->interfaces !== []) {
            $header .= ' extends ' . implode(', ', array_map(fn (string $i): string => $this->classRef($i), $symbol->interfaces));
        }
        $this->emitDoc($decl, $decl->typeParams);
        $this->w->line($header);
        $this->w->line('{');
        $this->w->indent();

        foreach ($decl->members as $i => $member) {
            if ($i > 0) {
                $this->w->blank();
            }
            $this->w->sourceLine = $member->line;
            if ($member instanceof MethodDecl) {
                if ($member->kind !== 'method') {
                    throw $this->error('SP0526', 'Interfaces cannot contain constructors', $member);
                }
                $this->emitMethod($member, true);
            } elseif ($member instanceof PropertyDecl) {
                if ($member->init !== null) {
                    throw $this->error('SP8053', 'Instance properties in interfaces cannot have initializers', $member);
                }
                $type = $symbol->members[$member->name]->type;
                if (in_array('static', $member->modifiers, true)) {
                    // static abstract: PHP has no static properties in interfaces, so it is a method.
                    $static = $symbol->members[$member->name];
                    $this->w->line('public static function ' . $static->accessorName('get') . '(): ' . $this->signatureTypeDecl($type) . ';');
                    continue;
                }
                $hooks = '';
                foreach ($member->accessors as $accessor) {
                    $hooks .= ' ' . ($accessor->kind === 'get' ? 'get' : 'set') . ';';
                }
                $hooks = $member->exprBody !== null ? ' get;' : $hooks;
                $this->w->line('public ' . $this->typeDecl($type) . " \${$member->name} {{$hooks} }");
            }
        }

        $this->w->outdent();
        $this->w->line('}');
    }

    /**
     * An enum as an int-backed PHP enum, a member without a value being the previous one plus 1:
     * `enum Color { Red, Green = 5, Blue }` => `case Red = 0; case Green = 5; case Blue = 6;`.
     * SP0266 when a value is not an integer constant (only literal arithmetic is folded).
     */
    private function emitEnum(TypeDecl $decl, TypeSymbol $symbol): void
    {
        $this->emitDoc($decl);
        $this->w->line($symbol->isFlags ? 'final class ' . Names::shortName($symbol->fqn) . ' extends ' . $this->runtime('FlagsValue') : 'enum ' . Names::shortName($symbol->fqn) . ': int');
        $this->w->line('{');
        $this->w->indent();
        $next = 0;
        $cases = [];
        try {
            foreach ($decl->enumMembers as $member) {
                $this->w->sourceLine = $member->line;
                $this->emitDoc($member);
                $case = $symbol->members[$member->name];
                $this->model?->reference($this->file, $member, $member->name, 'case', $case->type, $case);
                if ($member->value !== null) {
                    $value = $member->value instanceof LiteralExpr && $member->value->kind === 'char'
                        ? mb_ord($member->value->stringValue(), 'UTF-8')
                        : $this->evaluateConstant($member->value);
                    if (!is_int($value)) {
                        throw $this->error('SP0266', "Enum values must be integer constants ('{$member->name}')", $member->value);
                    }
                    $next = $value;
                }
                if ($symbol->isFlags) {
                    $this->w->line("public const int {$member->name} = $next;");
                    $this->enumValues[$member->name] = $next++;
                    continue;
                }
                // A second name for a value (A = 1, B = 1) is a constant: PHP's enum cases have distinct values.
                $this->w->line(isset($cases[$next]) ? "public const {$member->name} = self::{$cases[$next]};" : "case {$member->name} = $next;");
                $cases[$next] ??= $member->name;
                $this->enumValues[$member->name] = $next++; // B = A * 2 may name the members before it
            }
        } finally {
            $this->enumValues = null;
        }
        $this->w->outdent();
        $this->w->line('}');
    }

    // ------------------------------------------------------------------
    // Top-level statements
    // ------------------------------------------------------------------

    private function emitTopLevelProgram(CompilationUnit $unit): void
    {
        $symbol = $this->declarator->symbolOf($unit);
        $this->class = $symbol;
        $returnsValue = false;
        foreach ($unit->topLevelStatements as $statement) {
            if (NodeFinder::contains($statement, static fn (Node $n): bool => $n instanceof ReturnStmt && $n->value !== null)) {
                $returnsValue = true;
            }
        }
        $returnType = $returnsValue ? Type::int() : Type::void();
        // await in top-level statements makes Main async (Task / Task<int>).
        $async = false;
        foreach ($unit->topLevelStatements as $statement) {
            if (NodeFinder::contains($statement, static fn (Node $n): bool => $n instanceof AwaitExpr)) {
                $async = true;
            }
        }
        $mainType = $async ? Type::class(self::TASK_CLASS, $returnsValue ? [Type::int()] : []) : $returnType;
        $symbol->members['Main']->type = $mainType;

        $this->w->sourceLine = $unit->topLevelStatements[0]->line;
        $this->w->line('final class ' . Declarator::TOP_LEVEL_CLASS);
        $this->w->line('{');
        $this->w->indent();
        $this->w->line('public static function main(' . $this->classRef(Type::ARRAY_CLASS) . '|array $args): ' . ($async ? $this->classRef(self::TASK_CLASS) : $returnType->kind));
        $this->w->line('{');
        $this->w->indent();
        $context = new FunctionContext(true, $returnType);
        $context->isAsync = $async;
        $context->memberName = '<Main>$';
        self::analyzeCaptures($context, $unit->topLevelStatements);
        $this->inFunction($context, function () use ($unit, $async, $mainType): void {
            $this->inScope(function () use ($unit, $async, $mainType): void {
                $this->scope->declare('args', Type::array(Type::string()), 'parameter');
                if (NodeFinder::contains(new Block($unit->topLevelStatements), static fn (Node $n): bool => $n instanceof NameExpr && $n->name === 'args', true)) {
                    $this->w->line('$args = \\is_array($args) ? ' . $this->newArray('$args', Type::string())->code . ' : $args;');
                }
                if ($async) {
                    $this->asyncBody($mainType, true, ['args'], fn () => $this->statements($unit->topLevelStatements));
                } else {
                    $this->statements($unit->topLevelStatements);
                }
            });
        });
        $this->w->outdent();
        $this->w->line('}');
        foreach ($unit->localFunctions as $function) {
            $this->w->blank();
            $this->tolerating(fn () => $this->emitMethod($function, false));
        }
        $this->w->outdent();
        $this->w->line('}');
        $this->class = null;
    }

    // ------------------------------------------------------------------
    // Constant expressions
    // ------------------------------------------------------------------

    /**
     * Code for a value used where PHP requires a constant expression
     * (property defaults, class constants, parameter defaults).
     */
    private function constantValue(Expr $expr, Type $expected): string
    {
        // A decimal: an object, which PHP makes in a parameter's default value.
        if ($expected->isDecimal() && ($decimal = $this->decimalConstant($expr)) !== null) {
            return 'new ' . $this->classRef(Type::DECIMAL_CLASS) . '(' . self::phpString($decimal->invariantText()) . ')';
        }
        $value = $this->evaluateConstant($expr);
        if ($value !== self::notConstant()) {
            if ($expected->isFloat() && is_int($value)) {
                $value = (float) $value;
            }

            return $this->literalCode($value);
        }

        $outer = $this->fn;
        $this->fn = null;
        try {
            return $this->expr($expr, $expected)->code;
        } finally {
            $this->fn = $outer;
        }
    }

    /**
     * Whether a field or auto-property initializer is written as the PHP property's default value (see storageFor())
     * rather than assigned in the constructor or the static initializer: folded constants, typeof, nameof, default,
     * operators (not ++, --, /, % or ??) and conditionals over such operands, array initializers of them, and names
     * of constants (const fields, enum cases).
     */
    private function isConstantExpression(Expr $expr): bool
    {
        if (($expr instanceof MemberAccessExpr || $expr instanceof NameExpr) && $this->isFlagsMember($expr)) {
            return false; // made by a call
        }
        if ($this->evaluateConstant($expr) !== self::notConstant()) {
            return true;
        }

        return match (true) {
            $expr instanceof TypeOfExpr, $expr instanceof NameOfExpr, $expr instanceof DefaultExpr => true,
            $expr instanceof UnaryExpr => !in_array($expr->operator, ['++', '--'], true) && $this->isConstantExpression($expr->operand),
            $expr instanceof BinaryExpr => !in_array($expr->operator, ['/', '%', '??'], true)
                && $this->isConstantExpression($expr->left) && $this->isConstantExpression($expr->right),
            $expr instanceof ConditionalExpr => $this->isConstantExpression($expr->condition)
                && $this->isConstantExpression($expr->then) && $this->isConstantExpression($expr->else),
            $expr instanceof ArrayCreationExpr => false, // an object
            $expr instanceof NameExpr, $expr instanceof MemberAccessExpr => $this->isConstantMember($expr),
            default => false,
        };
    }

    /**
     * C#'s constant expressions, for const declarations (CS0133): literals, nameof, default, other
     * constants (const fields and locals, enum members, int.MaxValue, Math.PI, double.NaN), and
     * operators, casts and interpolations of constants. Not typeof, new, method calls or variables.
     */
    private function isCSharpConstant(Expr $expr): bool
    {
        if ($this->decimalConstant($expr) !== null) {
            return true;
        }
        // string.Empty is a static readonly field in .NET, not a constant.
        $target = $expr instanceof MemberAccessExpr ? $expr->target : null;
        if ($expr instanceof MemberAccessExpr && $expr->name === 'Empty'
            && (($target instanceof \SharpPhp\Syntax\PredefinedTypeExpr && $target->keyword === 'string') || ($target instanceof NameExpr && $target->name === 'String'))) {
            return false;
        }
        if ($this->evaluateConstant($expr) !== self::notConstant()) {
            return true;
        }
        if (($expr instanceof MemberAccessExpr || $expr instanceof NameExpr) && $this->isFlagsMember($expr) && $this->trial(fn (): Emitted => $this->expr($expr))->code[0] !== '$') {
            return true;
        }

        return match (true) {
            $expr instanceof NameOfExpr, $expr instanceof DefaultExpr => true,
            $expr instanceof UnaryExpr => !in_array($expr->operator, ['++', '--'], true) && $this->isCSharpConstant($expr->operand),
            $expr instanceof BinaryExpr => $this->isCSharpConstant($expr->left) && $this->isCSharpConstant($expr->right),
            $expr instanceof ConditionalExpr => $this->isCSharpConstant($expr->condition)
                && $this->isCSharpConstant($expr->then) && $this->isCSharpConstant($expr->else),
            $expr instanceof \SharpPhp\Syntax\CastExpr => $this->isCSharpConstant($expr->expr),
            $expr instanceof \SharpPhp\Syntax\InterpolatedStringExpr => array_reduce(
                $expr->parts,
                fn (bool $constant, string|\SharpPhp\Syntax\InterpolationHole $part): bool => $constant && (is_string($part) || ($part->format === null && $part->alignment === null && $this->isCSharpConstant($part->expr))),
                true,
            ),
            $expr instanceof NameExpr && $this->scope->lookup($expr->name) !== null => $this->scope->kindOf($expr->name) === 'const',
            $expr instanceof NameExpr, $expr instanceof MemberAccessExpr => $this->isConstantMember($expr),
            default => false,
        };
    }

    private function isConstantMember(NameExpr|MemberAccessExpr $expr): bool
    {
        try {
            $outer = $this->fn;
            $this->fn = null;
            $result = $expr instanceof NameExpr ? $this->name($expr, 'value') : $this->memberAccess($expr, 'value');
        } catch (\SharpPhp\Compiler\CompileError) {
            return false;
        } finally {
            $this->fn = $outer;
        }

        return $result->kind === 'value' && preg_match('/^[\\\\\w]+::[A-Za-z_]\w*$/', $result->code) === 1;
    }

    private static function notConstant(): object
    {
        /** @var \stdClass|null $marker */
        static $marker = null;
        $marker ??= new \stdClass();

        return $marker;
    }

    /** Folds literal arithmetic; returns the notConstant() marker otherwise. */
    /**
     * The value of a constant expression of decimals (1.5m * 2, -Rate, (decimal)3), in the culture that source code is
     * written in; null for anything else.
     */
    private function decimalConstant(Expr $expr, bool $whole = true): ?\SharpPhp\Runtime\System\Decimal
    {
        $decimal = \SharpPhp\Runtime\System\Decimal::class;
        try {
            return match (true) {
                $expr instanceof LiteralExpr && $expr->kind === 'float' && $expr->floating === 'decimal' => new $decimal($expr->digits ?? \SharpPhp\Runtime\Op::shortest($expr->floatValue())),
                // An int next to a decimal, or cast to one.
                $expr instanceof LiteralExpr && $expr->kind === 'int' && !$whole => new $decimal($expr->intValue()),
                $expr instanceof DefaultExpr && !$whole && $expr->type === null => new $decimal(0),
                $expr instanceof UnaryExpr && !$expr->postfix && in_array($expr->operator, ['-', '+'], true) => ($v = $this->decimalConstant($expr->operand, $whole)) === null ? null
                    : ($expr->operator === '-' ? $decimal::negate($v) : $v),
                $expr instanceof BinaryExpr && in_array($expr->operator, ['+', '-', '*', '/', '%'], true) => $this->decimalOperation($expr),
                $expr instanceof \SharpPhp\Syntax\CastExpr && $expr->type->name === 'decimal' && !$expr->type->nullable => $this->decimalConstant($expr->expr, false)
                    ?? (is_int($v = $this->evaluateConstant($expr->expr)) || is_float($v) ? new $decimal($v) : null),
                $expr instanceof NameExpr, $expr instanceof MemberAccessExpr => $this->decimalMember($expr),
                default => null,
            };
        } catch (\SharpPhp\Runtime\System\Exception) {
            return null; // 1m / 0m, an overflow: reported where the expression is compiled
        }
    }

    private function decimalOperation(BinaryExpr $expr): ?\SharpPhp\Runtime\System\Decimal
    {
        // One side says that it is decimal arithmetic; the other may be an int.
        $left = $this->decimalConstant($expr->left);
        $right = $this->decimalConstant($expr->right);
        if ($left === null && $right === null) {
            return null;
        }
        $left ??= $this->decimalConstant($expr->left, false);
        $right ??= $this->decimalConstant($expr->right, false);
        if ($left === null || $right === null) {
            return null;
        }
        $decimal = \SharpPhp\Runtime\System\Decimal::class;

        return match ($expr->operator) {
            '+' => $decimal::opAddition($left, $right),
            '-' => $decimal::opSubtraction($left, $right),
            '*' => $decimal::opMultiply($left, $right),
            '/' => $decimal::opDivision($left, $right),
            default => $decimal::opModulus($left, $right),
        };
    }

    /** The value of a const decimal that the name is of. */
    private function decimalMember(NameExpr|MemberAccessExpr $expr): ?\SharpPhp\Runtime\System\Decimal
    {
        if ($expr instanceof NameExpr && $this->scope->lookup($expr->name) !== null) {
            return null;
        }
        if (isset($this->decimalNames[spl_object_id($expr)])) {
            return null; // a constant that is defined by itself
        }
        $this->decimalNames[spl_object_id($expr)] = true;
        try {
            $member = $this->trial(fn (): Emitted => $this->expr($expr))->member;
        } catch (\SharpPhp\Compiler\CompileError) {
            return null;
        } finally {
            unset($this->decimalNames[spl_object_id($expr)]);
        }
        // decimal.MaxValue, decimal.Zero, ...: constants in C#.
        if ($member !== null && $member->owner->fqn === Type::DECIMAL_CLASS && in_array($member->name, ['MaxValue', 'MinValue', 'Zero', 'One', 'MinusOne'], true)) {
            return \SharpPhp\Runtime\System\Decimal::{'get' . $member->name}();
        }
        if ($member === null || $member->kind !== 'const' || !$member->type->isDecimal() || $member->constantValue === null) {
            return null;
        }

        return $this->decimalConstant($member->constantValue, false);
    }

    private function evaluateConstant(Expr $expr): mixed
    {
        $not = self::notConstant();

        if ($expr instanceof LiteralExpr) {
            // (A decimal is an object: see decimalConstant().)
            return $expr->kind === 'float' && $expr->floating === 'decimal' ? $not : $expr->value;
        }
        if ($this->enumValues !== null && $expr instanceof NameExpr && isset($this->enumValues[$expr->name])) {
            return $this->enumValues[$expr->name];
        }
        if ($this->enumValues !== null && $expr instanceof MemberAccessExpr && $expr->target instanceof NameExpr
            && $expr->target->name === $this->class?->shortName() && isset($this->enumValues[$expr->name])) {
            return $this->enumValues[$expr->name];
        }
        if ($expr instanceof UnaryExpr && !$expr->postfix) {
            $v = $this->evaluateConstant($expr->operand);
            if ($v === $not) {
                return $not;
            }

            return match ($expr->operator) {
                '-' => is_int($v) || is_float($v) ? -$v : $not,
                '+' => is_int($v) || is_float($v) ? $v : $not,
                '!' => is_bool($v) ? !$v : $not,
                '~' => is_int($v) ? ~$v : $not,
                default => $not,
            };
        }
        if ($expr instanceof BinaryExpr) {
            $l = $this->evaluateConstant($expr->left);
            $r = $this->evaluateConstant($expr->right);
            if ($l === $not || $r === $not) {
                return $not;
            }
            $numeric = (is_int($l) || is_float($l)) && (is_int($r) || is_float($r));
            $ints = is_int($l) && is_int($r);

            return match ($expr->operator) {
                '+' => $numeric ? $l + $r : (is_string($l) || is_string($r) ? self::constString($l) . self::constString($r) : $not),
                '-' => $numeric ? $l - $r : $not,
                '*' => $numeric ? $l * $r : $not,
                '/' => $numeric && $r != 0 ? ($ints ? intdiv($l, $r) : $l / $r) : $not,
                '%' => $ints && $r !== 0 ? $l % $r : $not,
                '<<' => $ints ? $l << $r : $not,
                '>>' => $ints ? $l >> $r : $not,
                '&' => $ints ? $l & $r : $not,
                '|' => $ints ? $l | $r : $not,
                '^' => $ints ? $l ^ $r : $not,
                default => $not,
            };
        }

        return $not;
    }

    private static function constString(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'True' : 'False',
            $value === null => '',
            is_scalar($value) => (string) $value,
            default => throw new \LogicException('Not a constant value: ' . get_debug_type($value)),
        };
    }

    private function literalCode(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            is_float($value) => self::phpFloat($value),
            is_string($value) => self::phpString($value),
            default => throw new \LogicException('Not a constant value: ' . get_debug_type($value)),
        };
    }

    /**
     * Finds the variables a lambda must capture by reference: C# lambdas capture variables, not
     * values, so "() => count" sees a later "count = 10". PHP's fn () => captures by value, which
     * stays right for variables that are never reassigned (a per-iteration "var item = ...").
     *
     * @param list<Node|null> $roots
     */
    private static function analyzeCaptures(FunctionContext $context, array $roots): void
    {
        $reassigned = [];
        $inLambdas = [];
        foreach (NodeFinder::all($roots, static fn (Node $n): bool => $n instanceof AssignExpr || $n instanceof UnaryExpr
            || $n instanceof Argument || $n instanceof LambdaExpr) as $node) {
            $target = match (true) {
                $node instanceof AssignExpr => $node->target,
                $node instanceof UnaryExpr => in_array($node->operator, ['++', '--'], true) ? $node->operand : null,
                $node instanceof Argument => in_array($node->modifier, ['ref', 'out'], true) ? $node->value : null,
                default => null,
            };
            if ($target instanceof NameExpr) {
                $reassigned[$target->name] = true;
            }
            if ($target instanceof TupleExpr) {
                foreach (NodeFinder::all([$target], static fn (Node $n): bool => $n instanceof NameExpr) as $name) {
                    \assert($name instanceof NameExpr);
                    $reassigned[$name->name] = true;
                }
            }
            if ($node instanceof LambdaExpr) {
                foreach (NodeFinder::all([$node->body], static fn (Node $n): bool => $n instanceof NameExpr) as $name) {
                    \assert($name instanceof NameExpr);
                    $inLambdas[$name->name] = true;
                }
            }
        }
        $context->reassigned = $reassigned;
        $context->capturedByLambdas = $inLambdas;
        foreach (NodeFinder::all($roots, static fn (Node $n): bool => $n instanceof \SharpPhp\Syntax\LabelStmt) as $label) {
            \assert($label instanceof \SharpPhp\Syntax\LabelStmt);
            $context->labels[] = $label->name;
        }
    }

    /**
     * Runs $callback with $context as the current function. Methods, accessors and constructors
     * also start a fresh flow state; lambdas (which have a parent) see the enclosing one.
     *
     * @template R
     * @param callable(): R $callback
     * @return R
     */
    private function inFunction(FunctionContext $context, callable $callback): mixed
    {
        $outer = $this->fn;
        $this->fn = $context;
        try {
            return $context->parent === null ? $this->flow->inFunction($callback) : $callback();
        } finally {
            $this->fn = $outer;
        }
    }
}
