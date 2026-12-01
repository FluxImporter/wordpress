<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Readers;

use Generator;

/**
 * Reads the records of a source file as EmDash's readers do (the Source formats page, template-format.md §1).
 */
interface ReaderInterface
{
    /**
     * Each record keyed by its `seq` (from 0): its value in `JsonValue::decode` form (any JSON value for JSON and
     * JSON Lines, a column map for CSV, an object for XML), or a ReaderError. A fatal error is the last thing yielded.
     *
     * @param array<string, mixed> $source  The template's `source` block (`format`, `records`).
     * @param array<string, mixed> $options Source settings that are not template keys: `delimiter` for CSV (P13).
     * @return Generator<int, mixed>
     */
    public function records(string $path, array $source, array $options): Generator;
}
