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
        $this->assertSame("```csharp\nstring Person.Name { get; set; }\n```", $hover['contents']['value'] ?? null);

        $hover = $this->service->hover($this->program, 10, 30);
        $this->assertSame("```csharp\nPerson Person.Create(string name)\n```", $hover['contents']['value'] ?? null);

        $hover = $this->service->hover($this->program, 13, 28);
        $this->assertSame("```csharp\n(local variable) Person person\n```", $hover['contents']['value'] ?? null);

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
        $this->assertSame(['Person Person.Create(string name)', 'string name'], $this->signature('        Person.Create(name: '), 'a named argument');
        $this->assertSame('Person()', $this->signature('        var p = new Person(')[0] ?? null, 'a constructor');

        $padLeft = $this->signature('        title.PadLeft(5, ');
        $this->assertStringStartsWith('string string.PadLeft(int totalWidth, ', $padLeft[0] ?? '', 'a string helper, without its receiver parameter');
        $this->assertStringStartsWith('string paddingChar', $padLeft[1] ?? '', 'the second argument');
        $this->assertSame('int totalWidth', $this->signature('        Console.WriteLine(title.PadLeft(')[1] ?? null, 'the innermost call');
        $this->assertSame('object? arg1', $this->signature('        Console.WriteLine("{0} {1}", 1, ')[1] ?? null, ".NET's overload for the arguments");
        $this->assertSame('params object?[]? arg', $this->signature('        Console.WriteLine("{0} {1} {2} {3}", 1, 2, 3, ')[1] ?? null, 'arguments past params');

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

        $move = "```csharp\nint Shape.Move(int dx, int dy) (+ 1 overload)\n```\n\nMoves the shape by `dx`.\n\n- `dx` — How far to the right.\n- `dy` — How far down, see `Name`.\n\n"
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
        $this->assertSame("```csharp\n(extension) string string.Shout(int times = 1)\n```", $hover['contents']['value'] ?? null);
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

    public function testImplementInterfaceAndAbstractClass(): void
    {
        $root = dirname($this->program, 2);
        file_put_contents("$root/src/Shapes.sphp", <<<'CS'
            namespace App.Shapes;

            public interface IShape<T>
            {
                T Area();
                string Name { get; set; }
                void Scale(double factor, out bool changed);
                event EventHandler<T> Changed;
            }

            public abstract class Base
            {
                protected abstract System.Text.StringBuilder Describe(List<int> parts);
            }

            public class Circle : Base, IShape<decimal>
            {
                private double r;
            }
            CS);
        $path = "$root/src/Shapes.sphp";

        $actions = $this->service->codeActions($path, 15, 15, []);
        $this->assertSame(["Implement abstract class 'Base'", "Implement interface 'IShape<decimal>'", 'Implement all missing members'], array_column($actions, 'title'));
        $this->assertSame([], $this->service->codeActions($path, 17, 17, []), 'only on the declaration, not in the body');

        $code = $this->applied((string) file_get_contents($path), $actions[2]);
        $this->assertStringContainsString("using System.Text;\n", $code, 'the namespace of StringBuilder');
        $this->assertStringContainsString(<<<'CS'
                private double r;

                protected override StringBuilder Describe(List<int> parts)
                {
                    throw new NotImplementedException();
                }

                public decimal Area()
                {
                    throw new NotImplementedException();
                }

                public string Name { get; set; }

                public void Scale(double factor, out bool changed)
                {
                    throw new NotImplementedException();
                }

                public event EventHandler<decimal> Changed;
            }
            CS, $code);

        // What it writes compiles.
        file_put_contents($path, $code);
        $this->assertSame([], array_merge(...array_values($this->service->diagnostics())));
    }

    public function testImplementCollectionInterfaces(): void
    {
        $root = dirname($this->program, 2);
        file_put_contents("$root/src/Bag.sphp", "namespace App;\n\npublic class Bag : IReadOnlyList<string>, IComparable<Bag> { }\n");
        $path = "$root/src/Bag.sphp";
        $all = array_values(array_filter($this->service->codeActions($path, 2, 2, []), static fn(array $a): bool => $a['title'] === 'Implement all missing members'));
        $code = $this->applied((string) file_get_contents($path), $all[0]);
        $this->assertStringContainsString('public IEnumerator<string> GetEnumerator()', $code);
        $this->assertStringContainsString("public string this[int index]\n    {\n        get => throw new NotImplementedException();\n    }", $code);
        $this->assertStringContainsString('public int CompareTo(Bag? other)', $code);
        // An IEnumerable<T> is an IEnumerable: the non-generic GetEnumerator(), explicitly, with its using.
        $this->assertStringContainsString('IEnumerator IEnumerable.GetEnumerator() => GetEnumerator();', $code);
        $this->assertStringStartsWith("using System.Collections;\n\nnamespace App;", $code);
        file_put_contents($path, $code);
        $this->assertSame([], array_merge(...array_values($this->service->diagnostics())));
    }

    public function testImplementNonGenericAndRuntimeInterfaces(): void
    {
        $root = dirname($this->program, 2);
        $path = "$root/src/Old.sphp";
        $cases = [
            // System.Collections' IEnumerable: IEnumerator GetEnumerator(), not IEnumerator<object>.
            'IEnumerable' => ["Implement interface 'IEnumerable'", ['public IEnumerator GetEnumerator()'], ['IEnumerator<object>']],
            'IEnumerator' => ["Implement interface 'IEnumerator'", ['public object Current { get; }', 'public void Reset()'], ['Dispose']],
            'IEnumerator<int>' => ["Implement interface 'IEnumerator<int>'", ['public int Current { get; }', 'public void Dispose()', 'object IEnumerator.Current => Current;'], ['public object Current']],
            'IList' => ["Implement interface 'IList'", ['public int Add(object? value)', 'public void Remove(object? value)', 'public void CopyTo(Array array, int index)', 'public object SyncRoot { get; }', 'public object? this[int index]'], ['<object>']],
            'IComparable' => ["Implement interface 'IComparable'", ['public int CompareTo(object? obj)'], []],
            'IComparer<int>' => ["Implement interface 'IComparer<int>'", ['public int Compare(int x, int y)'], []],
            'IDictionary<string, int>' => ["Implement interface 'IDictionary<string, int>'", ['public bool TryGetValue(string key, out int value)', "public int this[string key]\n    {\n        get => throw new NotImplementedException();\n        set => throw new NotImplementedException();\n    }"], ['TKey', 'TValue']],
            'ISet<int>' => ["Implement interface 'ISet<int>'", ['public bool Add(int item)', 'void ICollection<int>.Add(int item)'], []],
            'IAsyncDisposable' => ["Implement interface 'IAsyncDisposable'", ['public ValueTask DisposeAsync()'], []],
            // The nullability .NET declares: T? is string? for a string, int for an int (C# warns CS8767 otherwise).
            'IComparer' => ["Implement interface 'IComparer'", ['public int Compare(object? x, object? y)'], []],
            'IEqualityComparer' => ["Implement interface 'IEqualityComparer'", ['public new bool Equals(object? x, object? y)', 'public int GetHashCode(object obj)'], []],
            'IComparer<string>' => ["Implement interface 'IComparer<string>'", ['public int Compare(string? x, string? y)'], []],
            'IEqualityComparer<string>' => ["Implement interface 'IEqualityComparer<string>'", ['public bool Equals(string? x, string? y)', 'public int GetHashCode(string obj)'], ['new bool']],
            'IComparable<int>' => ["Implement interface 'IComparable<int>'", ['public int CompareTo(int other)'], ['int?']],
            'IComparable<Old>' => ["Implement interface 'IComparable<Old>'", ['public int CompareTo(Old? other)'], []],
            'IEquatable<Old>' => ["Implement interface 'IEquatable<Old>'", ['public bool Equals(Old? other)'], []],
            'IFormattable' => ["Implement interface 'IFormattable'", ['public string ToString(string? format, IFormatProvider? formatProvider)'], []],
            'IDictionaryEnumerator' => ["Implement interface 'IDictionaryEnumerator'", ['public object Key { get; }', 'public object? Value { get; }'], []],
            'IReadOnlyDictionary<string, int>' => ["Implement interface 'IReadOnlyDictionary<string, int>'", ['public bool TryGetValue(string key, out int value)', 'public int this[string key]'], ['set =>', 'int?']],
        ];
        foreach ($cases as $header => [$title, $present, $absent]) {
            file_put_contents($path, "using System.Collections;\n\nnamespace App;\n\npublic class Old : $header { }\n");
            $actions = $this->service->codeActions($path, 4, 4, []);
            $this->assertSame([$title], array_column($actions, 'title'), $header);
            $code = $this->applied((string) file_get_contents($path), $actions[0]);
            foreach ($present as $text) {
                $this->assertStringContainsString($text, $code, $header);
            }
            foreach ($absent as $text) {
                $this->assertStringNotContainsString($text, $code, $header);
            }
            file_put_contents($path, $code);
            $this->assertSame([], array_merge(...array_values($this->service->diagnostics())), $header);
        }
        unlink($path);
    }

    public function testAddUsing(): void
    {
        $root = dirname($this->program, 2);
        file_put_contents("$root/src/Text.sphp", "namespace App;\n\npublic static class Text\n{\n    public static string Make() => new StringBuilder().Append(\"x\").ToString();\n}\n");
        $path = "$root/src/Text.sphp";
        $diagnostic = array_values($this->service->diagnostics()[Workspace::normalize($path)] ?? [])[0] ?? [];
        $this->assertSame('SP0246', $diagnostic['code'] ?? null);
        $actions = $this->service->codeActions($path, 4, 4, [$diagnostic]);
        $this->assertSame(['using System.Text;'], array_column($actions, 'title'));
        $this->assertStringStartsWith("using System.Text;\n\nnamespace App;", $this->applied((string) file_get_contents($path), $actions[0]));
    }

    public function testAddUsingForTheTypeOfThatArity(): void
    {
        // IEnumerable without System.Collections finds only IEnumerable<T> (SP0305, C#'s CS0305): the quick fix is
        // System.Collections' IEnumerable, as Visual Studio's; List has only the generic one, so no fix.
        $root = dirname($this->program, 2);
        $path = "$root/src/Banana.sphp";
        foreach ([
            'IEnumerable' => ['using System.Collections;'],
            'IComparer' => ['using System.Collections;'],
            'IList' => ['using System.Collections;'],
            'List' => [],
            'Dictionary<int>' => [],
        ] as $base => $titles) {
            file_put_contents($path, "namespace App;\n\nusing System;\n\nclass Banana : $base\n{\n}\n");
            $diagnostic = array_values($this->service->diagnostics()[Workspace::normalize($path)] ?? [])[0] ?? [];
            $this->assertSame('SP0305', $diagnostic['code'] ?? null, $base);
            $actions = $this->service->codeActions($path, 5, 5, [$diagnostic]);
            $this->assertSame($titles, array_column($actions, 'title'), $base);
        }
        file_put_contents($path, "namespace App;\n\nusing System;\n\nclass Banana : IEnumerable\n{\n}\n");
        $diagnostic = array_values($this->service->diagnostics()[Workspace::normalize($path)] ?? [])[0] ?? [];
        $actions = $this->service->codeActions($path, 5, 5, [$diagnostic]);
        $this->assertStringStartsWith("namespace App;\n\nusing System;\nusing System.Collections;\n\nclass Banana", $this->applied((string) file_get_contents($path), $actions[0]), 'next to the other usings');
        unlink($path);
    }

    public function testImplementationErrorsWhereCSharpMarksThem(): void
    {
        // CS0535 at the type of the base list that brings the interface in (the whole of it), CS0534 at the class's name.
        $root = dirname($this->program, 2);
        $path = "$root/src/Shapes.sphp";
        $range = function (string $code) use ($path): array {
            file_put_contents($path, $code);
            $diagnostic = array_values($this->service->diagnostics()[Workspace::normalize($path)] ?? [])[0] ?? [];
            $r = $diagnostic['range'] ?? [];

            return [$diagnostic['code'] ?? null, $r['start']['line'] ?? null, $r['start']['character'] ?? null, $r['end']['character'] ?? null];
        };
        $this->assertSame(['SP0535', 4, 4, 20], $range("namespace App;\n\nclass Shape { }\nclass Bag : Shape,\n    IEnumerable<int>\n{\n}\n"), 'IEnumerable<int> on its own line');
        $this->assertSame(['SP0535', 2, 12, 30], $range("namespace App;\n\nclass Bag : System.IDisposable\n{\n}\n"), 'a qualified name');
        $this->assertSame(['SP0534', 3, 21, 26], $range("namespace App;\n\nabstract class Shape { public abstract double Area(); }\n[Serializable] class Round : Shape\n{\n}\n"), 'the name, after an attribute');
        unlink($path);
    }

    public function testOutline(): void
    {
        $symbols = $this->service->documentSymbols(dirname($this->program) . '/Models.sphp') ?? [];
        $this->assertSame('App.Models', $symbols[0]['name'] ?? null);
        $person = $symbols[0]['children'][0] ?? [];
        $this->assertSame(['Person', 5], [$person['name'] ?? null, $person['kind'] ?? null]);
        $this->assertSame(['Name', 'Age', 'secret', 'Greet', 'Create', 'Peek'], array_column($person['children'] ?? [], 'name'));
        $this->assertSame(['line' => 7, 'character' => 18], $person['children'][3]['selectionRange']['start'] ?? null, 'Greet');
        $this->assertSame(['line' => 10, 'character' => 1], $person['range']['end'] ?? null, 'after the closing brace');
    }

    public function testFindUsagesAndRename(): void
    {
        // Person.Name: declared in Models.sphp, used in both files.
        $models = dirname($this->program) . '/Models.sphp';
        $places = array_map(static fn(array $l): string => basename((string) $l['uri']) . ':' . ($l['range']['start']['line'] + 1) . ':' . ($l['range']['start']['character'] + 1), $this->service->references($this->program, 13, 35, true));
        $this->assertSame(['Models.sphp:5:19', 'Models.sphp:8:60', 'Models.sphp:9:62', 'Program.sphp:14:34'], $places);
        $this->assertSame($places, array_map(static fn(array $l): string => basename((string) $l['uri']) . ':' . ($l['range']['start']['line'] + 1) . ':' . ($l['range']['start']['character'] + 1), $this->service->references($models, 4, 20, true)), 'from the declaration too');
        $this->assertSame([4, 7, 8], array_map(static fn(array $h): int => $h['range']['start']['line'], $this->service->highlights($models, 4, 20)), 'the places in the file itself');

        $edit = $this->service->rename($this->program, 13, 35, 'FullName');
        $this->assertCount(3, $edit['changes'][Workspace::pathToUri(Workspace::normalize($models))] ?? []);
        $this->assertCount(1, $edit['changes'][Workspace::pathToUri(Workspace::normalize($this->program))] ?? []);
        $this->assertSame('Name', $this->service->prepareRename($this->program, 13, 35)['placeholder'] ?? null);

        // A type: its constructors too; the runtime library's names cannot be renamed.
        $this->assertNull($this->service->prepareRename($this->program, 13, 18), 'Console.WriteLine');
        $this->assertNull($this->service->rename($this->program, 13, 18, 'Print'));
        $this->expectException(\InvalidArgumentException::class);
        $this->service->rename($this->program, 13, 35, 'class');
    }

    public function testCompletionInInterpolationsInitializersAndArguments(): void
    {
        $this->assertContains('Greet', $this->complete('        var s = $"{person.'), 'in an interpolated string');
        $this->assertSame(['Age', 'Name'], $this->complete('        var copy = new Person { '), 'the members an initializer sets');
        $this->assertSame(['Age'], $this->complete('        var copy = new Person { Name = "x", '), 'but those it sets already');
        $this->assertContains('greeting:', $this->complete('        person.Greet('), 'parameter names');
    }

    public function testOverrideCompletion(): void
    {
        $root = dirname($this->program, 2);
        $text = "namespace App;\n\npublic abstract class Animal\n{\n    public virtual string Sound(int times) => \"\";\n    public abstract int Legs { get; }\n}\n\npublic class Dog : Animal\n{\n    public override \n}\n";
        file_put_contents("$root/src/Dog.sphp", $text);
        $this->workspace->open("$root/src/Dog.sphp", $text);
        $items = $this->service->completion("$root/src/Dog.sphp", 10, 20);
        $this->assertSame(['Sound(int times)', 'Legs', 'ToString()', 'Equals(object? obj)', 'GetHashCode()'], array_column($items, 'label'));
        $this->assertSame("public override string Sound(int times)\n    {\n        return base.Sound(times);\n    }", $items[0]['textEdit']['newText'] ?? null);
        $this->assertSame('public override int Legs => throw new NotImplementedException();', $items[1]['textEdit']['newText'] ?? null);
        $this->assertSame(['line' => 10, 'character' => 4], $items[0]['textEdit']['range']['start'] ?? null, 'from "public"');
    }

    public function testVisualStudioStyleHoverAndColors(): void
    {
        $root = dirname($this->program, 2);
        $text = "namespace App;\n\npublic static class Lists\n{\n    public static int Run()\n    {\n        var list = new List<int>();\n        list.Add(5);\n        var padded = \"x\".PadLeft(3);\n        return list.Count;\n    }\n}\n";
        file_put_contents("$root/src/Lists.sphp", $text);
        $path = "$root/src/Lists.sphp";

        $add = $this->service->hover($path, 7, 15)['contents']['value'] ?? '';
        $this->assertStringStartsWith("```csharp\nvoid List<int>.Add(int item)\n```\n\nAdds an object to the end of the List.", $add, '.NET\'s description, the receiver\'s type argument');
        $this->assertStringStartsWith("```csharp\nstring string.PadLeft(int totalWidth, char paddingChar = ' ')\n```", $this->service->hover($path, 8, 26)['contents']['value'] ?? '', "string's methods as instance methods");
        $this->assertStringStartsWith("```csharp\nint List<int>.Count { get; }\n```", $this->service->hover($path, 9, 22)['contents']['value'] ?? '');

        // Colors: (line, column, length, type, modifiers) of each name, relative to the one before.
        $data = $this->service->semanticTokens($path);
        $tokens = [];
        [$line, $column] = [0, 0];
        for ($i = 0; $i < count($data); $i += 5) {
            $line += $data[$i];
            $column = $data[$i] === 0 ? $column + $data[$i + 1] : $data[$i + 1];
            $tokens[] = ($line + 1) . ':' . ($column + 1) . ' ' . \SharpPhp\Lsp\SemanticTokens::TYPES[$data[$i + 3]];
        }
        $this->assertSame(['3:21 class', '5:23 method', '7:13 variable', '7:24 class', '8:9 variable', '8:14 method', '9:13 variable', '9:26 method', '10:16 variable', '10:21 property'], $tokens);
    }

    /** The text with the edits of a code action. */
    private function applied(string $text, array $action): string
    {
        $edits = array_merge(...array_values($action['edit']['changes']));
        usort($edits, static fn(array $a, array $b): int => [$b['range']['start']['line'], $b['range']['start']['character']] <=> [$a['range']['start']['line'], $a['range']['start']['character']]);
        $lines = explode("\n", $text);
        $offset = static fn(array $p): int => array_sum(array_map(static fn(string $l): int => strlen($l) + 1, array_slice($lines, 0, $p['line']))) + $p['character'];
        foreach ($edits as $edit) {
            $text = substr($text, 0, $offset($edit['range']['start'])) . $edit['newText'] . substr($text, $offset($edit['range']['end']));
        }

        return $text;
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
        $capabilities = $initialize['result']['capabilities'];
        $this->assertSame([true, true, true, ['prepareProvider' => true], ['codeActionKinds' => ['quickfix']]], [$capabilities['documentSymbolProvider'] ?? null, $capabilities['referencesProvider'] ?? null, $capabilities['documentHighlightProvider'] ?? null, $capabilities['renameProvider'] ?? null, $capabilities['codeActionProvider'] ?? null]);
        $this->assertContains('interface', $capabilities['semanticTokensProvider']['legend']['tokenTypes'] ?? []);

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
