<?php

declare(strict_types=1);

namespace SharpPhp\Tests;

use SharpPhp\Lsp\LanguageService;
use SharpPhp\Lsp\Workspace;

/**
 * The language server: completion, hover, go to definition and diagnostics.
 */
final class LspTest extends TestCase
{
    private const MODELS = <<<'CS'
        namespace App.Models;

        public class Person
        {
            public string Name { get; set; } = "";
            public int Age { get; set; }
            private int secret;
            public string Greet(string greeting) => $"{greeting}, {Name}";
            public static Person Create(string name) => new Person { Name = name };
            public int Peek() => this.secret;
        }

        public static class TextExtensions
        {
            public static string Shout(this string text, int times = 1) => text;

            extension(string text)
            {
                public int WordCount => text.Split(' ').Length;
            }

            extension(string)
            {
                public static string Line(int width) => new string('-', width);
                public static string Greeting => "Hello";
            }
        }
        CS;

    private const PROGRAM = <<<'CS'
        using System;
        using System.Collections.Generic;
        using App.Models;

        namespace App;

        public class Program
        {
            public static void Main(string[] args)
            {
                var person = Person.Create("Ann");
                var names = new List<string> { "a" };
                string title = "x";
                Console.WriteLine(person.Name);
            }
        }
        CS;

    private Workspace $workspace;
    private LanguageService $service;
    private string $program;

    protected function setUp(): void
    {
        $root = $this->tempDir();
        mkdir("$root/src");
        file_put_contents("$root/src/Models.sphp", self::MODELS);
        file_put_contents("$root/src/Program.sphp", self::PROGRAM);
        $this->program = "$root/src/Program.sphp";
        $this->workspace = new Workspace();
        $this->workspace->setRoot($root);
        $this->service = new LanguageService($this->workspace);
    }

    public function testMembersAfterADotInUnfinishedCode(): void
    {
        $this->assertSame(['Age', 'Greet', 'Name', 'Peek', 'Equals', 'GetHashCode', 'GetType', 'ToString'], $this->complete('        var n = person.'), "the class's members (private ones hidden outside it), then object's");
        $this->assertSame(['Create'], $this->complete('        Person.'), 'a type lists its static members');
        $this->assertContains('Where', $this->complete('        Console.WriteLine(names.'), 'LINQ inside an unclosed call');
        $this->assertContains('Add', $this->complete('        Console.WriteLine(names.'));

        $text = $this->complete('        title.To');
        $this->assertContains('ToUpper', $text);
        $this->assertSame(1, count(array_keys($text, 'ToString', true)), 'no duplicates');
        $this->assertContains('Length', $this->complete('        title.'));
        $this->assertContains('WriteLine', $this->complete('        Console.'));
    }

    public function testPrivateMembersAreListedInsideTheirClass(): void
    {
        $models = $this->workspace->text(dirname($this->program) . '/Models.sphp') ?? '';
        $this->workspace->open(dirname($this->program) . '/Models.sphp', str_replace('public int Peek() => this.secret;', 'public int Peek() => this.', $models));

        $items = array_column($this->service->completion(dirname($this->program) . '/Models.sphp', 9, strlen('    public int Peek() => this.')), 'label');
        $this->assertContains('secret', $items);
    }

    public function testNamesInScope(): void
    {
        $items = $this->complete('        per');

        foreach (['args', 'person', 'names', 'title', 'Person', 'Console', 'List', 'var', 'foreach'] as $name) {
            $this->assertContains($name, $items);
        }
    }

    public function testNamespacesAfterUsing(): void
    {
        $this->workspace->open($this->program, str_replace('using System.Collections.Generic;', 'using System.Col', self::PROGRAM));
        $items = array_column($this->service->completion($this->program, 1, strlen('using System.Col')), 'label');

        $this->assertContains('Collections', $items);
        $this->assertContains('Web', $items);
        $this->assertNotContains('Console', $items, 'types are not namespaces');
    }

    public function testHoverAndDefinition(): void
    {
        $hover = $this->service->hover($this->program, 13, 35);
        $this->assertSame("```csharp\n(property) string Person.Name\n```", $hover['contents']['value'] ?? null);

        $hover = $this->service->hover($this->program, 10, 30);
        $this->assertSame("```csharp\n(method) App.Models.Person Person.Create(string name)\n```", $hover['contents']['value'] ?? null);

        $hover = $this->service->hover($this->program, 13, 28);
        $this->assertSame("```csharp\n(local variable) App.Models.Person person\n```", $hover['contents']['value'] ?? null);

        $definition = $this->service->definition($this->program, 13, 35);
        $this->assertStringEndsWith('/src/Models.sphp', (string) ($definition['uri'] ?? ''));
        $this->assertSame(4, $definition['range']['start']['line'] ?? null, 'the line of the Name property');

        $local = $this->service->definition($this->program, 13, 28);
        $this->assertSame(10, $local['range']['start']['line'] ?? null, 'where person is declared');
    }

    public function testParameterInfo(): void
    {
        $this->assertSame(['string Person.Greet(string greeting)', 'string greeting'], $this->signature('        person.Greet('), 'an unclosed call');
        $this->assertSame(['string Person.Greet(string greeting)', 'string greeting'], $this->signature('        person.Greet(', ');'), 'a call the editor closed');
        $this->assertSame(['void List.Add(string item)', 'string item'], $this->signature('        names.Add('), "the receiver's type arguments");
        $this->assertSame(['App.Models.Person Person.Create(string name)', 'string name'], $this->signature('        Person.Create(name: '), 'a named argument');
        $this->assertSame('Person()', $this->signature('        var p = new Person(')[0] ?? null, 'a constructor');

        $padLeft = $this->signature('        title.PadLeft(5, ');
        $this->assertStringStartsWith('string string.PadLeft(int totalWidth, ', $padLeft[0] ?? '', 'a string helper, without its receiver parameter');
        $this->assertStringStartsWith('string paddingChar', $padLeft[1] ?? '', 'the second argument');
        $this->assertSame('int totalWidth', $this->signature('        Console.WriteLine(title.PadLeft(')[1] ?? null, 'the innermost call');
        $this->assertSame('params object[] args', $this->signature('        Console.WriteLine("{0} {1}", 1, ')[1] ?? null, 'arguments past params');

        $this->assertNull($this->signature('        Console.WriteLine(1); '), 'after the call');
        $this->assertNull($this->signature('        var s = "Greet('), 'in a string');
        $this->assertNull($this->signature('        names.ForEach(n => { '), 'in a lambda body');
    }

    private const DOCUMENTED = <<<'CS'
        using System;
        using App.Models;

        namespace App;

        /// <summary>A shape on a <c>grid</c>.</summary>
        /// <remarks>Immutable.</remarks>
        public class Shape
        {
            /// <summary>Its name.</summary>
            public string Name { get; set; } = "";

            /// <summary>
            /// Moves the shape by <paramref name="dx"/>.
            /// </summary>
            /// <param name="dx">How far to the right.</param>
            /// <param name="dy">How far down, see <see cref="Shape.Name"/>.</param>
            /// <returns>The distance &gt; 0.</returns>
            /// <exception cref="ArgumentException">When both are 0.</exception>
            public int Move(int dx, int dy) => dx + dy;

            /// <summary>Moves it by text.</summary>
            public int Move(string by) => by.Length;

            /** <summary>Creates one.</summary> <param name="name">The name.</param> */
            public Shape(string name) { Name = name; }
        }

        public class Square : Shape
        {
            public Square() : base("square") { }
        }

        public class Program
        {
            public static void Main(string[] args)
            {
                var shape = new Shape("a");
                shape.Move(1, 2);
                Console.WriteLine(shape.Name);
            }
        }
        CS;

    public function testDocumentationComments(): void
    {
        $this->workspace->open($this->program, self::DOCUMENTED);
        $lines = explode("\n", self::DOCUMENTED);
        $hover = function (string $text, string $word) use ($lines): string {
            foreach ($lines as $number => $line) {
                if (str_contains($line, $text)) {
                    $hover = $this->service->hover($this->program, $number, (int) strpos($line, $word, (int) strpos($line, $text)) + 1);

                    return (string) ($hover['contents']['value'] ?? '');
                }
            }

            return '';
        };

        $move = "```csharp\n(method) int Shape.Move(int dx, int dy) (+ 1 overload)\n```\n\nMoves the shape by `dx`.\n\n- `dx` — How far to the right.\n- `dy` — How far down, see `Name`.\n\n"
            . "**Returns:** The distance > 0.\n\n**Throws:**\n- `ArgumentException` — When both are 0.";
        $this->assertSame($move, $hover('shape.Move', 'Move'));
        $this->assertSame($move, $hover('public int Move(int dx', 'Move'), 'at its declaration');
        $this->assertStringContainsString("\n\nA shape on a `grid`.\n\nImmutable.", $hover('public class Shape', 'Shape'));
        $this->assertStringContainsString("\n\nA shape on a `grid`.", $hover('new Shape("a")', 'Shape'));
        $this->assertStringContainsString("\n\nIts name.", $hover('Console.WriteLine(shape', 'Name'));
        $this->assertStringContainsString("(parameter) int dx\n```\n\nHow far to the right.", $hover('=> dx + dy', 'dx'));
        $this->assertStringContainsString('```', $hover('Console.WriteLine(shape', 'WriteLine'));
    }

    public function testDocumentationInParameterInfo(): void
    {
        $help = function (string $call, string $rest = ''): array {
            $text = str_replace('shape.Move(1, 2);', $call . $rest, self::DOCUMENTED);
            $this->workspace->open($this->program, $text);
            foreach (explode("\n", $text) as $number => $line) {
                if (str_contains($line, $call)) {
                    return $this->service->signatureHelp($this->program, $number, (int) strpos($line, $call) + strlen($call)) ?? [];
                }
            }

            return [];
        };

        $first = $help('shape.Move(');
        $this->assertSame(['int Shape.Move(int dx, int dy)', 'int Shape.Move(string by)'], array_column($first['signatures'], 'label'));

        $second = $help('shape.Move(1, ');
        $this->assertSame([0, 1], [$second['activeSignature'], $second['activeParameter']], 'after the comma');
        $this->assertSame('**dy**: How far down, see `Name`.', $second['signatures'][0]['parameters'][1]['documentation']['value']);
        $this->assertStringStartsWith('Moves the shape by `dx`.', $second['signatures'][0]['documentation']['value']);

        $text = $help('shape.Move("a"', ');');
        $this->assertSame(1, $text['activeSignature'], 'the overload that takes a string');

        $constructor = $help('new Shape(', '"z");');
        $this->assertSame('**name**: The name.', $constructor['signatures'][0]['parameters'][0]['documentation']['value']);
    }

    public function testDocumentationInCompletion(): void
    {
        $text = str_replace('shape.Move(1, 2);', 'shape.', self::DOCUMENTED);
        $this->workspace->open($this->program, $text);
        $lines = explode("\n", $text);
        $number = (int) array_search('        shape.', $lines, true);
        $items = array_column($this->service->completion($this->program, $number, strlen('        shape.')), null, 'label');
        $this->assertSame('Its name.', $items['Name']['documentation']['value'] ?? null);
        $this->assertStringContainsString('(+ 1 overload)', (string) $items['Move']['detail']);

        // "///" above a declaration: its comment.
        $this->workspace->open($this->program, "public class A\n{\n    ///\n    public int Add<T>(int a, List<int, T> b = null)\n    {\n    }\n}\n");
        $items = $this->service->completion($this->program, 2, 7);
        $this->assertSame(
            " <summary>\n/// \$1\n/// </summary>\n/// <typeparam name=\"T\">\$2</typeparam>\n/// <param name=\"a\">\$3</param>\n/// <param name=\"b\">\$4</param>\n/// <returns>\$5</returns>",
            $items[0]['insertText'],
        );
        $this->workspace->open($this->program, "    /// <\n");
        $this->assertContains('param', array_column($this->service->completion($this->program, 0, 9), 'label'));
        $this->workspace->open($this->program, "var x = 4 /\n");
        $this->assertSame([], $this->service->completion($this->program, 0, 11), 'a division opens no list');
    }

    public function testExtensionMethods(): void
    {
        $this->assertContains('Shout', $this->complete('        title.'), 'an extension method of string');
        $this->assertNotContains('Shout', $this->complete('        person.'), 'only where the receiver converts to its "this" parameter');
        $this->assertSame(['string TextExtensions.Shout(int times = ...)', 'int times = ...'], $this->signature('        title.Shout('), 'without the "this" parameter');

        $lines = explode("\n", self::PROGRAM);
        $lines[13] = '        Console.WriteLine(title.Shout());';
        $this->workspace->open($this->program, implode("\n", $lines));
        $hover = $this->service->hover($this->program, 13, 33);
        $this->assertSame("```csharp\n(extension) string TextExtensions.Shout(this string text, int times = ...)\n```", $hover['contents']['value'] ?? null);
    }

    public function testDateTimeAndNullableMembers(): void
    {
        $static = $this->complete('        DateTime.');
        foreach (['Now', 'UtcNow', 'Parse', 'TryParse', 'MinValue', 'Compare'] as $name) {
            $this->assertContains($name, $static);
        }
        $this->assertNotContains('op_Addition', $static, 'operator methods are internal');

        $instance = $this->complete('        var d = DateTime.Now; d.');
        foreach (['Year', 'DayOfWeek', 'AddDays', 'Subtract', 'ToString'] as $name) {
            $this->assertContains($name, $instance);
        }

        $nullable = $this->complete('        DateTime? when = null; when.');
        foreach (['HasValue', 'Value', 'GetValueOrDefault', 'Equals'] as $name) {
            $this->assertContains($name, $nullable);
        }
        $this->assertNotContains('Year', $nullable, "DateTime?'s members are Nullable<T>'s, as in C#: when.Value.Year");
        $this->assertContains('HasValue', $this->complete('        int? count = null; count.'));
    }

    public function testDiagnosticsFollowTheOpenDocument(): void
    {
        $this->workspace->open($this->program, str_replace('string title = "x";', 'int title = "x";', self::PROGRAM));
        $diagnostics = $this->service->diagnostics()[Workspace::normalize($this->program)] ?? [];

        $this->assertCount(1, $diagnostics);
        $this->assertSame('SP0029', $diagnostics[0]['code']);
        $this->assertSame(['line' => 12, 'character' => 20], $diagnostics[0]['range']['start']);
        $this->assertSame(['line' => 12, 'character' => 23], $diagnostics[0]['range']['end'], 'the string literal is underlined');

        $this->workspace->open($this->program, self::PROGRAM);
        $this->assertSame([], $this->service->diagnostics()[Workspace::normalize($this->program)] ?? null);
    }

    public function testProtocol(): void
    {
        $root = dirname($this->program, 2);
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/sharp', 'lsp'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', self::nullDevice(), 'w']], $pipes, $root);
        self::assertIsResource($process);
        [$in, $out] = [$pipes[0], $pipes[1]];
        $uri = Workspace::pathToUri(Workspace::normalize($this->program));

        $initialize = $this->request($in, $out, 1, 'initialize', ['rootUri' => Workspace::pathToUri($root), 'capabilities' => new \stdClass()]);
        $this->assertSame(['.', '/', '<'], $initialize['result']['capabilities']['completionProvider']['triggerCharacters']);

        $this->send($in, ['jsonrpc' => '2.0', 'method' => 'initialized', 'params' => new \stdClass()]);
        $this->send($in, ['jsonrpc' => '2.0', 'method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $uri, 'languageId' => 'sharpphp', 'version' => 1, 'text' => str_replace('Console.WriteLine(person.Name);', 'person.', self::PROGRAM)]]]);
        $diagnostics = $this->receive($out, method: 'textDocument/publishDiagnostics');
        $this->assertSame($uri, $diagnostics['params']['uri']);
        $this->assertNotSame([], $diagnostics['params']['diagnostics'], '"person." does not compile');

        $completion = $this->request($in, $out, 2, 'textDocument/completion', ['textDocument' => ['uri' => $uri], 'position' => ['line' => 13, 'character' => 15]]);
        $this->assertContains('Greet', array_column($completion['result']['items'], 'label'));

        $this->assertSame(['(', ','], $initialize['result']['capabilities']['signatureHelpProvider']['triggerCharacters']);
        $this->send($in, ['jsonrpc' => '2.0', 'method' => 'textDocument/didChange', 'params' => ['textDocument' => ['uri' => $uri, 'version' => 2], 'contentChanges' => [['text' => str_replace('Console.WriteLine(person.Name);', 'person.Greet(', self::PROGRAM)]]]]);
        $signature = $this->request($in, $out, 3, 'textDocument/signatureHelp', ['textDocument' => ['uri' => $uri], 'position' => ['line' => 13, 'character' => 21]]);
        $this->assertSame('string Person.Greet(string greeting)', $signature['result']['signatures'][0]['label']);

        $this->request($in, $out, 4, 'shutdown', null);
        $this->send($in, ['jsonrpc' => '2.0', 'method' => 'exit']);
        fclose($in);
        $this->assertSame(0, proc_close($process));
    }

    /** @return list<string> labels of the completion at the end of $line, put in place of line 14 */
    public function testExtensionBlockMembers(): void
    {
        $this->assertContains('WordCount', $this->complete('        title.'), 'an extension property (C# 14 extension block)');
        $this->assertNotContains('get_WordCount', $this->complete('        title.'), 'its getter is not shown');
        $static = $this->complete('        string.');
        $this->assertContains('Line', $static, 'a static extension method on the type');
        $this->assertContains('Greeting', $static, 'a static extension property');
        $this->assertContains('IsNullOrEmpty', $static, "string's own static members too");

        $lines = explode("\n", self::PROGRAM);
        $lines[13] = '        Console.WriteLine(title.WordCount + string.Greeting);';
        $this->workspace->open($this->program, implode("\n", $lines));
        $this->assertSame("```csharp\n(extension) int string.WordCount\n```", $this->service->hover($this->program, 13, 34)['contents']['value'] ?? null);
        $this->assertSame("```csharp\n(extension) string string.Greeting\n```", $this->service->hover($this->program, 13, 52)['contents']['value'] ?? null);
    }

    public function testLocalFunctions(): void
    {
        $source = "using System;\nConsole.WriteLine(Square(4));\nvar n = Sq;\nstatic int Square(int x) => x * x;\n"
            . "class K { int A() { return H(1); int H(int v) => v + 1; } }\n";
        file_put_contents($this->program, $source);
        $this->workspace->open($this->program, $source);

        $this->assertContains('Square', array_column($this->service->completion($this->program, 2, 10), 'label'), 'a top-level local function');
        $this->assertNotContains('Main', array_column($this->service->completion($this->program, 2, 10), 'label'));
        $this->assertSame("```csharp\n(local function) int Square(int x)\n```", $this->service->hover($this->program, 1, 20)['contents']['value'] ?? null);
        $this->assertSame("```csharp\n(local function) int H(int v)\n```", $this->service->hover($this->program, 4, 28)['contents']['value'] ?? null);
    }

    private function complete(string $line): array
    {
        $lines = explode("\n", self::PROGRAM);
        $lines[13] = $line;
        $this->workspace->open($this->program, implode("\n", $lines));

        return array_column($this->service->completion($this->program, 13, strlen($line)), 'label');
    }

    /**
     * Parameter info at the end of $line (put in place of line 14, followed by $rest).
     *
     * @return array{0: string, 1: ?string}|null the signature, and the part of it that is the active parameter
     */
    private function signature(string $line, string $rest = ''): ?array
    {
        $lines = explode("\n", self::PROGRAM);
        $lines[13] = $line . $rest;
        $this->workspace->open($this->program, implode("\n", $lines));
        $help = $this->service->signatureHelp($this->program, 13, strlen($line));
        if ($help === null) {
            return null;
        }
        $signature = $help['signatures'][0];
        $range = $signature['parameters'][$help['activeParameter']]['label'] ?? null;

        return [$signature['label'], $range !== null ? substr($signature['label'], $range[0], $range[1] - $range[0]) : null];
    }

    /**
     * @param resource $in
     * @param resource $out
     * @return array<mixed>
     */
    private function request($in, $out, int $id, string $method, mixed $params): array
    {
        $this->send($in, ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);

        return $this->receive($out, id: $id);
    }

    /**
     * @param resource $in
     * @param array<string, mixed> $message
     */
    private function send($in, array $message): void
    {
        $json = (string) json_encode($message);
        fwrite($in, 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
        fflush($in);
    }

    /**
     * @param resource $out
     * @return array<mixed>
     */
    private function receive($out, ?int $id = null, ?string $method = null): array
    {
        for ($i = 0; $i < 50; $i++) {
            $length = 0;
            while (($line = fgets($out)) !== false && trim($line) !== '') {
                if (preg_match('/^Content-Length: (\d+)/i', $line, $m) === 1) {
                    $length = (int) $m[1];
                }
            }
            $body = '';
            while (strlen($body) < $length && !feof($out)) {
                $body .= (string) fread($out, $length - strlen($body));
            }
            $message = json_decode($body, true);
            self::assertIsArray($message, 'the server answered');
            if (($id !== null && ($message['id'] ?? null) === $id) || ($method !== null && ($message['method'] ?? null) === $method)) {
                return $message;
            }
        }
        self::fail('No answer from the language server');
    }
}
