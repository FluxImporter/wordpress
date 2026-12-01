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
     * `startOffset` and `startSeq` resume a read (spec J5, EmDash's `read(stream, {startOffset, startSeq})`): from a
     * `position()` the reader gave, the records that followed it, numbered on from `startSeq`.
     *
     * @param array<string, mixed> $source  The template's `source` block (`format`, `records`).
     * @param array<string, mixed> $options Source settings that are not template keys: `delimiter` for CSV (P13);
     *                                      `startOffset` and `startSeq` to resume.
     * @return Generator<int, mixed>
     */
    public function records(string $path, array $source, array $options): Generator;

    /**
     * Where the last record yielded ends: the byte just past it, and the next record's `seq`. A read started there
     * resumes after it. Before any record, where the read started.
     *
     * @return array{offset: int, seq: int}
     */
    public function position(): array;
}
