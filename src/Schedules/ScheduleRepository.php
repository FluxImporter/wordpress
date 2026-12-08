<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

use FluxImporter\Core\Uuid;
use FluxImporter\Jobs\MinRecords;
use FluxImporter\Notifications\NotifySetting;
use wpdb;

/**
 * Schedules (`fluximporter_schedules`, spec C1, C2): EmDash's `ScheduleRow` (`plugin/schedules.ts:71-110`) without
 * the fields later slices add, plus `lastImport` (C8).
 *
 * A row reads as `{id, name, templateId, templateRevision, sourceId, sourcePin, cron, publish, enabled, pause, due,
 * current, lastLaunch, lastImport, missing, minRecords, notify, triggerTokenHash, lastTriggerAt, launchFailures,
 * armedBy, nextRunAt, revision, version, createdAt, updatedAt, createdBy, updatedBy}`; times are ISO 8601 in UTC.
 * `triggerTokenHash` is the SHA-256 (hex) of the push trigger's token, never shown (WordPress Task 29). `revision`
 * is the route revision; `version` is what every write compares, so a tick's write never makes a route's revision
 * stale.
 */
final class ScheduleRepository
{
    public const TABLE_SUFFIX = 'fluximporter_schedules';

    public const NAME_MAX = 100;

    /** Patch keys written as JSON, by column. */
    private const JSON = [
        'pause'      => 'pause',
        'due'        => 'due',
        'current'    => 'launch',
        'lastLaunch' => 'last_launch',
        'lastImport' => 'last_import',
        // Parity slice 8 (Ruling 37): false, "template" or {maxPercent}; null when none is set.
        'missing'    => 'missing',
        // WordPress Task 27: {recipients, summary}; null when no one is emailed.
        'notify'     => 'notify',
    ];

    private const TEXT = [
        'name'       => 'name',
        'templateId' => 'template_id',
        'sourceId'   => 'source_id',
        'sourcePin'  => 'source_pin',
        'cron'       => 'cron',
    ];

    private const INTS = [
        'templateRevision' => 'template_revision',
        'launchFailures'   => 'launch_failures',
        'armedBy'          => 'armed_by',
        'revision'         => 'revision',
        'createdBy'        => 'created_by',
        'updatedBy'        => 'updated_by',
    ];

    private const BOOLS = ['publish' => 'publish', 'enabled' => 'enabled'];

    private const TIMES = [
        'nextRunAt'     => 'next_run_at',
        'updatedAt'     => 'updated_at',
        // WordPress Task 29: when the push trigger was last accepted; null when never.
        'lastTriggerAt' => 'last_trigger_at',
    ];

    /** A stored trigger hash: the SHA-256 of the token, in lower-case hex. */
    private const HASH = '/^[0-9a-f]{64}$/D';

    public function __construct(private readonly wpdb $wpdb)
    {
    }

    /**
     * Saves a new schedule and returns its row; null when the name is taken or the insert fails.
     *
     * @param  array<string, mixed> $fields The row's fields (camelCase), without `id`, the counters and the times.
     * @return array<string, mixed>|null
     */
    public function create(array $fields): ?array
    {
        if (null !== $this->findByName((string) $fields['name'])) {
            return null;
        }
        $id = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');
        $row = self::columns($fields + [
            'pause'          => null,
            'due'            => null,
            'current'        => null,
            'lastLaunch'     => null,
            'lastImport'     => null,
            'launchFailures' => 0,
            'revision'       => 1,
            'updatedBy'      => $fields['createdBy'] ?? 0,
        ]);
        $inserted = $this->wpdb->insert($this->table(), [
            'id'         => $id,
            'version'    => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ] + $row);

        return false === $inserted ? null : $this->find($id);
    }

    /**
     * @phpstan-impure
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        $table = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = $this->wpdb->prepare("SELECT * FROM {$table} WHERE id = %s", $id); // @phpstan-ignore argument.type
        $row = $this->wpdb->get_row($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        return is_array($row) ? self::decode($row) : null;
    }

    /**
     * The row named exactly `$name`.
     *
     * @phpstan-impure
     * @return array<string, mixed>|null
     */
    public function findByName(string $name): ?array
    {
        foreach ($this->where('name', $name) as $row) {
            // The column's collation ignores case; names are unique as written.
            if ($name === $row['name']) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Every schedule, oldest first (a site has at most `Scheduler::MAX_SCHEDULES`).
     *
     * @phpstan-impure
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $table = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is safe prefix+constant
        $rows = $this->wpdb->get_results("SELECT * FROM {$table} ORDER BY created_at ASC, id ASC", ARRAY_A);

        return array_values(array_map(
            static fn (array $row): array => self::decode($row),
            array_filter(is_array($rows) ? $rows : [], 'is_array'),
        ));
    }

    /**
     * @phpstan-impure
     */
    public function count(): int
    {
        return count($this->all());
    }

    /**
     * The schedules that run the source.
     *
     * @phpstan-impure
     * @return list<array<string, mixed>>
     */
    public function usingSource(string $sourceId): array
    {
        return $this->where('source_id', $sourceId);
    }

    /**
     * The schedules that run the template, whatever revision they pin.
     *
     * @phpstan-impure
     * @return list<array<string, mixed>>
     */
    public function usingTemplate(string $templateId): array
    {
        return $this->where('template_id', $templateId);
    }

    /**
     * Compare-and-set on `version`: applies `$patch` (camelCase fields; null clears a JSON or time field) when the
     * stored version is `$version`, and returns the row with the next version; null when the row is gone or another
     * write got there first. `revision` and `updatedAt` change only when the patch names them.
     *
     * @param  string               $id      The schedule.
     * @param  int                  $version The version read.
     * @param  array<string, mixed> $patch
     * @return array<string, mixed>|null
     */
    public function write(string $id, int $version, array $patch): ?array
    {
        $set = self::columns($patch);
        $set['version'] = $version + 1;
        $updated = $this->wpdb->update($this->table(), $set, ['id' => $id, 'version' => $version]);

        return 1 === $updated ? $this->find($id) : null;
    }

    public function delete(string $id, int $version): bool
    {
        return 1 === $this->wpdb->delete($this->table(), ['id' => $id, 'version' => $version], ['%s', '%d']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function where(string $column, string $value): array
    {
        $t = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names are constants
        $sql = $this->wpdb->prepare("SELECT * FROM {$t} WHERE {$column} = %s", $value); // @phpstan-ignore argument.type
        $rows = $this->wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        return array_values(array_map(
            static fn (array $row): array => self::decode($row),
            array_filter(is_array($rows) ? $rows : [], 'is_array'),
        ));
    }

    /**
     * The columns for camelCase fields.
     *
     * @param  array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function columns(array $fields): array
    {
        $set = [];
        foreach (self::TEXT as $key => $column) {
            if (array_key_exists($key, $fields)) {
                $set[$column] = (string) $fields[$key];
            }
        }
        foreach (self::INTS as $key => $column) {
            if (array_key_exists($key, $fields)) {
                $set[$column] = (int) $fields[$key];
            }
        }
        if (array_key_exists('minRecords', $fields)) {
            // WordPress Task 26: null when none is set.
            $set['min_records'] = MinRecords::of($fields['minRecords']);
        }
        foreach (self::BOOLS as $key => $column) {
            if (array_key_exists($key, $fields)) {
                $set[$column] = true === $fields[$key] ? 1 : 0;
            }
        }
        foreach (self::JSON as $key => $column) {
            if (array_key_exists($key, $fields)) {
                $set[$column] = null === $fields[$key] ? null : (string) wp_json_encode($fields[$key]);
            }
        }
        if (array_key_exists('triggerTokenHash', $fields)) {
            // WordPress Task 29: null removes the trigger; anything but a hash is never stored.
            $hash = $fields['triggerTokenHash'];
            $set['trigger_token_hash'] = is_string($hash) && 1 === preg_match(self::HASH, $hash) ? $hash : null;
        }
        foreach (self::TIMES as $key => $column) {
            if (array_key_exists($key, $fields)) {
                $time = is_string($fields[$key]) ? strtotime($fields[$key]) : false;
                $set[$column] = false === $time ? null : gmdate('Y-m-d H:i:s', $time);
            }
        }

        return $set;
    }

    /**
     * @param  array<mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $json = static function (mixed $text): ?array {
            $value = is_string($text) && '' !== $text ? json_decode($text, true) : null;
            return is_array($value) ? $value : null;
        };
        $time = static function (mixed $text): ?string {
            $at = is_string($text) && '' !== $text ? strtotime($text . ' UTC') : false;
            return false === $at ? null : gmdate('Y-m-d\TH:i:s.000\Z', $at);
        };

        return [
            'id'               => (string) ($row['id'] ?? ''),
            'name'             => (string) ($row['name'] ?? ''),
            'templateId'       => (string) ($row['template_id'] ?? ''),
            'templateRevision' => (int) ($row['template_revision'] ?? 0),
            'sourceId'         => (string) ($row['source_id'] ?? ''),
            'sourcePin'        => (string) ($row['source_pin'] ?? ''),
            'cron'             => (string) ($row['cron'] ?? ''),
            'publish'          => 1 === (int) ($row['publish'] ?? 1),
            'enabled'          => 1 === (int) ($row['enabled'] ?? 0),
            'pause'            => $json($row['pause'] ?? null),
            'due'              => $json($row['due'] ?? null),
            'current'          => $json($row['launch'] ?? null),
            'lastLaunch'       => $json($row['last_launch'] ?? null),
            'lastImport'       => $json($row['last_import'] ?? null),
            'missing'          => self::missing($row['missing'] ?? null),
            'minRecords'       => self::minRecords($row['min_records'] ?? null),
            'notify'           => NotifySetting::of($json($row['notify'] ?? null)),
            'triggerTokenHash' => self::hash($row['trigger_token_hash'] ?? null),
            'lastTriggerAt'    => $time($row['last_trigger_at'] ?? null),
            'launchFailures'   => (int) ($row['launch_failures'] ?? 0),
            'armedBy'          => (int) ($row['armed_by'] ?? 0),
            'nextRunAt'        => $time($row['next_run_at'] ?? null),
            'revision'         => (int) ($row['revision'] ?? 1),
            'version'          => (int) ($row['version'] ?? 1),
            'createdAt'        => (string) $time($row['created_at'] ?? null),
            'updatedAt'        => (string) $time($row['updated_at'] ?? null),
            'createdBy'        => (int) ($row['created_by'] ?? 0),
            'updatedBy'        => (int) ($row['updated_by'] ?? 0),
        ];
    }

    /**
     * The stored `missing` setting: false, "template" or `{maxPercent}`; null when none is set.
     *
     * @return array{maxPercent: int}|false|string|null
     */
    private static function missing(mixed $text): array|false|string|null
    {
        $value = is_string($text) && '' !== $text ? json_decode($text, true) : null;
        if (false === $value || 'template' === $value) {
            return $value;
        }

        return is_array($value) && is_int($value['maxPercent'] ?? null) ? ['maxPercent' => $value['maxPercent']] : null;
    }

    /**
     * The stored trigger hash; null when there is no trigger.
     */
    private static function hash(mixed $column): ?string
    {
        return is_string($column) && 1 === preg_match(self::HASH, $column) ? $column : null;
    }

    /**
     * The stored `minRecords` setting; null when none is set.
     */
    private static function minRecords(mixed $column): ?int
    {
        return is_numeric($column) ? MinRecords::of((int) $column) : null;
    }

    private function table(): string
    {
        return $this->wpdb->prefix . self::TABLE_SUFFIX;
    }
}
