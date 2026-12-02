<?php

declare(strict_types=1);

namespace SharpPhp\CodeGen\Concerns;

use SharpPhp\CodeGen\Emitted;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\TypeDecl;

/**
 * The members that C# gives records and structs: ToString(), Equals() and GetHashCode() of records, their JSON
 * serialization, and the copy of a struct.
 *
 * @internal part of {@see \SharpPhp\CodeGen\Emitter}
 */
trait EmitsRecordMembers
{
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
}
