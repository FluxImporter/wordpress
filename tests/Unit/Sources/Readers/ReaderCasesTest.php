<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Readers;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Sources\Readers\CsvReader;
use FluxImporter\Sources\Readers\ReaderError;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Sources\Readers\XlsxReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every `tests/Fixtures/shared/readers/<name>.expected.json` (EmDash's readers) reads the same here: the same records
 * with the same `seq` and value, or record errors with the same code, or the same source error. XLSX cases also pin
 * the header names and the conversion's warnings.
 */
final class ReaderCasesTest extends TestCase
{
    private const DIR = __DIR__ . '/../../../Fixtures/shared/readers/';

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function cases(): array
    {
        $rows = [];
        foreach (glob(self::DIR . '*.expected.json') ?: [] as $expected) {
            $name = basename($expected, '.expected.json');
            $source = glob(self::DIR . $name . '.*') ?: [];
            $source = array_values(array_filter($source, static fn (string $f): bool => $f !== $expected));
            self::assertCount(1, $source, $name);
            $rows[$name] = [$source[0], $expected];
        }

        return $rows;
    }

    public function test_fixture_has_every_case(): void
    {
        self::assertCount(26, self::cases());
    }

    #[DataProvider('cases')]
    public function test_reader_case(string $file, string $expectedFile): void
    {
        $json = file_get_contents($expectedFile);
        self::assertIsString($json);
        /** @var array<string, mixed> $expected */
        $expected = JsonValue::decode($json);
        /** @var array<string, mixed> $source */
        $source = $expected['source'];

        $reader = (new ReaderFactory())->for((string) $source['format']);
        $read = [];
        $fatal = null;
        foreach ($reader->records($file, $source, []) as $seq => $record) {
            if ($record instanceof ReaderError && $record->fatal) {
                $fatal = $record;
                break;
            }
            $read[] = $record instanceof ReaderError
                ? ['seq' => $seq, 'error' => ['code' => $record->code]]
                : ['seq' => $seq, 'value' => $record];
        }

        if (array_key_exists('error', $expected)) {
            self::assertNotNull($fatal, 'Expected the source error ' . $expected['error']['code']);
            self::assertSame($expected['error']['code'], $fatal->code, $fatal->message);
            return;
        }
        self::assertNull($fatal, null === $fatal ? '' : $fatal->code . ': ' . $fatal->message);
        self::assertSame(JsonValue::encode($expected['records']), JsonValue::encode($read));

        if ($reader instanceof XlsxReader) {
            self::assertSame($expected['columns'], $reader->columns());
            self::assertSame($expected['warnings'], $reader->warnings());
        } elseif (array_key_exists('columns', $expected)) {
            self::assertInstanceOf(CsvReader::class, $reader);
            self::assertSame($expected['columns'], $reader->header($file, []));
        }
    }
}
