<?php

declare(strict_types=1);

namespace SharpPhp\Tests;

use SharpPhp\Project;
use SharpPhp\Runtime\Interop;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\Collections\Generic\Dictionary;
use SharpPhp\Runtime\System\Collections\Generic\List_;

/**
 * A project mixing PHP and SharpPHP: each side calls the other, and collections become PHP arrays
 * (and back) where they meet.
 */
final class InteropTest extends TestCase
{
    public function testPhpAndSharpPhpCallEachOther(): void
    {
        $root = $this->tempDir();
        $ns = 'InteropT' . bin2hex(random_bytes(4));
        mkdir("$root/src");
        file_put_contents("$root/src/Store.php", <<<PHP
            <?php
            namespace $ns;
            final class Store
            {
                /** @return array<string, int> */
                public static function stock(): array { return ['apple' => 3, 'pear' => 0, '7' => 1]; }
                /** @param array<int, string> \$names */
                public static function save(array \$names): string { return implode('|', \$names); }
            }
            PHP);
        file_put_contents("$root/src/Pricing.sphp", <<<CS
            using System.Collections.Generic;
            using System.Linq;

            namespace $ns;

            public record Item(string Name, double Price, int Quantity);

            public class Pricing
            {
                public static double Total(List<Item> items) => items.Sum(i => i.Price * i.Quantity);

                public static List<string> InStock(Dictionary<string, int> stock) => stock.Where(p => p.Value > 0).Select(p => p.Key).ToList();

                public static string FromPhp()
                {
                    Dictionary<string, int> stock = Store.stock();
                    return Store.save(InStock(stock)) + " " + stock.ContainsKey("7");
                }
            }
            CS);
        require "$root/src/Store.php";

        Project::fromDirectory($root)->autoload();

        $pricing = "$ns\\Pricing";
        $item = "$ns\\Item";
        // PHP passes plain arrays where SharpPHP takes List<Item> and Dictionary<string, int>.
        $this->assertSame(40.0, $pricing::Total([new $item('Book', 12.5, 2), new $item('Pen', 1.5, 10)]));
        $inStock = $pricing::InStock(['apple' => 3, 'pear' => 0, 'kiwi' => 5]);
        $this->assertInstanceOf(List_::class, $inStock);
        $this->assertSame('["apple","kiwi"]', json_encode($inStock), 'collections are JSON arrays for PHP');
        $this->assertSame('apple|7 True', $pricing::FromPhp(), 'SharpPHP calls PHP with and receives arrays');

        $this->expectException(ArgumentException::class);
        $pricing::Total([1, 2]); // not Items: rejected like in C#
    }

    /**
     * A SharpPHP class derived from a PHP class that works like Laravel's Model: untyped properties to
     * redeclare ($fillable), and names answered by __callStatic, __call and __get.
     */
    public function testClassDerivedFromAMagicPhpClass(): void
    {
        $root = $this->tempDir();
        $ns = 'InteropM' . bin2hex(random_bytes(4));
        mkdir("$root/src");
        file_put_contents("$root/src/Model.php", <<<PHP
            <?php
            namespace $ns;
            abstract class Model
            {
                protected \$fillable = [];
                protected \$table;
                protected static \$booted = false;
                /** @var array<string, mixed> */
                private array \$attributes = [];
                public static function __callStatic(string \$name, array \$args): mixed
                {
                    \$model = new static();
                    if (\$name === 'create') {
                        foreach (\$args[0] as \$key => \$value) {
                            if (in_array(\$key, \$model->fillable, true)) {
                                \$model->attributes[\$key] = \$value;
                            }
                        }
                        return \$model;
                    }
                    return \$name . ' on ' . \$model->table;
                }
                public function __call(string \$name, array \$args): mixed { return "\$name()"; }
                public function __get(string \$name): mixed { return \$this->attributes[\$name] ?? null; }
                public function __set(string \$name, mixed \$value): void { \$this->attributes[\$name] = \$value; }
            }
            PHP);
        file_put_contents("$root/src/Post.sphp", <<<CS
            using System.Collections.Generic;

            namespace $ns;

            public class Post : Model
            {
                protected string[] fillable = new[] { "title" };
                protected string table = "posts";

                public string Shout() => ((string)this.title).ToUpper() + "!";

                public static string Demo()
                {
                    var post = (Post)Post.create(new Dictionary<string, object> { ["title"] = "hello", ["secret"] = "no" });
                    post.views = 3;
                    return post.Shout() + " " + post.views + " " + post.secret + "|" + Post.where("x") + "|" + post.save();
                }
            }
            CS);
        require "$root/src/Model.php";

        Project::fromDirectory($root)->autoload();

        $post = "$ns\\Post";
        $this->assertSame('HELLO! 3 |where on posts|save()', $post::Demo(), 'static, instance and property magic; $fillable and $table redeclared');
        $code = (string) file_get_contents("$root/var/sharp/classes/$ns/Post.php");
        $this->assertStringContainsString('protected $fillable = [\'title\'];', $code, 'untyped, like the PHP property it redeclares');
        $this->assertStringContainsString('protected $table = \'posts\';', $code);
    }

    public function testRedeclaringAPhpPropertyFollowsPhpRules(): void
    {
        $root = $this->tempDir();
        $ns = 'InteropR' . bin2hex(random_bytes(4));
        mkdir("$root/src");
        file_put_contents("$root/src/Base.php", "<?php\nnamespace $ns;\nclass Base { protected \$name; public \$size = 0; protected static \$count = 0; }\n");
        require "$root/src/Base.php";

        $private = $this->compileError("namespace $ns;\nclass Derived : Base { private string name = \"x\"; }\nclass P { static void Main() {} }");
        $this->assertSame('SP0507', $private->code);
        $this->assertSame("'$ns.Derived.name': cannot change access modifiers of the inherited 'protected' member '$ns.Base.name'", $private->message);

        $static = $this->compileError("namespace $ns;\nclass Derived : Base { protected int count = 1; }\nclass P { static void Main() {} }");
        $this->assertSame('SP0108', $static->code);

        $narrower = $this->compileError("namespace $ns;\nclass Derived : Base { protected int size = 1; }\nclass P { static void Main() {} }");
        $this->assertSame('SP0507', $narrower->code, 'public in PHP, protected here');

        $code = $this->compile("namespace $ns;\nclass Derived : Base { public int size = 5; protected string name = \"x\"; }\nclass P { static void Main() {} }");
        $this->assertStringContainsString('public $size = 5;', $code);
        $this->assertStringContainsString('protected $name = \'x\';', $code);
    }

    /**
     * System.IO and System.Threading are imported implicitly, after everything else: PHP's own \Directory
     * class does not hide System.IO.Directory, but a global class of the program or of a package (Laravel's
     * File alias) comes first. The second half runs in its own process, where a global File class can exist.
     */
    public function testSystemIoAgainstGlobalPhpClasses(): void
    {
        $code = $this->compile("class P { static void Main() { System.Console.WriteLine(Directory.Exists(\"/\")); } }");
        $this->assertStringContainsString('use SharpPhp\Runtime\System\IO\Directory;', $code);
        $this->assertStringContainsString('Directory::exists(\'/\')', $code);

        $script = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
            . ' final class File { public static function exists(string $path): string { return "global"; } }'
            . ' echo (new SharpPhp\Compiler\Compiler())->compileString(\'class P { static void Main() { System.Console.WriteLine(File.exists("/")); } }\')->files[0]->code;';
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        proc_close($process);
        $this->assertStringNotContainsString('System\IO\File', $output, $output);
        $this->assertStringContainsString('File::exists(\'/\')', $output, $output);
    }

    /**
     * PHP code may pass an int, a float or a numeric string where a public method, constructor or positional record of
     * the program takes a decimal (a price from a database is a string); private methods, called by C# code only,
     * keep their Decimal parameter. The results are .NET's (a double converts to decimal as in C#).
     */
    public function testPhpPassesNumbersAndStringsForDecimals(): void
    {
        $root = $this->tempDir();
        $ns = 'InteropD' . bin2hex(random_bytes(4));
        mkdir("$root/src");
        file_put_contents("$root/src/Money.sphp", <<<CS
            namespace $ns;

            public record Line(string Sku, decimal Price, int Quantity);

            public class Till
            {
                public Till(decimal vat = 0.20m) { Vat = vat; }
                public decimal Vat { get; }
                public decimal Total(Line line, decimal? tip = null) => Gross(line.Price * line.Quantity) + (tip ?? 0m);
                private decimal Gross(decimal net) => net * (1 + Vat);
            }
            CS);
        Project::fromDirectory($root)->autoload();

        $line = "$ns\\Line";
        $till = "$ns\\Till";
        $this->assertSame('24.0000', (string) (new $till())->total(new $line('A', '10.00', 2)));
        $this->assertSame('11.50', (string) (new $till('0.15'))->total(new $line('B', 10, 1)));
        $this->assertSame('12.50', (string) (new $till(0.25))->total(new $line('C', 10.0, 1), '0.0'));
        $this->assertSame('0.1', (string) (new $line('D', 0.1, 1))->Price, 'a float as .NET converts a double to decimal');
        $method = new \ReflectionMethod($till, 'gross');
        $this->assertSame('SharpPhp\\Runtime\\System\\Decimal', (string) $method->getParameters()[0]->getType());

        $this->expectException(\SharpPhp\Runtime\System\FormatException::class);
        new $line('E', 'ten', 1);
    }

    /** A public constructor takes PHP arrays whatever was compiled before it (a private method left it without). */
    public function testPublicConstructorAfterAPrivateMethodTakesArrays(): void
    {
        $php = $this->compile(<<<'CS'
            using System.Collections.Generic;
            public class A { private void Hidden() { } }
            public class B { public B(List<int> xs) { } }
            public class C { public void Shown() { } private C(Dictionary<string, int> d) { } public static C Make() => new([]); }
            CS);

        $this->assertStringContainsString('function __construct(List_|array|null $xs)', $php);
        $this->assertStringContainsString('function __construct(?Dictionary $d)', $php);
    }

    public function testConversions(): void
    {
        $dictionary = Interop::toDictionary(['7' => 'x', 'a' => 'y'], ['string', 'string']);
        $this->assertInstanceOf(Dictionary::class, $dictionary);
        $this->assertTrue($dictionary->ContainsKey('7'), 'PHP\'s integer key 7 is the string "7" again');
        $this->assertSame(['7' => 'x', 'a' => 'y'], Interop::toArray($dictionary));

        $list = Interop::toList([5 => 'b', 9 => 'c']);
        $this->assertSame(['b', 'c'], Interop::toArray($list), 'keys are dropped');
        $this->assertNull(Interop::toList(null));
        $this->assertSame(['a'], Interop::toArray(['a']), 'arrays pass through');
        $this->assertSame('{"a":1}', json_encode(new Dictionary(['a' => 1])));
    }
}
