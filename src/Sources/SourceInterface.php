<?php

declare(strict_types=1);

namespace FluxImporter\Sources;

interface SourceInterface
{
    /**
     * Fetch records from the source.
     *
     * @return list<array<array-key, mixed>>
     */
    public function fetch(): array;

    /**
     * True when the source is configured well enough to fetch.
     */
    public function validate(): bool;

    /**
     * Source-specific metadata (record count, detected fields, etc.).
     *
     * @return array<string, mixed>
     */
    public function getMetadata(): array;
}
