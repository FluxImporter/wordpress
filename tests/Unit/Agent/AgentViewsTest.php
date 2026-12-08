<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Agent;

use FluxImporter\Agent\AgentViews;
use FluxImporter\Jobs\RecordRow;
use PHPUnit\Framework\TestCase;

/**
 * Parity slice 14 (spec D12-D15): the job, step and record summaries, EmDash's `summaries.ts`.
 */
final class AgentViewsTest extends TestCase
{
    private const NOW = 1_800_000_000.0;

    public function test_next_says_what_to_do(): void
    {
        $row = ['leaseHolder' => null, 'leaseExpires' => null, 'stats' => []];

        self::assertSame('done', AgentViews::step(self::view(['status' => 'completed']), $row, self::NOW)['next']);
        foreach (['paused', 'failed', 'cancelled'] as $status) {
            self::assertSame('stopped', AgentViews::step(self::view(['status' => $status]), $row, self::NOW)['next']);
        }
        self::assertSame('next_batch', AgentViews::step(self::view(), $row, self::NOW)['next']);
        self::assertSame(
            'not_agent',
            AgentViews::job(self::view(['origin' => 'wizard']), $row, null, self::NOW)['next'],
        );
    }

    public function test_a_held_lease_is_a_wait_of_one_to_thirty_seconds(): void
    {
        $held = static fn (float $seconds): array => [
            'leaseHolder' => 'abc',
            'leaseExpires' => (int) (self::NOW + $seconds),
            'stats' => [],
        ];

        $step = AgentViews::step(self::view(), $held(12), self::NOW);
        self::assertSame('wait', $step['next']);
        self::assertSame(12000, $step['retryAfterMs']);
        self::assertSame(gmdate('Y-m-d\TH:i:s.000\Z', (int) self::NOW + 12), $step['busyUntil']);
        self::assertSame(30000, AgentViews::step(self::view(), $held(55), self::NOW)['retryAfterMs']);
        // An expired lease is no wait.
        self::assertSame('next_batch', AgentViews::step(self::view(), $held(-1), self::NOW)['next']);
    }

    public function test_the_job_summary_copies_fields_by_name_and_hides_internal_errors(): void
    {
        $view = self::view([
            'status' => 'failed',
            'dryRun' => true,
            'error' => ['code' => 'internal', 'message' => 'PDO said /var/www/html/wp-content/x failed'],
            'warnings' => array_map(static fn (int $i): string => 'warning ' . $i, range(1, 12)),
            'path' => '/var/www/html/wp-content/uploads/flux-importer/staged/x',
        ]);
        $row = ['leaseHolder' => null, 'leaseExpires' => null, 'stats' => ['missingLimit' => false]];
        $target = ['entity' => 'post', 'postType' => 'book'];

        $job = AgentViews::job($view, $row, $target, self::NOW);

        self::assertSame(7, $job['id']);
        self::assertSame('book', $job['collection']);
        self::assertSame($target, $job['target']);
        self::assertSame('t1', $job['templateId']);
        self::assertSame(3, $job['templateRevision']);
        self::assertFalse($job['missing']);
        self::assertSame(['code' => 'internal', 'message' => AgentViews::INTERNAL_JOB_MESSAGE], $job['error']);
        self::assertCount(10, $job['warnings']);
        self::assertSame(12, $job['warningCount']);
        self::assertSame('stopped', $job['next']);
        self::assertArrayNotHasKey('path', $job);
        self::assertArrayNotHasKey('dryRunOf', $job);
        self::assertSame(
            ['created', 'updated', 'unchanged', 'locked', 'conflict', 'failed', 'filtered', 'reverted', 'removed'],
            array_keys($job['counters']),
        );
    }

    public function test_a_rollback_counts_its_rows_and_its_records_name_fields_only(): void
    {
        $view = self::view(['kind' => 'rollback', 'counters' => ['reverted' => 3, 'conflict' => 1], 'read' => 99]);
        $row = ['leaseHolder' => null, 'leaseExpires' => null, 'stats' => []];

        self::assertSame(4, AgentViews::job($view, $row, null, self::NOW)['processed']);
        $record = AgentViews::record(
            new RecordRow('reverted', 'k1', 5, 'delete', [['field' => 'post_title', 'before' => 'a', 'after' => 'b']]),
            'rollback',
        );
        self::assertSame([['field' => 'post_title']], $record['changes']);
    }

    public function test_a_record_previews_values_and_cuts_lists(): void
    {
        $changes = array_map(
            static fn (int $i): array => ['field' => 'meta:f' . $i, 'before' => null, 'after' => str_repeat('x', 500)],
            range(1, 25),
        );
        $errors = array_map(static fn (int $i): array => ['code' => 'bad', 'message' => 'm' . $i], range(1, 7));
        $errors[0] = ['field' => 'post_title', 'code' => 'internal', 'message' => 'Fatal in /srv/secret.php'];

        $record = AgentViews::record(
            new RecordRow('planned', 'sku-1', null, 'create', $changes, $errors, [['code' => 'w', 'message' => 'w']], 4),
            'import',
        );

        self::assertSame(4, $record['seq']);
        self::assertSame('create', $record['action']);
        self::assertNull($record['entryId']);
        self::assertCount(20, $record['changes']);
        self::assertSame(25, $record['changeCount']);
        self::assertSame(200, mb_strlen($record['changes'][0]['value']) - 1);
        self::assertStringEndsWith('…', $record['changes'][0]['value']);
        self::assertCount(5, $record['errors']);
        self::assertSame(7, $record['errorCount']);
        self::assertSame(
            ['field' => 'post_title', 'code' => 'internal', 'message' => AgentViews::INTERNAL_RECORD_MESSAGE],
            $record['errors'][0],
        );
        self::assertSame(1, $record['warningCount']);
    }

    public function test_staged_names_and_site_paths_are_redacted(): void
    {
        $id = str_repeat('a1', 16);

        self::assertSame('read [staged file] and [staged file]', AgentViews::redact('read ' . $id . ' and ' . $id . '.part'));
        if (defined('ABSPATH')) {
            self::assertSame('[site]/wp-config.php', AgentViews::redact(rtrim((string) ABSPATH, '/') . '/wp-config.php'));
        }
        self::assertSame(str_repeat('é', 300) . '…', AgentViews::shown(str_repeat('é', 301)));
        // An uploads folder outside ABSPATH and the content folder (review M6).
        $GLOBALS['wp_test_uploads_base'] = '/srv/moved-uploads';
        self::assertSame('read [site]/flux-importer/x.csv', AgentViews::redact('read /srv/moved-uploads/flux-importer/x.csv'));
    }

    public function test_the_step_reply_gives_a_total_once_known(): void
    {
        $row = ['leaseHolder' => null, 'leaseExpires' => null, 'stats' => []];

        self::assertArrayNotHasKey('total', AgentViews::step(self::view(['recordTotal' => null]), $row, self::NOW));
        self::assertSame(40, AgentViews::step(self::view(['recordTotal' => 40]), $row, self::NOW)['total']);
        self::assertSame(
            5,
            AgentViews::step(self::view(['status' => 'completed', 'recordTotal' => null, 'read' => 5]), $row, self::NOW)['total'],
        );
    }

    /**
     * A job as `JobRunner::get()` shows it.
     *
     * @param  array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function view(array $fields = []): array
    {
        return $fields + [
            'id' => 7,
            'kind' => 'import',
            'status' => 'running',
            'dryRun' => false,
            'dryRunOf' => null,
            'startedAs' => null,
            'templateId' => 't1',
            'templateRevision' => 3,
            'origin' => 'agent',
            'publish' => true,
            'counters' => [],
            'recordTotal' => null,
            'read' => 2,
            'warnings' => [],
            'error' => null,
            'rolledBackBy' => null,
            'rollbackOf' => null,
            'missing' => null,
            'createdAt' => '2026-12-08T10:00:00.000Z',
            'updatedAt' => '2026-12-08T10:00:01.000Z',
        ];
    }
}
