<?php

declare(strict_types=1);

namespace SharpPhp\Syntax;

/**
 * case pattern [when expr]:  — $pattern is null for "default:".
 */
final class SwitchLabel extends Node
{
    public function __construct(
        public readonly ?Pattern $pattern,
        public readonly ?Expr $when,
    ) {}

    /** "case 1:" / "case Color.Red:": a single constant, which cannot make a switch cover every value. */
    /** The label as written ("case 1:"), which C# shows in CS0163. */
    public string $text = '';

    public function written(string $text): static
    {
        $this->text = $text;

        return $this;
    }

    public function isConstantCase(): bool
    {
        return $this->pattern !== null && $this->pattern->kind === 'constant';
    }
}
