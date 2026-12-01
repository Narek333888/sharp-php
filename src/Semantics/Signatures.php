<?php

declare(strict_types=1);

namespace SharpPhp\Semantics;

/**
 * Methods as C# tells them apart: by name and parameter types. PHP has one method per name, so the methods of an
 * overloaded name have PHP names of their own (see assignNames()).
 */
final class Signatures
{
    /** @var array<string, true> types whose overloads have their PHP names */
    private array $named = [];

    /** @var array<int, string> names of interface methods that a class could not implement with their plain ones */
    private array $forced = [];

    public function __construct(private readonly SymbolTable $symbols)
    {
    }

    /**
     * The parameter types of a method, comparable as text; a generic method's own type parameters by position.
     *
     * @param array<string, Type> $subst the type parameters of the method's class
     */
    public function of(MemberSymbol $method, array $subst = []): string
    {
        foreach ($method->typeParams as $i => $name) {
            $subst[$name] = Type::typeParam('!!' . $i);
        }
        $params = array_map(
            fn (ParameterSymbol $p): string => (in_array($p->modifier, ['ref', 'out', 'in'], true) ? 'ref ' : '') . $this->identity($p->type->substitute($subst)),
            $method->params,
        );

        // Conversions may differ in their result only.
        $result = in_array($method->name, ['op_Implicit', 'op_Explicit'], true) ? $this->identity($method->type->substitute($subst)) : '';

        return count($method->typeParams) . '(' . implode(',', $params) . ')' . $result;
    }

    /** C#'s identity of types: int is not long, string is string?, int is not int?. */
    public function identity(Type $type): string
    {
        $head = match ($type->kind) {
            'int' => 'int:' . $type->integralName(),
            'float' => 'float:' . $type->floatingName(),
            'typeparam' => 'typeparam:' . $type->param,
            'class' => 'class:' . strtolower(ltrim((string) $type->class, '\\')),
            'iterable' => 'iterable:' . $type->collectionInterface(),
            'array' => 'array' . ($type->isPhpArray() ? ':php' : $type->rank()),
            default => $type->kind,
        };
        $symbol = $type->kind === 'class' ? $this->symbols->symbolForType($type) : null;
        $valueType = $type->isValueType() || ($symbol !== null && ($symbol->isEnum() || $symbol->isStruct));
        $args = array_map(fn (Type $t): string => $this->identity($t), $type->args);

        return $head . ($args !== [] ? '<' . implode(',', $args) . '>' : '') . ($type->nullable && $valueType ? '?' : '');
    }

    /**
     * Every method called $name that $type has, the most derived first; overridden ones and those hidden by a method
     * with the same parameters are left out.
     *
     * @return list<MemberSymbol>
     */
    public function methods(TypeSymbol $type, string $name): array
    {
        $result = [];
        $seen = [];
        foreach ($this->lineage($type) as $symbol) {
            $subst = $this->substitution($type, $symbol);
            foreach (self::own($symbol, $name) as $method) {
                $signature = $this->of($method, $subst);
                if (!isset($seen[$signature])) {
                    $seen[$signature] = true;
                    $result[] = $method;
                }
            }
        }

        return $result;
    }

    /** The method of $type (or inherited by it) that has the parameters of $member, a method of its base or interface. */
    public function implementation(TypeSymbol $type, MemberSymbol $member, bool $inherited = true): ?MemberSymbol
    {
        $wanted = $this->of($member, $this->substitution($type, $member->owner));
        for ($current = $type; $current !== null; $current = $inherited && $current->baseClass !== null ? $this->symbols->find($current->baseClass) : null) {
            foreach ($current->allMembers() as $explicit) {
                if ($explicit->explicitOf === $member->owner && $explicit->name === $member->name && $this->of($explicit, $this->substitution($type, $current)) === $wanted) {
                    return $explicit;
                }
            }
        }
        foreach ($inherited ? $this->classes($type) : [$type] as $symbol) {
            $subst = $this->substitution($type, $symbol);
            foreach (self::own($symbol, $member->name) as $method) {
                if ($this->of($method, $subst) === $wanted) {
                    return $method;
                }
            }
        }

        return null;
    }

    /** The method of a base class that $method, a method of $type, overrides or hides. */
    public function inherited(TypeSymbol $type, MemberSymbol $method): ?MemberSymbol
    {
        $wanted = $this->of($method);
        foreach (array_slice($this->classes($type), 1) as $symbol) {
            $subst = $this->substitution($type, $symbol);
            foreach (self::own($symbol, $method->name) as $candidate) {
                // PHP's own classes have one method per name.
                if ($symbol->external || $this->of($candidate, $subst) === $wanted) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /** @return list<MemberSymbol> the methods called $name that $type declares itself */
    public static function own(TypeSymbol $type, string $name): array
    {
        $member = $type->members[$name] ?? null;
        if ($member === null || $member->kind !== 'method') {
            $member = $type->members[$name . '()'] ?? null;
        }

        return $member !== null && $member->kind === 'method' ? [$member, ...$member->overloads] : [];
    }

    /**
     * Names the methods of all types (see assignNames()). Two interfaces of a class with F(int) and F(string): both
     * cannot be f() there, so the second is fString().
     *
     * @param iterable<TypeSymbol> $types
     */
    public function assignAllNames(iterable $types): void
    {
        $types = [...$types];
        do {
            $forced = count($this->forced);
            $this->named = [];
            foreach ($types as $type) {
                foreach ($type->allMembers() as $member) {
                    if ($member->kind === 'method') {
                        $member->phpName = null;
                    }
                }
            }
            foreach ($types as $type) {
                $this->assignNames($type);
            }
        } while (count($this->forced) > $forced);
    }

    /**
     * Gives the methods of an overloaded name PHP names: the first is getTotal, another is called by its parameter
     * types, getTotalString. An override and the implementation of an interface's method have the name of that method.
     */
    private function assignNames(TypeSymbol $type): void
    {
        if (isset($this->named[$type->fqn]) || $type->external) {
            return;
        }
        $this->named[$type->fqn] = true;
        $parents = [...array_slice($this->classes($type), 1), ...$this->symbols->interfacesOf($type)];
        foreach ($parents as $parent) {
            $this->assignNames($parent);
        }

        /** @var array<string, array<string, string>> $inherited lower-case name => ("Name|signature" => PHP name) */
        $inherited = [];
        /** @var array<string, MemberSymbol> $php methods of PHP classes and interfaces, by lower-case name */
        $php = [];
        foreach ($parents as $parent) {
            $subst = $this->substitution($type, $parent);
            foreach ($parent->allMembers() as $member) {
                if ($member->kind !== 'method' || $member->visibility === 'private' || $member->isLocalFunction) {
                    continue;
                }
                if ($parent->isInterface() && $this->isExplicit($type, $parent, $member)) {
                    continue; // named with the explicit implementations
                }
                if ($parent->external) {
                    $php[strtolower($member->name)] ??= $member;
                } else {
                    $name = $member->emittedName();
                    $key = $this->key($member, $subst);
                    if ($parent->isInterface() && !isset($inherited[strtolower($member->name)][$key])
                        && in_array(strtolower($name), array_map(strtolower(...), $inherited[strtolower($member->name)] ?? []), true)) {
                        $this->forced[spl_object_id($member)] = $name . self::suffix($member);
                    }
                    $inherited[strtolower($member->name)][$key] ??= $name;
                }
            }
        }
        $own = [];
        $explicit = [];
        foreach ($type->allMembers() as $member) {
            if ($member->kind === 'method') {
                $member->explicitOf !== null ? $explicit[] = $member : $own[strtolower($member->name)][] = $member;
            }
        }

        foreach ($own as $lower => $methods) {
            $known = $inherited[$lower] ?? [];
            $taken = array_fill_keys(array_map(strtolower(...), $known), true);
            $free = [];
            foreach ($methods as $method) {
                if (isset($known[$this->key($method)])) {
                    $inheritedName = $known[$this->key($method)];
                    $method->phpName = $inheritedName === $method->emittedName() ? $method->phpName : $inheritedName;
                } else {
                    $free[] = $method;
                }
            }
            if (count($known) + count($free) < 2 && !isset($this->forced[spl_object_id($methods[0])])) {
                continue;
            }
            // The plain name goes to the implementation of a PHP method, else to an override (ToString() and
            // Equals(object) of System.Object), else to the method declared first.
            $count = isset($php[$lower]) ? count($php[$lower]->params) : -1;
            usort($free, static fn (MemberSymbol $a, MemberSymbol $b): int => [count($b->params) === $count, $b->isOverride] <=> [count($a->params) === $count, $a->isOverride]);
            foreach ($free as $method) {
                $name = $this->forced[spl_object_id($method)] ?? $method->emittedName();
                if (isset($taken[strtolower($name)])) {
                    $name .= self::suffix($method);
                    for ($base = $name, $i = 2; isset($taken[strtolower($name)]) || isset($own[strtolower($name)]); $i++) {
                        $name = $base . $i;
                    }
                }
                $taken[strtolower($name)] = true;
                $method->phpName = $name === $method->emittedName() ? null : $name;
            }
        }
        $this->nameExplicit($type, $explicit, array_merge(...array_values($own)));
    }

    private function isExplicit(TypeSymbol $type, TypeSymbol $interface, MemberSymbol $member): bool
    {
        foreach ($type->allMembers() as $candidate) {
            if ($candidate->explicitOf === $interface && $candidate->name === $member->name && ($interface->external || $this->of($candidate) === $this->of($member, $this->substitution($type, $interface)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * An explicit implementation has the PHP name of the interface's method. When the class has another method of that
     * name (its own Draw(), or another interface's), the interface's is renamed: drawOfIShape().
     *
     * @param list<MemberSymbol> $explicit
     * @param list<MemberSymbol> $own
     */
    private function nameExplicit(TypeSymbol $type, array $explicit, array $own): void
    {
        $taken = [];
        foreach ($own as $method) {
            $taken[strtolower($method->emittedName())] = $method;
        }
        foreach ($explicit as $method) {
            $interface = $method->explicitOf;
            if ($interface === null) {
                continue;
            }
            $declared = null;
            $wanted = $this->of($method);
            foreach (self::own($interface, $method->name) as $candidate) {
                if ($interface->external || $this->of($candidate, $this->substitution($type, $interface)) === $wanted) {
                    $declared = $candidate;
                }
            }
            if ($declared === null) {
                continue;
            }
            $name = $declared->emittedName();
            if (isset($taken[strtolower($name)])) {
                if ($interface->external) {
                    $taken[strtolower($name)]->phpName = $name . 'Of' . $type->shortName();
                } else {
                    $this->forced[spl_object_id($declared)] = $name . 'Of' . $interface->shortName();
                }
            }
            $taken[strtolower($name)] = $method;
            $method->phpName = $name;
        }
    }

    /** @param array<string, Type> $subst */
    private function key(MemberSymbol $method, array $subst = []): string
    {
        return $method->name . '|' . $this->of($method, $subst);
    }

    /** "IntString" for (int, string), "WithoutArguments" for (). */
    public static function suffix(MemberSymbol $method): string
    {
        $words = array_map(static fn (ParameterSymbol $p): string => self::word($p->type), $method->params);
        if (in_array($method->name, ['op_Implicit', 'op_Explicit'], true)) {
            return implode('', $words) . 'To' . self::word($method->type);
        }

        return $words === [] ? 'WithoutArguments' : implode('', $words);
    }

    private static function word(Type $type): string
    {
        if ($type->kind === 'array') {
            return self::word($type->element()) . 'Array' . ($type->rank() > 1 ? $type->rank() : '');
        }
        if ($type->kind === 'closure') {
            return 'Delegate';
        }
        $text = preg_replace('/<.*$/s', '', $type->withNullable(false)->describe()) ?? '';
        $dot = strrpos($text, '.');

        return ucfirst((string) preg_replace('/\W+/', '', $dot === false ? $text : substr($text, $dot + 1)));
    }

    /** @return list<TypeSymbol> the class and its bases */
    private function classes(TypeSymbol $type): array
    {
        $result = [];
        for ($current = $type; $current !== null; $current = $current->baseClass !== null ? $this->symbols->find($current->baseClass) : null) {
            $result[] = $current;
        }

        return $result;
    }

    /** @return list<TypeSymbol> the class, its bases and its interfaces */
    private function lineage(TypeSymbol $type): array
    {
        return [...$this->classes($type), ...$this->symbols->interfacesOf($type)];
    }

    /** @return array<string, Type> the type parameters of $base as $type passes them */
    private function substitution(TypeSymbol $type, TypeSymbol $base): array
    {
        if ($base === $type || $base->typeParams === []) {
            return [];
        }
        $arguments = $this->symbols->supertypeArgs($type, array_map(Type::typeParam(...), $type->typeParams), $base->fqn);
        $map = [];
        foreach ($base->typeParams as $i => $param) {
            $map[$param] = $arguments[$i] ?? Type::mixed();
        }

        return $map;
    }
}
