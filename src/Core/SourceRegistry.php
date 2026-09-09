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
     * The source types the wizard offers. XML and CSV are file formats, not source
     * types: FileSource reads all three, so they are reached through 'file'. Every
     * entry must name a config component the wizard actually ships.
     *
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
