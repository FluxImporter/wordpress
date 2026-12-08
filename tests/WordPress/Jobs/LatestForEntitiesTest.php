<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\JobCounters;
use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Plugin;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * `RecordRepository::latestForEntities()` (WordPress Task 31; EmDash's `entries/info`): each entity's newest record row
 * of a real job of that entity, in one query. Dry runs write nothing, so they never count; a term's row never answers
 * for a post with the same id.
 */
final class LatestForEntitiesTest extends TestCase
{
    private static function records(): RecordRepository
    {
        return Plugin::getInstance()->container()->get(RecordRepository::class);
    }

    /**
     * A job of a template of `$entity`; a dry run when `$dryRun`.
     *
     * @param array<string, mixed> $stats
     */
    private static function job(
        string $entity,
        bool $dryRun = false,
        string $templateId = 'latest-template',
        array $stats = [],
    ): int {
        $id = Plugin::getInstance()->container()->get(JobRepository::class)->insert([
            'kind' => 'import',
            'template_id' => $templateId,
            'template' => ['version' => 1, 'source' => ['format' => 'csv'], 'target' => ['entity' => $entity], 'key' => ['from' => 'k']],
            'origin' => 'api',
            'dry_run' => $dryRun,
            'source_kind' => 'upload',
            'source_ref' => '1',
            'format' => 'csv',
            'status' => 'completed',
            'counters' => JobCounters::of([]),
            'warnings' => [],
            'stats' => $stats,
        ]);
        self::assertGreaterThan(0, $id);

        return $id;
    }

    /**
     * A row of the job for the entity, handled at `$at` (UTC).
     */
    private static function row(int $jobId, int $seq, int $entityId, string $status, string $key, string $at): void
    {
        self::assertTrue(self::records()->put($jobId, $seq, new RecordRow($status, $key, $entityId, null)));
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'fluximporter_records',
            ['updated_at' => $at],
            ['job_id' => $jobId, 'seq' => $seq],
        );
    }

    public function test_latest_real_run_of_each_entity_in_one_query(): void
    {
        $first = self::job('post');
        $second = self::job('post');
        $dry = self::job('post', true);
        $term = self::job('term');
        $other = self::job('post', false, '');
        self::row($first, 1, 900001, 'created', 'A', '2026-12-01 08:00:00');
        self::row($second, 1, 900001, 'updated', 'A', '2026-12-02 08:00:00');
        // A newer dry run of the post, and a newer term with the post's id: neither is the post's latest import.
        self::row($dry, 1, 900001, 'planned', 'A', '2026-12-03 08:00:00');
        self::row($term, 1, 900002, 'created', 'T', '2026-12-03 08:00:00');
        self::row($other, 1, 900002, 'unchanged', 'B', '2026-12-01 09:30:00');
        // Two rows in the same second: the later job's wins.
        self::row($first, 2, 900003, 'created', 'C', '2026-12-01 08:00:00');
        self::row($second, 2, 900003, 'failed', 'C', '2026-12-01 08:00:00');

        $queries = 0;
        $count = static function (string $sql) use (&$queries): string {
            ++$queries;
            return $sql;
        };
        add_filter('query', $count);
        $found = self::records()->latestForEntities('post', [900001, 900002, 900003, 900004, 900001]);
        remove_filter('query', $count);
        self::assertSame(1, $queries);

        self::assertSame([900001, 900002, 900003], array_keys($found), 'an entity without a row is left out');
        self::assertSame(
            ['jobId' => $second, 'kind' => 'import', 'status' => 'updated', 'at' => '2026-12-02T08:00:00.000Z', 'key' => 'A'],
            array_intersect_key($found[900001], array_flip(['jobId', 'kind', 'status', 'at', 'key'])),
        );
        self::assertSame([$other, 'unchanged', ''], [$found[900002]['jobId'], $found[900002]['status'], $found[900002]['templateId']]);
        self::assertSame([$second, 'failed'], [$found[900003]['jobId'], $found[900003]['status']]);
        self::assertSame([], self::records()->latestForEntities('post', []));
        self::assertSame([900002], array_keys(self::records()->latestForEntities('term', [900002, 900001])));
    }

    public function test_the_run_that_wrote_last_is_the_latest_even_an_older_job(): void
    {
        // EmDash's entry-info.ts orders the rows by `updatedAt desc`: of two runs that overlap, the one that wrote the
        // entity last left it as it is. A long run (the older job) writes the post after a newer job did.
        $older = self::job('post');
        $newer = self::job('post');
        self::row($older, 1, 900007, 'created', 'T', '2026-12-05 10:00:00');
        self::row($newer, 1, 900007, 'updated', 'T', '2026-12-05 10:00:00');

        self::assertSame($newer, self::records()->latestForEntities('post', [900007])[900007]['jobId'], 'a tie: the later job');

        self::row($older, 2, 900007, 'updated', 'T', '2026-12-05 10:00:01');

        $found = self::records()->latestForEntities('post', [900007])[900007];
        self::assertSame([$older, 'updated'], [$found['jobId'], $found['status']], 'the older job wrote it last');
    }

    public function test_a_job_being_purged_does_not_count(): void
    {
        // EmDash `entries/info` (entry-info.ts, `found.purging === true`): retention has started deleting the newer
        // import, so the post's latest import is the one before it, and its log link never points at a going job.
        $kept = self::job('post');
        $going = self::job('post', false, 'latest-template', ['purging' => true, 'announced' => 'x']);
        self::row($kept, 1, 900011, 'created', 'P', '2026-12-01 08:00:00');
        self::row($going, 1, 900011, 'updated', 'P', '2026-12-02 08:00:00');
        self::row($going, 2, 900012, 'created', 'Q', '2026-12-02 08:00:00');
        // A stats value that only mentions the word is no mark.
        $named = self::job('post', false, 'latest-template', ['note' => '"purging":true']);
        self::row($named, 1, 900013, 'created', 'R', '2026-12-02 08:00:00');

        $found = self::records()->latestForEntities('post', [900011, 900012, 900013]);
        self::assertSame([900011, 900013], array_keys($found), 'an entity only the purging job names has none');
        self::assertSame([$kept, 'created'], [$found[900011]['jobId'], $found[900011]['status']]);
        self::assertSame($named, $found[900013]['jobId']);
    }
}
