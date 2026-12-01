<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Readers\Xlsx;

use FluxImporter\Sources\Readers\Xlsx\XlsxError;
use FluxImporter\Sources\Readers\Xlsx\ZipParts;
use FluxImporter\Tests\Support\XlsxBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The zip directory (`zip.ts`): what is refused, decided before either inflater runs.
 */
final class ZipPartsTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function inflaters(): array
    {
        return ['ZipArchive' => [true], 'zlib' => [false]];
    }

    #[DataProvider('inflaters')]
    public function test_reads_stored_and_deflated_parts(bool $zipArchive): void
    {
        $data = implode('', array_map(static fn (int $r): string => '<row r="' . $r . '"/>', range(1, 20000)));
        $parts = $this->open(XlsxBuilder::zip([
            ['name' => 'a.xml', 'data' => $data],
            ['name' => 'b.xml', 'data' => $data, 'method' => 0],
        ]), $zipArchive);

        self::assertSame($data, implode('', iterator_to_array($parts->chunks('a.xml'), false)));
        self::assertSame($data, implode('', iterator_to_array($parts->chunks('b.xml'), false)));
    }

    public function test_ignores_names_that_could_escape_the_archive(): void
    {
        $parts = $this->open(XlsxBuilder::zip([
            ['name' => '../xl/evil.xml', 'data' => 'x'],
            ['name' => 'xl/../../evil.xml', 'data' => 'x'],
            ['name' => '/xl/abs.xml', 'data' => 'x'],
            ['name' => 'xl\\win.xml', 'data' => 'x'],
            ['name' => 'xl/win.xml', 'data' => 'second'],
        ]), false);

        self::assertFalse($parts->has('../xl/evil.xml'));
        self::assertFalse($parts->has('xl/abs.xml'));
        self::assertTrue($parts->has('xl/win.xml'));
        self::assertSame('x', implode('', iterator_to_array($parts->chunks('xl/win.xml'), false)));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refused(): array
    {
        $ok = XlsxBuilder::zip([['name' => 'a.xml', 'data' => '<a/>']]);
        $end = strlen($ok) - 22;

        return [
            'an OLE file' => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 100), 'encrypted workbook or an old .xls'],
            'not a zip' => ['hello', 'it is not a zip archive'],
            'truncated' => [substr($ok, 0, -1), 'truncated or corrupt'],
            'ZIP64 count' => [substr_replace($ok, "\xFF\xFF", $end + 10, 2), 'ZIP64'],
            'ZIP64 locator' => [
                substr($ok, 0, $end) . pack('V', 0x07064b50) . str_repeat("\0", 16) . substr($ok, $end),
                'ZIP64',
            ],
            'split' => [substr_replace($ok, "\x01\x00", $end + 4, 2), 'split across several disks'],
        ];
    }

    #[DataProvider('refused')]
    public function test_refuses_archives_it_cannot_read(string $bytes, string $message): void
    {
        $this->expectException(XlsxError::class);
        $this->expectExceptionMessage($message);
        ZipParts::open($bytes, '', false);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusedParts(): array
    {
        return [
            'encrypted' => [['flags' => 1], 'The workbook is encrypted'],
            'strong encryption' => [['flags' => 0x40], 'The workbook is encrypted'],
            'another method' => [['declaredMethod' => 12], 'uses compression method 12'],
            'short' => [['declaredSize' => 99], 'is corrupt'],
        ];
    }

    /**
     * @param array<string, mixed> $falsified
     */
    #[DataProvider('refusedParts')]
    public function test_refuses_parts_it_cannot_read(array $falsified, string $message): void
    {
        foreach ([true, false] as $zipArchive) {
            $parts = $this->open(XlsxBuilder::zip([['name' => 'a.xml', 'data' => '<a>x</a>'] + $falsified]), $zipArchive);
            try {
                iterator_to_array($parts->chunks('a.xml'));
                self::fail('Expected a refusal');
            } catch (XlsxError $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function test_a_lower_cap_applies_to_one_part(): void
    {
        $parts = $this->open(XlsxBuilder::zip([['name' => 'a.xml', 'data' => str_repeat('a', 100), 'method' => 0]]), false);

        $this->expectExceptionMessage('The part a.xml is larger than 50 bytes');
        iterator_to_array($parts->chunks('a.xml', 50));
    }

    private function open(string $bytes, bool $zipArchive): ZipParts
    {
        $file = XlsxBuilder::file($bytes);
        $this->files[] = $file;

        return ZipParts::open($bytes, $file, $zipArchive);
    }
}
