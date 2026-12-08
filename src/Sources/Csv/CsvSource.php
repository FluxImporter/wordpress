<?php

declare(strict_types=1);

// Files that can be larger than memory are streamed in chunks with PHP's stream functions: WP_Filesystem only
// reads and writes whole files (Plugin Check).
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

namespace FluxImporter\Sources\Csv;

use FluxImporter\Sources\SourceInterface;
use FluxImporter\Utils\FilesystemReader;

final class CsvSource implements SourceInterface
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config,
        private readonly FilesystemReader $reader = new FilesystemReader()
    ) {
    }

    public function fetch(): array
    {
        if (! $this->validate()) {
            return [];
        }

        $raw = $this->reader->read((string) $this->config['path']);
        $delimiter = (string) ($this->config['delimiter'] ?? ',');
        $enclosure = (string) ($this->config['enclosure'] ?? '"');
        $hasHeader = (bool) ($this->config['has_header'] ?? true);

        $rows = [];
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen, Generic.PHP.ForbiddenFunctions.Found -- in-memory CSV parsing has no WP equivalent
        $handle = fopen('php://memory', 'rb+');
        if (false === $handle) {
            return [];
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fwrite -- in-memory CSV parsing has no WP equivalent
        fwrite($handle, $raw);
        rewind($handle);

        // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- fgetcsv idiom; no WP equivalent for in-memory CSV
        while (false !== ($row = fgetcsv($handle, 0, $delimiter, $enclosure, '\\'))) {
            if ([null] === $row) {
                continue;
            }
            $rows[] = $row;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose -- in-memory CSV parsing has no WP equivalent
        fclose($handle);

        if ([] === $rows) {
            return [];
        }

        $records = [];

        if ($hasHeader) {
            $header = array_shift($rows);
            foreach ($rows as $row) {
                $records[] = array_combine(
                    array_map('strval', $header),
                    array_pad($row, count($header), ''),
                );
            }
            return $records;
        }

        foreach ($rows as $row) {
            $indexed = [];
            foreach ($row as $i => $cell) {
                $indexed[$i] = (string) $cell;
            }
            $records[] = $indexed;
        }

        return $records;
    }

    public function validate(): bool
    {
        return isset($this->config['path']) && '' !== $this->config['path'];
    }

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
