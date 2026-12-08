<?php

declare(strict_types=1);

namespace SharpPhp\Compiler;

use RuntimeException;

/**
 * Thrown by the lexer, parser and emitter; carries a diagnostic, and the others a phase found with it when it went on
 * after the first (the members a class does not implement).
 */
final class CompileError extends RuntimeException
{
    /** @var non-empty-list<Diagnostic> the diagnostic and the others found with it */
    public readonly array $diagnostics;

    public function __construct(public readonly Diagnostic $diagnostic, Diagnostic ...$others)
    {
        parent::__construct($diagnostic->format());
        $this->diagnostics = [$diagnostic, ...array_values($others)];
    }

    /** @param non-empty-list<CompileError> $errors */
    public static function all(array $errors): self
    {
        return count($errors) === 1 ? $errors[0] : new self(...array_merge(...array_map(static fn(self $e): array => $e->diagnostics, $errors)));
    }

    /** @param int $length how many characters it marks: the whole of "IEnumerable<int>"; 0 for the word at the column */
    public static function at(string $code, string $message, ?SourceFile $file, int $line, int $column, int $length = 0): self
    {
        return new self(new Diagnostic($code, $message, $file, $line, $column, $length));
    }
}
