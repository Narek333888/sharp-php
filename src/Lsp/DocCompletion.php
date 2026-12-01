<?php

declare(strict_types=1);

namespace SharpPhp\Lsp;

/**
 * Completion in documentation comments: after "///" the comment of the declaration that follows, with a <param> for
 * each of its parameters; after "<" in one, the tags.
 *
 *   /// <summary>
 *   /// |
 *   /// </summary>
 *   /// <param name="name"></param>
 *   /// <returns></returns>
 */
final class DocCompletion
{
    private const array TAGS = [
        'summary' => 'What it is or does',
        'param' => 'A parameter: <param name="x">',
        'returns' => 'What a method returns',
        'remarks' => 'More about it',
        'exception' => 'An exception it throws: <exception cref="ArgumentException">',
        'typeparam' => 'A type parameter: <typeparam name="T">',
        'example' => 'An example',
        'code' => 'Lines of code',
        'c' => 'Code in a text',
        'see' => 'A link: <see cref="Person"/>',
        'para' => 'A paragraph',
        'value' => 'What a property holds',
        'inheritdoc' => 'The documentation of the member it overrides or implements',
    ];

    public function __construct(private readonly Workspace $workspace)
    {
    }

    /** @return list<array<string, mixed>>|null LSP CompletionItems; null when the cursor is not in a documentation comment */
    public function complete(string $path, int $line, int $character): ?array
    {
        $lines = explode("\n", $this->workspace->text($path) ?? '');
        $before = mb_substr(rtrim($lines[$line] ?? '', "\r"), 0, $character);
        if (preg_match('#^\s*///(?!/)(.*)$#u', $before, $m) !== 1) {
            // A "/" or "<" in code opens no list (a / b, List<int>).
            return preg_match('#[/<]$#', $before) === 1 ? [] : null;
        }
        if ($m[1] === '') {
            $previous = trim($lines[$line - 1] ?? '');
            if (str_starts_with($previous, '///')) {
                return [];
            }

            return [[
                'label' => '/// <summary>',
                'kind' => 15, // Snippet
                'detail' => 'Documentation comment',
                'sortText' => '0',
                'preselect' => true,
                'filterText' => '///',
                'insertTextFormat' => 2,
                'insertText' => $this->template(array_slice($lines, $line + 1)),
            ]];
        }
        if (preg_match('/<(\w*)$/', $m[1]) !== 1) {
            return [];
        }
        $items = [];
        foreach (self::TAGS as $tag => $detail) {
            $items[] = [
                'label' => $tag,
                'kind' => 14, // Keyword
                'detail' => $detail,
                'insertTextFormat' => 2,
                'insertText' => match ($tag) {
                    'param', 'typeparam' => "$tag name=\"\$1\">\$2</$tag>",
                    'exception' => 'exception cref="$1">$2</exception>',
                    'see' => 'see cref="$1"/>',
                    'inheritdoc' => 'inheritdoc/>',
                    default => "$tag>\$1</$tag>",
                },
            ];
        }

        return $items;
    }

    /**
     * The comment's text after "///", as a snippet: <summary>, and what the declaration below has.
     *
     * @param list<string> $following the lines below the comment
     */
    private function template(array $following): string
    {
        $declaration = '';
        foreach ($following as $text) {
            $text = trim($text);
            if ($text === '' && $declaration === '') {
                continue;
            }
            $declaration .= ' ' . preg_replace('#//.*$#', '', $text);
            if (preg_match('/[{;]|=>/', (string) preg_replace('/\[[^\]]*\]/', '', $text)) === 1) {
                break;
            }
        }
        $stop = 1;
        $snippet = " <summary>\n/// \$" . $stop++ . "\n/// </summary>";
        $declaration = trim((string) preg_replace('/^\s*(?:\[[^\]]*\]\s*)+/', '', $declaration));
        if (preg_match('/^(?<head>[^({;=]*?)(?:<(?<types>[\w, ]+)>)?\s*(?:\((?<params>(?:[^()]|\([^()]*\))*)\))?\s*(?:where\b.*|:.*)?(?:[{;].*|=>.*)?$/s', $declaration, $m) !== 1) {
            return $snippet;
        }
        foreach (array_filter(array_map(trim(...), explode(',', $m['types'] ?? ''))) as $type) {
            $snippet .= "\n/// <typeparam name=\"$type\">\$" . $stop++ . '</typeparam>';
        }
        if (!isset($m['params']) || !str_contains($declaration, '(')) {
            return $snippet;
        }
        foreach (self::splitTopLevel($m['params']) as $param) {
            $name = preg_match('/(\w+)\s*(?:=.*)?$/s', trim($param), $p) === 1 ? $p[1] : '';
            if ($name !== '') {
                $snippet .= "\n/// <param name=\"$name\">\$" . $stop++ . '</param>';
            }
        }
        // "public int Add(": a type before the name, which a constructor and a type do not have.
        $words = preg_split('/\s+(?![^<]*>)/', trim($m['head'])) ?: [];
        $words = array_values(array_diff($words, ['public', 'private', 'protected', 'internal', 'static', 'virtual', 'abstract', 'override', 'sealed', 'async', 'partial', 'new', 'readonly']));
        if (count($words) >= 2 && !in_array($words[0], ['void', 'class', 'struct', 'record', 'interface', 'Task'], true)) {
            $snippet .= "\n/// <returns>\$$stop</returns>";
        }

        return $snippet;
    }

    /** @return list<string> */
    private static function splitTopLevel(string $text): array
    {
        $parts = [''];
        $depth = 0;
        foreach (str_split($text) as $c) {
            $depth += (in_array($c, ['<', '(', '[', '{'], true) ? 1 : 0) - (in_array($c, ['>', ')', ']', '}'], true) ? 1 : 0);
            if ($c === ',' && $depth === 0) {
                $parts[] = '';
            } else {
                $parts[count($parts) - 1] .= $c;
            }
        }

        return array_values(array_filter($parts, static fn (string $part): bool => trim($part) !== ''));
    }
}
