<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

use FluxImporter\Utils\FilesystemReader;
use Throwable;

final class FileRecordDetector implements RecordPathDetectorInterface
{
    public function __construct(
        private readonly XmlRecordDetector $xml,
        private readonly JsonRecordDetector $json,
        private readonly CsvRecordDetector $csv,
        private readonly FilesystemReader $reader
    ) {
    }

    /**
     * @param  array<string, mixed> $config Expects `file_type` and `path`.
     * @return list<array{path: string, sample_count: int, sample_keys: list<string>}>
     */
    public function detect(array $config): array
    {
        $type = strtolower((string) ($config['file_type'] ?? ''));

        return match ($type) {
            'xml'  => $this->xml->detect($config),
            'json' => $this->json->detect($this->withBody($config)),
            'csv'  => $this->csv->detect($config),
            default => [],
        };
    }

    /**
     * @param  array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function withBody(array $config): array
    {
        $path = (string) ($config['path'] ?? '');
        if ('' === $path) {
            return $config;
        }
        try {
            $config['body'] = $this->reader->read($path);
        } catch (Throwable) {
            $config['body'] = '';
        }
        return $config;
    }
}
