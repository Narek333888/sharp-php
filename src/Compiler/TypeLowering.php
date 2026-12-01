<?php

declare(strict_types=1);

namespace SharpPhp\Compiler;

use SharpPhp\Syntax\CompilationUnit;
use SharpPhp\Syntax\MethodDecl;
use SharpPhp\Syntax\NamespaceDecl;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\TypeDecl;

/**
 * What PHP has no types for, as types it has: a nested type becomes a type of the namespace its class opens
 * (App.Order.Line), with the type parameters of the types around it, and the parts of a partial type become one.
 */
final class TypeLowering
{
    /** @var array<int, array{0: CompilationUnit, 1: NamespaceDecl}> where a part of a partial type that is not the first was written, by its members */
    private array $origins = [];

    /**
     * @param list<CompilationUnit> $units
     * @return list<CompilationUnit>
     * @throws CompileError
     */
    public function lower(array $units): array
    {
        return $this->mergeParts(array_map($this->liftNested(...), $units));
    }

    /**
     * Where a member was written, when it is of another part of its type than the first.
     *
     * @return array{0: CompilationUnit, 1: NamespaceDecl}|null
     */
    public function originOf(Node $node): ?array
    {
        return $this->origins[spl_object_id($node)] ?? null;
    }

    private function liftNested(CompilationUnit $unit): CompilationUnit
    {
        $namespaces = [];
        foreach ($unit->namespaces as $ns) {
            $namespaces[] = $ns;
            foreach ($ns->types as $type) {
                array_push($namespaces, ...$this->nestedOf($type, $ns));
            }
        }
        if (count($namespaces) === count($unit->namespaces)) {
            return $unit;
        }

        return (new CompilationUnit($unit->file, $unit->usings, $namespaces, $unit->topLevelStatements, $unit->localFunctions))->at($unit);
    }

    /** @return list<NamespaceDecl> */
    private function nestedOf(TypeDecl $outer, NamespaceDecl $ns): array
    {
        if ($outer->nested === []) {
            return [];
        }
        $name = ($ns->name === '' ? '' : $ns->name . '.') . $outer->name;
        $types = [];
        foreach ($outer->nested as $inner) {
            $lifted = $inner;
            if ($outer->typeParams !== [] && $inner->kind !== 'enum') {
                $lifted = (new TypeDecl(
                    $inner->kind,
                    $inner->name,
                    $inner->modifiers,
                    [...$outer->typeParams, ...$inner->typeParams],
                    $inner->baseTypes,
                    $inner->members,
                    $inner->recordParams,
                    $inner->enumMembers,
                    [...$outer->constraints, ...$inner->constraints],
                    $inner->variance,
                    $inner->baseArgs,
                ))->at($inner)->copyNameOf($inner);
                $lifted->nested = $inner->nested;
                [$lifted->isFlags, $lifted->isRecordStruct] = [$inner->isFlags, $inner->isRecordStruct];
                $lifted->outerTypeParams = count($outer->typeParams);
            }
            $lifted->container = $name;
            $types[] = $lifted;
        }
        $lifted = (new NamespaceDecl($name, $ns->usings, $types))->at($outer);
        $result = [$lifted];
        foreach ($types as $type) {
            array_push($result, ...$this->nestedOf($type, $lifted));
        }

        return $result;
    }

    /**
     * @param list<CompilationUnit> $units
     * @return list<CompilationUnit>
     */
    private function mergeParts(array $units): array
    {
        /** @var array<string, list<array{0: CompilationUnit, 1: NamespaceDecl, 2: TypeDecl}>> $types */
        $types = [];
        foreach ($units as $unit) {
            foreach ($unit->namespaces as $ns) {
                foreach ($ns->types as $type) {
                    $types[strtolower($ns->name . '.' . $type->name)][] = [$unit, $ns, $type];
                }
            }
        }
        $merged = [];
        foreach ($types as $parts) {
            $partial = array_filter($parts, static fn (array $p): bool => in_array('partial', $p[2]->modifiers, true));
            if (count($parts) < 2 || $partial === []) {
                if (count($parts) === 1 && $partial !== []) {
                    $merged[spl_object_id($parts[0][2])] = $this->withoutPartialMethods($parts[0][2]);
                }
                continue;
            }
            foreach ($parts as [$unit, , $type]) {
                if (!in_array('partial', $type->modifiers, true)) {
                    throw CompileError::at('SP0260', "Missing partial modifier on declaration of type '{$type->name}'; another partial declaration of this type exists", $unit->file, $type->line, $type->column);
                }
                if ($type->kind !== $parts[0][2]->kind) {
                    throw CompileError::at('SP0261', "Partial declarations of '{$type->name}' must be all classes, all record classes, all structs, all record structs, or all interfaces", $unit->file, $type->line, $type->column);
                }
                if (count($type->typeParams) !== count($parts[0][2]->typeParams)) {
                    continue 2; // two types, which the Declarator reports
                }
            }
            foreach ($parts as $i => [, , $type]) {
                $merged[spl_object_id($type)] = $i === 0 ? $this->merge($parts) : null;
            }
        }
        if ($merged === []) {
            return $units;
        }

        return array_map(static function (CompilationUnit $unit) use ($merged): CompilationUnit {
            $namespaces = array_map(static function (NamespaceDecl $ns) use ($merged): NamespaceDecl {
                $types = [];
                foreach ($ns->types as $type) {
                    $replacement = array_key_exists(spl_object_id($type), $merged) ? $merged[spl_object_id($type)] : $type;
                    if ($replacement !== null) {
                        $types[] = $replacement;
                    }
                }

                return (new NamespaceDecl($ns->name, $ns->usings, $types))->at($ns);
            }, $unit->namespaces);

            return (new CompilationUnit($unit->file, $unit->usings, $namespaces, $unit->topLevelStatements, $unit->localFunctions))->at($unit);
        }, $units);
    }

    /** @param non-empty-list<array{0: CompilationUnit, 1: NamespaceDecl, 2: TypeDecl}> $parts */
    private function merge(array $parts): TypeDecl
    {
        $first = $parts[0][2];
        $modifiers = $baseTypes = $members = $recordParams = $constraints = [];
        $doc = null;
        $baseArgs = null;
        foreach ($parts as $i => [$unit, $ns, $type]) {
            $modifiers = array_values(array_unique([...$modifiers, ...$type->modifiers]));
            foreach ($type->baseTypes as $base) {
                $known = array_filter($baseTypes, static fn ($b): bool => $b->name === $base->name && count($b->args) === count($base->args));
                if ($known === []) {
                    $baseTypes[] = $base;
                }
            }
            array_push($members, ...$type->members);
            $recordParams = $recordParams === [] ? $type->recordParams : $recordParams;
            $baseArgs ??= $type->baseArgs;
            $constraints += $type->constraints;
            $doc ??= $type->doc;
            if ($i > 0) {
                foreach ([...$type->members, ...$type->baseTypes, ...$type->recordParams] as $node) {
                    $this->origins[spl_object_id($node)] = [$unit, $ns];
                }
            }
        }
        // The base class comes first, whichever part names it: the Declarator asks for that order.
        usort($baseTypes, static fn ($a, $b): int => (preg_match('/(^|\.)I[A-Z]/', $a->name) === 1 ? 1 : 0) <=> (preg_match('/(^|\.)I[A-Z]/', $b->name) === 1 ? 1 : 0));
        $type = (new TypeDecl($first->kind, $first->name, $modifiers, $first->typeParams, $baseTypes, $members, $recordParams, $first->enumMembers, $constraints, $first->variance, $baseArgs))->at($first)->copyNameOf($first);
        $type->doc = $doc;
        $type->attributes = array_merge(...array_map(static fn (array $p): array => $p[2]->attributes, $parts));
        $type->container = $first->container;
        [$type->isFlags, $type->isRecordStruct] = [$first->isFlags, $first->isRecordStruct];
        $type->outerTypeParams = $first->outerTypeParams;
        $type->nested = array_merge(...array_map(static fn (array $p): array => $p[2]->nested, $parts));

        return $this->withoutPartialMethods($type);
    }

    /** partial void OnChanged(); is the part that declares a method another part implements; alone, it does nothing. */
    private function withoutPartialMethods(TypeDecl $type): TypeDecl
    {
        $isPartial = static fn (Node $m): bool => $m instanceof MethodDecl && in_array('partial', $m->modifiers, true);
        if (array_filter($type->members, $isPartial) === []) {
            return $type;
        }
        $members = [];
        foreach ($type->members as $member) {
            if (!$isPartial($member)) {
                $members[] = $member;
                continue;
            }
            \assert($member instanceof MethodDecl);
            $hasBody = $member->body !== null || $member->exprBody !== null;
            $other = array_filter($type->members, static fn (Node $m): bool => $m !== $member && $isPartial($m) && $m instanceof MethodDecl && $m->name === $member->name
                && count($m->params) === count($member->params) && ($m->body !== null || $m->exprBody !== null));
            if (!$hasBody && $other !== []) {
                continue;
            }
            $modifiers = array_values(array_diff($member->modifiers, ['partial']));
            $kept = (new MethodDecl($modifiers, $member->returnType, $member->name, $member->typeParams, $member->params, $hasBody ? $member->body : new \SharpPhp\Syntax\Block([]), $member->exprBody, $member->kind, $member->initializer, $member->initializerArgs, $member->constraints))->at($member)->copyNameOf($member);
            $kept->doc = $member->doc;
            if (isset($this->origins[spl_object_id($member)])) {
                $this->origins[spl_object_id($kept)] = $this->origins[spl_object_id($member)];
            }
            $members[] = $kept;
        }
        $result = (new TypeDecl($type->kind, $type->name, $type->modifiers, $type->typeParams, $type->baseTypes, $members, $type->recordParams, $type->enumMembers, $type->constraints, $type->variance, $type->baseArgs))->at($type)->copyNameOf($type);
        [$result->doc, $result->container, $result->outerTypeParams, $result->nested] = [$type->doc, $type->container, $type->outerTypeParams, $type->nested];
        [$result->isFlags, $result->isRecordStruct] = [$type->isFlags, $type->isRecordStruct];

        return $result;
    }
}
