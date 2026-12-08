<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\Semantics\DocComment;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\Type;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\FieldDecl;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\PropertyDecl;
use SharpPhp\Syntax\TypeDecl;

/**
 * What a declaration says to tools: its docblock (from its XML comment and its types) and its attributes as PHP's.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsDocsAndAttributes
{
    /**
     * The docblock of a declaration: what its XML comment says (PHPDoc, as PSR-5 and PSR-19 have it), and its type
     * parameters.
     *
     * @param list<string> $typeParams
     * @param list<ParameterSymbol> $params
     * @param list<string> $metadata tags of the compiler ("@sharp-interfaces ..."), after the doc comment's
     */
    private function emitDoc(?Node $node, array $typeParams = [], array $params = [], ?Type $returns = null, array $metadata = []): void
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
        $lines = [...array_map(static fn(string $line): string => str_replace(['*/', '@sharp-', '@internal'], ['* /', '@ sharp-', '@ internal'], $line), [...$lines, ...$tags]), ...$metadata];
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
            throw $this->error('SP0616', "'{$symbol->displayName()}' is not an attribute class", $attribute);
        }
        if ($symbol->isAbstract) {
            throw $this->error('SP0653', "Cannot apply attribute class '{$symbol->displayName()}' because it is abstract", $attribute);
        }
        $usage = $this->declarator->attributeUsage($symbol);
        if (isset($seen[$symbol->fqn]) && !$symbol->external && !($usage['AllowMultiple'] ?? false)) {
            throw $this->error('SP0579', "Duplicate '{$attribute->name->name}' attribute", $attribute);
        }
        $seen[$symbol->fqn] = true;
        $params = $this->symbols->constructorParams($symbol) ?? [];
        $name = $symbol->displayName();
        $this->checkArguments($attribute->args, $params, $name, $this->signature("$name.{$symbol->shortName()}", $params), $attribute, constructor: true, runtime: false);
        $this->trial(fn(): array => $this->arguments($attribute->args, $params));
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

            return $type->isClass() ? $this->classRef((string) $type->class) . '::class' : PhpLiteral::string($type->describe());
        }
        $items = match (true) {
            $value instanceof \SharpPhp\Syntax\ArrayCreationExpr => $value->elements,
            $value instanceof \SharpPhp\Syntax\CollectionExpr => $value->elements,
            default => null,
        };
        if ($items !== null) {
            $element = $expected->isArray() ? $expected->element() : Type::mixed();
            $codes = '[' . implode(', ', array_map(fn(Expr $item): string => $this->attributeValue($item, $element, $phpCode), $items)) . ']';
            $spec = $this->arraySpec($element);

            return $phpCode || !$expected->isArray() ? $codes : 'new ' . $this->runtime('System\\Array_') . "($codes" . ($spec !== null ? ", $spec" : '') . ')';
        }
        if (!$this->isCSharpConstant($value) || $this->symbolForType($expected)?->isFlags === true) {
            throw $this->startError('SP0182', 'An attribute argument must be a constant expression, typeof expression or array creation expression of an attribute parameter type', $value);
        }
        $this->trial(fn(): Emitted => $this->convert($value, $expected));

        return $this->constantValue($value, $expected);
    }
}
