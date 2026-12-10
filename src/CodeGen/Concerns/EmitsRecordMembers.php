<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\Type;
use SharpPhp\CodeGen\PhpLiteral;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\TypeDecl;

/**
 * The members that C# gives records and structs: ToString(), Equals() and GetHashCode() of records, their JSON
 * serialization, and the copy of a struct; and the System.Object members that interfaces require of a class.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsRecordMembers
{
    /**
     * The System.Object members that C# gives records and structs when they declare none: a record's ToString(),
     * Equals() and GetHashCode() by their fields, with a struct's copy; a record's JSON serialization; and the
     * System.Object members that the class's interfaces require.
     */
    private function emitObjectMembers(TypeDecl $decl, TypeSymbol $symbol, int &$sections): void
    {
        if ($symbol->isRecord && !isset($symbol->members['ToString']) && !$this->baseSealsToString($symbol)) {
            if ($sections++ > 0) {
                $this->w->blank();
            }
            $this->emitRecordToString($decl, $symbol);
        }
        $printer = $symbol->isRecord ? $this->recordPrinter($symbol) : null;
        $declared = array_filter($decl->members, static fn(\SharpPhp\Syntax\Node $member): bool => $member instanceof \SharpPhp\Syntax\MethodDecl && $member->name === 'PrintMembers');
        if ($printer !== null && $printer->owner === $symbol && $declared === []) {
            if ($sections++ > 0) {
                $this->w->blank();
            }
            $this->emitRecordPrintMembers($decl, $symbol, $printer);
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
     * A record's ToString() when it declares none, as C#'s: its name, then what its PrintMembers() writes (the
     * public instance fields and properties, base record members first, each as its type writes itself):
     * `Person { Name = Bob, Age = 3 }`, and `Person { }` without members.
     */
    private function emitRecordToString(TypeDecl $decl, TypeSymbol $symbol): void
    {
        $this->w->sourceLine = $decl->line;
        $printer = $this->recordPrinter($symbol);
        if ($printer !== null) {
            $builder = $this->classRef(Names::RUNTIME_NAMESPACE . '\\System\\Text\\StringBuilder');
            $this->w->line('public function toString(): string');
            $this->w->line('{');
            $this->w->line("    \$builder = new $builder(" . PhpLiteral::string($decl->name . ' { ') . ');');
            $this->w->line('');
            $this->w->line("    return \$builder->append(\$this->{$printer->emittedName()}(\$builder) ? ' }' : '}')->toString();");
            $this->w->line('}');

            return;
        }
        // A record with a PrintMembers of another kind (PrintMembers(int)): the members, as C#'s PrintMembers writes them.
        [$names, $types] = $this->printableMembers($symbol, true);
        $code = PhpLiteral::string($decl->name . ' { ') . ($names === [] ? '' : ' . ' . $this->printedMembers($names, $types));
        $this->w->line('public function toString(): string');
        $this->w->line('{');
        $this->w->line('    return ' . $code . ' . ' . PhpLiteral::string($names === [] ? '}' : ' }') . ';');
        $this->w->line('}');
    }

    /** A base record declares `sealed override string ToString()`, which the records derived from it keep (C# 10). */
    private function baseSealsToString(TypeSymbol $symbol): bool
    {
        for ($base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null; $base !== null && !$base->external; $base = $base->baseClass !== null ? $this->symbols->find($base->baseClass) : null) {
            foreach ($this->declarator->declarationOf($base)->members ?? [] as $member) {
                if ($member instanceof \SharpPhp\Syntax\MethodDecl && $member->name === 'ToString' && $member->params === [] && in_array('sealed', $member->modifiers, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * C#'s PrintMembers(StringBuilder) of a record that declares none: what the base record's writes, a ", ", and
     * the record's own public instance fields and properties; true when it wrote members.
     */
    private function emitRecordPrintMembers(TypeDecl $decl, TypeSymbol $symbol, MemberSymbol $printer): void
    {
        $this->w->sourceLine = $decl->line;
        $base = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null;
        $inherited = $base !== null && !$base->external && $base->isRecord ? $this->recordPrinter($base) : null;
        [$names, $types] = $this->printableMembers($symbol, $inherited === null);
        $type = $inherited?->params[0]->type ?? $printer->params[0]->type;
        $this->w->line("{$printer->visibility} function {$printer->emittedName()}({$this->signatureTypeDecl($type)} \$builder): bool");
        $this->w->line('{');
        $parent = $inherited !== null ? "parent::{$inherited->emittedName()}(\$builder)" : null;
        if ($names === []) {
            $this->w->line('    return ' . ($parent ?? 'false') . ';');
        } else {
            if ($parent !== null) {
                $this->w->line("    if ($parent) {");
                $this->w->line("        \$builder->append(', ');");
                $this->w->line('    }');
            }
            $this->w->line('    $builder->append(' . $this->printedMembers($names, $types) . ');');
            $this->w->line('');
            $this->w->line('    return true;');
        }
        $this->w->line('}');
    }

    /**
     * The PrintMembers(StringBuilder) of a record, its own or the one C# gives it; null when it has a PrintMembers of
     * another kind, or a base record has.
     */
    private function recordPrinter(TypeSymbol $symbol): ?MemberSymbol
    {
        $printer = null;
        for ($owner = $symbol; $owner !== null && !$owner->external && $owner->isRecord; $owner = $owner->baseClass !== null ? $this->symbols->find($owner->baseClass) : null) {
            $found = null;
            $first = $owner->members['PrintMembers'] ?? null;
            foreach ($first !== null && $first->kind === 'method' ? [$first, ...$first->overloads] : [] as $method) {
                $param = $method->params[0] ?? null;
                if (count($method->params) === 1 && !$method->isStatic && $param !== null && $param->modifier === null && $param->type->isClass()
                    && strcasecmp((string) $param->type->class, Names::RUNTIME_NAMESPACE . '\\System\\Text\\StringBuilder') === 0) {
                    $found = $method;
                }
            }
            if ($found === null) {
                return null;
            }
            $printer ??= $found;
        }

        return $printer;
    }

    /**
     * The public instance fields and properties that PrintMembers writes: the record's own, after those of the base
     * records, which come first when $withBases.
     *
     * @return array{0: list<string>, 1: array<string, Type>}
     */
    private function printableMembers(TypeSymbol $record, bool $withBases): array
    {
        $chain = [];
        for ($symbol = $record; $symbol !== null && !$symbol->external; $symbol = $symbol->baseClass !== null ? $this->symbols->find($symbol->baseClass) : null) {
            array_unshift($chain, $symbol);
        }
        $names = [];
        $types = [];
        $own = [];
        foreach ($chain as $symbol) {
            foreach ($symbol->members as $member) {
                if ($member->isValue() && !$member->isStatic && $member->visibility === 'public' && !in_array($member->name, $names, true)) {
                    $names[] = $member->name;
                    $types[$member->name] = $member->type;
                    if ($symbol === $record) {
                        $own[] = $member->name;
                    }
                }
            }
        }

        return [$withBases ? $names : $own, $types];
    }

    /**
     * `X = 1, Y = 2`: the members, each as its type writes itself (a double: 0.30000000000000004).
     *
     * @param list<string> $names
     * @param array<string, Type> $types
     */
    private function printedMembers(array $names, array $types): string
    {
        $parts = [];
        $text = '';
        foreach ($names as $i => $name) {
            $text .= ($i > 0 ? ', ' : '') . $name . ' = ';
            $parts[] = PhpLiteral::string($text);
            $parts[] = $this->wrap($this->asString(Emitted::value("\$this->$name", $types[$name])), \SharpPhp\CodeGen\Prec::CONCAT);
            $text = '';
        }

        return implode(' . ', $parts);
    }
}
