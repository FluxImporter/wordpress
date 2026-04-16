<?php

declare(strict_types=1);

namespace FluxImporter\Sources\File;

use FluxImporter\Api\Services\JsonProcessor;
use FluxImporter\Api\Services\XmlProcessor;
use FluxImporter\Sources\Csv\CsvSource;
use FluxImporter\Sources\SourceInterface;
use FluxImporter\Utils\FilesystemReader;

final class FileSource implements SourceInterface
{
    private const SUPPORTED = ['json', 'xml', 'csv'];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config,
        private readonly JsonProcessor $json = new JsonProcessor(),
        private readonly XmlProcessor $xml = new XmlProcessor(),
        private readonly FilesystemReader $reader = new FilesystemReader()
    ) {
    }

    /**
     * @return list<array<array-key, mixed>>
     *
     * @throws \JsonException When the file contains invalid JSON.
     * @throws \FluxImporter\Core\Exceptions\XmlProcessorException When the file contains malformed XML.
     */
    public function fetch(): array
    {
        if (! $this->validate()) {
            return [];
        }

        $type = (string) $this->config['file_type'];

        return match ($type) {
            'json' => $this->fetchJson(),
            'xml'  => $this->xml->extract(
                $this->reader->read((string) $this->config['path']),
                (string) ($this->config['recordPath'] ?? $this->config['element_path'] ?? '/*/*'),
            ),
            'csv'  => (new CsvSource($this->config, $this->reader))->fetch(),
            default => [],
        };
    }

    public function validate(): bool
    {
        if (! isset($this->config['path']) || '' === $this->config['path']) {
            return false;
        }
        $type = (string) ($this->config['file_type'] ?? '');
        return in_array($type, self::SUPPORTED, true);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws \JsonException When the file contains invalid JSON.
     * @throws \FluxImporter\Core\Exceptions\XmlProcessorException When the file contains malformed XML.
     */
    public function getMetadata(): array
    {
        $records = $this->fetch();
        $fields = [] === $records ? [] : array_keys($records[0]);
        return [
            'count'  => count($records),
            'fields' => array_map('strval', $fields),
        ];
    }

    /**
     * @return list<array<array-key, mixed>>
     *
     * @throws \JsonException When the file contains invalid JSON.
     */
    private function fetchJson(): array
    {
        $raw = $this->reader->read((string) $this->config['path']);
        $decoded = $this->json->decode($raw);
        $path = (string) ($this->config['dataPath'] ?? $this->config['data_path'] ?? '');
        return $this->json->extract($decoded, $path);
    }
}
