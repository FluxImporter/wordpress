<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

final class DetectorRegistry
{
    private static ?self $instance = null;

    private function __construct()
    {
    }

    public static function getInstance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function reset(): void
    {
        self::$instance = null;
    }

    /**
     * @return array<string, class-string>
     */
    public function getDetectors(): array
    {
        $default = [
            'api'  => ApiRecordDetector::class,
            'file' => FileRecordDetector::class,
            'xml'  => XmlRecordDetector::class,
            'csv'  => CsvRecordDetector::class,
        ];
        /** @var array<string, class-string> $filtered */
        $filtered = apply_filters('flux_importer/detectors', $default);
        return $filtered;
    }

    public function has(string $type): bool
    {
        return isset($this->getDetectors()[$type]);
    }
}
