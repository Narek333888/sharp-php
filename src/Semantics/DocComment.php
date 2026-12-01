<?php

declare(strict_types=1);

namespace SharpPhp\Semantics;

/**
 * The documentation of a declaration: a C# XML comment (/// <summary>...</summary>) or a PHP docblock.
 */
final class DocComment
{
    public string $summary = '';

    public string $remarks = '';

    public string $returns = '';

    public string $example = '';

    /** @var array<string, string> the description of each parameter */
    public array $params = [];

    /** @var array<string, string> */
    public array $typeParams = [];

    /** @var array<string, string> exception type => when it is thrown */
    public array $exceptions = [];

    /** <inheritdoc/>: the documentation of the member it overrides or implements. */
    public bool $inherits = false;

    /** @param string $text the comment, without its /// or with its PHP delimiters */
    public static function parse(string $text): self
    {
        return str_starts_with(ltrim($text), '/**') ? self::php($text) : self::xml($text);
    }

    public function isEmpty(): bool
    {
        return $this->summary === '' && $this->remarks === '' && $this->returns === '' && $this->params === [] && $this->exceptions === [] && $this->example === '';
    }

    /** As an editor shows it on hover. */
    public function markdown(bool $withParams = true): string
    {
        $parts = [$this->summary, $this->remarks];
        if ($withParams) {
            $lines = [];
            foreach ([...$this->typeParams, ...$this->params] as $name => $description) {
                if ($description !== '') {
                    $lines[] = "- `$name` — " . str_replace("\n", "\n  ", $description);
                }
            }
            $parts[] = implode("\n", $lines);
        }
        $parts[] = $this->returns !== '' ? '**Returns:** ' . $this->returns : '';
        $lines = [];
        foreach ($this->exceptions as $type => $description) {
            $lines[] = "- `$type`" . ($description !== '' ? " — $description" : '');
        }
        $parts[] = $lines !== [] ? "**Throws:**\n" . implode("\n", $lines) : '';
        $parts[] = $this->example !== '' ? "**Example:**\n\n" . $this->example : '';

        return implode("\n\n", array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    private static function xml(string $text): self
    {
        $doc = new self();
        $doc->inherits = preg_match('/<inheritdoc\b/i', $text) === 1;
        if (preg_match('/<\w+/', $text) !== 1) {
            $doc->summary = self::text($text);

            return $doc;
        }
        preg_match_all('/<(summary|remarks|returns|value|example|param|typeparam|exception)\b([^>]*?)(?:\/>|>(.*?)<\/\1\s*>)/si', $text, $elements, PREG_SET_ORDER);
        foreach ($elements as $element) {
            $name = preg_match('/\b(?:name|cref)\s*=\s*["\']([^"\']*)["\']/', $element[2], $m) === 1 ? $m[1] : '';
            $content = self::text($element[3] ?? '');
            switch (strtolower($element[1])) {
                case 'param':
                    $doc->params[$name] = $content;
                    break;
                case 'typeparam':
                    $doc->typeParams[$name] = $content;
                    break;
                case 'exception':
                    $doc->exceptions[self::reference($name)] = $content;
                    break;
                case 'value':
                    $doc->remarks = $doc->remarks === '' ? $content : $doc->remarks;
                    break;
                case 'summary':
                    $doc->summary = self::joined($doc->summary, $content);
                    break;
                case 'remarks':
                    $doc->remarks = self::joined($doc->remarks, $content);
                    break;
                case 'returns':
                    $doc->returns = self::joined($doc->returns, $content);
                    break;
                default:
                    $doc->example = self::joined($doc->example, $content);
            }
        }

        return $doc;
    }

    private static function joined(string $first, string $second): string
    {
        return $first === '' ? $second : "$first\n\n$second";
    }

    /** The text of an XML element as markdown. */
    private static function text(string $xml): string
    {
        $blocks = [];
        $keep = static function (string $markdown) use (&$blocks): string {
            $blocks[] = $markdown;

            return "\x02" . (count($blocks) - 1) . "\x03";
        };
        $xml = (string) preg_replace_callback('/<code\b[^>]*>(.*?)<\/code\s*>/si', static function (array $m) use ($keep): string {
            $lines = explode("\n", trim(self::decode($m[1]), "\r\n"));
            $indents = array_map(static fn (string $l): int => strlen($l) - strlen(ltrim($l)), array_filter($lines, static fn (string $l): bool => trim($l) !== ''));
            $indent = $indents === [] ? 0 : min($indents);

            return "\x04" . $keep("```csharp\n" . implode("\n", array_map(static fn (string $l): string => rtrim(substr($l, $indent)), $lines)) . "\n```") . "\x04";
        }, $xml);
        $xml = (string) preg_replace_callback('/<c\b[^>]*>(.*?)<\/c\s*>/si', static fn (array $m): string => $keep('`' . trim(self::decode($m[1])) . '`'), $xml);
        $xml = (string) preg_replace_callback('/<(?:see|seealso)\b([^>]*?)(?:\/>|>(.*?)<\/(?:see|seealso)\s*>)/si', static function (array $m) use ($keep): string {
            $shown = trim(self::decode($m[2] ?? ''));
            if (preg_match('/\bhref\s*=\s*["\']([^"\']*)["\']/', $m[1], $href) === 1) {
                return $keep('[' . ($shown !== '' ? $shown : $href[1]) . '](' . $href[1] . ')');
            }
            $target = preg_match('/\b(?:cref|langword)\s*=\s*["\']([^"\']*)["\']/', $m[1], $cref) === 1 ? self::reference($cref[1]) : '';

            return $keep('`' . ($shown !== '' ? $shown : $target) . '`');
        }, $xml);
        $xml = (string) preg_replace_callback('/<(?:paramref|typeparamref)\b[^>]*?name\s*=\s*["\']([^"\']*)["\'][^>]*>/i', static fn (array $m): string => $keep('`' . $m[1] . '`'), $xml);
        $xml = (string) preg_replace('/<item\b[^>]*>/i', "\x04- ", $xml);
        $xml = (string) preg_replace('/<\/?(?:para|br|list)\b[^>]*>/i', "\x04", $xml);
        $xml = self::decode((string) preg_replace('/<\/?[A-Za-z][^>]*>/', '', $xml));
        $paragraphs = [];
        foreach (preg_split('/\x04+/', $xml) ?: [] as $paragraph) {
            $paragraph = trim((string) preg_replace('/\s+/', ' ', $paragraph));
            if ($paragraph !== '') {
                $paragraphs[] = $paragraph;
            }
        }
        $result = '';
        foreach ($paragraphs as $i => $paragraph) {
            $result .= ($i === 0 ? '' : (str_starts_with($paragraph, '- ') && str_starts_with($paragraphs[$i - 1], '- ') ? "\n" : "\n\n")) . $paragraph;
        }

        return (string) preg_replace_callback('/\x02(\d+)\x03/', static fn (array $m): string => $blocks[(int) $m[1]], $result);
    }

    /** "M:App.Person.Greet(System.String)" and "Greet(string)" as "Greet". */
    private static function reference(string $cref): string
    {
        $name = (string) preg_replace('/^[A-Z]:/', '', $cref);
        $name = strtr((string) preg_replace('/\(.*$/', '', $name), ['{' => '<', '}' => '>']);
        $dot = strrpos((string) preg_replace('/<.*$/', '', $name), '.');

        return $dot === false ? $name : substr($name, $dot + 1);
    }

    private static function decode(string $text): string
    {
        return html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function php(string $text): self
    {
        $doc = new self();
        $text = (string) preg_replace(['/^\s*\/\*\*/', '/\*\/\s*$/'], '', $text);
        $lines = array_map(static fn (string $l): string => rtrim((string) preg_replace('/^\s*\* ?/', '', $l)), explode("\n", $text));
        $doc->inherits = preg_match('/\{?@inheritdoc\b/i', $text) === 1;
        $target = ['summary', ''];
        $collected = ['summary' => ['' => []]];
        foreach ($lines as $line) {
            if (preg_match('/^@(\S+)\s*(.*)$/', trim($line), $m) === 1) {
                [$tag, $rest] = [$m[1], $m[2]];
                $target = match (true) {
                    $tag === 'param' && preg_match('/\$(\w+)\s*(.*)$/', $rest, $p) === 1 => ['params', $p[1]],
                    $tag === 'return' => ['returns', ''],
                    $tag === 'throws' && preg_match('/^(\S+)\s*(.*)$/', $rest, $p) === 1 => ['exceptions', self::shortName($p[1])],
                    default => ['ignored', $tag],
                };
                $collected[$target[0]][$target[1]][] = match ($target[0]) {
                    'params', 'exceptions' => $p[2] ?? '',
                    'returns' => self::withoutType($rest),
                    default => '',
                };
                continue;
            }
            $collected[$target[0]][$target[1]][] = $line;
        }
        $doc->summary = self::paragraphs($collected['summary']['']);
        $doc->returns = self::paragraphs($collected['returns'][''] ?? []);
        foreach ($collected['params'] ?? [] as $name => $description) {
            if (self::paragraphs($description) !== '') {
                $doc->params[(string) $name] = self::paragraphs($description);
            }
        }
        foreach ($collected['exceptions'] ?? [] as $name => $description) {
            $doc->exceptions[(string) $name] = self::paragraphs($description);
        }

        return $doc;
    }

    /** @param list<string> $lines */
    private static function paragraphs(array $lines): string
    {
        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    private static function shortName(string $class): string
    {
        $slash = strrpos($class, '\\');

        return $slash === false ? $class : substr($class, $slash + 1);
    }

    /** "array<string, int> the totals" => "the totals" */
    private static function withoutType(string $text): string
    {
        $depth = 0;
        for ($i = 0; $i < strlen($text); $i++) {
            $c = $text[$i];
            $depth += ($c === '<' || $c === '(' || $c === '{' ? 1 : 0) - ($c === '>' || $c === ')' || $c === '}' ? 1 : 0);
            if ($c === ' ' && $depth <= 0 && preg_match('/^\s*[|&:]|[|&:,]$/', substr($text, 0, $i) . "\0" . substr($text, $i)) !== 1) {
                return trim(substr($text, $i));
            }
        }

        return '';
    }
}
