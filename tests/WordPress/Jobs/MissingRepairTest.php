<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\Hooks;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\Journal;
use FluxImporter\Jobs\Missing;
use FluxImporter\Jobs\Owner;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Jobs\Rollback;
use FluxImporter\Plugin;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Tests\Support\LocalHttpServer;
use FluxImporter\Tests\WordPress\TestCase;
use RuntimeException;

/**
 * The missing phase where the feed or the step goes wrong (parity slice 8 fix round 1): records without a key, later
 * jobs' posts at a page boundary, a re-cased key, a step killed part way (resumed, or cancelled), a blocked removal,
 * the rollback of an unpublish, and a schedule saved before it could choose a setting (Ruling 38).
 */
final class MissingRepairTest extends TestCase
{
    use JobFixtures;

    private ?LocalHttpServer $feed = null;

    /** @var list<array{0: int, 1: array<string, mixed>}> */
    private array $removed = [];

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        add_action(Hooks::RECORD_REMOVED, [$this, 'listen'], 10, 2);
    }

    protected function tearDown(): void
    {
        remove_action(Hooks::RECORD_REMOVED, [$this, 'listen'], 10);
        $this->feed?->stop();
        $this->removeTempFiles();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $context
     */
    public function listen(int $id, array $context): void
    {
        $this->removed[] = [$id, $context];
    }

    /**
     * @param  array<string, mixed> $missing
     * @return array<string, mixed>
     */
    private static function missingTemplate(string $owner, array $missing): array
    {
        return ['rules' => ['owner' => $owner, 'missing' => $missing]] + self::postsTemplate();
    }

    private static function csv(string $prefix, int ...$numbers): string
    {
        $csv = "sku,name,price\n";
        foreach ($numbers as $n) {
            $csv .= sprintf("%s%d,Item %d,%d\n", $prefix, $n, $n, $n);
        }

        return $csv;
    }

    /**
     * A real job of the template over `$bytes`, as the CLI makes one, not yet stepped.
     */
    private function realJob(string $templateId, string $bytes): int
    {
        return self::runner()->create($templateId, new JobSource(JobSource::FILE, $this->tempFile($bytes)), [
            'origin' => 'cli',
        ]);
    }

    /**
     * Rolls the import back to its end and returns the rollback job.
     *
     * @return array<string, mixed>
     */
    private function rollBack(int $importId): array
    {
        $id = Plugin::getInstance()->container()->get(Rollback::class)->start($importId);

        return self::runner()->runToEnd($id);
    }

    public function test_records_without_a_key_skip_the_phase(): void
    {
        $missing = ['action' => 'trash', 'maxPercent' => 100];
        $templateId = $this->saveTemplate('Missing keyless', self::missingTemplate('shop-keyless', $missing));
        $numbers = range(1, 10);
        $this->import($templateId, $this->upload(self::csv('KL', ...$numbers)));
        $owned = array_map(static fn (int $n): int => self::postFor('KL' . $n)->ID, $numbers);

        // A blank key cell, then a row with a stray delimiter: each a record the feed may hold an entry for.
        $blank = self::csv('KL', 1, 2, 3, 4, 5, 6, 7, 8, 9) . ",Item 10,10\n";
        $stray = self::csv('KL', 1, 2, 3, 4, 5, 6, 7, 8, 9) . "KL10,Item, 10,10\n";
        foreach (['blank key' => $blank, 'stray delimiter' => $stray] as $case => $bytes) {
            $job = self::runner()->runToEnd($this->realJob($templateId, $bytes));
            self::assertSame('completed', $job['status'], $case);
            self::assertSame('skipped', $job['missing']['verdict'] ?? null, $case);
            self::assertContains(Missing::unkeyedWarning(1), $job['warnings'], $case);
            self::assertSame(0, $job['counters']['removed'], $case);
        }
        self::assertSame(
            'Missing entries were not checked: 1 record had no readable key (or was skipped by the reader), so its '
            . 'entry may be in the feed',
            Missing::unkeyedWarning(1),
        );
        self::assertSame(
            'Missing entries were not checked: 2 records had no readable key (or were skipped by the reader), so '
            . 'their entries may be in the feed',
            Missing::unkeyedWarning(2),
        );
        foreach ($owned as $id) {
            self::assertSame('publish', get_post_status($id), 'nothing is trashed');
        }
        self::assertSame([], $this->removed);
    }

    public function test_later_jobs_posts_at_a_page_boundary_do_not_end_the_count(): void
    {
        $templateId = $this->saveTemplate('Missing paging', self::missingTemplate('shop-paging', ['action' => 'trash']));
        $this->import($templateId, $this->upload(self::csv('KP', ...range(1, 150))));
        // A later job of the same owner wrote the first five, which the feed no longer lists.
        foreach (range(1, 5) as $n) {
            update_post_meta(self::postFor('KP' . $n)->ID, Owner::META_JOB, '999999');
        }

        // The feed lists 6-100: 50 of the 145 candidates are missing (35%), over 25%, though page one has none.
        $job = self::runner()->runToEnd($this->realJob($templateId, self::csv('KP', ...range(6, 100))));
        self::assertSame(
            ['verdict' => 'refused', 'owned' => 145, 'found' => 50, 'removed' => 0],
            array_intersect_key((array) $job['missing'], ['verdict' => 0, 'owned' => 0, 'found' => 0, 'removed' => 0]),
        );
        self::assertSame('publish', get_post_status(self::postFor('KP150')->ID));
        self::assertSame([], $this->removed);
    }

    public function test_a_recased_key_still_names_its_post(): void
    {
        $missing = ['action' => 'trash', 'maxPercent' => 100];
        $templateId = $this->saveTemplate('Missing recased', self::missingTemplate('shop-case', $missing));
        $this->import($templateId, $this->upload("sku,name,price\nab-100,Lamp,1\nab-101,Clock,2\nab-102,Vase,3\n"));
        $lamp = self::postFor('ab-100')->ID;

        $job = self::runner()->runToEnd($this->realJob(
            $templateId,
            "sku,name,price\nAB-100,Lamp,1\nab-101,Clock,2\nab-102,Vase,3\n",
        ));
        self::assertSame('completed', $job['status']);
        self::assertSame($lamp, self::rows((int) $job['id'])[0]->entityId, 'the first pass found the same post');
        self::assertSame([0, 0], [$job['missing']['found'] ?? null, $job['counters']['removed']]);
        self::assertSame('publish', get_post_status($lamp), 'the post the feed lists stays');
        self::assertSame([], $this->removed);
    }

    /**
     * Owned KD1-KD4, and a real job over KD1-KD2 that removes KD3 and KD4, killed as it marks KD3 (`$after`: once
     * the mark is stored; else before it), after the trash and the journal's written state.
     *
     * @return array{0: int, 1: int, 2: int} The job, KD3 and KD4.
     */
    private function killedAtTheMark(string $name, bool $after = false): array
    {
        $templateId = $this->saveTemplate($name, self::missingTemplate('shop-' . sanitize_title($name), [
            'action' => 'trash',
            'maxPercent' => 50,
        ]));
        $this->import($templateId, $this->upload(self::csv('KD', 1, 2, 3, 4)));
        $third = self::postFor('KD3')->ID;
        $fourth = self::postFor('KD4')->ID;
        $id = $this->realJob($templateId, self::csv('KD', 1, 2));
        $killed = false;
        $kill = static function () use (&$killed): void {
            if (! $killed) {
                $killed = true;
                throw new RuntimeException('killed');
            }
        };
        $before = static function (mixed $check, int $objectId, string $metaKey) use ($kill): mixed {
            if (Owner::META_MISSING === $metaKey) {
                $kill();
            }
            return $check;
        };
        $stored = static function (int $metaId, int $objectId, string $metaKey) use ($kill): void {
            if (Owner::META_MISSING === $metaKey) {
                $kill();
            }
        };
        if ($after) {
            add_action('added_post_meta', $stored, 10, 3);
        } else {
            add_filter('update_post_metadata', $before, 10, 3);
        }
        try {
            self::runner()->runToEnd($id);
            self::fail('the step was not killed');
        } catch (RuntimeException $e) {
            self::assertSame('killed', $e->getMessage());
        } finally {
            remove_action('added_post_meta', $stored, 10);
            remove_filter('update_post_metadata', $before, 10);
        }
        self::assertSame('trash', get_post_status($third), 'the trash landed');
        self::assertSame($after, null !== Owner::mark($third));
        self::assertSame('running', self::runner()->get($id)['status'] ?? null);

        return [$id, $third, $fourth];
    }

    public function test_a_step_killed_between_the_journal_and_the_mark_resumes_once(): void
    {
        [$id, $third, $fourth] = $this->killedAtTheMark('Missing resume');

        $job = self::runner()->runToEnd($id);
        self::assertSame(['completed', 2], [$job['status'], $job['counters']['removed']]);
        self::assertSame(2, $job['missing']['removed'] ?? null);
        $rows = self::rows($id);
        self::assertSame([0, 1, 2, 3], array_map(static fn (RecordRow $r): int => $r->seq, $rows), 'no row is lost');
        self::assertSame([[RecordRow::REMOVED, $third], [RecordRow::REMOVED, $fourth]], array_map(
            static fn (RecordRow $r): array => [$r->status, $r->entityId],
            array_slice($rows, 2),
        ));
        self::assertSame([$third, $fourth], array_column($this->removed, 0), 'each removal is announced once');
        self::assertSame($id, Owner::mark($third)['jobId'] ?? null);

        $rollback = $this->rollBack($id);
        self::assertSame('completed', $rollback['status']);
        self::assertSame('publish', get_post_status($third), 'the rollback brings back the killed step\'s removal');
        self::assertSame('publish', get_post_status($fourth));
    }

    public function test_a_step_killed_then_cancelled_settles_its_removal(): void
    {
        [$id, $third, $fourth] = $this->killedAtTheMark('Missing cancel');

        $cancelled = self::runner()->transition($id, 'cancel');
        self::assertSame('cancelled', $cancelled['status']);
        $job = self::runner()->get($id);
        self::assertSame(1, $job['counters']['removed'] ?? null, 'the landed removal is counted');
        self::assertSame(RecordRow::REMOVED, self::rows($id)[2]->status);
        self::assertSame($id, Owner::mark($third)['jobId'] ?? null, 'and marked');
        self::assertSame([$third], array_column($this->removed, 0), 'and announced');
        self::assertSame('publish', get_post_status($fourth), 'nothing is decided anew');

        $this->rollBack($id);
        self::assertSame('publish', get_post_status($third), 'the rollback brings it back');
    }

    public function test_a_step_killed_then_a_later_job_wrote_the_post_is_unverified(): void
    {
        [$id, $third, $fourth] = $this->killedAtTheMark('Missing later write');
        // A later job of the same owner brought the post back and wrote it before this one resumed.
        wp_untrash_post($third);
        wp_publish_post($third);
        update_post_meta($third, Owner::META_JOB, (string) ($id + 1));

        $job = self::runner()->runToEnd($id);

        self::assertSame('completed', $job['status']);
        $row = self::rows($id)[2];
        self::assertSame([RecordRow::CONFLICT, 'missing_unverified'], [$row->status, $row->errors[0]['code'] ?? null]);
        self::assertSame('publish', get_post_status($third), 'the later job\'s post is not trashed');
        self::assertNull(Owner::mark($third));
        self::assertSame('trash', get_post_status($fourth));
    }

    public function test_a_step_killed_then_the_post_changed_owner_is_unverified(): void
    {
        [$id, $third, $fourth] = $this->killedAtTheMark('Missing new owner');
        // Another template took the post over before this job resumed (spec I18's owner clause).
        wp_untrash_post($third);
        wp_publish_post($third);
        update_post_meta($third, Migrator::META_OWNER, 'someone-else');

        $job = self::runner()->runToEnd($id);

        self::assertSame('completed', $job['status']);
        $row = self::rows($id)[2];
        self::assertSame([RecordRow::CONFLICT, 'missing_unverified'], [$row->status, $row->errors[0]['code'] ?? null]);
        self::assertSame('publish', get_post_status($third), 'the other owner\'s post is not trashed');
        self::assertSame('trash', get_post_status($fourth));
    }

    public function test_a_step_killed_after_the_mark_announces_on_resume(): void
    {
        [$id, $third, $fourth] = $this->killedAtTheMark('Missing marked', true);
        self::assertSame([], $this->removed);

        $job = self::runner()->runToEnd($id);
        self::assertSame(['completed', 2], [$job['status'], $job['counters']['removed']]);
        self::assertSame([$third, $fourth], array_column($this->removed, 0), 'at least once, for each removal');
        self::assertCount(4, self::rows($id));
    }

    public function test_a_blocked_removal_leaves_no_journal_row(): void
    {
        $templateId = $this->saveTemplate('Missing blocked', self::missingTemplate('shop-blocked', [
            'action' => 'trash',
            'maxPercent' => 50,
        ]));
        $this->import($templateId, $this->upload(self::csv('KB', 1, 2)));
        $kept = self::postFor('KB2')->ID;
        $block = static fn (): bool => false;
        add_filter('pre_trash_post', $block);
        try {
            $job = self::runner()->runToEnd($this->realJob($templateId, self::csv('KB', 1)));
        } finally {
            remove_filter('pre_trash_post', $block);
        }
        $row = self::rows((int) $job['id'])[1];
        self::assertSame([RecordRow::FAILED, 'missing_blocked'], [$row->status, $row->errors[0]['code'] ?? null]);
        self::assertSame('publish', get_post_status($kept));
        $journal = Plugin::getInstance()->container()->get(Journal::class);
        self::assertNull($journal->forObject((int) $job['id'], 'post', $kept), 'no call landed, so no journal row');
        self::assertSame([], $this->removed);
    }

    public function test_a_rollback_republishes_an_unpublished_post_with_its_dates(): void
    {
        $templateId = $this->saveTemplate('Missing unpublish dates', self::missingTemplate('shop-dates', [
            'action' => 'unpublish',
            'maxPercent' => 50,
        ]));
        $this->import($templateId, $this->upload(self::csv('KU', 1, 2)));
        $hidden = self::postFor('KU2');
        $dates = [$hidden->post_date, $hidden->post_date_gmt];

        $job = self::runner()->runToEnd($this->realJob($templateId, self::csv('KU', 1)));
        self::assertSame(1, $job['counters']['removed']);
        self::assertSame('draft', get_post_status($hidden->ID));

        $this->rollBack((int) $job['id']);
        $back = get_post($hidden->ID);
        self::assertSame('publish', $back->post_status);
        self::assertSame($dates, [$back->post_date, $back->post_date_gmt], 'its dates are as they were');
        self::assertSame('', get_post_meta($hidden->ID, Owner::META_MISSING, true));
    }

    public function test_a_schedule_saved_without_a_setting_skips_the_phase(): void
    {
        $this->feed = LocalHttpServer::start(self::csv('KS', 1, 2, 3, 4), ['Content-Type' => 'text/csv']);
        $templateId = $this->saveTemplate('Missing unchosen', self::missingTemplate('shop-unchosen', [
            'action' => 'trash',
            'maxPercent' => 100,
        ]));
        $template = $this->call('GET', '/templates/' . $templateId)->get_data();
        $source = Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => 'Missing unchosen feed',
            'url'  => 'http://127.0.0.1:' . $this->feed->port . '/feed.csv',
        ]);
        self::assertIsArray($source);
        $created = $this->call('POST', '/schedules', [
            'name'             => 'Missing unchosen',
            'templateId'       => $templateId,
            'templateRevision' => $template['revision'],
            'sourceId'         => $source['id'],
            'cron'             => '0 6 * * *',
            'missing'          => 'template',
        ]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $id = (string) $created->get_data()['schedule']['id'];
        $schedules = Plugin::getInstance()->container()->get(ScheduleRepository::class);
        $scheduler = Plugin::getInstance()->container()->get(Scheduler::class);
        $due = fn (): ?array => $schedules->write($id, (int) $schedules->find($id)['version'], [
            'nextRunAt' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 60),
        ]);
        $due();
        $scheduler->tick();

        // Saved before database version 13: no setting.
        $schedules->write($id, (int) $schedules->find($id)['version'], ['missing' => null]);
        $this->feed->serve(self::csv('KS', 1));
        $due();
        $scheduler->tick();
        $jobId = (int) ($schedules->find($id)['lastLaunch']['jobId'] ?? 0);
        $job = self::runner()->get($jobId);
        self::assertSame('completed', $job['status'] ?? null);
        self::assertSame('skipped', $job['missing']['verdict'] ?? null);
        self::assertContains(Missing::UNCHOSEN_WARNING, $job['warnings']);
        self::assertSame(
            'Missing entries were not checked: the schedule was saved before it could say what to do with entries '
            . 'missing from the feed; edit the schedule and choose a setting',
            Missing::UNCHOSEN_WARNING,
        );
        self::assertSame('publish', get_post_status(self::postFor('KS4')->ID), 'removal is a choice someone makes');
        self::assertSame([], $this->removed);
    }
}
