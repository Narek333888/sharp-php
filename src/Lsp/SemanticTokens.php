<?php

declare(strict_types=1);

namespace SharpPhp\Lsp;

use SharpPhp\Compiler\SemanticModel;

/**
 * Colors by meaning, as Visual Studio colors C#: classes, interfaces, structs, enums, methods, properties, parameters
 * and local variables each their own way, and .NET's own types and members apart from the project's (LSP's semantic
 * tokens; the TextMate grammar colors keywords, strings, numbers and comments).
 *
 * @phpstan-import-type Reference from SemanticModel
 */
final class SemanticTokens
{
    /** LSP's token types, in the legend's order. */
    public const array TYPES = ['namespace', 'class', 'enum', 'interface', 'struct', 'typeParameter', 'parameter', 'variable', 'property', 'enumMember', 'event', 'function', 'method'];

    /** LSP's token modifiers: bit 0 declaration, 1 static, 2 readonly, 3 deprecated, 4 defaultLibrary. */
    public const array MODIFIERS = ['declaration', 'static', 'readonly', 'deprecated', 'defaultLibrary'];

    /**
     * The tokens of a file, encoded as LSP wants them: five numbers each (line and column relative to the token
     * before, length, type, modifiers).
     *
     * @return list<int>
     */
    public static function of(SemanticModel $model, string $path): array
    {
        $tokens = [];
        foreach ($model->references[$path] ?? [] as $ref) {
            $type = self::typeOf($ref);
            if ($type === null || $ref['length'] === 0) {
                continue;
            }
            $tokens[$ref['line'] . ':' . $ref['column']] = [$ref['line'] - 1, $ref['column'] - 1, $ref['length'], $type, self::modifiersOf($ref, $path)];
        }
        usort($tokens, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $data = [];
        [$line, $column] = [0, 0];
        $end = -1;
        foreach ($tokens as [$tokenLine, $tokenColumn, $length, $type, $modifiers]) {
            if ($tokenLine === $line && $tokenColumn < $end) {
                continue; // overlapping
            }
            array_push($data, $tokenLine - $line, $tokenLine === $line ? $tokenColumn - $column : $tokenColumn, $length, $type, $modifiers);
            [$line, $column, $end] = [$tokenLine, $tokenColumn, $tokenColumn + $length];
        }

        return $data;
    }

    /** @param Reference $ref */
    private static function typeOf(array $ref): ?int
    {
        $member = $ref['member'];
        $symbol = $ref['symbol'];
        $name = match (true) {
            $ref['kind'] === 'namespace' => 'namespace',
            $ref['kind'] === 'type' && $symbol !== null => match (true) {
                $symbol->isInterface() => 'interface',
                $symbol->isEnum() => 'enum',
                $symbol->isStruct => 'struct',
                default => 'class',
            },
            $ref['kind'] === 'type' && $ref['type']->kind === 'typeparam' => 'typeParameter',
            $ref['kind'] === 'local' => 'variable',
            $ref['kind'] === 'parameter' => 'parameter',
            $ref['kind'] === 'case' => 'enumMember',
            $member !== null && $member->isEvent => 'event',
            $member !== null && $member->isLocalFunction => 'function',
            $ref['kind'] === 'method' => 'method',
            in_array($ref['kind'], ['property', 'field', 'const'], true) => 'property',
            default => null,
        };
        $index = $name !== null ? array_search($name, self::TYPES, true) : false;

        return $index === false ? null : $index;
    }

    /** @param Reference $ref */
    private static function modifiersOf(array $ref, string $path): int
    {
        $member = $ref['member'];
        $declaration = $ref['declaration'];
        $bits = 0;
        if ($declaration !== null && $declaration[0] === $path && $declaration[1] === $ref['line'] && $declaration[2] === $ref['column']) {
            $bits |= 1;
        }
        if ($member !== null && ($member->isStatic || $member->kind === 'const')) {
            $bits |= 2;
        }
        if ($member !== null && ($member->isReadonly || $member->kind === 'const')) {
            $bits |= 4;
        }
        if ($member !== null && $member->obsolete !== null) {
            $bits |= 8;
        }
        $owner = $member !== null ? $member->owner : $ref['symbol'];
        if ($owner !== null && $owner->external) {
            $bits |= 16;
        }

        return $bits;
    }
}
