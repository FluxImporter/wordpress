<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Importer\JobException;
use FluxImporter\Jobs\Fingerprints;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Tests\Support\XlsxBuilder;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Steps, leases and resuming (parity slice 6, spec J7, J10): a step killed mid-record resumes from the saved cursor,
 * repairs the record it was writing, and rewrites none it finished.
 */
final class JobRunnerTest extends TestCase
{
    use JobFixtures;

    /** @var list<callable(): void> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->cleanup) as $undo) {
            $undo();
        }
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function test_killed_chunk_resumes_without_rewriting_records(): void
    {
        $prefix = 'kill-' . bin2hex(random_bytes(4));
        // The step runs in another process, which sees only what is committed.
        $this->cleanup[] = $this->commitForChildren($prefix);
        $id = $this->committedJob($prefix, 10);

        // The process dies inside the third record's write, after WordPress saved the post.
        $out = self::child(sprintf(
            '$n = 0; add_action("save_post", function () use (&$n) { if (3 === ++$n) { echo "killed"; exit(1); } });'
            . ' \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\JobRunner::class)->step(%d);',
            $id,
        ));
        self::assertStringEndsWith('killed', $out);
        $job = self::jobRows()->find($id);
        self::assertSame(['running', 2, null], [$job['status'], $job['cursor']['seq'], $job['leaseHolder']], 'the cursor stands after record 2; the shutdown let go of the lease');
        $rows = self::rows($id);
        self::assertSame([RecordRow::CREATED, RecordRow::CREATED, RecordRow::WRITING], array_map(static fn (RecordRow $r): string => $r->status, $rows));

        $saved = [];
        $track = static function (int $post) use (&$saved): void {
            $saved[] = (string) get_post_meta($post, '_flux_importer_key', true);
        };
        add_action('save_post', $track);
        try {
            $job = self::runner()->runToEnd($id);
        } finally {
            remove_action('save_post', $track);
        }

        self::assertSame('completed', $job['status']);
        self::assertSame(10, $job['counters']['created'], (string) wp_json_encode($job['counters']));
        self::assertSame(0, $job['counters']['failed']);
        self::assertNotContains($prefix . '-1', $saved, 'record 1 was not written again');
        self::assertNotContains($prefix . '-2', $saved, 'record 2 was not written again');
        // Record 3's post was saved before the kill; the repair writes only what is missing, its meta (Ruling 28).
        self::assertNotContains($prefix . '-3', $saved, 'record 3\'s post is not saved again');
        for ($i = 1; $i <= 10; ++$i) {
            self::assertCount(1, self::postsFor($prefix . '-' . $i), 'one post for record ' . $i);
        }
        self::assertSame('3', get_post_meta(self::postFor($prefix . '-3')->ID, 'price', true));
        self::assertSame(
            array_fill(0, 10, RecordRow::CREATED),
            array_map(static fn (RecordRow $r): string => $r->status, self::rows($id)),
        );
    }

    public function test_a_spent_budget_ends_the_step_after_each_record_and_resumes_where_it_stopped(): void
    {
        $templateId = $this->saveTemplate('Budget');
        $dry = $this->call('POST', '/jobs', [
            'templateId' => $templateId,
            'fileId' => $this->upload("sku,name,price\nB1,Lamp,12\nB2,Clock,7\nB3,Board,3\n"),
            'dryRun' => true,
        ])->get_data();
        $statuses = [];
        do {
            $step = self::runner()->step((int) $dry['id'], 0.0);
            $statuses[] = $step->status . ($step->more ? '+' : '');
        } while ($step->more && count($statuses) < 10);

        self::assertSame(['running+', 'running+', 'running+', 'completed'], $statuses);
        self::assertSame(3, $step->counters['created']);
    }

    public function test_pause_resume_cancel_follow_the_transitions(): void
    {
        $templateId = $this->saveTemplate('Transitions');
        $id = (int) $this->call('POST', '/jobs', [
            'templateId' => $templateId,
            'fileId' => $this->upload("sku,name,price\nT1,Lamp,12\n"),
            'dryRun' => true,
        ])->get_data()['id'];

        self::assertSame('paused', $this->call('POST', '/jobs/' . $id . '/pause')->get_data()['status']);
        self::assertFalse(self::runner()->step($id)->more, 'a paused job does not step');
        $again = $this->call('POST', '/jobs/' . $id . '/pause');
        self::assertSame([409, 'invalid_transition', 'paused'], [$again->get_status(), $again->get_data()['code'], $again->get_data()['data']['jobStatus']]);
        self::assertSame('running', $this->call('POST', '/jobs/' . $id . '/resume')->get_data()['status']);
        self::assertSame('cancelled', $this->call('POST', '/jobs/' . $id . '/cancel')->get_data()['status']);
        $resume = $this->call('POST', '/jobs/' . $id . '/resume');
        self::assertSame([409, 'invalid_transition'], [$resume->get_status(), $resume->get_data()['code']]);
        self::assertSame(404, $this->call('POST', '/jobs/999999/cancel')->get_status());
    }

    public function test_the_lists_page_and_count_real_jobs_and_dry_runs_apart(): void
    {
        $templateId = $this->saveTemplate('Lists');
        $fileId = $this->upload("sku,name,price\nL1,Lamp,12\n");
        $this->import($templateId, $fileId);
        $this->dryRun($templateId, $fileId);
        $this->dryRun($templateId, $fileId);

        $dry = $this->call('GET', '/jobs?dryRun=1&limit=1')->get_data();
        self::assertCount(1, $dry['items']);
        self::assertTrue($dry['hasMore']);
        self::assertGreaterThanOrEqual(3, $dry['total']);
        $next = $this->call('GET', '/jobs?dryRun=1&limit=1&cursor=' . $dry['cursor'])->get_data();
        self::assertLessThan($dry['items'][0]['id'], $next['items'][0]['id']);
        $real = $this->call('GET', '/jobs')->get_data();
        self::assertSame([false], array_values(array_unique(array_column($real['items'], 'dryRun'))));
        self::assertSame('Lists', $real['items'][0]['templateName']);
    }

    public function test_idle_dry_runs_are_cleared_with_their_rows(): void
    {
        global $wpdb;
        $templateId = $this->saveTemplate('Idle');
        $dry = $this->dryRun($templateId, $this->upload("sku,name,price\nI1,Lamp,12\n"));
        $fresh = $this->dryRun($templateId, $this->upload("sku,name,price\nI2,Lamp,12\n"));
        $wpdb->update($wpdb->prefix . 'fluximporter_jobs', ['updated_at' => gmdate('Y-m-d H:i:s', time() - 3601)], ['id' => $dry['id']]);

        self::assertGreaterThanOrEqual(1, self::runner()->clearDryRuns());
        self::assertNull(self::jobRows()->find((int) $dry['id']));
        self::assertSame([], self::rows((int) $dry['id']));
        self::assertNotNull(self::jobRows()->find((int) $fresh['id']), 'a dry run used within the hour stays');
        self::assertSame(3600000, JobRunner::DRY_RUN_IDLE_MS);
    }

    public function test_two_creates_of_one_template_at_once_leave_one_real_job(): void
    {
        global $wpdb;
        $templateId = $this->saveTemplate('Race');
        $file = $this->tempFile("sku,name,price\nR1,Lamp,12\n");
        $refused = null;
        $rival = null;
        // The second create runs while the first is between its check and its insert.
        $race = static function (string $query) use (&$race, &$refused, &$rival, $wpdb, $templateId, $file): string {
            if (str_starts_with($query, 'INSERT INTO `' . $wpdb->prefix . 'fluximporter_jobs`')) {
                remove_filter('query', $race);
                try {
                    $rival = self::runner()->create($templateId, new JobSource(JobSource::FILE, $file), ['origin' => 'cli']);
                } catch (JobException $e) {
                    $refused = $e->errorCode;
                }
            }
            return $query;
        };
        add_filter('query', $race);
        try {
            $first = self::runner()->create($templateId, new JobSource(JobSource::FILE, $file), ['origin' => 'cli']);
        } finally {
            remove_filter('query', $race);
        }

        self::assertSame([null, 'job_in_progress'], [$rival, $refused]);
        $unfinished = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}fluximporter_jobs WHERE template_id = %s AND dry_run = 0",
            $templateId,
        ));
        self::assertSame(1, $unfinished);
        self::assertSame($first, self::runner()->active($templateId)['id'] ?? null);
    }

    public function test_starting_a_dry_run_while_a_create_of_its_template_inserts_leaves_one_real_job(): void
    {
        global $wpdb;
        $templateId = $this->saveTemplate('Start race');
        $fileId = $this->upload("sku,name,price\nS1,Lamp,12\n");
        $dry = $this->dryRun($templateId, $fileId);
        $refused = null;
        $race = static function (string $query) use (&$race, &$refused, $wpdb, $dry): string {
            if (str_starts_with($query, 'INSERT INTO `' . $wpdb->prefix . 'fluximporter_jobs`')) {
                remove_filter('query', $race);
                try {
                    self::runner()->start((int) $dry['id']);
                } catch (JobException $e) {
                    $refused = $e->errorCode;
                }
            }
            return $query;
        };
        add_filter('query', $race);
        try {
            self::runner()->create($templateId, new JobSource(JobSource::UPLOAD, (string) $fileId), ['origin' => 'cli']);
        } finally {
            remove_filter('query', $race);
        }

        self::assertSame('job_in_progress', $refused);
        self::assertNull(self::jobRows()->find((int) $dry['id'])['startedAs']);
    }

    public function test_a_failed_workbook_job_keeps_its_converted_file_so_resume_finishes_it(): void
    {
        global $wpdb;
        $templateId = $this->saveTemplate('Workbook', [
            'version' => 1,
            'source'  => ['format' => 'xlsx'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
        ]);
        $rows = '<row r="1">' . XlsxBuilder::text('A1', 'sku') . XlsxBuilder::text('B1', 'name') . '</row>'
            . '<row r="2">' . XlsxBuilder::text('A2', 'W1') . XlsxBuilder::text('B2', 'Lamp') . '</row>';
        $path = $this->tempFile(XlsxBuilder::workbook($rows));
        $id = self::runner()->create($templateId, new JobSource(JobSource::FILE, $path), ['origin' => 'cli']);
        $job = self::jobRows()->find($id);
        $snapshot = (string) $job['template'];
        $wpdb->update($wpdb->prefix . 'fluximporter_jobs', ['template' => '{'], ['id' => $id]);

        self::assertSame('failed', self::runner()->step($id)->status);
        self::assertNotNull(StagedFiles::forSite()->path((string) $job['stagedId']), 'a failed job keeps its file');

        $wpdb->update($wpdb->prefix . 'fluximporter_jobs', ['template' => $snapshot], ['id' => $id]);
        self::runner()->transition($id, 'resume');
        self::assertSame('completed', self::runner()->runToEnd($id)['status']);
        self::assertSame('Lamp', self::postFor('W1')->post_title);
        self::assertNull(StagedFiles::forSite()->path((string) $job['stagedId']), 'a completed job lets go of it');
    }

    public function test_a_dry_run_used_while_it_is_cleared_stays(): void
    {
        global $wpdb;
        $dry = $this->dryRun($this->saveTemplate('Touched'), $this->upload("sku,name,price\nU1,Lamp,12\n"));
        $jobs = $wpdb->prefix . 'fluximporter_jobs';
        $wpdb->update($jobs, ['updated_at' => gmdate('Y-m-d H:i:s', time() - 3601)], ['id' => $dry['id']]);
        // A step touches the dry run after the sweep chose it and before the sweep deletes anything.
        $touch = static function (string $query) use (&$touch, $wpdb, $jobs, $dry): string {
            if (str_starts_with($query, 'DELETE') && str_contains($query, 'fluximporter_')) {
                remove_filter('query', $touch);
                $wpdb->update($jobs, ['updated_at' => gmdate('Y-m-d H:i:s')], ['id' => $dry['id']]);
            }
            return $query;
        };
        add_filter('query', $touch);
        try {
            $cleared = self::runner()->clearDryRuns();
        } finally {
            remove_filter('query', $touch);
        }

        self::assertSame(0, $cleared);
        self::assertNotNull(self::jobRows()->find((int) $dry['id']));
        self::assertCount(1, self::rows((int) $dry['id']));
    }

    public function test_start_checks_the_site_again(): void
    {
        register_post_type('flux_gone', ['public' => false]);
        $template = self::postsTemplate();
        $template['target']['postType'] = 'flux_gone';
        $dry = $this->dryRun($this->saveTemplate('Gone type', $template), $this->upload("sku,name,price\nG1,Lamp,12\n"));
        unregister_post_type('flux_gone');

        $started = $this->call('POST', '/jobs/' . $dry['id'] . '/start');

        self::assertSame([422, 'template_not_runnable'], [$started->get_status(), $started->get_data()['code']]);
    }

    public function test_rules_mode_create_and_update_skip_with_a_warning(): void
    {
        $existing = $this->saveTemplate('Seed');
        $this->import($existing, $this->upload("sku,name,price\nM1,Lamp,12\n"));

        $create = self::postsTemplate();
        $create['rules'] = ['mode' => 'create'];
        $created = $this->import($this->saveTemplate('Create only', $create), $this->upload("sku,name,price\nM1,Changed,1\nM2,Clock,7\n"));
        self::assertSame([1, 1, 0], [$created['counters']['created'], $created['counters']['unchanged'], $created['counters']['updated']]);
        self::assertSame('Lamp', self::postFor('M1')->post_title, 'create mode leaves an existing entry alone');
        self::assertSame('exists', self::rows((int) $created['id'])[0]->warnings[0]['code']);

        $update = self::postsTemplate();
        $update['rules'] = ['mode' => 'update'];
        $updated = $this->import($this->saveTemplate('Update only', $update), $this->upload("sku,name,price\nM1,Changed,1\nM3,Board,3\n"));
        self::assertSame([0, 1, 1], [$updated['counters']['created'], $updated['counters']['unchanged'], $updated['counters']['updated']]);
        self::assertSame('Changed', self::postFor('M1')->post_title);
        self::assertSame([], self::postsFor('M3'), 'update mode creates nothing');
        self::assertSame('not_found', self::rows((int) $updated['id'])[1]->warnings[0]['code']);
    }

    public function test_a_post_open_in_the_editor_is_locked_in_the_dry_run_and_the_run(): void
    {
        $templateId = $this->saveTemplate('Locks');
        $this->import($templateId, $this->upload("sku,name,price\nL1,Lamp,12\nL2,Clock,7\n"));
        [$locked, $free] = [self::postFor('L1')->ID, self::postFor('L2')->ID];
        $editor = wp_insert_user(['user_login' => 'lock-editor', 'user_pass' => wp_generate_password(), 'role' => 'editor']);
        self::assertIsInt($editor);
        // As the block editor keeps it while the post is open: another user's lock, renewed within 150 seconds.
        update_post_meta($locked, '_edit_lock', time() . ':' . $editor);
        $changed = "sku,name,price\nL1,Desk lamp,14\nL2,Wall clock,8\n";

        // EmDash's code and words (`engine/batch.ts`), in the dry run as in the run.
        $dry = $this->dryRun($templateId, $this->upload($changed));
        self::assertSame([1, 1], [$dry['counters']['locked'], $dry['counters']['updated']]);
        $row = self::rows((int) $dry['id'])[0];
        self::assertSame([RecordRow::LOCKED, 'L1', $locked, 'update'], [$row->status, $row->sourceKey, $row->entityId, $row->action]);
        self::assertSame([['code' => 'locked', 'message' => 'Not imported: the entry is being edited (locked)']], $row->errors);
        self::assertSame(JobRunner::LOCKED_MESSAGE, $row->errors[0]['message']);
        self::assertSame(RecordRow::PLANNED, self::rows((int) $dry['id'])[1]->status);

        $saved = [];
        $track = static function (int $post) use (&$saved): void {
            $saved[] = $post;
        };
        add_action('save_post', $track);
        try {
            $job = $this->import($templateId, $this->upload($changed));
        } finally {
            remove_action('save_post', $track);
        }
        self::assertSame([1, 1, 0], [$job['counters']['locked'], $job['counters']['updated'], $job['counters']['failed']]);
        self::assertSame([RecordRow::LOCKED, RecordRow::UPDATED], array_map(
            static fn (RecordRow $r): string => $r->status,
            self::rows((int) $job['id']),
        ));
        self::assertNotContains($locked, $saved, 'the locked post is not written');
        self::assertSame(['Lamp', 'Wall clock'], [get_post($locked)?->post_title, get_post($free)?->post_title]);
        self::assertSame('12', get_post_meta($locked, 'price', true));

        // A record with nothing to write is unchanged, locked or not, as on EmDash.
        $same = $this->import($templateId, $this->upload("sku,name,price\nL1,Lamp,12\n"));
        self::assertSame([0, 1], [$same['counters']['locked'], $same['counters']['unchanged']]);

        // The importing user's own lock doesn't stop it (`wp_check_post_lock()`, as EmDash skips the job's own user).
        update_post_meta($locked, '_edit_lock', time() . ':' . get_current_user_id());
        $own = $this->import($templateId, $this->upload("sku,name,price\nL1,Desk lamp,14\n"));
        self::assertSame([0, 1], [$own['counters']['locked'], $own['counters']['updated']]);
        self::assertSame('Desk lamp', get_post($locked)?->post_title);

        // Closed in the editor, the post imports as before.
        delete_post_meta($locked, '_edit_lock');
        $after = $this->import($templateId, $this->upload("sku,name,price\nL1,Floor lamp,30\n"));
        self::assertSame([0, 1], [$after['counters']['locked'], $after['counters']['updated']]);
        self::assertSame('Floor lamp', get_post($locked)?->post_title);
    }

    public function test_equal_values_with_stale_fingerprints_refresh_them_without_a_write(): void
    {
        $templateId = $this->saveTemplate('Refresh');
        $csv = "sku,name,price\nF1,Lamp,12\n";
        $this->import($templateId, $this->upload($csv));
        $post = self::postFor('F1')->ID;
        $kept = get_post_meta($post, Fingerprints::META_KEY, true);
        self::assertIsArray($kept);
        update_post_meta($post, Fingerprints::META_KEY, array_map(static fn (): string => 'stale', $kept));

        $saves = 0;
        $count = static function () use (&$saves): void {
            ++$saves;
        };
        add_action('save_post', $count);
        try {
            $job = $this->import($templateId, $this->upload($csv));
        } finally {
            remove_action('save_post', $count);
        }

        self::assertSame(0, $saves, 'nothing is written');
        self::assertSame(1, $job['counters']['unchanged']);
        self::assertSame($kept, get_post_meta($post, Fingerprints::META_KEY, true), 'the fingerprints are kept again');
    }

    public function test_a_huge_change_is_cut_for_its_row_and_a_row_that_cannot_be_saved_fails_its_record(): void
    {
        global $wpdb;
        $template = self::postsTemplate();
        $template['fields']['post_content'] = ['type' => 'text', 'from' => 'body'];
        $templateId = $this->saveTemplate('Huge', $template);
        $body = str_repeat('é', 100000);
        $dry = $this->dryRun($templateId, $this->upload("sku,name,price,body\nH1,Lamp,12,{$body}\nH2,Clock,7,short\n"));

        $changes = array_column(self::rows((int) $dry['id'])[0]->changes, 'after', 'field');
        $after = $changes['post_content'] ?? null;
        self::assertIsString($after);
        self::assertLessThanOrEqual(65536, strlen($after));
        self::assertStringEndsWith('…', $after);

        // The database refuses the second record's row.
        $refuse = static function (string $query) use ($wpdb): string {
            $records = 'INSERT INTO ' . $wpdb->prefix . 'fluximporter_records';
            return str_starts_with($query, $records) && str_contains($query, "'H2'") && ! str_contains($query, 'record_not_saved')
                ? 'INSERT INTO no_such_table VALUES (1)'
                : $query;
        };
        add_filter('query', $refuse);
        $wpdb->suppress_errors(true);
        try {
            $second = $this->dryRun($templateId, $this->upload("sku,name,price,body\nH1,Lamp,12,x\nH2,Clock,7,short\n"));
        } finally {
            $wpdb->suppress_errors(false);
            remove_filter('query', $refuse);
        }
        self::assertSame([1, 1], [$second['counters']['created'], $second['counters']['failed']]);
        $row = self::rows((int) $second['id'])[1];
        self::assertSame([RecordRow::FAILED, 'record_not_saved'], [$row->status, $row->errors[0]['code']]);
    }

    public function test_messages_are_cut_to_emdash_length(): void
    {
        $long = str_repeat('x', 1500);
        $row = new RecordRow(RecordRow::FAILED, null, null, null, [], [['code' => 'c', 'message' => $long]]);
        self::runner(); // The container is up.
        $records = \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\RecordRepository::class);
        self::assertTrue($records->put(999999, 1, $row));
        $read = $records->find(999999, 1);
        self::assertNotNull($read);
        self::assertSame(1000, mb_strlen($read->errors[0]['message']));
        self::assertStringEndsWith('…', $read->errors[0]['message']);
        $records->deleteJob(999999);
    }

    public function test_a_cancel_before_the_step_starts_writes_nothing(): void
    {
        global $wpdb;
        $templateId = $this->saveTemplate('Early cancel');
        $file = $this->tempFile("sku,name,price\nE1,Lamp,12\n");
        $id = self::runner()->create($templateId, new JobSource(JobSource::FILE, $file), ['origin' => 'cli']);
        // The cancel lands between the step taking its lease and the job turning running.
        $cancel = static function (string $query) use (&$cancel, $wpdb, $id): string {
            if (str_starts_with($query, 'UPDATE ' . $wpdb->prefix . 'fluximporter_jobs') && str_contains($query, "'running'")) {
                remove_filter('query', $cancel);
                self::runner()->transition($id, 'cancel');
            }
            return $query;
        };
        add_filter('query', $cancel);
        try {
            $step = self::runner()->step($id);
        } finally {
            remove_filter('query', $cancel);
        }

        self::assertSame(['cancelled', false], [$step->status, $step->more]);
        self::assertSame([], self::postsFor('E1'));
        self::assertSame([], self::rows($id));
    }

    public function test_a_step_while_another_holds_the_job_says_busy(): void
    {
        $templateId = $this->saveTemplate('Busy');
        $id = (int) $this->call('POST', '/jobs', [
            'templateId' => $templateId,
            'fileId' => $this->upload("sku,name,price\nB1,Lamp,12\n"),
            'dryRun' => true,
        ])->get_data()['id'];
        self::assertTrue(self::jobRows()->acquireLease($id, 'someone-else', time() + 60, time()));

        $ran = $this->call('POST', '/jobs/' . $id . '/run')->get_data();

        self::assertSame([true, true, 0], [$ran['more'], $ran['busy'], $ran['read']]);
        self::jobRows()->releaseLease($id, 'someone-else');
        $done = $this->call('POST', '/jobs/' . $id . '/run')->get_data();
        self::assertSame([false, false, 'completed'], [$done['more'], $done['busy'], $done['status']]);
        self::assertTrue($done['sourceStored']);
    }

    public function test_a_job_whose_file_is_gone_says_so(): void
    {
        $path = $this->tempFile("sku,name,price\nG1,Lamp,12\n");
        $id = self::runner()->create($this->saveTemplate('Gone file'), new JobSource(JobSource::FILE, $path), ['origin' => 'cli']);
        unlink($path);

        self::assertSame('failed', self::runner()->step($id)->status);
        self::assertFalse(self::runner()->get($id)['sourceStored']);
    }

    public function test_the_create_lock_lasts_a_minute_and_an_expired_one_is_taken_over(): void
    {
        global $wpdb;
        $templateId = $this->saveTemplate('Lock');
        $file = $this->tempFile("sku,name,price\nK1,Lamp,12\n");
        $name = 'flux_importer_job_lock_' . md5($templateId);
        $held = null;
        $read = static function (string $query) use (&$read, &$held, $wpdb, $name): string {
            if (str_starts_with($query, 'INSERT INTO `' . $wpdb->prefix . 'fluximporter_jobs`')) {
                remove_filter('query', $read);
                $held = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
            }
            return $query;
        };
        add_filter('query', $read);
        try {
            $first = self::runner()->create($templateId, new JobSource(JobSource::FILE, $file), ['origin' => 'cli']);
        } finally {
            remove_filter('query', $read);
        }
        self::assertIsString($held);
        self::assertLessThanOrEqual(time() + 60, (int) strtok($held, ':'), 'the lock runs out within a minute');
        self::assertSame(60, JobRunner::LOCK_TTL_SECONDS);
        self::runner()->transition($first, 'cancel');

        // A create that died holding the lock 61 seconds ago left it expired: the next create takes it over.
        $wpdb->insert($wpdb->options, ['option_name' => $name, 'option_value' => (time() - 1) . ':dead', 'autoload' => 'off']);
        $second = self::runner()->create($templateId, new JobSource(JobSource::FILE, $file), ['origin' => 'cli']);
        self::assertGreaterThan($first, $second);
        self::assertNull($wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name)));
    }
}
