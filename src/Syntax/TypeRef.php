<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * A type as written in source. Arrays use the name "[]" with the element in $args[0].
 */
final class TypeRef extends Node
{
    public function __construct(
        public readonly string $name,
        /** @var list<TypeRef> */
        public readonly array $args,
        public readonly bool $nullable,
        /** @var list<?string> the element names of a tuple type, whose name is "()" */
        public readonly array $names = [],
    ) {}

    /** typeof(List<>), typeof(Dictionary<,>): the number of type parameters of an unbound generic type, else 0. */
    public int $unbound = 0;

    /** The type as C# writes it: "List<int>", "int[]", "(int x, string)", "string?". */
    public function text(): string
    {
        $text = match (true) {
            $this->name === '()' => '(' . implode(', ', array_map(static fn(TypeRef $t, ?string $n): string => $t->text() . ($n !== null ? " $n" : ''), $this->args, array_pad($this->names, count($this->args), null))) . ')',
            str_starts_with($this->name, '[') && isset($this->args[0]) => $this->args[0]->text() . $this->name,
            default => $this->name . ($this->args !== [] ? '<' . implode(', ', array_map(static fn(TypeRef $t): string => $t->text(), $this->args)) . '>' : ''),
        };

        return $this->nullable ? $text . '?' : $text;
    }
}
