<?php

declare(strict_types=1);

namespace SharpPhp\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The examples of the browser playground (playground/examples): C# programs that .NET 10 runs too. Each
 * *.expected.txt is what .NET prints; SharpPHP must print the same.
 */
final class PlaygroundExamplesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function examples(): iterable
    {
        foreach (glob(dirname(__DIR__) . '/playground/examples/*.sphp') ?: [] as $file) {
            yield basename($file, '.sphp') => [$file];
        }
    }

    #[DataProvider('examples')]
    public function testExamplePrintsWhatDotNetPrints(string $file): void
    {
        $run = $this->runProject(['Program.sphp' => (string) file_get_contents($file)]);

        $expected = (string) file_get_contents(substr($file, 0, -strlen('.sphp')) . '.expected.txt');
        $this->assertSame(self::lf($expected), $run['stdout'], $run['stderr']);
        $this->assertSame(0, $run['exit']);
    }
}
