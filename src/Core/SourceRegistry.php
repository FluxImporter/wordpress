<?php

declare(strict_types=1);

namespace FluxImporter\Core;

final class SourceRegistry
{
    private static ?SourceRegistry $instance = null;

    public static function getInstance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getSources(): array
    {
        $defaults = [
            'api' => [
                'type'        => 'api',
                'label'       => __('REST API', 'flux-importer'),
                'icon'        => 'link',
                'description' => __('Connect to any REST API', 'flux-importer'),
                'component'   => 'ApiSourceConfig',
                'group'       => __('Default Sources', 'flux-importer'),
            ],
            'file' => [
                'type'        => 'file',
                'label'       => __('File Upload', 'flux-importer'),
                'icon'        => 'upload',
                'description' => __('Upload a JSON, XML, or CSV file', 'flux-importer'),
                'component'   => 'FileSourceConfig',
                'group'       => __('Default Sources', 'flux-importer'),
            ],
            'xml' => [
                'type'        => 'xml',
                'label'       => __('XML File', 'flux-importer'),
                'icon'        => 'media-code',
                'description' => __('XML file with XPath record selection', 'flux-importer'),
                'component'   => 'XmlSourceConfig',
                'group'       => __('Default Sources', 'flux-importer'),
            ],
            'csv' => [
                'type'        => 'csv',
                'label'       => __('CSV File', 'flux-importer'),
                'icon'        => 'media-spreadsheet',
                'description' => __('CSV file with optional header row', 'flux-importer'),
                'component'   => 'CsvSourceConfig',
                'group'       => __('Default Sources', 'flux-importer'),
            ],
        ];

        /** @var array<string, array<string, mixed>> $merged */
        $merged = apply_filters('flux_importer_import_sources', $defaults);
        return $merged;
    }

    public static function reset(): void
    {
        self::$instance = null;
    }

    public function has(string $type): bool
    {
        return isset($this->getSources()[$type]);
    }
}
