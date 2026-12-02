<?php

declare(strict_types=1);

namespace SharpPhp\Lsp;

use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\SymbolTable;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeSymbol;

/**
 * Signatures as Visual Studio shows them: short type names (DateTime, List<int>, decimal), the receiver's type
 * arguments put in (void List<int>.Add(int item)), string's methods as instance methods (string.PadLeft(int
 * totalWidth, char paddingChar = ' ')), default values, and the number of other overloads.
 */
final class Display
{
    public function __construct(private readonly ?SymbolTable $symbols)
    {
    }

    public function type(Type $type): string
    {
        return (new TypeText($this->symbols, []))->of($type);
    }

    /**
     * A member's signature: "void List<int>.Add(int item)", "int List<int>.Count { get; }", "DateTime DateTime.Now
     * { get; }", for a member reached through a value of type $receiver (or through its type, when null).
     */
    public function member(MemberSymbol $member, ?Type $receiver = null): string
    {
        [$owner, $subst, $params] = $this->view($member, $receiver);
        $name = $member->csharpName ?? $member->name;
        $type = $this->type($member->type->substitute($subst));

        return match ($member->kind) {
            'method' => in_array($name, ['get_Item', 'set_Item', 'offsetGet'], true)
                ? "$type $owner" . '[' . $this->params(array_slice($params, 0, $name === 'set_Item' ? -1 : null), $subst) . ']'
                : ($name === '__construct' ? "$owner(" : "$type $owner.$name" . ($member->typeParams !== [] ? '<' . implode(', ', array_map(fn (string $t): string => isset($subst[$t]) ? $this->type($subst[$t]) : $t, $member->typeParams)) . '>' : '') . '(')
                    . $this->params($params, $subst) . ')' . $this->overloads($member),
            'field' => ($member->isReadonly ? '(readonly field) ' : '(field) ') . "$type $owner.$name",
            'const' => "(constant) $type $owner.$name",
            'case' => "$owner.$name",
            default => "$type $owner.$name" . ($member->isEvent ? '' : ($member->setter !== null && !$member->isGetOnly ? ' { get; ' . ($member->setter === 'init' ? 'init' : 'set') . '; }' : ' { get; }')),
        };
    }

    /**
     * The owner as it is shown, the substitution of type parameters, and the parameters C# code passes.
     *
     * @return array{0: string, 1: array<string, Type>, 2: list<ParameterSymbol>}
     */
    public function view(MemberSymbol $member, ?Type $receiver): array
    {
        $params = $member->params;
        $subst = [];
        if (self::isHelper($member)) {
            // String_::PadLeft($s, $totalWidth): string.PadLeft(totalWidth), the receiver's type bound.
            $first = array_shift($params);
            if ($receiver !== null && $first !== null) {
                $this->bind($first->type, $receiver->withNullable(false), $subst);
            }
            $owner = $receiver !== null ? $this->type($receiver->withNullable(false)) : $this->ownerName($member->owner);

            return [$owner, $subst, $params];
        }
        if ($receiver !== null && !$member->isStatic && $this->symbols !== null && $member->owner->typeParams !== []) {
            $subst = $this->symbols->typeArguments($member->owner, $receiver->withNullable(false));
        }
        $owner = $subst !== [] ? $this->type(Type::class($member->owner->fqn, array_map(static fn (string $p): Type => $subst[$p] ?? Type::typeParam($p), $member->owner->typeParams))) : $this->ownerName($member->owner);

        return [$owner, $subst, $params];
    }

    /** A static method of the runtime library that takes the value it is called on first: "abc".PadLeft(5). */
    public static function isHelper(MemberSymbol $member): bool
    {
        return $member->isStatic && $member->owner->external && $member->kind === 'method'
            && in_array($member->params[0]->name ?? '', ['s', 'source'], true)
            && in_array($member->owner->csharpName(), ['System.String', 'System.Linq.Enumerable'], true);
    }

    /**
     * @param list<ParameterSymbol> $params
     * @param array<string, Type> $subst
     */
    public function params(array $params, array $subst = []): string
    {
        return implode(', ', array_map(function (ParameterSymbol $p) use ($subst): string {
            $type = $p->type->substitute($subst);
            if ($p->modifier === 'params') {
                // A PHP variadic (...$args) has the element's type; C# writes the array, and no default.
                return 'params ' . $this->type($type->kind === 'array' ? $type : Type::array($type)) . ' ' . $p->name;
            }
            $default = $p->optional ? ' = ' . ($p->defaultText ?? '...') : '';
            // The runtime library takes a char as a one-character string: paddingChar = ' '.
            $text = $type->isString() && str_starts_with((string) $p->defaultText, "'") ? 'char' . ($type->nullable ? '?' : '') : $this->type($type);

            return ($p->modifier !== null ? $p->modifier . ' ' : '') . $text . ' ' . $p->name . $default;
        }, $params));
    }

    /** " (+ 2 overloads)", as Visual Studio shows it. */
    private function overloads(MemberSymbol $member): string
    {
        if ($member->kind !== 'method') {
            return '';
        }
        $first = $member->owner->members[$member->name] ?? $member->owner->members[$member->name . '()'] ?? $member;
        $more = count($first->overloads);

        return $more > 0 ? " (+ $more overload" . ($more > 1 ? 's' : '') . ')' : '';
    }

    private function ownerName(TypeSymbol $owner): string
    {
        $text = $this->type(Type::class($owner->fqn));

        return $owner->typeParams !== [] && !str_contains($text, '<') ? $text . '<' . implode(', ', $owner->typeParams) . '>' : $text;
    }

    /**
     * Binds type parameters of $pattern to what $actual has in their places: iterable<TSource> and List<int> give
     * TSource = int.
     *
     * @param array<string, Type> $subst
     */
    private function bind(Type $pattern, Type $actual, array &$subst): void
    {
        if ($pattern->kind === 'typeparam') {
            $subst[(string) $pattern->param] ??= $actual;

            return;
        }
        if (in_array($pattern->kind, ['iterable', 'array'], true)) {
            $element = in_array($actual->kind, ['iterable', 'array', 'string'], true) ? $actual->element() : ($this->symbols?->elementType($actual));
            if ($element !== null) {
                $this->bind($pattern->element(), $element, $subst);
            }

            return;
        }
        foreach ($pattern->args as $i => $arg) {
            if (isset($actual->args[$i])) {
                $this->bind($arg, $actual->args[$i], $subst);
            }
        }
    }
}
