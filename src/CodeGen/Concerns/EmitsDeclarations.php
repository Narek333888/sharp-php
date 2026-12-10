<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\CaptureAnalysis;
use SharpPhp\CodeGen\FunctionContext;
use SharpPhp\Compiler\Declarator;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\AwaitExpr;
use SharpPhp\Syntax\Block;
use SharpPhp\Syntax\CompilationUnit;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\FieldDecl;
use SharpPhp\Syntax\LiteralExpr;
use SharpPhp\Syntax\MethodDecl;
use SharpPhp\Syntax\NameExpr;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\NodeFinder;
use SharpPhp\Syntax\PropertyDecl;
use SharpPhp\Syntax\ReturnStmt;
use SharpPhp\Syntax\TypeDecl;

/**
 * Type declarations: classes, structs and records, interfaces, enums and top-level statements, with the default
 * implementations of interface members that PHP does not have.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsDeclarations
{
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

    /** Hovering a declaration's own name shows it, as hovering its uses does. */
    private function recordDeclaration(Node $node, string $name, MemberSymbol $member): void
    {
        if ($this->model !== null && $node->nameLine > 0) {
            $at = new \SharpPhp\Syntax\EmptyStmt();
            [$at->line, $at->column] = [$node->nameLine, $node->nameColumn];
            $this->model->reference($this->file, $at, $name, $member->kind, $member->type, $member);
        }
    }

    /**
     * A class, struct or record as a PHP class: its header, then its members by kind (constants and fields,
     * properties, what reflection and JsonSerializer need, constructors, methods, the default implementations of
     * interface members, the finalizer), the members that PHP needs to treat its objects as C# does (getIterator(),
     * count(), Equals, ToString, ArrayAccess, __toString()), and its static initialization.
     */
    private function emitClass(TypeDecl $decl, TypeSymbol $symbol): void
    {
        [$header, $indexers] = $this->classHeader($decl, $symbol);
        $this->emitDoc($decl, $decl->typeParams, metadata: $this->interfaceMetadata($symbol));
        $this->w->line($header);
        $this->w->line('{');
        $this->w->indent();

        [
            'consts' => $consts, 'fields' => $fields, 'properties' => $properties, 'methods' => $methods,
            'constructors' => $constructors, 'staticConstructor' => $staticConstructor, 'finalizer' => $finalizer,
        ] = $this->membersByKind($decl);
        $constructor = $constructors !== [] ? $constructors[count($constructors) - 1] : null;

        /** @var list<array{0: string, 1: Expr, 2: Type, 3: int}> $instanceInits */
        $instanceInits = [];
        /** @var list<array{0: string, 1: Expr, 2: Type, 3: int}> $staticInits */
        $staticInits = [];
        $sections = 0;
        $this->emitFieldsAndProperties([$consts, $fields], $properties, $instanceInits, $staticInits, $sections);

        if ($this->declarator->usesJson && !$symbol->isStatic) {
            $this->emitMemberTypes($symbol, $sections);
        }
        if ($this->declarator->usesReflection) {
            $this->emitMemberKinds($symbol, $sections);
        }
        foreach ($this->ownReified($symbol) as $param) {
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
            $this->inOrigin($constructor ?? $decl, fn() => count($symbol->constructors) > 1
                ? $this->emitConstructors($constructors, $decl, $symbol, $instanceInits)
                : $this->emitConstructor($constructor, $decl, $symbol, $instanceInits));
        }

        foreach ($methods as $method) {
            if ($sections++ > 0) {
                $this->w->blank();
            }
            $this->inOrigin($method, fn() => $this->emitMethod($method, false));
        }
        // partial class Program: the Main of the top-level statements, written in their file.
        $topLevel = $this->declarator->topLevelUnitOf($symbol);
        if ($topLevel !== null) {
            if ($sections++ > 0) {
                $this->w->blank();
            }
            $this->inContext($this->declarator->contextFor($topLevel, null), fn() => $this->emitTopLevelMembers($topLevel));
        }

        $this->emitDefaults($symbol, $sections);
        $this->emitPhpIteration($symbol);
        if ($finalizer !== null) {
            if ($sections++ > 0) {
                $this->w->blank();
            }
            $this->tolerating(fn() => $this->emitFinalizer($finalizer, $symbol));
        }
        $this->emitObjectMembers($decl, $symbol, $sections);
        if ($indexers !== []) {
            $this->emitArrayAccess($indexers);
        }
        $this->emitPhpToString($symbol);

        if ($staticInits !== [] || $staticConstructor !== null) {
            $this->w->blank();
            $this->emitStaticInitializer($staticInits, $staticConstructor);
            $this->staticInitCalls[] = Names::shortName($symbol->fqn) . '::sharpStaticConstructor();';
        }

        $this->w->outdent();
        $this->w->line('}');
    }

    /**
     * The collection interfaces that a class or an interface of the program implements, by their .NET names, for
     * Type.GetInterfaces() ("@sharp-interfaces System.Collections.Generic.IEnumerable`1, System.Collections.IEnumerable").
     *
     * @return list<string>
     */
    private function interfaceMetadata(TypeSymbol $symbol): array
    {
        $names = [];
        foreach ($symbol->sequences as $sequence) {
            foreach (Type::COLLECTION_INTERFACES[$sequence->collectionInterface()] ?? [$sequence->collectionInterface()] as $interface) {
                $names[$sequence->isNonGeneric() ? "System.Collections.$interface" : "System.Collections.Generic.$interface`1"] = true;
                if (!$sequence->isNonGeneric() && $interface === 'IEnumerable') {
                    $names['System.Collections.IEnumerable'] = true;
                }
            }
        }

        return $names === [] ? [] : ['@sharp-interfaces ' . implode(', ', array_keys($names))];
    }

    /**
     * System.Collections' ICollection and IList that a class or an interface of the program declares: PHP marker
     * interfaces, for "x is ICollection" (an ICollection<T> is a PHP Countable too).
     *
     * @return list<string>
     */
    private function nonGenericMarkers(TypeSymbol $symbol): array
    {
        $markers = [];
        foreach ($symbol->sequences as $sequence) {
            if ($sequence->isNonGeneric() && $sequence->collectionInterface() !== 'IEnumerable') {
                $markers[$sequence->collectionInterface() === 'IList' ? 'NonGenericList' : 'NonGenericCollection'] = true;
            }
        }
        if (isset($markers['NonGenericList'])) {
            unset($markers['NonGenericCollection']);
        }

        return array_map(fn(string $m): string => $this->runtime($m), array_keys($markers));
    }

    /**
     * The header of a class: abstract, or final for a sealed or static class and a struct; its base class; its
     * interfaces, \JsonSerializable for a record that serializes itself, ValueType for a struct, and \ArrayAccess for
     * the indexers that PHP code can use. Also returns those indexers.
     *
     * @return array{0: string, 1: list<array{member: MemberSymbol, get: ?MemberSymbol, set: ?MemberSymbol}>}
     */
    private function classHeader(TypeDecl $decl, TypeSymbol $symbol): array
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
        $implements = [...array_map(fn(string $i): string => $this->classRef($i), $symbol->interfaces), ...$this->nonGenericMarkers($symbol)];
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

        return [$header, $indexers];
    }

    /**
     * The members of a class declaration by kind, without those that the declarator leaves out.
     *
     * @return array{consts: list<FieldDecl>, fields: list<FieldDecl>, properties: list<PropertyDecl>, methods: list<MethodDecl>, constructors: list<MethodDecl>, staticConstructor: ?MethodDecl, finalizer: ?MethodDecl}
     */
    private function membersByKind(TypeDecl $decl): array
    {
        $consts = $fields = $properties = $methods = $constructors = [];
        $staticConstructor = null;
        $finalizer = null;
        foreach ($decl->members as $member) {
            if ($this->declarator->isLeftOut($member)) {
                continue;
            }
            match (true) {
                $member instanceof FieldDecl => $member->isConst ? $consts[] = $member : $fields[] = $member,
                $member instanceof PropertyDecl => $properties[] = $member,
                $member instanceof MethodDecl && $member->kind === 'constructor' => $constructors[] = $member,
                $member instanceof MethodDecl && $member->kind === 'static_constructor' => $staticConstructor = $member,
                $member instanceof MethodDecl && $member->kind === 'finalizer' => $finalizer = $member,
                $member instanceof MethodDecl => $methods[] = $member,
                default => null,
            };
        }

        return [
            'consts' => $consts, 'fields' => $fields, 'properties' => $properties, 'methods' => $methods,
            'constructors' => $constructors, 'staticConstructor' => $staticConstructor, 'finalizer' => $finalizer,
        ];
    }

    /**
     * The constants and fields, then the properties of a class, a blank line between sections; the initializers
     * that are not PHP default values are left in $instanceInits and $staticInits for the constructors.
     *
     * @param list<list<FieldDecl>> $fieldGroups the constants, and the fields
     * @param list<PropertyDecl> $properties
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $instanceInits
     * @param list<array{0: string, 1: Expr, 2: Type, 3: int}> $staticInits
     */
    private function emitFieldsAndProperties(array $fieldGroups, array $properties, array &$instanceInits, array &$staticInits, int &$sections): void
    {
        foreach ($fieldGroups as $group) {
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
    }

    /**
     * PHP's foreach and \count() of an object of a class that is a sequence in C#: getIterator() of the
     * GetEnumerator() that the class declares, and count() of its Count when it is a collection.
     */
    private function emitPhpIteration(TypeSymbol $symbol): void
    {
        $getEnumerator = $this->ownGetEnumerator($symbol);
        if ($getEnumerator !== null) {
            $this->w->blank();
            $this->w->line('public function getIterator(): \\Iterator');
            $this->w->line('{');
            $this->w->line('    return ' . $this->runtime('Enumerator') . '::iterate($this->' . $getEnumerator->emittedName() . '());');
            $this->w->line('}');
        }
        if (isset($symbol->members['Count']) && $symbol->members['Count']->isValue() && array_filter($this->symbols->sequencesOf($symbol), static fn(Type $t): bool => $t->collectionInterface() !== 'IEnumerable') !== []) {
            $this->w->blank();
            $this->w->line('public function count(): int');
            $this->w->line('{');
            $this->w->line('    return $this->Count;');
            $this->w->line('}');
        }
    }

    /** PHP's string conversion of an object of a class that declares ToString() (or of a record): __toString(). */
    private function emitPhpToString(TypeSymbol $symbol): void
    {
        if (!isset($symbol->members['ToString']) && !$symbol->isRecord) {
            return;
        }
        $toString = null;
        foreach (\SharpPhp\Semantics\Signatures::own($symbol, 'ToString') as $candidate) {
            $toString = $toString === null || $candidate->params === [] ? $candidate : $toString;
        }
        if ($toString === null || ($toString->kind === 'method' && !$toString->isStatic && $toString->params === [])) {
            $this->w->blank();
            $this->w->line('public function __toString(): string');
            $this->w->line('{');
            // (toStringWithoutArguments() when IFormattable's ToString(format, formatProvider) is toString().)
            $this->w->line('    return $this->' . ($toString?->emittedName() ?? 'toString') . '();');
            $this->w->line('}');
        }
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
                $context = $member->defaultContext;
                if ($decl === null || $context === null) {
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
                        $this->tolerating(fn() => $this->inContext($context, fn() => $this->emitMethod($decl, false)));
                    } else {
                        $symbol->members[$member->name] ??= $member;
                        $none = [];
                        $this->tolerating(fn() => $this->inContext($context, function () use ($decl, &$none): void {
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

    private function emitInterface(TypeDecl $decl, TypeSymbol $symbol): void
    {
        $header = 'interface ' . Names::shortName($symbol->fqn);
        $extends = [...array_map(fn(string $i): string => $this->classRef($i), $symbol->interfaces), ...$this->nonGenericMarkers($symbol)];
        if ($extends !== []) {
            $header .= ' extends ' . implode(', ', $extends);
        }
        $this->emitDoc($decl, $decl->typeParams, metadata: $this->interfaceMetadata($symbol));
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
                // (null too, as a class's property of a reference type takes it: see propertyPhpType().)
                $this->w->line('public ' . $this->signatureTypeDecl($type) . " \${$member->name} {{$hooks} }");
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
                        throw $this->startError('SP0266', "Enum values must be integer constants ('{$member->name}')", $member->value);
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
        // Without a member of value 0, its default value (of a field, an array item, default(T)) is a number.
        if (!$symbol->isFlags && !isset($cases[0])) {
            $symbol->holdsNumbers = true;
        }
        $this->w->outdent();
        $this->w->line('}');
    }

    private function emitTopLevelProgram(CompilationUnit $unit): void
    {
        $this->class = $this->declarator->symbolOf($unit);
        $this->w->sourceLine = $unit->topLevelStatements[0]->line;
        $this->w->line('final class ' . Declarator::TOP_LEVEL_CLASS);
        $this->w->line('{');
        $this->w->indent();
        $this->emitTopLevelMembers($unit);
        $this->w->outdent();
        $this->w->line('}');
        $this->class = null;
    }

    /** Main of the top-level statements, and their local functions, which are methods of Program. */
    private function emitTopLevelMembers(CompilationUnit $unit): void
    {
        $symbol = $this->declarator->symbolOf($unit);
        $returnsValue = false;
        foreach ($unit->topLevelStatements as $statement) {
            if (NodeFinder::contains($statement, static fn(Node $n): bool => $n instanceof ReturnStmt && $n->value !== null)) {
                $returnsValue = true;
            }
        }
        $returnType = $returnsValue ? Type::int() : Type::void();
        // await in top-level statements makes Main async (Task / Task<int>).
        $async = false;
        foreach ($unit->topLevelStatements as $statement) {
            if (NodeFinder::contains($statement, static fn(Node $n): bool => $n instanceof AwaitExpr)) {
                $async = true;
            }
        }
        $mainType = $async ? Type::class(self::TASK_CLASS, $returnsValue ? [Type::int()] : []) : $returnType;
        $symbol->members['Main']->type = $mainType;

        $this->w->sourceLine = $unit->topLevelStatements[0]->line;
        $this->w->line('public static function main(' . $this->classRef(Type::ARRAY_CLASS) . '|array $args): ' . ($async ? $this->classRef(self::TASK_CLASS) : $returnType->kind));
        $this->w->line('{');
        $this->w->indent();
        $context = new FunctionContext(true, $returnType);
        $context->isAsync = $async;
        $context->memberName = '<Main>$';
        CaptureAnalysis::analyze($context, $unit->topLevelStatements);
        $this->inFunction($context, function () use ($unit, $async, $mainType): void {
            $this->inScope(function () use ($unit, $async, $mainType): void {
                $this->scope->declare('args', Type::array(Type::string()), 'parameter');
                if (NodeFinder::contains(new Block($unit->topLevelStatements), static fn(Node $n): bool => $n instanceof NameExpr && $n->name === 'args', true)) {
                    $this->w->line('$args = \\is_array($args) ? ' . $this->newArray('$args', Type::string())->code . ' : $args;');
                }
                if ($async) {
                    $this->asyncBody($mainType, true, ['args'], fn() => $this->statements($unit->topLevelStatements));
                } else {
                    $this->statements($unit->topLevelStatements);
                }
            });
        });
        $this->w->outdent();
        $this->w->line('}');
        foreach ($unit->localFunctions as $function) {
            $this->w->blank();
            $this->tolerating(fn() => $this->emitMethod($function, false));
        }
    }
}
