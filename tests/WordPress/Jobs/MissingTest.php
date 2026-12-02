<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Api\Endpoints\SchedulesEndpoint;
use FluxImporter\Jobs\Hooks;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\Missing;
use FluxImporter\Jobs\Owner;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Plugin;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Tests\Support\LocalHttpServer;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Missing entries on a real WordPress (parity slice 8, spec M6-M18): after a completed first pass, the owner's posts
 * no record had are counted against `maxPercent`, then moved to the Trash or unpublished, journalled for a rollback
 * and announced through `record_removed`; an empty source, a refused phase and an unchanged feed remove nothing.
 */
final class MissingTest extends TestCase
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

    public function test_trash_and_unpublish(): void
    {
        $trash = $this->saveTemplate('Missing trash', self::missingTemplate('shop-trash', ['action' => 'trash']));
        $this->import($trash, $this->upload(self::csv('MT', 1, 2, 3, 4)));
        $gone = self::postFor('MT4')->ID;

        // One of four is missing: 25%, at the default limit, so it goes.
        $dry = $this->dryRun($trash, $this->upload(self::csv('MT', 1, 2, 3)));
        self::assertSame(1, $dry['counters']['removed']);
        $planned = self::rows((int) $dry['id'])[3];
        self::assertSame([RecordRow::PLANNED, 'trash', 'MT4', $gone], [$planned->status, $planned->action, $planned->sourceKey, $planned->entityId]);
        self::assertSame([['field' => 'status', 'before' => 'publish', 'after' => 'trashed']], $planned->changes);
        self::assertSame('publish', get_post_status($gone), 'a dry run removes nothing');

        $job = $this->import($trash, $this->upload(self::csv('MT', 1, 2, 3)));
        self::assertSame('completed', $job['status']);
        self::assertSame([3, 1], [$job['counters']['unchanged'], $job['counters']['removed']]);
        $rows = self::rows((int) $job['id']);
        self::assertCount(4, $rows, 'the phase\'s rows follow the import\'s');
        self::assertSame([RecordRow::REMOVED, 'trash', 3], [$rows[3]->status, $rows[3]->action, $rows[3]->seq]);
        self::assertSame('trash', get_post_status($gone));
        self::assertSame(
            ['jobId' => (int) $job['id'], 'action' => 'trash'],
            array_intersect_key((array) get_post_meta($gone, Owner::META_MISSING, true), ['jobId' => 0, 'action' => '']),
        );
        self::assertSame(['stage' => 'done', 'verdict' => 'act', 'owned' => 4, 'found' => 1, 'removed' => 1], array_intersect_key(
            (array) $job['missing'],
            ['stage' => 0, 'verdict' => 0, 'owned' => 0, 'found' => 0, 'removed' => 0],
        ));

        // A rollback brings it back.
        $rollback = $this->call('POST', '/jobs/' . $job['id'] . '/rollback');
        self::assertSame(201, $rollback->get_status(), (string) wp_json_encode($rollback->get_data()));
        $this->drive((int) $rollback->get_data()['id']);
        self::assertSame('publish', get_post_status($gone), 'the rollback brings the trashed post back');

        // Unpublish, with a higher limit: one of two missing is 50%.
        $off = $this->saveTemplate('Missing unpublish', self::missingTemplate('shop-off', ['action' => 'unpublish', 'maxPercent' => 50]));
        $this->import($off, $this->upload(self::csv('MU', 1, 2)));
        $hidden = self::postFor('MU2')->ID;
        $unpublished = $this->import($off, $this->upload(self::csv('MU', 1)));
        self::assertSame(1, $unpublished['counters']['removed']);
        $row = self::rows((int) $unpublished['id'])[1];
        self::assertSame([RecordRow::REMOVED, 'unpublish'], [$row->status, $row->action]);
        self::assertSame('draft', get_post_status($hidden));
        self::assertSame('Item 2', get_post($hidden)->post_title, 'only the status changes');

        // Its key comes back: it is updated and published again, and the mark goes.
        $back = $this->import($off, $this->upload(self::csv('MU', 1, 2)));
        self::assertSame([1, 0], [$back['counters']['updated'], $back['counters']['removed']]);
        self::assertSame('publish', get_post_status($hidden));
        self::assertSame('', get_post_meta($hidden, Owner::META_MISSING, true));
    }

    public function test_empty_source_refuses_missing_phase(): void
    {
        $missing = ['action' => 'trash', 'maxPercent' => 100];
        $csv = $this->saveTemplate('Empty CSV', self::missingTemplate('shop-empty', $missing));
        $numbers = range(1, 10);
        $this->import($csv, $this->upload(self::csv('ME', ...$numbers)));
        $owned = array_map(static fn (int $n): int => self::postFor('ME' . $n)->ID, $numbers);

        $lines = $this->saveTemplate('Empty JSON Lines', ['source' => ['format' => 'jsonl']] + self::missingTemplate('shop-empty', $missing));
        foreach ([[$csv, "sku,name,price\n"], [$lines, '']] as [$templateId, $bytes]) {
            // The wizard's dry run plans nothing, and its real run is refused.
            $dry = $this->dryRun($templateId, $this->upload($bytes));
            self::assertSame(['completed', 0], [$dry['status'], $dry['counters']['removed']]);
            self::assertContains(Missing::NO_KEY_WARNING, $dry['warnings']);
            self::assertSame('skipped', $dry['missing']['verdict'] ?? null);
            $start = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
            self::assertSame([409, 'dry_run_empty'], [$start->get_status(), $start->get_data()['code'] ?? null]);

            // A real run that starts without one (the CLI, a schedule) completes and removes nothing.
            $id = self::runner()->create($templateId, new JobSource(JobSource::FILE, $this->tempFile($bytes)), ['origin' => 'cli']);
            $real = self::runner()->runToEnd($id);
            self::assertSame(['completed', 0], [$real['status'], $real['counters']['removed']]);
            self::assertContains(Missing::NO_KEY_WARNING, $real['warnings']);
            self::assertSame('skipped', $real['missing']['verdict'] ?? null);
        }
        self::assertSame(
            'Missing entries were not checked: the import read no record with a key',
            Missing::NO_KEY_WARNING,
        );

        foreach ($owned as $id) {
            self::assertSame('publish', get_post_status($id), 'nothing is removed');
        }
        self::assertSame([], $this->removed, 'and nothing is announced');
    }

    public function test_delete_action_invalid(): void
    {
        $delete = $this->call('POST', '/templates', [
            'name'     => 'Missing delete',
            'template' => self::missingTemplate('shop-delete', ['action' => 'delete']),
        ]);
        self::assertSame(400, $delete->get_status(), 'delete is not offered (D3)');
        self::assertContains(
            'rules.missing.action: Invalid option: expected one of "trash"|"unpublish"',
            $delete->get_data()['data']['problems'] ?? [],
            (string) wp_json_encode($delete->get_data()),
        );

        $users = [
            'target' => ['entity' => 'user'],
            'fields' => ['user_email' => ['type' => 'text', 'from' => 'email']],
        ] + self::missingTemplate('shop-users', ['action' => 'trash']);
        $user = $this->call('POST', '/templates', ['name' => 'Missing users', 'template' => $users]);
        self::assertSame(400, $user->get_status());
        self::assertContains(
            'rules: rules.missing applies only to a post target',
            $user->get_data()['data']['problems'] ?? [],
            (string) wp_json_encode($user->get_data()),
        );

        // The job option is for a template that removes missing entries.
        $plain = $this->saveTemplate('Missing option');
        $refused = $this->call('POST', '/jobs', [
            'templateId' => $plain,
            'fileId'     => $this->upload(self::csv('MO', 1)),
            'dryRun'     => true,
            'missing'    => ['maxPercent' => 50],
        ]);
        self::assertSame([400, 'invalid_options'], [$refused->get_status(), $refused->get_data()['code'] ?? null]);
        $odd = $this->saveTemplate('Missing option odd', self::missingTemplate('shop-odd', ['action' => 'trash']));
        $bad = $this->call('POST', '/jobs', [
            'templateId' => $odd,
            'fileId'     => $this->upload(self::csv('MO', 1)),
            'dryRun'     => true,
            'missing'    => ['maxPercent' => 101],
        ]);
        self::assertSame([400, 'invalid_options'], [$bad->get_status(), $bad->get_data()['code'] ?? null]);
    }

    public function test_missing_trashed_conflict(): void
    {
        $templateId = $this->saveTemplate('Missing trashed', self::missingTemplate('shop-back', ['action' => 'trash', 'maxPercent' => 50]));
        $this->import($templateId, $this->upload(self::csv('MB', 1, 2)));
        $gone = self::postFor('MB2')->ID;
        $job = $this->import($templateId, $this->upload(self::csv('MB', 1)));
        self::assertSame('trash', get_post_status($gone));

        $message = sprintf(
            'Not imported: the import moved this entry to Trash because it was missing from an earlier feed (job %d);'
            . ' restore it from Trash, or roll that job back, then retry',
            (int) $job['id'],
        );
        $dry = $this->dryRun($templateId, $this->upload(self::csv('MB', 1, 2)));
        self::assertSame(1, $dry['counters']['conflict']);
        $back = $this->import($templateId, $this->upload(self::csv('MB', 1, 2)));
        self::assertSame([1, 0], [$back['counters']['conflict'], $back['counters']['created']]);
        $row = self::rows((int) $back['id'])[1];
        self::assertSame([RecordRow::CONFLICT, $gone], [$row->status, $row->entityId]);
        self::assertSame([['code' => 'missing_trashed', 'message' => $message]], $row->errors);
        self::assertSame([], self::postsFor('MB2'), 'no second post is created');
        self::assertSame('trash', get_post_status($gone));
    }

    public function test_scheduled_run_writes_nothing_on_unchanged_feed(): void
    {
        $csv = self::csv('MS', 1, 2, 3);
        $this->feed = LocalHttpServer::start($csv, ['Content-Type' => 'text/csv']);
        $templateId = $this->saveTemplate('Missing schedule', self::missingTemplate('shop-sched', ['action' => 'trash']));
        $template = $this->call('GET', '/templates/' . $templateId)->get_data();
        $source = Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => 'Missing schedule feed',
            'url'  => 'http://127.0.0.1:' . $this->feed->port . '/feed.csv',
        ]);
        self::assertIsArray($source);
        $created = $this->call('POST', '/schedules', self::scheduleBody([
            'name'             => 'Missing schedule',
            'templateId'       => $templateId,
            'templateRevision' => $template['revision'],
            'sourceId'         => $source['id'],
            'cron'             => '0 6 * * *',
        ]));
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $id = (string) $created->get_data()['schedule']['id'];
        $scheduler = Plugin::getInstance()->container()->get(Scheduler::class);
        $schedules = Plugin::getInstance()->container()->get(ScheduleRepository::class);

        $this->makeDue($schedules, $id);
        $scheduler->tick();
        self::assertSame('started', $schedules->find($id)['lastLaunch']['outcome'] ?? null);
        $posts = array_map(static fn (int $n): \WP_Post => self::postFor('MS' . $n), [1, 2, 3]);

        // The same feed again: the tick skips it.
        $this->makeDue($schedules, $id);
        $scheduler->tick();
        self::assertSame('unchanged', $schedules->find($id)['lastLaunch']['outcome'] ?? null);

        // Forced, it runs, and every record is unchanged: no post is written, none removed, nothing announced.
        $this->call('POST', '/schedules/' . $id . '/run', ['force' => true]);
        $scheduler->tick();
        $launch = $schedules->find($id)['lastLaunch'];
        self::assertSame('started', $launch['outcome'] ?? null);
        $job = self::runner()->get((int) $launch['jobId']);
        self::assertIsArray($job);
        self::assertSame('completed', $job['status']);
        self::assertSame(
            ['created' => 0, 'updated' => 0, 'unchanged' => 3, 'removed' => 0],
            array_intersect_key($job['counters'], ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0]),
        );
        self::assertSame(['act', 0], [$job['missing']['verdict'] ?? null, $job['missing']['found'] ?? null]);
        foreach ($posts as $post) {
            $now = get_post($post->ID);
            self::assertSame([$post->post_status, $post->post_modified_gmt], [$now->post_status, $now->post_modified_gmt]);
        }
        self::assertSame([], $this->removed);
    }

    public function test_a_refused_phase_or_an_empty_feed_pauses_the_schedule(): void
    {
        $this->feed = LocalHttpServer::start(self::csv('MP', 1, 2, 3, 4), ['Content-Type' => 'text/csv']);
        $templateId = $this->saveTemplate('Missing pause', self::missingTemplate('shop-pause', ['action' => 'trash']));
        $template = $this->call('GET', '/templates/' . $templateId)->get_data();
        $source = Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => 'Missing pause feed',
            'url'  => 'http://127.0.0.1:' . $this->feed->port . '/feed.csv',
        ]);
        self::assertIsArray($source);
        $created = $this->call('POST', '/schedules', self::scheduleBody([
            'name'             => 'Missing pause',
            'templateId'       => $templateId,
            'templateRevision' => $template['revision'],
            'sourceId'         => $source['id'],
            'cron'             => '0 6 * * *',
        ]));
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $id = (string) $created->get_data()['schedule']['id'];
        $scheduler = Plugin::getInstance()->container()->get(Scheduler::class);
        $schedules = Plugin::getInstance()->container()->get(ScheduleRepository::class);
        $this->makeDue($schedules, $id);
        $scheduler->tick();
        self::assertTrue($schedules->find($id)['enabled']);

        // Three of the four entries go missing, over the template's 25%: the phase refuses and the schedule pauses.
        $this->feed->serve(self::csv('MP', 1));
        $this->makeDue($schedules, $id);
        $scheduler->tick();
        $row = $schedules->find($id);
        $jobId = (int) ($row['lastLaunch']['jobId'] ?? 0);
        self::assertSame('refused', self::runner()->get($jobId)['missing']['verdict'] ?? null);
        self::assertFalse($row['enabled']);
        self::assertSame(['missing_refused', $jobId], [$row['pause']['reason'] ?? null, $row['pause']['jobId'] ?? null]);
        self::assertSame('too many entries were missing from the feed', SchedulesEndpoint::view($row)['pause']['message']);
        self::assertSame('publish', get_post_status(self::postFor('MP4')->ID), 'nothing is removed');
        self::assertSame([], $this->removed);

        // Switched on again, an empty feed (the header alone) pauses it too, and removes nothing.
        $on = $this->call('PATCH', '/schedules/' . $id, ['revision' => (int) $row['revision'], 'enabled' => true]);
        self::assertSame(200, $on->get_status(), (string) wp_json_encode($on->get_data()));
        $this->feed->serve("sku,name,price\n");
        $this->makeDue($schedules, $id);
        $scheduler->tick();
        $row = $schedules->find($id);
        self::assertSame('empty_feed', $row['pause']['reason'] ?? null);
        self::assertSame('the feed was empty', SchedulesEndpoint::view($row)['pause']['message']);
        self::assertSame('publish', get_post_status(self::postFor('MP4')->ID));
    }

    public function test_missing_phase_fires_record_removed(): void
    {
        $trash = $this->saveTemplate('Missing hook trash', self::missingTemplate('shop-hook', ['action' => 'trash', 'maxPercent' => 50]));
        $this->import($trash, $this->upload(self::csv('MH', 1, 2)));
        $gone = self::postFor('MH2')->ID;
        $dry = $this->dryRun($trash, $this->upload(self::csv('MH', 1)));
        self::assertSame([], $this->removed, 'a dry run fires nothing');
        $job = $this->import($trash, $this->upload(self::csv('MH', 1)));

        $off = $this->saveTemplate('Missing hook unpublish', self::missingTemplate('shop-hook-off', ['action' => 'unpublish', 'maxPercent' => 50]));
        $this->import($off, $this->upload(self::csv('MK', 1, 2)));
        $hidden = self::postFor('MK2')->ID;
        $unpublished = $this->import($off, $this->upload(self::csv('MK', 1)));

        self::assertSame([$gone, $hidden], array_column($this->removed, 0));
        [$trashed, $drafted] = [$this->removed[0][1], $this->removed[1][1]];
        self::assertSame(
            ['entity' => 'post', 'action' => 'trash', 'job_id' => (int) $job['id'], 'template_id' => $trash, 'schedule_id' => null, 'owner' => 'shop-hook', 'key' => 'MH2'],
            array_intersect_key($trashed, ['entity' => 0, 'action' => 0, 'job_id' => 0, 'template_id' => 0, 'schedule_id' => 0, 'owner' => 0, 'key' => 0]),
        );
        self::assertSame(['unpublish', (int) $unpublished['id'], 'MK2'], [$drafted['action'], $drafted['job_id'], $drafted['key']]);
        self::assertSame('trash', get_post_status($gone), 'the hook fires after the change');
        self::assertNotSame((int) $dry['id'], $trashed['job_id']);
    }

    public function test_refused_phase_fires_nothing(): void
    {
        $templateId = $this->saveTemplate('Missing refused', self::missingTemplate('shop-ref', ['action' => 'trash']));
        $this->import($templateId, $this->upload(self::csv('MR', 1, 2, 3, 4)));
        $ids = array_map(static fn (int $n): int => self::postFor('MR' . $n)->ID, [1, 2, 3, 4]);

        // Three of four missing: 75%, over the default 25%.
        $dry = $this->dryRun($templateId, $this->upload(self::csv('MR', 1)));
        $warning = 'Missing entries: 3 of the 4 entries owner shop-ref created before this import are not in the feed (75%),'
            . ' more than the limit of 25%, so a real run would leave them alone. Check the feed, then import it again with'
            . ' the job option missing: { maxPercent: 75 } to apply it (with force: true for an unchanged URL source).';
        self::assertContains($warning, $dry['warnings']);
        self::assertSame(3, $dry['counters']['removed'], 'the dry run still plans the rows');

        $job = $this->import($templateId, $this->upload(self::csv('MR', 1)));
        self::assertSame('completed', $job['status']);
        self::assertSame(0, $job['counters']['removed']);
        self::assertSame('refused', $job['missing']['verdict'] ?? null);
        self::assertContains(
            'Missing entries were left alone: 3 of the 4 entries owner shop-ref created before this import are not in the'
            . ' feed (75%), more than the limit of 25%. Check the feed, then import it again with the job option missing:'
            . ' { maxPercent: 75 } to apply it (with force: true for an unchanged URL source).',
            $job['warnings'],
        );
        self::assertCount(1, self::rows((int) $job['id']), 'no phase rows');

        // An owned post stamped from another saved source refuses the phase too.
        update_post_meta($ids[3], Owner::META_SOURCE, 'other-feed');
        $mixed = $this->import($templateId, $this->upload(self::csv('MR', 1, 2, 3)));
        self::assertSame('refused', $mixed['missing']['verdict'] ?? null);
        self::assertContains(
            'Missing entries were left alone: owner shop-ref also has entries created from another saved source (other-feed);'
            . ' give each feed its own owner',
            $mixed['warnings'],
        );

        // With the option raised, the same feed applies.
        delete_post_meta($ids[3], Owner::META_SOURCE);
        self::assertSame([], $this->removed, 'a refused phase fires nothing');
        $raised = $this->import($templateId, $this->upload(self::csv('MR', 1)), ['missing' => ['maxPercent' => 75]]);
        self::assertSame(3, $raised['counters']['removed']);
        foreach (array_slice($ids, 1) as $id) {
            self::assertSame('trash', get_post_status($id));
        }
        self::assertCount(3, $this->removed);
    }

    public function test_kept_posts_are_left_alone(): void
    {
        $templateId = $this->saveTemplate('Missing kept', self::missingTemplate('shop-kept', ['action' => 'trash', 'maxPercent' => 100]));
        $this->import($templateId, $this->upload(self::csv('MK', 1, 2, 3, 4, 5)));
        [$edited, $pending, $locked, $foreign] = array_map(static fn (int $n): int => self::postFor('MK' . $n)->ID, [2, 3, 4, 5]);
        wp_update_post(['ID' => $edited, 'post_title' => 'Edited by hand']);
        wp_update_post(['ID' => $pending, 'post_status' => 'pending']);
        $editor = wp_insert_user(['user_login' => 'kept-editor', 'user_pass' => wp_generate_password(), 'role' => 'editor']);
        self::assertIsInt($editor);
        update_post_meta($locked, '_edit_lock', time() . ':' . $editor);
        $other = $this->saveTemplate('Missing kept other', self::missingTemplate('shop-other', ['action' => 'trash']));
        $this->import($other, $this->upload(self::csv('MK', 5)));
        self::assertSame('', get_post_meta($foreign, '_flux_importer_id', true), 'another owner\'s record took it');

        $job = $this->import($templateId, $this->upload(self::csv('MK', 1)));
        $byId = [];
        foreach (array_slice(self::rows((int) $job['id']), 1) as $row) {
            $byId[$row->entityId] = $row;
        }
        // A status an editor set is an edit, which the verdicts check first.
        self::assertSame(['missing_edited', 'missing_edited'], [
            $byId[$edited]->warnings[0]['code'] ?? null,
            $byId[$pending]->warnings[0]['code'] ?? null,
        ]);
        self::assertSame([RecordRow::LOCKED, 'locked'], [$byId[$locked]->status, $byId[$locked]->errors[0]['code'] ?? null]);
        self::assertArrayNotHasKey($foreign, $byId, 'a post of no owner is no candidate');
        self::assertSame(0, $job['counters']['removed']);
        foreach ([$edited, $locked, $foreign] as $id) {
            self::assertSame('publish', get_post_status($id));
        }
        self::assertSame('pending', get_post_status($pending));
        self::assertSame([], $this->removed);
    }

    /**
     * The schedule's body; part 2 adds its `missing` setting.
     *
     * @param  array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function scheduleBody(array $body): array
    {
        return $body + ['missing' => 'template'];
    }

    private function makeDue(ScheduleRepository $schedules, string $id): void
    {
        $row = $schedules->find($id);
        self::assertIsArray($row);
        self::assertNotNull($schedules->write($id, (int) $row['version'], [
            'nextRunAt' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 60),
        ]));
    }
}
