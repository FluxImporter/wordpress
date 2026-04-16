<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Utils;

use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FilesystemReaderTest extends TestCase
{
    private string $tmpFile = '';

    protected function setUp(): void
    {
        $this->tmpFile = tempnam(sys_get_temp_dir(), 'flux');
        file_put_contents($this->tmpFile, "hello\nworld");
    }

    protected function tearDown(): void
    {
        if ('' !== $this->tmpFile && file_exists($this->tmpFile)) {
            unlink($this->tmpFile);
        }
    }

    public function test_read_returns_file_contents(): void
    {
        $reader = new FilesystemReader();
        self::assertSame("hello\nworld", $reader->read($this->tmpFile));
    }

    public function test_read_throws_when_file_missing(): void
    {
        $this->expectException(RuntimeException::class);
        (new FilesystemReader())->read('/nonexistent/path/does/not/exist.txt');
    }

    public function test_read_throws_when_path_is_directory(): void
    {
        $this->expectException(RuntimeException::class);
        (new FilesystemReader())->read(sys_get_temp_dir());
    }
}
