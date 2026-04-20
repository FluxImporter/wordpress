<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

interface RecordPathDetectorInterface
{
    /**
     * @param  array<string, mixed> $config Source config (after FileResolver::resolve).
     * @return list<array{path: string, sample_count: int, sample_keys: list<string>}>
     */
    public function detect(array $config): array;
}
