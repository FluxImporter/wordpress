<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

/**
 * One record's row (spec J2; EmDash's `RecordRow`): its status (`RecordStatus`), its key, the entity it wrote or would
 * write, the action (`create`, `update`, `unchanged`; a rollback's `delete`, `restore`, `recover`), the changes, and
 * what went wrong or is worth knowing. A rollback's rows are keyed by journal row id.
 */
final class RecordRow
{
    public const WRITING = 'writing';
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const UNCHANGED = 'unchanged';
    public const FAILED = 'failed';
    public const FILTERED = 'filtered';
    public const PLANNED = 'planned';

    /** A rollback's row (parity slice 7, spec R9): the entity was deleted, restored or brought back. */
    public const REVERTED = 'reverted';

    /** A rollback's row: the entity changed since the import wrote it, so it is kept. */
    public const CONFLICT = 'conflict';

    /** A rollback's row: another user holds the post's edit lock, so it is kept. */
    public const LOCKED = 'locked';

    /** The missing phase's row (parity slice 8, spec M15): the post was moved to the Trash or unpublished. */
    public const REMOVED = 'removed';

    /** The statuses a row keeps once its record is done. */
    public const FINAL = [
        self::CREATED, self::UPDATED, self::UNCHANGED, self::FAILED, self::FILTERED, self::PLANNED, self::REVERTED,
        self::CONFLICT, self::LOCKED, self::REMOVED,
    ];

    /** A rollback row's actions (spec R9), and the `undo` count each adds to. */
    public const UNDO = ['delete' => 'deleted', 'restore' => 'restored', 'recover' => 'recovered'];

    /** A row keeps at most this many errors and warnings (EmDash's `MAX_RECORD_ERRORS`, `MAX_RECORD_WARNINGS`). */
    public const MAX_ERRORS = 50;
    public const MAX_WARNINGS = 20;

    /** A row's message keeps at most this many characters (EmDash's `MAX_RECORD_MESSAGE_LENGTH`). */
    public const MAX_MESSAGE_LENGTH = 1000;

    /**
     * A change's `before` or `after` keeps at most this many bytes of its text (WordPress only: EmDash keeps them
     * whole), so a row stays well under MySQL's `max_allowed_packet`.
     */
    public const MAX_CHANGE_BYTES = 65536;

    /**
     * `$writeAfter` is kept on a `writing` row that creates a user or term: the highest id of its table when the write
     * began, so a repair adopts only an entity created after it (`RecordWriter::adopt`). `$writeAt` is when the row was
     * last saved, read back (a `writing` row is saved as its write begins), in Unix seconds.
     *
     * @param list<array{field: string, before: mixed, after: mixed}>    $changes
     * @param list<array{field?: string, code: string, message: string}> $errors
     * @param list<array{field?: string, code: string, message: string}> $warnings
     */
    public function __construct(
        public string $status,
        public ?string $sourceKey = null,
        public ?int $entityId = null,
        public ?string $action = null,
        public array $changes = [],
        public array $errors = [],
        public array $warnings = [],
        public int $seq = 0,
        public ?int $writeAfter = null,
        public ?int $writeAt = null
    ) {
    }

    /**
     * The counter the row counts toward: its status, or a planned row's action (EmDash).
     */
    public function counter(): ?string
    {
        if (self::PLANNED === $this->status) {
            return match ($this->action) {
                'create' => 'created',
                'update' => 'updated',
                'unchanged' => 'unchanged',
                'delete', 'restore', 'recover' => 'reverted',
                'trash', 'unpublish' => 'removed',
                default => null,
            };
        }

        return in_array($this->status, self::FINAL, true) ? $this->status : null;
    }

    /**
     * The row as the routes show it.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'seq' => $this->seq,
            'status' => $this->status,
            'sourceKey' => $this->sourceKey,
            'entityId' => $this->entityId,
            'action' => $this->action,
            'changes' => $this->changes,
            'errors' => $this->errors,
            'warnings' => $this->warnings,
        ];
    }
}
