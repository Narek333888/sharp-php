<?php

declare(strict_types=1);

namespace SharpPhp\Lexer;

use SharpPhp\Compiler\CompileError;
use SharpPhp\Compiler\SourceFile;

/**
 * Turns SharpPHP source text into tokens.
 *
 * Note: '>>' and '>>=' are never produced; the parser composes them from adjacent
 * '>' tokens so that nested generics like List<List<int>> work.
 */
final class Lexer
{
    public const KEYWORDS = [
        'abstract', 'as', 'base', 'bool', 'break', 'byte', 'case', 'catch', 'char', 'checked', 'class',
        'const', 'continue', 'decimal', 'default', 'delegate', 'do', 'double', 'else', 'enum', 'event',
        'explicit', 'extern', 'false', 'finally', 'fixed', 'float', 'for', 'foreach', 'goto', 'if',
        'implicit', 'in', 'int', 'interface', 'internal', 'is', 'lock', 'long', 'namespace', 'new', 'null',
        'object', 'operator', 'out', 'override', 'params', 'private', 'protected', 'public', 'readonly',
        'ref', 'return', 'sbyte', 'sealed', 'short', 'sizeof', 'stackalloc', 'static', 'string', 'struct',
        'switch', 'this', 'throw', 'true', 'try', 'typeof', 'uint', 'ulong', 'unchecked', 'unsafe',
        'ushort', 'using', 'virtual', 'void', 'volatile', 'while',
    ];

    private const PUNCTUATORS = [
        '<<=', '??=',
        '=>', '==', '!=', '<=', '>=', '&&', '||', '++', '--', '+=', '-=', '*=', '/=', '%=', '&=', '|=',
        '^=', '<<', '??', '?.', '::', '..',
        '{', '}', '(', ')', '[', ']', ';', ',', '.', ':', '?', '+', '-', '*', '/', '%', '&', '|', '^',
        '!', '~', '=', '<', '>',
    ];

    /** @var array<string, true> */
    private static array $keywordSet = [];

    /**
     * Symbols #if knows without #define: one source can be compiled by .NET and by SharpPHP
     * (#if SHARPPHP ... #else ... #endif).
     */
    private const DEFINED = ['SHARPPHP' => true];

    private int $pos = 0;

    /** @var list<string> the lines of the documentation comment before the next token */
    private array $doc = [];
    private int $line;
    private int $column;

    /** @var array<string, true> preprocessor symbols (#define) */
    private array $symbols = self::DEFINED;

    /** @var list<array{line: int, column: int, else: bool}> the #if directives around the current position */
    private array $conditions = [];

    private readonly string $text;
    private readonly int $length;

    public function __construct(
        private readonly SourceFile $file,
        ?string $text = null,
        int $line = 1,
        int $column = 1,
        private readonly int $baseOffset = 0,
    ) {
        $this->text = $text ?? $file->text;
        $this->length = strlen($this->text);
        $this->line = $line;
        $this->column = $column;
        self::$keywordSet = self::$keywordSet ?: array_fill_keys(self::KEYWORDS, true);
    }

    /** @return list<Token> */
    public static function tokenize(SourceFile $file): array
    {
        return (new self($file))->all();
    }

    /** @return list<Token> */
    public function all(): array
    {
        $tokens = [];
        while (true) {
            $token = $this->next();
            $tokens[] = $token;
            if ($token->type === TokenType::EndOfFile) {
                return $tokens;
            }
        }
    }

    /**
     * The next token after whitespace and comments: an interpolated string ($"..." and its verbatim forms), a verbatim
     * string or identifier, an identifier or keyword, a number, a string or char literal, or the longest punctuator
     * ("?." before a digit is "?" and a number: "a ?.5 : b"). At the end it is the end-of-file token; an unexpected
     * character is SP1001.
     */
    private function next(): Token
    {
        $this->skipTrivia();

        $start = $this->pos;
        $line = $this->line;
        $column = $this->column;

        if ($this->pos >= $this->length) {
            return $this->token(TokenType::EndOfFile, '', $start, $line, $column);
        }

        $c = $this->text[$this->pos];
        $n = $this->peekChar(1);

        // Raw strings: """...""", with interpolation $"""...""" and $$"""..."""
        if (preg_match('/\G(\$*)("{3,})/', $this->text, $m, 0, $this->pos) === 1 && ($m[1] === '' || $c === '$')) {
            $this->advance(strlen($m[1]));
            $parts = $this->rawString(strlen($m[2]), strlen($m[1]), $line, $column);

            return $m[1] === ''
                ? $this->token(TokenType::String, is_string($parts[0]) ? $parts[0] : '', $start, $line, $column)
                : $this->token(TokenType::InterpolatedString, $parts, $start, $line, $column);
        }

        // Interpolated strings: $"..."  $@"..."  @$"..."
        if ($c === '$' && $n === '"') {
            $this->advance(2);
            return $this->token(TokenType::InterpolatedString, $this->interpolated(false), $start, $line, $column);
        }
        if (($c === '$' && $n === '@' || $c === '@' && $n === '$') && $this->peekChar(2) === '"') {
            $this->advance(3);
            return $this->token(TokenType::InterpolatedString, $this->interpolated(true), $start, $line, $column);
        }

        // Verbatim strings: @"..."
        if ($c === '@' && $n === '"') {
            $this->advance(2);
            return $this->token(TokenType::String, $this->verbatimString(), $start, $line, $column);
        }

        // Verbatim identifiers: @class
        if ($c === '@' && $n !== '' && self::isIdentStart($n)) {
            $this->advance(1);
            $name = $this->identifierText();
            return $this->token(TokenType::Identifier, $name, $start, $line, $column);
        }

        if (self::isIdentStart($c)) {
            $name = $this->identifierText();
            $type = isset(self::$keywordSet[$name]) ? TokenType::Keyword : TokenType::Identifier;
            return $this->token($type, $name, $start, $line, $column);
        }

        if (ctype_digit($c) || ($c === '.' && ctype_digit($n))) {
            return $this->number($start, $line, $column);
        }

        if ($c === '"') {
            $this->advance(1);
            return $this->token(TokenType::String, $this->regularString(), $start, $line, $column);
        }

        if ($c === "'") {
            $this->advance(1);
            return $this->token(TokenType::Char, $this->charLiteral(), $start, $line, $column);
        }

        foreach (self::PUNCTUATORS as $punct) {
            if (substr_compare($this->text, $punct, $this->pos, strlen($punct)) === 0) {
                // "a ?.5 : b" is a conditional followed by a number, not '?.'.
                if ($punct === '?.' && ctype_digit($this->peekChar(2))) {
                    continue;
                }
                $this->advance(strlen($punct));
                return $this->token(TokenType::Punct, $punct, $start, $line, $column);
            }
        }

        throw $this->error("Unexpected character '$c'", $line, $column);
    }

    /**
     * Skips whitespace, line and block comments, and preprocessor lines (a '#' first on its line: #region, #pragma, but
     * also #if, #else and #endif, so the code of every branch is kept). A block comment without its end is SP1001.
     */
    private function skipTrivia(): void
    {
        while ($this->pos < $this->length) {
            $c = $this->text[$this->pos];

            if ($c === "\n" || $c === "\r" || $c === ' ' || $c === "\t" || $c === "\f" || $c === "\v") {
                $this->advance(1);
                continue;
            }

            if ($c === '/' && $this->peekChar(1) === '/') {
                $start = $this->pos;
                while ($this->pos < $this->length && $this->text[$this->pos] !== "\n") {
                    $this->advance(1);
                }
                $comment = rtrim(substr($this->text, $start, $this->pos - $start));
                if (str_starts_with($comment, '///') && !str_starts_with($comment, '////')) {
                    $line = substr($comment, 3);
                    $this->doc[] = str_starts_with($line, ' ') ? substr($line, 1) : $line;
                }
                continue;
            }

            if ($c === '/' && $this->peekChar(1) === '*') {
                $line = $this->line;
                $column = $this->column;
                $end = strpos($this->text, '*/', $this->pos + 2);
                if ($end === false) {
                    throw $this->error('End-of-file found, \'*/\' expected', $line, $column);
                }
                $comment = substr($this->text, $this->pos, $end + 2 - $this->pos);
                if (preg_match('/^\/\*\*(?![*\/])/', $comment) === 1) {
                    foreach (explode("\n", substr($comment, 3, -2)) as $docLine) {
                        $this->doc[] = rtrim((string) preg_replace('/^\s*\* ?/', '', $docLine));
                    }
                }
                $this->advance($end + 2 - $this->pos);
                continue;
            }

            if ($c === '#' && $this->atLineStart()) {
                $this->directive();
                continue;
            }

            return;
        }
        if ($this->conditions !== []) {
            throw $this->error('#endif directive expected', $this->line, $this->column, 'SP1027');
        }
    }

    /**
     * A preprocessor directive: the conditional ones choose which lines are compiled, #define and #undef change the
     * symbols they test, #error is SP1029. #region, #pragma, #nullable, #line, #warning and the directives of
     * file-based programs (#!, #:) are skipped; any other is SP1024.
     */
    private function directive(): void
    {
        [$line, $column] = [$this->line, $this->column];
        [$name, $rest] = $this->directiveText();

        switch ($name) {
            case 'if':
                $this->conditions[] = ['line' => $line, 'column' => $column, 'else' => false];
                if (!$this->condition($rest, $line, $column)) {
                    $this->skipBranch(true);
                }

                return;
            case 'elif':
            case 'else':
            case 'endif':
                $open = array_key_last($this->conditions);
                if ($open === null || ($name !== 'endif' && $this->conditions[$open]['else'])) {
                    throw $this->error('Unexpected preprocessor directive', $line, $column, 'SP1028');
                }
                if ($name === 'endif') {
                    array_pop($this->conditions);

                    return;
                }
                // The branch before this one was compiled: the remaining ones are not.
                $this->conditions[$open]['else'] = $name === 'else';
                $this->skipBranch(false);

                return;
            case 'define':
                $this->symbols[$rest] = true;

                return;
            case 'undef':
                unset($this->symbols[$rest]);

                return;
            case 'error':
                throw $this->error("#error: '$rest'", $line, $column, 'SP1029');
            case 'region': case 'endregion': case 'pragma': case 'nullable': case 'line': case 'warning': case '!': case ':':
                return;
            default:
                throw $this->error('Preprocessor directive expected', $line, $column, 'SP1024');
        }
    }

    /**
     * Skips lines that are not compiled up to the branch that is, or to the matching #endif. Nested #if sections are
     * skipped whole.
     *
     * @param bool $mayTake no branch of this #if was compiled yet: a true #elif or the #else is
     */
    private function skipBranch(bool $mayTake): void
    {
        $open = (int) array_key_last($this->conditions);
        $depth = 0;
        while ($this->pos < $this->length) {
            while ($this->pos < $this->length && in_array($this->text[$this->pos], [' ', "\t", "\r"], true)) {
                $this->advance(1);
            }
            [$line, $column] = [$this->line, $this->column];
            if ($this->peekChar(0) !== '#') {
                $this->skipLine();
                continue;
            }
            [$name, $rest] = $this->directiveText();
            if ($name === 'if') {
                $depth++;
            } elseif ($name === 'endif' && $depth-- === 0) {
                array_pop($this->conditions);

                return;
            } elseif (($name === 'else' || $name === 'elif') && $depth === 0) {
                if ($this->conditions[$open]['else']) {
                    throw $this->error('Unexpected preprocessor directive', $line, $column, 'SP1028');
                }
                $this->conditions[$open]['else'] = $name === 'else';
                if ($mayTake && ($name === 'else' || $this->condition($rest, $line, $column))) {
                    return;
                }
            }
        }
    }

    /** @return array{0: string, 1: string} name and text of the directive at the current position, which is consumed */
    private function directiveText(): array
    {
        $start = $this->pos + 1;
        $this->skipLine();
        $text = trim(substr($this->text, $start, $this->pos - $start));
        if ($text !== '' && ($text[0] === '!' || $text[0] === ':')) {
            return [$text[0], ''];
        }
        preg_match('/^(\w*)\s*(.*)$/s', $text, $m);
        $rest = $m[2] ?? '';
        if (($m[1] ?? '') !== 'error') {
            $rest = trim(preg_replace('~//.*$~s', '', $rest) ?? $rest);
        }

        return [$m[1] ?? '', $rest];
    }

    private function skipLine(): void
    {
        while ($this->pos < $this->length && $this->text[$this->pos] !== "\n") {
            $this->advance(1);
        }
        if ($this->pos < $this->length) {
            $this->advance(1);
        }
    }

    /** The value of an #if expression: symbols, true, false, !, &&, ||, ==, != and parentheses (SP1517 otherwise). */
    private function condition(string $text, int $line, int $column): bool
    {
        if (preg_match_all('/\s*(\w+|&&|\|\||==|!=|!|\(|\))/A', $text, $m) === 0 || strlen(implode('', $m[0])) !== strlen($text)) {
            throw $this->error('Invalid preprocessor expression', $line, $column, 'SP1517');
        }
        $tokens = $m[1];
        $value = $this->conditionOr($tokens);
        if ($value === null || $tokens !== []) {
            throw $this->error('Invalid preprocessor expression', $line, $column, 'SP1517');
        }

        return $value;
    }

    /** @param list<string> $tokens */
    private function conditionOr(array &$tokens): ?bool
    {
        $value = $this->conditionAnd($tokens);
        while (($tokens[0] ?? '') === '||') {
            array_shift($tokens);
            $right = $this->conditionAnd($tokens);
            $value = $value === null || $right === null ? null : $value || $right;
        }

        return $value;
    }

    /** @param list<string> $tokens */
    private function conditionAnd(array &$tokens): ?bool
    {
        $value = $this->conditionEquality($tokens);
        while (($tokens[0] ?? '') === '&&') {
            array_shift($tokens);
            $right = $this->conditionEquality($tokens);
            $value = $value === null || $right === null ? null : $value && $right;
        }

        return $value;
    }

    /** @param list<string> $tokens */
    private function conditionEquality(array &$tokens): ?bool
    {
        $value = $this->conditionUnary($tokens);
        while (in_array($tokens[0] ?? '', ['==', '!='], true)) {
            $equal = array_shift($tokens) === '==';
            $right = $this->conditionUnary($tokens);
            $value = $value === null || $right === null ? null : ($value === $right) === $equal;
        }

        return $value;
    }

    /** @param list<string> $tokens */
    private function conditionUnary(array &$tokens): ?bool
    {
        $token = array_shift($tokens) ?? '';
        if ($token === '!') {
            $value = $this->conditionUnary($tokens);

            return $value === null ? null : !$value;
        }
        if ($token === '(') {
            $value = $this->conditionOr($tokens);

            return array_shift($tokens) === ')' ? $value : null;
        }
        if (preg_match('/^[A-Za-z_]\w*$/', $token) !== 1) {
            return null;
        }

        return $token === 'true' || ($token !== 'false' && isset($this->symbols[$token]));
    }

    private function atLineStart(): bool
    {
        for ($i = $this->pos - 1; $i >= 0; $i--) {
            $c = $this->text[$i];
            if ($c === "\n") {
                return true;
            }
            if ($c !== ' ' && $c !== "\t") {
                return false;
            }
        }

        return true;
    }

    private function identifierText(): string
    {
        $start = $this->pos;
        while ($this->pos < $this->length && self::isIdentPart($this->text[$this->pos])) {
            $this->advance(1);
        }

        return substr($this->text, $start, $this->pos - $start);
    }

    /**
     * A numeric literal: 0x and 0b integers, decimal digits with '_' separators, a fraction and an exponent, and C#'s
     * suffixes (u, l, ul for integers; f, d, m for reals). The token is an Int when the value fits a PHP int and a
     * Float otherwise; the parser reads the suffix from the source text to type the literal (10L, 1.5m).
     */
    private function number(int $start, int $line, int $column): Token
    {
        $text = $this->text;
        $isFloat = false;

        if ($text[$this->pos] === '0' && in_array(strtolower($this->peekChar(1)), ['x', 'b'], true)) {
            $base = strtolower($this->peekChar(1)) === 'x' ? 16 : 2;
            $this->advance(2);
            $digitsStart = $this->pos;
            while ($this->pos < $this->length && ($text[$this->pos] === '_' || ($base === 16 ? ctype_xdigit($text[$this->pos]) : in_array($text[$this->pos], ['0', '1'], true)))) {
                $this->advance(1);
            }
            $digits = str_replace('_', '', substr($text, $digitsStart, $this->pos - $digitsStart));
            $this->integerSuffix();
            if ($digits === '') {
                throw $this->error('Invalid number', $line, $column, 'SP1013');
            }
            $significant = strlen(ltrim($digits, '0'));
            if ($significant > ($base === 16 ? 16 : 64)) {
                throw $this->error('Integral constant is too large', $line, $column, 'SP1021');
            }
            $value = $base === 16 ? hexdec($digits) : bindec($digits);
            if (!is_int($value)) {
                throw $this->error('Integral constants above long.MaxValue are not supported: SharpPHP\'s ulong is a PHP int', $line, $column, 'SP1010');
            }

            return $this->token(TokenType::Int, $value, $start, $line, $column);
        }

        $this->digits();
        if ($this->peekChar(0) === '.' && ctype_digit($this->peekChar(1))) {
            $isFloat = true;
            $this->advance(1);
            $this->digits();
        }
        if (in_array($this->peekChar(0), ['e', 'E'], true)
            && (ctype_digit($this->peekChar(1)) || (in_array($this->peekChar(1), ['+', '-'], true) && ctype_digit($this->peekChar(2))))) {
            $isFloat = true;
            $this->advance(2);
            $this->digits();
        }

        $raw = str_replace('_', '', substr($text, $start, $this->pos - $start));

        if (in_array($this->peekChar(0), ['f', 'F', 'd', 'D', 'm', 'M'], true)) {
            $this->advance(1);
            $isFloat = true;
        } else {
            $this->integerSuffix();
        }

        if ($isFloat) {
            return $this->token(TokenType::Float, (float) $raw, $start, $line, $column);
        }

        $significant = ltrim($raw, '0');
        $value = $significant === '' ? 0 : filter_var($significant, FILTER_VALIDATE_INT);
        if ($value === false) {
            // 9223372036854775808 is only valid after a minus (long.MinValue); the parser needs its value for that.
            if ($significant === '9223372036854775808') {
                return $this->token(TokenType::Float, (float) $raw, $start, $line, $column);
            }
            $fitsUlong = strlen($significant) < 20 || (strlen($significant) === 20 && strcmp($significant, '18446744073709551615') <= 0);
            throw $fitsUlong
                ? $this->error('Integral constants above long.MaxValue are not supported: SharpPHP\'s ulong is a PHP int', $line, $column, 'SP1010')
                : $this->error('Integral constant is too large', $line, $column, 'SP1021');
        }

        return $this->token(TokenType::Int, $value, $start, $line, $column);
    }

    private function digits(): void
    {
        while ($this->pos < $this->length && (ctype_digit($this->text[$this->pos]) || $this->text[$this->pos] === '_')) {
            $this->advance(1);
        }
    }

    private function integerSuffix(): void
    {
        while (in_array($this->peekChar(0), ['u', 'U', 'l', 'L'], true)) {
            $this->advance(1);
        }
    }

    /**
     * The text of a regular string literal after its opening quote, with its escape sequences decoded; a newline or the
     * end of the file before the closing quote is SP1001 ("Newline in constant").
     */
    private function regularString(): string
    {
        $line = $this->line;
        $column = $this->column - 1;
        $out = '';
        while (true) {
            if ($this->pos >= $this->length || $this->text[$this->pos] === "\n") {
                throw $this->error('Newline in constant', $line, $column);
            }
            $c = $this->text[$this->pos];
            if ($c === '"') {
                $this->advance(1);
                return $out;
            }
            if ($c === '\\') {
                $out .= $this->escape();
                continue;
            }
            $out .= $c;
            $this->advance(1);
        }
    }

    /**
     * The text of a verbatim string after its opening quote: no escape sequences, "" is a quote, and it may span lines.
     * Without its closing quote it is SP1001.
     */
    private function verbatimString(): string
    {
        $line = $this->line;
        $column = $this->column - 2;
        $out = '';
        while (true) {
            if ($this->pos >= $this->length) {
                throw $this->error('Unterminated string literal', $line, $column);
            }
            $c = $this->text[$this->pos];
            if ($c === '"') {
                if ($this->peekChar(1) === '"') {
                    $out .= '"';
                    $this->advance(2);
                    continue;
                }
                $this->advance(1);
                return $out;
            }
            $out .= $c;
            $this->advance(1);
        }
    }

    /**
     * A char literal after its opening quote: one escape sequence or one (UTF-8) character, then the closing quote. An
     * empty literal ('') and one of several characters ('ab') are SP1001.
     */
    private function charLiteral(): string
    {
        $line = $this->line;
        $column = $this->column - 1;
        if ($this->peekChar(0) === '\\') {
            $value = $this->escape(inCharLiteral: true);
        } else {
            $value = mb_substr(substr($this->text, $this->pos, 4), 0, 1);
            if ($value === '' || $value === "'" || $value === "\n") {
                throw $this->error('Empty character literal', $line, $column);
            }
            $this->advance(strlen($value));
        }
        if ($this->peekChar(0) !== "'") {
            throw $this->error('Too many characters in character literal', $line, $column);
        }
        $this->advance(1);

        return $value;
    }

    /**
     * Decodes the escape sequence at a backslash, as UTF-8: the simple ones (\n, \t, \0, \", \e ...), \x with 1 to 4
     * hex digits, \u with exactly 4 and \U with up to 8. An unknown escape (\q) is SP1001.
     *
     * A char of SharpPHP is a Unicode code point, so a UTF-16 surrogate pair in a string ("😀") is the one
     * character it encodes, as "\U0001F600" is; in a char literal the pair is two chars, as in C#. A surrogate without
     * its other half has no UTF-8 form: SP1010.
     */
    private function escape(bool $inCharLiteral = false): string
    {
        $line = $this->line;
        $column = $this->column;
        $this->advance(1); // backslash
        $c = $this->peekChar(0);
        $this->advance(1);

        $simple = [
            'n' => "\n", 't' => "\t", 'r' => "\r", '0' => "\0", '\\' => '\\', '"' => '"', "'" => "'",
            'a' => "\x07", 'b' => "\x08", 'f' => "\f", 'v' => "\v", 'e' => "\x1B",
        ];
        if (isset($simple[$c])) {
            return $simple[$c];
        }

        if ($c === 'u' || $c === 'x' || $c === 'U') {
            $max = $c === 'U' ? 8 : 4;
            $hex = '';
            while (strlen($hex) < $max && ctype_xdigit($this->peekChar(0))) {
                $hex .= $this->peekChar(0);
                $this->advance(1);
            }
            if ($hex === '' || ($c === 'u' && strlen($hex) !== 4) || ($c === 'U' && (strlen($hex) !== 8 || hexdec($hex) > 0x10FFFF))) {
                throw $this->error('Unrecognized escape sequence', $line, $column, 'SP1009');
            }

            $code = (int) hexdec($hex);
            $low = $code >= 0xD800 && $code <= 0xDBFF ? $this->lowSurrogate() : null;
            if ($low !== null && $inCharLiteral) {
                throw $this->error('Too many characters in character literal', $line, $column - 1);
            }
            if ($low !== null) {
                $this->advance(6);
                $code = 0x10000 + (($code - 0xD800) << 10) + ($low - 0xDC00);
            }
            if ($code >= 0xD800 && $code <= 0xDFFF) {
                throw $this->error("A lone surrogate (\\$c$hex) is not supported: a char of SharpPHP is a Unicode code point; write the pair in a string (\"\\uD83D\\uDE00\") or the code point (\"\\U0001F600\")", $line, $column, 'SP1010');
            }

            return (string) mb_chr($code, 'UTF-8');
        }

        throw $this->error('Unrecognized escape sequence', $line, $column, 'SP1009');
    }

    /**
     * @return list<string|array{expr: string, line: int, column: int, offset: int, format: ?string, alignment: ?int}>
     */
    private function interpolated(bool $verbatim): array
    {
        $line = $this->line;
        $column = $this->column - ($verbatim ? 3 : 2);
        $parts = [];
        $text = '';

        while (true) {
            if ($this->pos >= $this->length || (!$verbatim && $this->text[$this->pos] === "\n")) {
                throw $this->error('Unterminated interpolated string', $line, $column);
            }
            $c = $this->text[$this->pos];

            if ($c === '"') {
                if ($verbatim && $this->peekChar(1) === '"') {
                    $text .= '"';
                    $this->advance(2);
                    continue;
                }
                $this->advance(1);
                break;
            }
            if ($c === '{' && $this->peekChar(1) === '{') {
                $text .= '{';
                $this->advance(2);
                continue;
            }
            if ($c === '}' && $this->peekChar(1) === '}') {
                $text .= '}';
                $this->advance(2);
                continue;
            }
            if ($c === '}') {
                throw $this->error("A '}' character must be escaped (by doubling) in an interpolated string", $this->line, $this->column);
            }
            if ($c === '\\' && !$verbatim) {
                $text .= $this->escape();
                continue;
            }
            if ($c === '{') {
                if ($text !== '') {
                    $parts[] = $text;
                    $text = '';
                }
                $parts[] = $this->interpolationHole($verbatim);
                continue;
            }
            $text .= $c;
            $this->advance(1);
        }

        if ($text !== '' || $parts === []) {
            $parts[] = $text;
        }

        return $parts;
    }

    /**
     * A raw string literal at its opening quotes: the text as it is, up to as many closing quotes. A multi-line one loses
     * its first and last line break and the closing line's indentation on every line. With $dollars, holes are as many
     * braces: {x} for $, {{x}} for $$ (more braces than that are text).
     *
     * @return non-empty-list<string|array{expr: string, line: int, column: int, offset: int, format: ?string, alignment: ?int}>
     */
    private function rawString(int $quotes, int $dollars, int $line, int $column): array
    {
        $this->advance($quotes);
        $multiline = preg_match('/\G[ \t]*\r?\n/', $this->text, $m, 0, $this->pos) === 1;
        $end = $this->pos;
        // The closing quotes: at least as many as the opening ones.
        if (preg_match('/"{' . $quotes . ',}/', $this->text, $close, PREG_OFFSET_CAPTURE, $multiline ? $this->pos + strlen($m[0]) - 1 : $this->pos) !== 1) {
            throw $this->error('Unterminated raw string literal.', $line, $column, 'SP8997');
        }
        $end = $close[0][1] + strlen($close[0][0]) - $quotes;
        $indent = '';
        $bodyEnd = $end;
        if ($multiline) {
            $this->advance(strlen($m[0]));
            $lastLine = strrpos(substr($this->text, 0, $end), "\n");
            $indent = substr($this->text, (int) $lastLine + 1, $end - (int) $lastLine - 1);
            if (trim($indent, " \t") !== '') {
                throw $this->error('Raw string literal delimiter must be on its own line.', $line, $column, 'SP9000');
            }
            $bodyEnd = max($this->pos, (int) $lastLine - (($this->text[(int) $lastLine - 1] ?? '') === "\r" ? 1 : 0));
        }

        $parts = [];
        $text = '';
        $lineStart = $multiline;
        while ($this->pos < $bodyEnd) {
            if ($lineStart) {
                $lineStart = false;
                $blank = preg_match('/\G[ \t]*(?=\r?\n)/', $this->text, $b, 0, $this->pos) === 1;
                if (substr_compare($this->text, $indent, $this->pos, strlen($indent)) === 0) {
                    $this->advance(strlen($indent));
                } elseif ($blank) {
                    $this->advance(strlen($b[0]));
                } else {
                    throw $this->error('Line does not start with the same whitespace as the closing line of the raw string literal.', $this->line, $this->column, 'SP8999');
                }
                continue;
            }
            $c = $this->text[$this->pos];
            if ($dollars > 0 && $c === '{') {
                $braces = strspn($this->text, '{', $this->pos);
                if ($braces >= $dollars) {
                    // The innermost braces open the hole.
                    $text .= str_repeat('{', $braces - $dollars);
                    $this->advance($braces - 1);
                    if ($text !== '') {
                        $parts[] = $text;
                        $text = '';
                    }
                    $parts[] = $this->interpolationHole(true);
                    $this->advance(min($dollars - 1, strspn($this->text, '}', $this->pos)));
                    continue;
                }
                $text .= str_repeat('{', $braces);
                $this->advance($braces);
                continue;
            }
            $text .= $c;
            $lineStart = $multiline && $c === "\n";
            $this->advance(1);
        }
        $this->advance($end + $quotes - $this->pos);
        if ($text !== '' || $parts === []) {
            $parts[] = $text;
        }

        return $parts;
    }

    /**
     * One {expression[,alignment][:format]} of an interpolated string ($"{name,-10}|{price,8:F2}"). As in C#, the escape sequences of a regular
     * (not verbatim) string apply to the format too: $"{span:hh\\:mm}" formats with hh\:mm.
     *
     * @return array{expr: string, line: int, column: int, offset: int, format: ?string, alignment: ?int}
     */
    private function interpolationHole(bool $verbatim): array
    {
        $holeLine = $this->line;
        $holeColumn = $this->column;
        $this->advance(1); // {
        $exprLine = $this->line;
        $exprColumn = $this->column;
        $exprStart = $this->pos;
        $depth = 0;
        $format = null;
        $alignment = null;
        $exprEnd = null;

        while (true) {
            if ($this->pos >= $this->length) {
                throw $this->error('Unterminated interpolation hole', $holeLine, $holeColumn);
            }
            $c = $this->text[$this->pos];

            if ($c === '"' || $c === "'" || ($c === '@' && $this->peekChar(1) === '"') || ($c === '$' && in_array($this->peekChar(1), ['"', '@'], true))) {
                $this->next(); // skip nested literal as a whole token
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif (($c === ')' || $c === ']') && $depth > 0) {
                $depth--;
            } elseif ($c === '}') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($c === ',' && $depth === 0 && $exprEnd === null
                && preg_match('/\G,\s*([+-]?\s*\d+)\s*(?=[:}])/', $this->text, $m, 0, $this->pos) === 1) {
                // The alignment: a number after a comma (a comma in "Dictionary<int, string>" is not one).
                $exprEnd = $this->pos;
                $alignment = (int) str_replace(' ', '', $m[1]);
                $this->advance(strlen($m[0]));
                continue;
            } elseif ($c === ':' && $depth === 0 && $this->peekChar(1) !== ':') {
                $exprEnd ??= $this->pos;
                $this->advance(1);
                $format = '';
                while ($this->pos < $this->length && $this->text[$this->pos] !== '}') {
                    if ($this->text[$this->pos] === '\\' && !$verbatim) {
                        $format .= $this->escape();
                        continue;
                    }
                    $format .= $this->text[$this->pos];
                    $this->advance(1);
                }
                break;
            }
            $this->advance(1);
        }

        $expr = substr($this->text, $exprStart, ($exprEnd ?? $this->pos) - $exprStart);
        $this->advance(1); // }

        if (trim($expr) === '') {
            throw $this->error('Empty interpolation hole', $holeLine, $holeColumn);
        }

        return [
            'expr' => $expr,
            'line' => $exprLine,
            'column' => $exprColumn,
            'offset' => $this->baseOffset + $exprStart,
            'format' => $format,
            'alignment' => $alignment,
        ];
    }

    private function peekChar(int $ahead): string
    {
        return $this->text[$this->pos + $ahead] ?? '';
    }

    /** The low surrogate of a \uDC00 to \uDFFF escape that comes next (not read yet), or null. */
    private function lowSurrogate(): ?int
    {
        $hex = substr($this->text, $this->pos + 2, 4);
        if (substr($this->text, $this->pos, 2) !== '\\u' || strlen($hex) !== 4 || !ctype_xdigit($hex)) {
            return null;
        }
        $code = (int) hexdec($hex);

        return $code >= 0xDC00 && $code <= 0xDFFF ? $code : null;
    }

    private function advance(int $count): void
    {
        for ($i = 0; $i < $count && $this->pos < $this->length; $i++) {
            $c = $this->text[$this->pos++];
            if ($c === "\n") {
                $this->line++;
                $this->column = 1;
            } elseif ((ord($c) & 0xC0) !== 0x80) {
                $this->column++;
            }
        }
    }

    private function token(TokenType $type, mixed $value, int $start, int $line, int $column): Token
    {
        $token = new Token($type, $value, $line, $column, $this->baseOffset + $start, $this->pos - $start);
        if ($this->doc !== []) {
            $token->doc = implode("\n", $this->doc);
            $this->doc = [];
        }

        return $token;
    }

    private function error(string $message, int $line, int $column, string $code = 'SP1001'): CompileError
    {
        return CompileError::at($code, $message, $this->file, $line, $column);
    }

    private static function isIdentStart(string $c): bool
    {
        return $c === '_' || ctype_alpha($c) || ord($c) >= 0x80;
    }

    private static function isIdentPart(string $c): bool
    {
        return $c === '_' || ctype_alnum($c) || ord($c) >= 0x80;
    }
}
