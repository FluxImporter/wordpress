<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Readers;

use Generator;

/**
 * JSON (EmDash's `jsonReader`): the elements of the top-level array, or of the array at the dot path
 * `source.records`, each one record of any JSON value.
 */
final class JsonReader implements ReaderInterface
{
    /** @var array{offset: int, seq: int} */
    private array $position = ['offset' => 0, 'seq' => 0];

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $options
     * @return Generator<int, mixed>
     */
    public function records(string $path, array $source, array $options): Generator
    {
        [$start, $seq] = CsvReader::start($options);
        $this->position = ['offset' => $start, 'seq' => $seq];
        $records = $source['records'] ?? null;
        $scanner = new JsonScanner(is_string($records) && '' !== $records ? explode('.', $records) : [], $start, $seq);
        try {
            $end = $start;
            foreach (ByteSource::chunks($path, true, $start) as $offset => $bytes) {
                try {
                    $scanner->feed($bytes, $offset);
                } finally {
                    foreach ($scanner->drain() as $record) {
                        $seq = $record['seq'] + 1;
                        $this->position = ['offset' => $record['end'], 'seq' => $seq];
                        yield $record['seq'] => self::value($record);
                    }
                }
                $end = $offset + strlen($bytes);
                if ($scanner->done()) {
                    return;
                }
            }
            $scanner->finish($end);
            foreach ($scanner->drain() as $record) {
                $seq = $record['seq'] + 1;
                $this->position = ['offset' => $record['end'], 'seq' => $seq];
                yield $record['seq'] => self::value($record);
            }
        } catch (SourceError $e) {
            yield $seq => new ReaderError($seq, $e->sourceCode, $e->getMessage(), true);
        }
    }

    public function position(): array
    {
        return $this->position;
    }

    /**
     * @param array{seq: int, end?: int, value?: mixed, error?: array{code: string, message: string}} $record
     */
    public static function value(array $record): mixed
    {
        if (isset($record['error'])) {
            return new ReaderError($record['seq'], $record['error']['code'], $record['error']['message'], false);
        }

        return $record['value'] ?? null;
    }
}
