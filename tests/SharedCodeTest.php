<?php

declare(strict_types=1);

namespace SharpPhp\Tests;

/**
 * examples/shared-pricing: one C# library (Pricing/*.cs) that .NET builds for the back office (dotnet/) and SharpPHP
 * compiles for the PHP shop (php/). expected.txt is what the .NET program prints; plain PHP code calling the library
 * must print the same.
 */
final class SharedCodeTest extends TestCase
{
    public function testThePhpShopPrintsWhatDotNetPrints(): void
    {
        $example = dirname(__DIR__) . '/examples/shared-pricing';
        $root = $this->tempDir();
        self::copy("$example/Pricing", "$root/Pricing");
        self::copy("$example/php", "$root/php");
        // What a .NET build leaves next to the project is no source: obj/ has generated .cs files.
        mkdir("$root/Pricing/obj/Debug/net10.0", 0777, true);
        mkdir("$root/Pricing/bin");
        file_put_contents("$root/Pricing/obj/Debug/net10.0/Pricing.GlobalUsings.g.cs", "global using global::System;\nnot C#\n");
        file_put_contents("$root/Pricing/bin/Old.cs", 'class {');
        mkdir("$root/php/vendor");
        file_put_contents("$root/php/vendor/autoload.php", "<?php\n\nreturn require " . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ";\n");

        $process = proc_open([PHP_BINARY, 'index.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, "$root/php");
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($process);

        $this->assertSame(self::lf((string) file_get_contents("$example/expected.txt")), self::lf($stdout), $stderr);
        $this->assertSame(0, $exit);
    }

    private static function copy(string $from, string $to): void
    {
        mkdir($to, 0777, true);
        foreach (scandir($from) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || in_array($entry, ['bin', 'obj', 'vendor', 'var', 'composer.lock'], true)) {
                continue;
            }
            is_dir("$from/$entry") ? self::copy("$from/$entry", "$to/$entry") : copy("$from/$entry", "$to/$entry");
        }
    }
}
