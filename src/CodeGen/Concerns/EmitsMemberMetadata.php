<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\BinaryExpr;
use SharpPhp\Syntax\Expr;
use SharpPhp\Syntax\UnaryExpr;

/**
 * What reflection and JsonSerializer know about the members of a class, which PHP's reflection does not: which are
 * fields and which properties, their C# types, names and flags.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsMemberMetadata
{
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
                $members[] = PhpLiteral::string($member->name) . ' => [' . PhpLiteral::string($member->kind) . ', ' . PhpLiteral::string($spec) . ']';
            }
        }
        $spec = static fn(\SharpPhp\Semantics\Type $type): string => PhpLiteral::string($type->isClass() && !$type->isTuple() ? (string) $type->class . ($type->nullable ? '?' : '') : $type->describe());
        $methods = [];
        foreach ($symbol->members as $member) {
            foreach ($member->kind === 'method' ? [$member, ...$member->overloads] : [] as $method) {
                if (($method->visibility !== 'public' || $method->isInternal) && !$method->isLocalFunction && $method->name !== '__construct') {
                    $hiddenMethods = true;
                }
                if ($method->visibility !== 'public' || $method->isInternal || $method->isLocalFunction || $method->operator !== null || $method->name === '__construct' || str_starts_with($method->name, 'op_')) {
                    continue;
                }
                $params = array_map(static fn(\SharpPhp\Semantics\ParameterSymbol $p): string => '[' . PhpLiteral::string($p->name) . ', ' . $spec($p->type) . ', ' . PhpLiteral::string((string) $p->modifier) . ']', $method->params);
                $methods[] = PhpLiteral::string($method->emittedName()) . ' => [' . PhpLiteral::string($method->csharpName ?? $method->name) . ', ' . $spec($method->type) . ', [' . implode(', ', $params) . ']]';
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
        $types = $names = $ignored = $required = $fields = $publicFields = [];
        for ($current = $symbol; $current !== null && !$current->external; $current = $current->baseClass !== null ? $this->symbols->find($current->baseClass) : null) {
            $arguments = $this->symbols->supertypeArgs($symbol, array_map(Type::typeParam(...), $symbol->typeParams), $current->fqn) ?? [];
            $map = $current->substitutionFor(Type::class($current->fqn, $arguments));
            foreach ($current->members as $member) {
                if ($member->isStatic || $member->isEvent || !in_array($member->kind, ['property', 'field'], true)) {
                    continue;
                }
                $is = static fn(string $name): bool => array_filter($member->attributes, static fn($a): bool => $a->is($name)) !== [];
                $included = $is('JsonInclude');
                // Left out as .NET does: public fields and internal members (public in PHP), unless [JsonInclude].
                if ($is('JsonIgnore') || ($member->kind === 'field' && $member->visibility === 'public' && !$included) || ($member->isInternal && !$included)) {
                    $ignored[$member->name] ??= PhpLiteral::string($member->name);
                    // (A public field is in JSON with JsonSerializerOptions.IncludeFields.)
                    if (!$this->declarator->usesIncludeFields || $is('JsonIgnore') || $member->isInternal || $member->kind !== 'field' || $member->visibility !== 'public') {
                        continue;
                    }
                    $publicFields[$member->name] ??= PhpLiteral::string($member->name);
                }
                if ($member->visibility !== 'public') {
                    continue;
                }
                if ($member->kind === 'field') {
                    $fields[$member->name] ??= PhpLiteral::string($member->name);
                }
                if (($member->isRequired || $is('JsonRequired')) && !isset($publicFields[$member->name])) {
                    $required[$member->name] ??= PhpLiteral::string($member->name);
                }
                foreach ($member->attributes as $attribute) {
                    if ($attribute->is('JsonPropertyName')) {
                        $names[$member->name] ??= PhpLiteral::string($member->name) . ' => ' . PhpLiteral::string($attribute->text() ?? '');
                    }
                }
                if ($member->kind === 'field' || $member->setter !== null || $member->isAutoProperty) {
                    // "-": only a constructor sets it.
                    $fixed = $member->kind === 'field' || $included || in_array($member->setter, ['public', 'init'], true) ? '' : '-';
                    $types[$member->name] ??= PhpLiteral::string($member->name) . ' => ' . PhpLiteral::string($fixed . $member->type->substitute($map)->jsonSpec());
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
        foreach (['NAMES' => [$names, 'the names in JSON'], 'IGNORED' => [$ignored, 'the members that JSON leaves out'], 'FIELDS' => [$fields, 'the fields in JSON, after the properties'], 'REQUIRED' => [$required, 'the members that JSON must have'], 'PUBLIC_FIELDS' => [$publicFields, 'the public fields, in JSON with IncludeFields']] as $const => [$values, $what]) {
            if ($values !== []) {
                $this->w->line("/** @internal $what */");
                $this->w->line("public const array SHARP_JSON_$const = [" . implode(', ', $values) . '];');
            }
        }
        if ($types !== [] && $symbol->typeParams !== []) {
            $this->w->line('/** @internal the names of the type parameters in SHARP_TYPES */');
            $this->w->line('public const array SHARP_TYPE_PARAMS = [' . implode(', ', array_map(PhpLiteral::string(...), $symbol->typeParams)) . '];');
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
            throw $this->startError('SP0133', 'The expression being assigned must be constant', $e);
        }

        return $m[1];
    }

    private function isFlagsMember(Expr $e): bool
    {
        try {
            return $this->symbolForType($this->trial(fn(): Emitted => $this->expr($e))->type)?->isFlags === true;
        } catch (\SharpPhp\Compiler\CompileError) {
            return false;
        }
    }
}
