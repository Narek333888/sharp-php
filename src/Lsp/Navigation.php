<?php

declare(strict_types=1);

namespace SharpPhp\Lsp;

use SharpPhp\Compiler\SemanticModel;
use SharpPhp\Compiler\SourceFile;
use SharpPhp\Lexer\Lexer;
use SharpPhp\Lexer\Token;
use SharpPhp\Lexer\TokenType;
use SharpPhp\Parser\Parser;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Syntax\EnumMember;
use SharpPhp\Syntax\EventDecl;
use SharpPhp\Syntax\FieldDecl;
use SharpPhp\Syntax\MethodDecl;
use SharpPhp\Syntax\Node;
use SharpPhp\Syntax\Parameter;
use SharpPhp\Syntax\PropertyDecl;
use SharpPhp\Syntax\TypeDecl;
use SharpPhp\Syntax\TypeRef;
use SharpPhp\Syntax\VarDeclarator;

/**
 * The outline of a file (Structure, ⌘F12), the places a name is used (Find Usages, ⌥F7, and the highlighting of a
 * name under the cursor) and renaming (Shift+F6), across the project's files.
 *
 * Positions in and out are 1-based lines and columns.
 *
 * @phpstan-import-type Location from SemanticModel
 * @phpstan-type Occurrence array{0: string, 1: int, 2: int, 3: int}
 */
final class Navigation
{
    // LSP's SymbolKind
    private const int NAMESPACE = 3;
    private const int CLASS_ = 5;
    private const int METHOD = 6;
    private const int PROPERTY = 7;
    private const int FIELD = 8;
    private const int CONSTRUCTOR = 9;
    private const int ENUM = 10;
    private const int INTERFACE = 11;
    private const int FUNCTION = 12;
    private const int CONSTANT = 14;
    private const int ENUM_MEMBER = 22;
    private const int STRUCT = 23;
    private const int EVENT = 24;

    private const array KEYWORDS = [
        'abstract', 'as', 'base', 'bool', 'break', 'byte', 'case', 'catch', 'char', 'checked', 'class', 'const', 'continue',
        'decimal', 'default', 'delegate', 'do', 'double', 'else', 'enum', 'event', 'explicit', 'extern', 'false', 'finally',
        'fixed', 'float', 'for', 'foreach', 'goto', 'if', 'implicit', 'in', 'int', 'interface', 'internal', 'is', 'lock',
        'long', 'namespace', 'new', 'null', 'object', 'operator', 'out', 'override', 'params', 'private', 'protected',
        'public', 'readonly', 'ref', 'return', 'sbyte', 'sealed', 'short', 'sizeof', 'stackalloc', 'static', 'string',
        'struct', 'switch', 'this', 'throw', 'true', 'try', 'typeof', 'uint', 'ulong', 'unchecked', 'unsafe', 'ushort',
        'using', 'virtual', 'void', 'volatile', 'while',
    ];

    /** @var array<string, list<Token>> */
    private array $tokens = [];

    public function __construct(private readonly SemanticModel $model)
    {
    }

    // ---- outline -----------------------------------------------------------------------------------------------

    /**
     * The file's namespaces, types and members, nested, as LSP DocumentSymbols; null when it does not parse.
     *
     * @return list<array<string, mixed>>|null
     */
    public function outline(SourceFile $file): ?array
    {
        try {
            $unit = Parser::parseFile($file);
        } catch (\Throwable) {
            return null;
        }
        $symbols = [];
        foreach ($unit->localFunctions as $function) {
            $symbols[] = $this->symbol($file, $function, $function->name, self::FUNCTION, $this->parameters($function->params), []);
        }
        foreach ($unit->namespaces as $namespace) {
            $types = array_map(fn (TypeDecl $t): array => $this->typeSymbol($file, $t), $namespace->types);
            if ($namespace->name === '' || $namespace->line === 0) {
                array_push($symbols, ...$types);
                continue;
            }
            $symbol = $this->symbol($file, $namespace, $namespace->name, self::NAMESPACE, null, $types);
            // namespace App;  covers the rest of the file
            [$endLine] = $this->endOf($file, $namespace->line, $namespace->column);
            if ($endLine === $namespace->line && $types !== [] && str_contains($file->line($namespace->line), ';')) {
                $last = substr_count($file->text, "\n") + 1;
                $symbol['range'] = self::range($namespace->line, $namespace->column, $last, mb_strlen($file->line($last)) + 1);
            }
            $symbols[] = $symbol;
        }

        return $symbols;
    }

    /** @return array<string, mixed> */
    private function typeSymbol(SourceFile $file, TypeDecl $type): array
    {
        $kind = match ($type->kind) {
            'interface' => self::INTERFACE,
            'enum' => self::ENUM,
            'struct' => self::STRUCT,
            default => self::CLASS_,
        };
        $children = [];
        foreach ($type->recordParams as $param) {
            $children[] = $this->symbol($file, $param, $param->name, self::PROPERTY, $param->type !== null ? self::typeText($param->type) : null, []);
        }
        foreach ($type->enumMembers as $member) {
            $children[] = $this->symbol($file, $member, $member->name, self::ENUM_MEMBER, null, []);
        }
        foreach ($type->members as $member) {
            array_push($children, ...$this->memberSymbols($file, $member));
        }
        foreach ($type->nested as $nested) {
            $children[] = $this->typeSymbol($file, $nested);
        }
        $name = $type->name . ($type->typeParams !== [] ? '<' . implode(', ', $type->typeParams) . '>' : '');

        return $this->symbol($file, $type, $name, $kind, $type->kind === 'record' ? 'record' : null, $children);
    }

    /** @return list<array<string, mixed>> */
    private function memberSymbols(SourceFile $file, Node $member): array
    {
        return match (true) {
            $member instanceof TypeDecl => [$this->typeSymbol($file, $member)],
            $member instanceof MethodDecl && !$member->isLocalFunction => [$this->symbol(
                $file,
                $member,
                $member->kind === 'constructor' ? $member->name : ($member->extensionProperty ?? $member->name),
                $member->kind === 'method' ? self::METHOD : self::CONSTRUCTOR,
                $this->parameters($member->params) . ($member->returnType !== null ? ': ' . self::typeText($member->returnType) : ''),
                [],
            )],
            $member instanceof PropertyDecl => [$this->symbol($file, $member, $member->name, self::PROPERTY, self::typeText($member->type), [])],
            $member instanceof EventDecl => [$this->symbol($file, $member, $member->name, self::EVENT, self::typeText($member->type), [])],
            $member instanceof FieldDecl => array_map(
                fn (VarDeclarator $declarator): array => $this->symbol($file, $declarator, $declarator->name, $member->isConst ? self::CONSTANT : (in_array('event', $member->modifiers, true) ? self::EVENT : self::FIELD), self::typeText($member->type), [], $member),
                $member->declarators,
            ),
            default => [],
        };
    }

    /** @param list<Parameter> $params */
    private function parameters(array $params): string
    {
        return '(' . implode(', ', array_map(static fn (Parameter $p): string => $p->type !== null ? self::typeText($p->type) : $p->name, $params)) . ')';
    }

    /**
     * @param list<array<string, mixed>> $children
     * @return array<string, mixed>
     */
    private function symbol(SourceFile $file, Node $node, string $name, int $kind, ?string $detail, array $children, ?Node $extentOf = null): array
    {
        $nameLine = $node->nameLine > 0 ? $node->nameLine : $node->line;
        $nameColumn = $node->nameLine > 0 ? $node->nameColumn : $node->column;
        $bare = (string) preg_replace('/[<(].*$/', '', $name);
        // The declaration's name, where the node starts before it (with its modifiers or type).
        $found = $this->nameAt($file, $nameLine, $nameColumn, $bare);
        if ($found !== null) {
            $nameColumn = $found;
        }
        $start = $extentOf ?? $node;
        [$endLine, $endColumn] = $this->endOf($file, $start->line, $start->column);
        $symbol = [
            'name' => $name === '' ? '?' : $name,
            'kind' => $kind,
            'range' => self::range($start->line, $start->column, max($endLine, $nameLine), $endLine > $nameLine || ($endLine === $nameLine && $endColumn > $nameColumn) ? $endColumn : $nameColumn + mb_strlen($bare)),
            'selectionRange' => self::range($nameLine, $nameColumn, $nameLine, $nameColumn + mb_strlen($bare)),
        ];
        if ($detail !== null && $detail !== '') {
            $symbol['detail'] = $detail;
        }
        if ($children !== []) {
            $symbol['children'] = $children;
        }

        return $symbol;
    }

    /**
     * Where a declaration that starts at a position ends: after the "}" of its body, or its ";".
     *
     * @return array{0: int, 1: int} line and column just after it
     */
    private function endOf(SourceFile $file, int $line, int $column): array
    {
        $tokens = $this->tokensOf($file);
        $depth = 0;
        $started = false;
        foreach ($tokens as $i => $token) {
            if (!$started) {
                if ($token->line < $line || ($token->line === $line && $token->column < $column)) {
                    continue;
                }
                $started = true;
            }
            if ($token->type !== TokenType::Punct) {
                continue;
            }
            $value = $token->value;
            if ($value === '{' || $value === '(' || $value === '[') {
                $depth++;
            } elseif ($value === '}' || $value === ')' || $value === ']') {
                $depth--;
                if ($depth < 0) {
                    return [$token->line, $token->column]; // the end of what contains it
                }
                // A body ends a declaration, unless "=" (a property's initializer) or ";" goes on.
                if ($depth === 0 && $value === '}') {
                    $next = $tokens[$i + 1] ?? null;
                    if ($next === null || $next->type !== TokenType::Punct || !in_array($next->value, ['=', ';'], true)) {
                        return [$token->line, $token->column + 1];
                    }
                }
            } elseif (($value === ';' || $value === ',') && $depth === 0) {
                return [$token->line, $token->column + ($value === ';' ? 1 : 0)];
            }
        }

        return [$line, $column];
    }

    private static function typeText(TypeRef $type): string
    {
        $text = match (true) {
            str_starts_with($type->name, '[') => self::typeText($type->args[0] ?? new TypeRef('?', [], false)) . $type->name,
            $type->name === '()' => '(' . implode(', ', array_map(self::typeText(...), $type->args)) . ')',
            default => $type->name . ($type->args !== [] ? '<' . implode(', ', array_map(self::typeText(...), $type->args)) . '>' : ''),
        };

        return $type->nullable ? $text . '?' : $text;
    }

    // ---- usages and renaming -----------------------------------------------------------------------------------

    /**
     * Every place of the name at a position: its declaration(s) and the references to it, in every file; for a
     * member, also the members that override or implement it (or that it implements), which a rename must follow.
     *
     * @return array{name: string, renamable: bool, places: list<Occurrence>}|null
     */
    public function occurrences(string $path, int $line, int $column): ?array
    {
        $file = $this->fileOf($path);
        $word = $file !== null ? self::wordAt($file, $line, $column) : null;
        if ($file === null || $word === null) {
            return null;
        }
        [$start, $name] = $word;
        $declarations = $this->declarationsAt($path, $line, $start, $name);
        if ($declarations === []) {
            return null;
        }
        $keys = array_fill_keys(array_map(self::key(...), $declarations), true);
        $places = [];
        foreach ($this->model->references as $refPath => $references) {
            foreach ($references as $ref) {
                if ($ref['declaration'] !== null && isset($keys[self::key($ref['declaration'])]) && $ref['name'] === $name) {
                    $places[] = [$refPath, $ref['line'], $ref['column'], $ref['length']];
                }
            }
        }
        $renamable = true;
        foreach ($declarations as [$declPath, $declLine, $declColumn]) {
            $declFile = $this->fileOf($declPath);
            if ($declFile === null) {
                $renamable = false; // the runtime library's, or PHP code's
                continue;
            }
            $at = $this->nameAt($declFile, $declLine, $declColumn, $name);
            if ($at !== null) {
                $places[] = [$declPath, $declLine, $at, mb_strlen($name)];
            }
        }
        // A type's constructors and finalizer carry its name.
        foreach ($this->typesDeclaredAt($declarations, $name) as [$typePath, $decl]) {
            array_push($places, ...$this->constructorNames($typePath, $decl, $name));
        }
        $unique = [];
        foreach ($places as $place) {
            $unique[implode('|', $place)] = $place;
        }
        $places = array_values($unique);
        usort($places, static fn (array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        return ['name' => $name, 'renamable' => $renamable, 'places' => $places];
    }

    /**
     * The declarations the name at a position stands for: the one a reference there points at, or, on a declaration,
     * that one; with the members related to it by overriding and implementing.
     *
     * @return list<Location>
     */
    private function declarationsAt(string $path, int $line, int $start, string $name): array
    {
        $found = null;
        $member = null;
        foreach ($this->model->references[$path] ?? [] as $ref) {
            if ($ref['line'] === $line && $ref['column'] === $start && $ref['name'] === $name && $ref['declaration'] !== null) {
                $found = $ref['declaration'];
                $member = $ref['member'];
            }
        }
        if ($found === null) {
            // On the declaration itself: what references declared there point at.
            $text = ($this->fileOf($path)?->line($line) ?? '');
            foreach ($this->model->references as $references) {
                foreach ($references as $ref) {
                    $decl = $ref['declaration'];
                    if ($decl !== null && $decl[0] === $path && $decl[1] === $line && $ref['name'] === $name && $decl[2] <= $start
                        && preg_match('/[,;=(){}]/', mb_substr($text, $decl[2] - 1, $start - $decl[2])) !== 1) {
                        $found = $decl;
                        $member = $ref['member'];
                        break 2;
                    }
                }
            }
        }
        if ($found === null) {
            return [];
        }
        $declarations = [$found];
        if ($member !== null && !$member->owner->external && in_array($member->kind, ['method', 'property', 'field'], true) && !$member->isStatic) {
            array_push($declarations, ...$this->related($member));
        }

        return $declarations;
    }

    /**
     * The members that override or implement $member, and those it overrides or implements.
     *
     * @return list<Location>
     */
    private function related(MemberSymbol $member): array
    {
        $symbols = $this->model->symbols;
        if ($symbols === null) {
            return [];
        }
        $related = [];
        $owner = $member->owner->fqn;
        foreach ($this->model->types as $types) {
            foreach ($types as $type) {
                $other = $type['symbol'];
                if ($other->fqn === $owner || (!$symbols->isSubtypeOf($other->fqn, $owner) && !$symbols->isSubtypeOf($owner, $other->fqn))) {
                    continue;
                }
                foreach ($other->allMembers() as $candidate) {
                    if ($candidate->name === $member->name && $candidate->kind === $member->kind && !$candidate->isStatic
                        && count($candidate->params) === count($member->params) && $candidate->location !== null) {
                        $related[] = $candidate->location;
                    }
                }
            }
        }

        return $related;
    }

    /**
     * The declarations of types among $declarations.
     *
     * @param list<Location> $declarations
     * @return list<array{0: string, 1: TypeDecl}>
     */
    private function typesDeclaredAt(array $declarations, string $name): array
    {
        $found = [];
        foreach ($declarations as [$path, $line]) {
            foreach ($this->model->types[$path] ?? [] as $type) {
                $decl = $type['decl'];
                if ($decl->name === $name && ($decl->nameLine > 0 ? $decl->nameLine : $decl->line) === $line) {
                    $found[] = [$path, $decl];
                }
            }
        }

        return $found;
    }

    /**
     * Person(...) and ~Person() in the body of Person.
     *
     * @return list<Occurrence>
     */
    private function constructorNames(string $path, TypeDecl $decl, string $name): array
    {
        $file = $this->fileOf($path);
        if ($file === null) {
            return [];
        }
        $tokens = $this->tokensOf($file);
        $places = [];
        $depth = 0;
        $inBody = false;
        foreach ($tokens as $i => $token) {
            if ($token->line < $decl->line || ($token->line === $decl->line && $token->column < $decl->column)) {
                continue;
            }
            if ($token->type === TokenType::Punct && $token->value === '{') {
                $depth++;
                $inBody = true;
            } elseif ($token->type === TokenType::Punct && $token->value === '}') {
                $depth--;
                if ($inBody && $depth === 0) {
                    break;
                }
            } elseif ($depth === 1 && $token->type === TokenType::Identifier && $token->value === $name
                && ($tokens[$i + 1] ?? null)?->value === '(') {
                $previous = $tokens[$i - 1] ?? null;
                if ($previous !== null && ($previous->type === TokenType::Keyword || in_array($previous->value, ['{', '}', ';', ']', '~'], true))) {
                    $places[] = [$path, $token->line, $token->column, mb_strlen($name)];
                }
            }
        }

        return $places;
    }

    /**
     * The edits of renaming the name at a position: null when it is not a name of the project's code; an exception
     * (shown to the user) when the new name cannot be one.
     *
     * @return array<string, list<array<string, mixed>>>|null uri => TextEdits
     */
    public function rename(string $path, int $line, int $column, string $newName): ?array
    {
        $found = $this->occurrences($path, $line, $column);
        if ($found === null || !$found['renamable']) {
            return null;
        }
        $bare = ltrim($newName, '@');
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $bare) !== 1 || (in_array($bare, self::KEYWORDS, true) && !str_starts_with($newName, '@'))) {
            throw new \InvalidArgumentException("'$newName' is not a valid C# name");
        }
        $changes = [];
        foreach ($found['places'] as [$placePath, $placeLine, $placeColumn, $length]) {
            $changes[Workspace::pathToUri($placePath)][] = [
                'range' => self::range($placeLine, $placeColumn, $placeLine, $placeColumn + $length),
                'newText' => $newName,
            ];
        }

        return $changes;
    }

    /**
     * The name at a position and where it is, for renaming; null when it cannot be renamed.
     *
     * @return array{range: array<string, mixed>, placeholder: string}|null
     */
    public function prepareRename(string $path, int $line, int $column): ?array
    {
        $found = $this->occurrences($path, $line, $column);
        $file = $this->fileOf($path);
        $word = $file !== null ? self::wordAt($file, $line, $column) : null;
        if ($found === null || !$found['renamable'] || $word === null) {
            return null;
        }

        return ['range' => self::range($line, $word[0], $line, $word[0] + mb_strlen($word[1])), 'placeholder' => $word[1]];
    }

    // ---- helpers -----------------------------------------------------------------------------------------------

    private function fileOf(string $path): ?SourceFile
    {
        return ($this->model->units[$path] ?? null)?->file;
    }

    /**
     * The identifier at a position: its first column and its text.
     *
     * @return array{0: int, 1: string}|null
     */
    private static function wordAt(SourceFile $file, int $line, int $column): ?array
    {
        $text = $file->line($line);
        $offset = max(0, $column - 1);
        foreach (preg_split('/(?<=[^A-Za-z0-9_])|(?=[^A-Za-z0-9_])/u', $text, -1, PREG_SPLIT_OFFSET_CAPTURE) ?: [] as [$part, $byte]) {
            $start = mb_strlen(substr($text, 0, $byte));
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $part) === 1 && $offset >= $start && $offset <= $start + mb_strlen($part)) {
                return [$start + 1, $part];
            }
        }

        return null;
    }

    /** The column of $name as a whole word on the line, at $column or after it. */
    private function nameAt(SourceFile $file, int $line, int $column, string $name): ?int
    {
        $text = $file->line($line);
        $from = strlen(mb_substr($text, 0, max(0, $column - 1)));
        if ($name === '' || preg_match('/(?<![A-Za-z0-9_])' . preg_quote($name, '/') . '(?![A-Za-z0-9_])/', $text, $m, PREG_OFFSET_CAPTURE, $from) !== 1) {
            return null;
        }

        return mb_strlen(substr($text, 0, $m[0][1])) + 1;
    }

    /** @param Location $location */
    private static function key(array $location): string
    {
        return $location[0] . '|' . $location[1] . '|' . $location[2];
    }

    /** @return list<Token> */
    private function tokensOf(SourceFile $file): array
    {
        if (!isset($this->tokens[$file->path])) {
            try {
                $this->tokens[$file->path] = Lexer::tokenize($file);
            } catch (\Throwable) {
                $this->tokens[$file->path] = [];
            }
        }

        return $this->tokens[$file->path];
    }

    /** @return array{start: array{line: int, character: int}, end: array{line: int, character: int}} */
    private static function range(int $line, int $column, int $endLine, int $endColumn): array
    {
        return ['start' => ['line' => $line - 1, 'character' => $column - 1], 'end' => ['line' => $endLine - 1, 'character' => $endColumn - 1]];
    }
}
