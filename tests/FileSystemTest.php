<?php

declare(strict_types=1);

namespace SharpPhp\Tests;

use SharpPhp\Runtime\System\IO\File;
use SharpPhp\Runtime\System\IO\FileInfo;
use SharpPhp\Runtime\System\IO\FileSystem;
use SharpPhp\Runtime\System\IO\StreamReader;
use SharpPhp\Runtime\System\UnauthorizedAccessException;

/**
 * What the fixture net_io_files cannot check, because it depends on the system: case-insensitive patterns (macOS
 * and Windows, as .NET there) and permissions (which root does not need).
 */
final class FileSystemTest extends TestCase
{
    public function testPatternsIgnoreCaseWhereDotNetDoes(): void
    {
        $this->assertTrue(FileSystem::matches('*.txt', 'c.TXT', true, ignoreCase: true));
        $this->assertFalse(FileSystem::matches('*.txt', 'c.TXT', true, ignoreCase: false));
        $this->assertTrue(FileSystem::matches('A.?xT', 'a.txt', true, ignoreCase: true));
        $this->assertSame(
            PHP_OS_FAMILY === 'Darwin' || PHP_OS_FAMILY === 'Windows',
            FileSystem::matches('*.txt', 'c.TXT', true),
            '.NET ignores case on macOS and Windows, not on Linux',
        );
    }

    public function testReadOnlyFiles(): void
    {
        $dir = $this->tempDir();
        $path = "$dir/ro.txt";
        file_put_contents($path, 'r');
        $info = new FileInfo($path);
        $this->assertFalse($info->IsReadOnly);

        $info->IsReadOnly = true;
        $this->assertTrue((new FileInfo($path))->IsReadOnly);
        $this->assertSame(0, fileperms($path) & 0222, 'no one may write');
        if (self::isRoot()) {
            $info->IsReadOnly = false;
            $this->markTestSkipped('root may write to a read-only file');
        }
        try {
            File::writeAllText($path, 'x');
            $this->fail('A read-only file was written');
        } catch (UnauthorizedAccessException $e) {
            $this->assertSame("Access to the path '" . realpath($path) . "' is denied.", str_replace($dir, (string) realpath($dir), $e->getMessage()));
        }

        $info->IsReadOnly = false;
        $this->assertSame(0200, fileperms($path) & 0200, 'the owner may write again');
        File::writeAllText($path, 'w');
        $this->assertSame('w', file_get_contents($path));
        File::delete($path);
        $this->assertFileDoesNotExist($path);
    }

    public function testUnreadableFile(): void
    {
        if (self::isRoot()) {
            $this->markTestSkipped('root may read any file');
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('chmod() cannot make a file unreadable on Windows');
        }
        $path = $this->tempDir() . '/locked.txt';
        file_put_contents($path, 'secret');
        chmod($path, 0);
        try {
            foreach ([fn() => File::readAllText($path), fn() => File::readAllBytes($path), fn() => new StreamReader($path), fn() => File::readLines($path)] as $read) {
                try {
                    $read();
                    $this->fail('An unreadable file was read');
                } catch (UnauthorizedAccessException $e) {
                    $this->assertStringEndsWith("/locked.txt' is denied.", $e->getMessage());
                }
            }
        } finally {
            chmod($path, 0600);
        }
    }

    private static function isRoot(): bool
    {
        return function_exists('posix_geteuid') ? posix_geteuid() === 0 : getenv('USER') === 'root';
    }
}
