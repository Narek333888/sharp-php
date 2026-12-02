<?php

declare(strict_types=1);

namespace SharpPhp\Lsp;

use SharpPhp\Compiler\CompilationFailed;
use SharpPhp\Compiler\Compiler;
use SharpPhp\Compiler\Diagnostic;
use SharpPhp\Compiler\SemanticModel;
use SharpPhp\Semantics\DocComment;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\ParameterSymbol;

/**
 * Editor features on top of the compiler: diagnostics, hover, go to definition, completion and
 * parameter info. Positions in and out are LSP positions (0-based line and character).
 *
 * @phpstan-import-type Reference from SemanticModel
 */
final class LanguageService
{
    /** @var array{key: string, model: SemanticModel}|null analysis of the current sources, reused until they change */
    private ?array $analysis = null;

    public function __construct(private readonly Workspace $workspace)
    {
    }

    /**
     * Compile errors of every file, exactly as "sharp build" reports them.
     *
     * @return array<string, list<array<string, mixed>>> path => LSP Diagnostics
     */
    public function diagnostics(): array
    {
        $sources = $this->workspace->sources();
        $byFile = [];
        foreach ($sources as $file) {
            $byFile[$file->path] = [];
        }
        try {
            (new Compiler())->compile($sources);
        } catch (CompilationFailed $e) {
            foreach ($e->diagnostics as $diagnostic) {
                $path = $diagnostic->file?->path;
                if ($path !== null) {
                    $byFile[$path][] = self::lspDiagnostic($diagnostic);
                }
            }
        }

        return $byFile;
    }

    /** @return array<string, mixed>|null LSP Hover */
    public function hover(string $path, int $line, int $character): ?array
    {
        $ref = $this->model()->referenceAt(Workspace::normalize($path), $line + 1, $character + 1);
        if ($ref === null) {
            return null;
        }

        return [
            'contents' => ['kind' => 'markdown', 'value' => "```csharp\n" . self::describe($ref) . self::moreOverloads($ref['member']) . "\n```" . self::documentation($ref['doc'])],
            'range' => self::range($ref['line'], $ref['column'], $ref['length']),
        ];
    }

    private static function documentation(?string $doc): string
    {
        $markdown = $doc !== null ? DocComment::parse($doc)->markdown() : '';

        return $markdown !== '' ? "\n\n" . $markdown : '';
    }

    /** " (+ 2 overloads)", as C# editors show it. */
    private static function moreOverloads(?MemberSymbol $member): string
    {
        if ($member === null || $member->kind !== 'method' || $member->owner->external) {
            return '';
        }
        $first = $member->owner->members[$member->name] ?? $member;
        $more = count($first->overloads);

        return $more > 0 ? " (+ $more overload" . ($more > 1 ? 's' : '') . ')' : '';
    }

    /** @return array<string, mixed>|null LSP Location */
    public function definition(string $path, int $line, int $character): ?array
    {
        $ref = $this->model()->referenceAt(Workspace::normalize($path), $line + 1, $character + 1);
        $declaration = $ref['declaration'] ?? null;
        if ($declaration === null) {
            return null;
        }
        [$file, $declLine, $declColumn] = $declaration;

        return ['uri' => Workspace::pathToUri($file), 'range' => self::range($declLine, $declColumn, 0)];
    }

    /** @return list<array<string, mixed>> LSP CompletionItems */
    public function completion(string $path, int $line, int $character): array
    {
        return (new DocCompletion($this->workspace))->complete($path, $line, $character)
            ?? (new Completion($this->workspace))->complete($path, $line, $character);
    }

    /**
     * Quick fixes for the lines (0-based, as LSP's range).
     *
     * @param list<array<string, mixed>> $diagnostics
     * @return list<array<string, mixed>> LSP CodeActions
     */
    public function codeActions(string $path, int $line, int $endLine, array $diagnostics): array
    {
        $path = Workspace::normalize($path);
        $model = $this->model();
        $file = $this->sourceOf($path);

        return $file === null ? [] : (new CodeActions($model, $file))->at($line + 1, $endLine + 1, $diagnostics);
    }

    /** @return list<array<string, mixed>>|null LSP DocumentSymbols: the outline of the file */
    public function documentSymbols(string $path): ?array
    {
        $file = $this->sourceOf(Workspace::normalize($path));

        return $file === null ? [] : (new Navigation($this->model()))->outline($file);
    }

    /** @return list<array<string, mixed>> LSP Locations of the name at a position, in every file */
    public function references(string $path, int $line, int $character, bool $includeDeclaration): array
    {
        $found = (new Navigation($this->model()))->occurrences(Workspace::normalize($path), $line + 1, $character + 1);

        return array_map(
            static fn (array $place): array => ['uri' => Workspace::pathToUri($place[0]), 'range' => self::range($place[1], $place[2], $place[3])],
            $found['places'] ?? [],
        );
    }

    /** @return list<array<string, mixed>> LSP DocumentHighlights: the name at a position wherever it is in the file */
    public function highlights(string $path, int $line, int $character): array
    {
        $path = Workspace::normalize($path);
        $found = (new Navigation($this->model()))->occurrences($path, $line + 1, $character + 1);
        $places = array_filter($found['places'] ?? [], static fn (array $place): bool => $place[0] === $path);

        return array_values(array_map(static fn (array $place): array => ['range' => self::range($place[1], $place[2], $place[3]), 'kind' => 1], $places));
    }

    /** @return array<string, mixed>|null LSP WorkspaceEdit */
    public function rename(string $path, int $line, int $character, string $newName): ?array
    {
        $changes = (new Navigation($this->model()))->rename(Workspace::normalize($path), $line + 1, $character + 1, $newName);

        return $changes === null ? null : ['changes' => $changes];
    }

    /** @return array<string, mixed>|null the range and text of the name to rename */
    public function prepareRename(string $path, int $line, int $character): ?array
    {
        return (new Navigation($this->model()))->prepareRename(Workspace::normalize($path), $line + 1, $character + 1);
    }

    private function sourceOf(string $path): ?\SharpPhp\Compiler\SourceFile
    {
        foreach ($this->workspace->sources() as $file) {
            if ($file->path === $path) {
                return $file;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null LSP SignatureHelp: the signature of the call whose arguments the cursor is in */
    public function signatureHelp(string $path, int $line, int $character): ?array
    {
        return (new SignatureHelp($this->workspace))->help($path, $line, $character);
    }

    private function model(): SemanticModel
    {
        $sources = $this->workspace->sources();
        $key = sha1(implode("\0", array_map(static fn ($f): string => $f->path . "\0" . $f->text, $sources)));
        if ($this->analysis === null || $this->analysis['key'] !== $key) {
            $model = new SemanticModel();
            (new Compiler())->analyze($sources, $model);
            $this->analysis = ['key' => $key, 'model' => $model];
        }

        return $this->analysis['model'];
    }

    /** @param Reference $ref */
    private static function describe(array $ref): string
    {
        $member = $ref['member'];
        if ($member !== null && $member->extensionProperty !== null) {
            // A property of an extension block (C# 14): shown on the type it extends.
            $extended = $member->staticExtensionOf ?? ($member->params[0]->type ?? null);

            return '(extension) ' . $ref['type']->describe() . ' ' . ($extended?->describe() ?? $member->owner->shortName()) . '.' . $member->extensionProperty;
        }
        if ($member !== null && $member->staticExtensionOf !== null) {
            return '(extension) ' . $member->type->describe() . ' ' . $member->staticExtensionOf->describe() . ".{$member->name}(" . implode(', ', array_map(
                static fn (ParameterSymbol $p): string => $p->type->describe() . ' ' . $p->name,
                $member->params,
            )) . ')';
        }
        if ($member !== null && $member->isLocalFunction) {
            return '(local function) ' . $member->type->describe() . " {$member->name}(" . implode(', ', array_map(
                static fn (ParameterSymbol $p): string => ($p->modifier !== null ? $p->modifier . ' ' : '') . $p->type->describe() . ' ' . $p->name . ($p->optional ? ' = ...' : ''),
                $member->params,
            )) . ')';
        }
        if ($member !== null) {
            $owner = $member->owner->shortName();

            return match ($member->kind) {
                'method' => ($member->isExtension ? '(extension) ' : '(method) ') . $member->type->describe() . " $owner." . ($member->csharpName ?? $member->name) . '(' . implode(', ', array_map(
                    static fn (ParameterSymbol $p): string => ($p->modifier !== null ? $p->modifier . ' ' : '') . $p->type->describe() . ' ' . $p->name . ($p->optional ? ' = ...' : ''),
                    $member->params,
                )) . ')',
                'field' => '(field) ' . $member->type->describe() . " $owner.{$member->name}",
                'const' => '(constant) ' . $member->type->describe() . " $owner.{$member->name}",
                'case' => "(enum member) $owner.{$member->name}",
                default => '(property) ' . $member->type->describe() . " $owner.{$member->name}",
            };
        }
        $symbol = $ref['symbol'];
        if ($symbol !== null) {
            $kind = match (true) {
                $symbol->isInterface() => 'interface',
                $symbol->isEnum() => 'enum',
                $symbol->isRecord => 'record',
                $symbol->isStruct => 'struct',
                default => 'class',
            };

            return $kind . ' ' . $ref['type']->describe();
        }

        return match ($ref['kind']) {
            'parameter' => '(parameter) ' . $ref['type']->describe() . ' ' . $ref['name'],
            'local' => '(local variable) ' . $ref['type']->describe() . ' ' . $ref['name'],
            'namespace' => 'namespace ' . $ref['name'],
            default => $ref['type']->describe() . ' ' . $ref['name'],
        };
    }

    /** @return array<string, mixed> */
    private static function lspDiagnostic(Diagnostic $diagnostic): array
    {
        $line = max(1, $diagnostic->line);
        $column = max(1, $diagnostic->column);
        $text = $diagnostic->file?->line($line) ?? '';
        // Underline the word (or the character) the error points at.
        $rest = mb_substr($text, $column - 1);
        $length = preg_match('/^(?:[A-Za-z0-9_]+|"(?:[^"\\\\]|\\\\.)*"|\S)/u', $rest, $m) === 1 ? mb_strlen($m[0]) : 1;

        return [
            'range' => self::range($line, $column, $length),
            'severity' => 1,
            'code' => $diagnostic->code,
            'source' => 'sharpphp',
            'message' => $diagnostic->message,
        ];
    }

    /** @return array{start: array{line: int, character: int}, end: array{line: int, character: int}} from a 1-based position */
    private static function range(int $line, int $column, int $length): array
    {
        return [
            'start' => ['line' => $line - 1, 'character' => $column - 1],
            'end' => ['line' => $line - 1, 'character' => $column - 1 + $length],
        ];
    }
}
