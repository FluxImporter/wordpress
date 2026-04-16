<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Xml;

use FluxImporter\Api\Services\XmlProcessor;
use FluxImporter\Sources\SourceInterface;
use FluxImporter\Utils\FilesystemReader;

final class XmlSource implements SourceInterface
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config,
        private readonly XmlProcessor $processor = new XmlProcessor(),
        private readonly FilesystemReader $reader = new FilesystemReader()
    ) {
    }

    /**
     * Fetch records from the XML file.
     *
     * @return list<array<array-key, mixed>>
     *
     * @throws \RuntimeException When the file cannot be read.
     * @throws \FluxImporter\Core\Exceptions\XmlProcessorException When the XML content is malformed.
     */
    public function fetch(): array
    {
        if (! $this->validate()) {
            return [];
        }

        $xml = $this->reader->read((string) $this->config['path']);
        $xpath = (string) ($this->config['recordPath'] ?? $this->config['element_path'] ?? '/*/*');
        return $this->processor->extract($xml, $xpath);
    }

    /**
     * True when the source is configured well enough to fetch.
     */
    public function validate(): bool
    {
        return isset($this->config['path']) && '' !== $this->config['path'];
    }

    /**
     * Source-specific metadata (record count, detected fields, etc.).
     *
     * @return array<string, mixed>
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
}
