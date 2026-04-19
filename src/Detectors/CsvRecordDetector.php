<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

final class CsvRecordDetector implements RecordPathDetectorInterface
{
    /**
     * CSV has no hierarchical record path; the UI reads `CsvSource::getMetadata()['fields']` instead.
     *
     * @param  array<string, mixed> $config
     * @return list<array{path: string, sample_count: int, sample_keys: list<string>}>
     */
    public function detect(array $config): array
    {
        return [];
    }
}
