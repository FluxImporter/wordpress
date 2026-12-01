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
    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $options
     * @return Generator<int, mixed>
     */
    public function records(string $path, array $source, array $options): Generator
    {
        unset($options);
        $records = $source['records'] ?? null;
        $scanner = new JsonScanner(is_string($records) && '' !== $records ? explode('.', $records) : []);
        $seq = 0;
        try {
            $end = 0;
            foreach (ByteSource::chunks($path) as $offset => $bytes) {
                try {
                    $scanner->feed($bytes, $offset);
                } finally {
                    foreach ($scanner->drain() as $record) {
                        $seq = $record['seq'] + 1;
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
                yield $record['seq'] => self::value($record);
            }
        } catch (SourceError $e) {
            yield $seq => new ReaderError($seq, $e->sourceCode, $e->getMessage(), true);
        }
    }

    /**
     * @param array{seq: int, value?: mixed, error?: array{code: string, message: string}} $record
     */
    public static function value(array $record): mixed
    {
        if (isset($record['error'])) {
            return new ReaderError($record['seq'], $record['error']['code'], $record['error']['message'], false);
        }

        return $record['value'] ?? null;
    }
}
