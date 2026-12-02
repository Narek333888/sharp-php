<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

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
}
