<?php

declare(strict_types=1);

namespace SharpPhp\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SharpPhp\Compiler\Compiler;
use SharpPhp\Compiler\GeneratedFile;
use SharpPhp\Project;
use SharpPhp\Semantics\Names;

/**
 * The generated PHP follows the PHP-FIG standards: PSR-1 names (camelCase methods, UPPER_CASE constants), one class
 * per file where PSR-4 looks for it. C# code and stack traces keep the C# names.
 */
final class PsrTest extends TestCase
{
    private const SOURCE = <<<'CS'
        using System;
        using System.Collections.Generic;

        namespace App.Shop;

        public interface IPriced { double GetTotal(); }

        public abstract class Base
        {
            public const int MaxItems = 5;
            protected const string DefaultURL = "x";
            private static string title = "t";
            public static string Title { get => title; set { title = value.Trim(); } }
            public string GetTitle() => "method";
            public virtual void OnChanged() { throw new InvalidOperationException(DefaultURL); }
        }

        public class Order : Base, IPriced
        {
            private readonly List<double> prices = new List<double> { 1.5, 2 };
            public double GetTotal() { double sum = 0; foreach (var p in prices) sum += p; return sum; }
            public string URLValue() => Title + MaxItems;
            public override string ToString() => "order";
            public void lower() => OnChanged();
        }
        CS;

    /** @return iterable<array{string, string}> */
    public static function methods(): iterable
    {
        yield ['GetTotal', 'getTotal'];
        yield ['URLValue', 'urlValue'];
        yield ['ID', 'id'];
        yield ['X', 'x'];
        yield ['ToJSON', 'toJSON'];
        yield ['lower', 'lower'];
        yield ['_private', '_private'];
        yield ['__construct', '__construct'];
    }

    #[DataProvider('methods')]
    public function testMethodNames(string $csharp, string $php): void
    {
        $this->assertSame($php, Names::phpMethod($csharp));
    }

    public function testConstantNames(): void
    {
        $this->assertSame(['MAX_ITEMS', 'DEFAULT_URL', 'HTTP_STATUS', 'A', 'ALREADY_UPPER', 'VERSION2'], array_map(
            Names::phpConstant(...),
            ['MaxItems', 'DefaultURL', 'HTTPStatus', 'A', 'ALREADY_UPPER', 'Version2'],
        ));
    }

    public function testEveryClassHasItsFileAndPsrNames(): void
    {
        $files = (new Compiler())->compileString(self::SOURCE)->files;
        $this->assertSame(['App/Shop/IPriced.php', 'App/Shop/Base.php', 'App/Shop/Order.php'], array_map(static fn (GeneratedFile $f): string => $f->path(), $files));

        foreach ($files as $file) {
            $this->assertSame(1, preg_match_all('/^(?:abstract |final )?(?:class|interface|enum|trait) /m', $file->code), 'one class per file');
            preg_match_all('/function (\w+)\(/', $file->code, $m);
            foreach ($m[1] as $name) {
                $this->assertMatchesRegularExpression('/^(?:[a-z][A-Za-z0-9]*|__[a-z]\w*)$/', $name, 'PSR-1: methods are camelCase');
            }
            preg_match_all('/const (?:\w+ )?(\w+) =/', $file->code, $m);
            foreach ($m[1] as $name) {
                $this->assertMatchesRegularExpression('/^[A-Z][A-Z0-9_]*$/', $name, 'PSR-1: constants are upper case');
            }
        }
    }

    public function testPhpCodeMayUseEitherNameAndStackTracesShowTheCSharpOne(): void
    {
        $root = $this->tempDir();
        mkdir("$root/src");
        $namespace = 'Psr' . bin2hex(random_bytes(4));
        file_put_contents("$root/src/Order.sphp", str_replace('App.Shop', $namespace, self::SOURCE));
        $manifest = Project::fromDirectory($root)->build();
        Project::fromDirectory($root)->autoload();

        $class = "$namespace\\Order";
        $order = new $class();
        $this->assertSame([3.5, 3.5, 't5', 'order'], [$order->getTotal(), $order->GetTotal(), $order->urlValue(), (string) $order]);
        $this->assertSame(5, constant("$class::MAX_ITEMS"));
        $this->assertSame('method', $order->GetTitle(), 'a method called like the accessor of a static property');
        $this->assertSame('t', $class::getTitleProperty());

        $map = [];
        foreach ($manifest['sourcemap'] as $file => $entry) {
            $map[realpath($root) . "/var/sharp/$file"] = $entry;
        }
        try {
            $order->lower();
            $this->fail('lower() throws');
        } catch (\Throwable $e) {
            $trace = implode("\n", (new \SharpPhp\Runtime\StackTrace($map))->frames($e));
            $this->assertStringContainsString("$namespace.Base.OnChanged() in", $trace);
        }
    }
}
