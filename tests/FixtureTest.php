<?php

declare(strict_types=1);

namespace SharpPhp\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SharpPhp\Paths;

/**
 * End-to-end tests: every directory in tests/Fixtures is a small program.
 *
 *   src/*.sphp            sources
 *   expected.txt          expected stdout
 *   expected_stderr.txt   (optional) expected stderr; {src} is replaced by the source directory
 *   args.txt              (optional) program arguments
 *   exit_code.txt         (optional) expected exit code, default 0
 *   requires.txt          (optional) PHP extensions the program needs (intl); skipped without them
 */
final class FixtureTest extends TestCase
{
    /**
     * Fixtures whose expected output .NET wrote on macOS or Linux and that print what differs on Windows, where
     * .NET differs the same way: Environment.NewLine ("\r\n") inside a line, paths with "\\" and drive letters, file
     * names Windows does not allow, the system's messages and its ICU data. They run on macOS and Linux.
     */
    private const array NotOnWindows = [
        'io_streams_and_info' => 'file lengths with "\r\n", paths with "\\"',
        'net_apiextra' => 'the root directory is C:\\',
        'net_cases' => 'rooted paths',
        'net_cultures' => 'the ICU data of PHP for Windows',
        'net_features' => 'Environment.NewLine.Length, paths with "\\"',
        'net_http' => 'exception messages with "\r\n", the system\'s message for a refused connection',
        'net_io_files' => 'file names ending with "." and other names Windows does not allow',
        'net_memory_reflection' => 'exception messages with "\r\n"',
        'net_text' => 'StringBuilder.AppendLine of "\r\n"',
        'net_text_intl' => 'StringBuilder.AppendLine of "\r\n"',
    ];

    /** @return iterable<string, array{string}> */
    public static function fixtures(): iterable
    {
        foreach (glob(__DIR__ . '/Fixtures/*', GLOB_ONLYDIR) ?: [] as $dir) {
            yield basename($dir) => [$dir];
        }
    }

    #[DataProvider('fixtures')]
    public function testFixture(string $fixture): void
    {
        if (DIRECTORY_SEPARATOR === '\\' && isset(self::NotOnWindows[basename($fixture)])) {
            self::markTestSkipped('Its expected output is .NET\'s on macOS and Linux: ' . self::NotOnWindows[basename($fixture)]);
        }
        $requires = is_file("$fixture/requires.txt") ? preg_split('/\s+/', trim((string) file_get_contents("$fixture/requires.txt"))) : [];
        foreach ($requires ?: [] as $extension) {
            if ($extension !== '' && !extension_loaded($extension)) {
                self::markTestSkipped("Needs ext-$extension");
            }
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$fixture/src", \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $files[substr($file->getPathname(), strlen("$fixture/src/"))] = (string) file_get_contents($file->getPathname());
        }
        $args = is_file("$fixture/args.txt") ? preg_split('/\s+/', trim((string) file_get_contents("$fixture/args.txt"))) : [];

        $result = $this->runProject($files, $args ?: []);

        $expectedExit = is_file("$fixture/exit_code.txt") ? (int) file_get_contents("$fixture/exit_code.txt") : 0;
        $this->assertSame(file_get_contents("$fixture/expected.txt"), $result['stdout'], "stderr:\n" . $result['stderr']);
        $this->assertSame($expectedExit, $result['exit'], "stderr:\n" . $result['stderr']);

        if (is_file("$fixture/expected_stderr.txt")) {
            // Stack traces show the sources as SharpPHP spells paths: with "/" (see Paths).
            $expected = str_replace('{src}', Paths::normalize((string) realpath($result['dir'])) . '/src', (string) file_get_contents("$fixture/expected_stderr.txt"));
            $this->assertSame($expected, $result['stderr']);
        } elseif ($expectedExit === 0) {
            $this->assertSame('', $result['stderr']);
        }
    }
}
