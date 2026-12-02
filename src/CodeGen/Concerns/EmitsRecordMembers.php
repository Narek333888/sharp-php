<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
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
            $code = PhpLiteral::string($decl->name . ' { }');
        } else {
            $code = '';
            $text = $decl->name . ' { ';
            foreach ($names as $i => $name) {
                $text .= ($i > 0 ? ', ' : '') . $name . ' = ';
                // Each member as its type writes itself (a double: 0.30000000000000004).
                $code .= PhpLiteral::string($text) . ' . ' . $this->wrap($this->asString(Emitted::value("\$this->$name", $types[$name])), \SharpPhp\CodeGen\Prec::CONCAT) . ' . ';
                $text = '';
            }
            $code .= PhpLiteral::string(' }');
        }
        $this->w->line('public function toString(): string');
        $this->w->line('{');
        $this->w->line("    return $code;");
        $this->w->line('}');
    }
}
