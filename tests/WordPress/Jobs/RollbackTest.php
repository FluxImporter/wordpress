<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Jobs\Hooks;
use FluxImporter\Jobs\Journal;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Jobs\Retention;
use FluxImporter\Jobs\Rollback;
use FluxImporter\Jobs\RollbackPlan;
use FluxImporter\Plugin;
use FluxImporter\Template\Template;
use FluxImporter\Tests\WordPress\TestCase;
use WP_User;

/**
 * The run journal and rollback (parity slice 7, spec R1-R16): a rollback deletes what the import created, restores
 * what it updated (core fields, every meta key it wrote, terms) and keeps whatever changed since; the dry rollback
 * counts what the real one does and changes nothing; a killed rollback step resumes; retention prunes after 30 days.
 */
final class RollbackTest extends TestCase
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

    public function test_deletes_created_restores_updated(): void
    {
        $templateId = $this->saveTemplate('Roll back');
        $this->import($templateId, $this->upload("sku,name,price\nR1,Lamp,12\n"));
        $lamp = self::postFor('R1')->ID;
        $job = $this->import($templateId, $this->upload("sku,name,price\nR1,Lamp Two,13\nR2,Clock,7\n"));
        self::assertSame([1, 1], [$job['counters']['created'], $job['counters']['updated']]);
        $clock = self::postFor('R2')->ID;

        $created = $this->call('POST', '/jobs/' . $job['id'] . '/rollback');
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $rollback = $created->get_data();
        self::assertSame(['rollback', false, (int) $job['id']], [$rollback['kind'], $rollback['dryRun'], $rollback['rollbackOf']]);
        $done = $this->drive((int) $rollback['id']);

        self::assertSame('completed', $done['status']);
        self::assertSame('trash', get_post_status($clock), 'the created post goes to the Trash');
        self::assertSame('Lamp', get_post($lamp)->post_title, 'the updated post has its title back');
        self::assertSame('12', get_post_meta($lamp, 'price', true), 'and its meta');
        self::assertSame(
            ['toDelete' => 1, 'toRestore' => 1, 'toBringBack' => 0, 'kept' => 0, 'gone' => 0],
            $done['plan'],
        );
        self::assertSame((int) $rollback['id'], self::runner()->get((int) $job['id'])['rolledBackBy']);

        $again = $this->call('POST', '/jobs/' . $job['id'] . '/rollback');
        self::assertSame(409, $again->get_status());
        self::assertSame('invalid_transition', $again->get_data()['code']);
        $resume = $this->call('POST', '/jobs/' . $job['id'] . '/resume');
        self::assertSame(409, $resume->get_status(), 'a rolled-back import cannot come back behind the rollback');
    }

    public function test_keeps_entries_edited_since(): void
    {
        $templateId = $this->saveTemplate('Edited since');
        $this->import($templateId, $this->upload("sku,name,price\nE0,Base,1\n"));
        $job = $this->import(
            $templateId,
            $this->upload("sku,name,price\nE0,Base,2\nE1,Lamp,12\nE2,Clock,7\nE3,Board,3\n"),
        );
        $base = self::postFor('E0')->ID;
        $lamp = self::postFor('E1')->ID;
        $clock = self::postFor('E2')->ID;
        $board = self::postFor('E3')->ID;

        // An editor changes the updated post's meta and the created lamp's title; another user edits the board.
        update_post_meta($base, 'price', '99');
        wp_update_post(['ID' => $lamp, 'post_title' => 'Lamp (edited)']);
        $editor = (int) wp_insert_user(['user_login' => 'rb-editor-' . wp_rand(), 'user_pass' => 'x', 'role' => 'editor']);
        require_once ABSPATH . 'wp-admin/includes/post.php';
        wp_set_current_user($editor);
        wp_set_post_lock($board);
        wp_set_current_user(1);

        $rollback = Plugin::getInstance()->container()->get(Rollback::class);
        $id = $rollback->start((int) $job['id']);
        $done = self::runner()->runToEnd($id);

        self::assertSame('completed', $done['status']);
        self::assertSame('99', get_post_meta($base, 'price', true), 'the editor\'s value stays');
        self::assertSame('Lamp (edited)', get_post($lamp)->post_title, 'the edited created post stays');
        self::assertNotNull(get_post($board), 'the locked post stays');
        self::assertSame('trash', get_post_status($clock), 'the untouched created post goes');
        self::assertSame(
            ['toDelete' => 1, 'toRestore' => 0, 'toBringBack' => 0, 'kept' => 3, 'gone' => 0],
            $done['plan'],
        );
        $byEntity = [];
        foreach (self::rows($id) as $row) {
            $byEntity[$row->entityId] = $row;
        }
        self::assertSame(RecordRow::CONFLICT, $byEntity[$base]->status);
        self::assertSame('rollback_changed', $byEntity[$base]->errors[0]['code']);
        self::assertSame(RecordRow::CONFLICT, $byEntity[$lamp]->status);
        self::assertSame(RecordRow::LOCKED, $byEntity[$board]->status);
        self::assertSame(RecordRow::REVERTED, $byEntity[$clock]->status);
    }

    public function test_dry_rollback_counts_match_real_rollback(): void
    {
        $templateId = $this->saveTemplate('Dry rollback');
        $this->import($templateId, $this->upload("sku,name,price\nD0,Base,1\nD9,Other,9\n"));
        $job = $this->import(
            $templateId,
            $this->upload("sku,name,price\nD0,Base,2\nD9,Other,8\nD1,Lamp,12\nD2,Clock,7\nD3,Board,3\n"),
        );
        $other = self::postFor('D9')->ID;
        $lamp = self::postFor('D1')->ID;
        $board = self::postFor('D3')->ID;
        update_post_meta($other, 'price', '50');
        wp_delete_post($board, true);

        $rollback = Plugin::getInstance()->container()->get(Rollback::class);
        $plan = $rollback->plan((int) $job['id']);

        self::assertInstanceOf(RollbackPlan::class, $plan);
        self::assertSame(
            ['toDelete' => 2, 'toRestore' => 1, 'toBringBack' => 0, 'kept' => 1, 'gone' => 1],
            $plan->toArray(),
        );
        self::assertNotNull(get_post($lamp), 'the dry rollback deleted nothing');
        self::assertSame('2', get_post_meta(self::postFor('D0')->ID, 'price', true), 'and restored nothing');
        self::assertNull(self::runner()->get((int) $job['id'])['rolledBackBy'], 'nor marked the import');

        $real = self::runner()->runToEnd($rollback->start((int) $job['id']));
        self::assertSame($plan->toArray(), $real['plan'], 'the real rollback did what the dry one counted');
        self::assertSame('trash', get_post_status($lamp));
        self::assertSame('1', get_post_meta(self::postFor('D0')->ID, 'price', true));
    }

    public function test_restores_meta_and_terms(): void
    {
        $lamps = (int) wp_insert_term('rb-Lamps-' . wp_rand(), 'category')['term_id'];
        $template = self::postsTemplate();
        $template['fields']['meta:colour'] = ['type' => 'text', 'from' => 'colour'];
        $template['fields']['meta:sizes'] = ['type' => 'json', 'from' => 'sizes'];
        $template['taxonomies'] = ['category' => ['from' => 'cat', 'create' => true]];
        $templateId = $this->saveTemplate('Meta and terms', $template);
        $lampsSlug = get_term($lamps)->slug;
        $this->import($templateId, $this->upload(
            "sku,name,price,colour,sizes,cat\nM1,Lamp,12,,\"[1,2]\",{$lampsSlug}\n",
        ));
        $post = self::postFor('M1')->ID;
        add_post_meta($post, 'colour', 'kept-by-another-plugin');
        $beforeMeta = get_post_meta($post);
        $beforeTerms = wp_get_object_terms($post, 'category', ['fields' => 'ids']);

        $job = $this->import($templateId, $this->upload(
            "sku,name,price,colour,sizes,cat\nM1,Lamp,13,red,\"{\"\"a\"\":[3]}\",rb-clocks-new\n",
        ));
        self::assertSame(1, $job['counters']['updated'], (string) wp_json_encode(self::rows((int) $job['id'])));
        self::assertNotSame($beforeTerms, wp_get_object_terms($post, 'category', ['fields' => 'ids']));

        $id = Plugin::getInstance()->container()->get(Rollback::class)->start((int) $job['id']);
        self::assertSame('completed', self::runner()->runToEnd($id)['status']);

        wp_cache_flush();
        $afterMeta = get_post_meta($post);
        // Each key's values, not the keys' order: a restored key is stored again, after the others.
        ksort($beforeMeta);
        ksort($afterMeta);
        self::assertSame($beforeMeta, $afterMeta, 'every meta key the template wrote is as it was');
        self::assertSame([1, 2], get_post_meta($post, 'sizes', true), 'arrays come back as arrays');
        self::assertSame($beforeTerms, wp_get_object_terms($post, 'category', ['fields' => 'ids']));

        // A user's rollback puts back its fields and meta, never its password.
        $users = [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'user'],
            'key'     => ['from' => 'sku'],
            'fields'  => [
                'user_login' => ['type' => 'text', 'from' => 'sku'],
                'first_name' => ['type' => 'text', 'from' => 'first'],
                'user_pass'  => ['type' => 'text', 'from' => 'pass'],
                'meta:price' => ['type' => 'number', 'from' => 'price'],
            ],
            'rules'   => ['updateFields' => ['user_pass', 'first_name', 'meta:price']],
        ];
        $usersId = $this->saveTemplate('User rollback', $users);
        $this->import($usersId, $this->upload("sku,first,pass,price\nrb-user-1,Ann,first-Pass-1,1\n"));
        $job = $this->import($usersId, $this->upload("sku,first,pass,price\nrb-user-1,Bea,second-Pass-2,2\n"));
        $user = get_user_by('login', 'rb-user-1');
        self::assertInstanceOf(WP_User::class, $user);
        $hash = $user->user_pass;

        $mails = 0;
        $count = static function () use (&$mails): bool {
            ++$mails;
            return false;
        };
        add_filter('send_password_change_email', $count);
        add_filter('send_email_change_email', $count);
        try {
            $id = Plugin::getInstance()->container()->get(Rollback::class)->start((int) $job['id']);
            self::assertSame('completed', self::runner()->runToEnd($id)['status']);
        } finally {
            remove_filter('send_password_change_email', $count);
            remove_filter('send_email_change_email', $count);
        }
        clean_user_cache($user->ID);
        $user = get_user_by('id', $user->ID);
        self::assertSame('Ann', $user->first_name);
        self::assertSame('1', get_user_meta($user->ID, 'price', true));
        self::assertSame($hash, $user->user_pass, 'the password is never touched');
        self::assertSame(0, $mails);
        global $wpdb;
        $journal = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT GROUP_CONCAT(CONCAT(IFNULL(scope, ''), IFNULL(prior, ''), IFNULL(written, ''))) FROM {$wpdb->prefix}fluximporter_journal WHERE job_id = %d",
            (int) $job['id'],
        ));
        self::assertStringNotContainsString('user_pass', $journal, 'the journal never holds a password');
    }

    public function test_rollback_resumes_after_killed_step(): void
    {
        $prefix = 'rbkill-' . bin2hex(random_bytes(4));
        $this->cleanup[] = $this->commitForChildren($prefix);
        $import = $this->committedJob($prefix, 5);
        self::assertSame('completed', self::runner()->runToEnd($import)['status']);
        $id = Plugin::getInstance()->container()->get(Rollback::class)->start($import);

        // The process dies inside the third delete, after WordPress moved the post to the Trash.
        $out = self::child(sprintf(
            '$n = 0; add_action("trashed_post", function () use (&$n) { if (3 === ++$n) { echo "killed"; exit(1); } });'
            . ' \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\JobRunner::class)->step(%d);',
            $id,
        ));
        self::assertStringEndsWith('killed', $out);
        $rows = self::rows($id);
        self::assertSame(
            [RecordRow::WRITING, RecordRow::REVERTED, RecordRow::REVERTED],
            array_map(static fn (RecordRow $r): string => $r->status, $rows),
        );

        $removed = [];
        $listen = static function (int $object, array $context) use (&$removed): void {
            $removed[] = $context['key'];
        };
        add_action(Hooks::RECORD_REMOVED, $listen, 10, 2);
        try {
            $done = self::runner()->runToEnd($id);
        } finally {
            remove_action(Hooks::RECORD_REMOVED, $listen, 10);
        }

        self::assertSame('completed', $done['status']);
        self::assertSame(5, $done['counters']['reverted']);
        self::assertSame(0, $done['counters']['failed'] + $done['counters']['conflict']);
        self::assertSame([$prefix . '-3', $prefix . '-2', $prefix . '-1'], $removed, 'the killed delete is finished');
        for ($i = 1; $i <= 5; ++$i) {
            self::assertSame([], self::postsFor($prefix . '-' . $i));
        }
    }

    public function test_retention_prunes_after_30_days(): void
    {
        global $wpdb;
        $templateId = $this->saveTemplate('Retention');
        $old = (int) $this->import($templateId, $this->upload("sku,name,price\nT1,Lamp,1\n"))['id'];
        $held = (int) $this->import($templateId, $this->upload("sku,name,price\nT1,Lamp,2\n"))['id'];
        $recent = (int) $this->import($templateId, $this->upload("sku,name,price\nT1,Lamp,3\n"))['id'];
        $rollback = Plugin::getInstance()->container()->get(Rollback::class);
        $heldBy = $rollback->start($held);
        self::runner()->runToEnd($heldBy);
        $unfinished = self::runner()->create(
            $templateId,
            new \FluxImporter\Jobs\JobSource(\FluxImporter\Jobs\JobSource::FILE, $this->tempFile("sku,name,price\nT2,Clock,1\n")),
            ['origin' => 'cli'],
        );
        $longAgo = gmdate('Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS);
        foreach ([$old, $held, $unfinished] as $job) {
            $wpdb->update($wpdb->prefix . 'fluximporter_jobs', ['created_at' => $longAgo], ['id' => $job]);
        }
        $journal = static fn (int $job): int => (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}fluximporter_journal WHERE job_id = %d",
            $job,
        ));
        $records = static fn (int $job): int => (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}fluximporter_records WHERE job_id = %d",
            $job,
        ));
        self::assertSame([1, 1], [$journal($old), $records($old)]);

        $pruned = Plugin::getInstance()->container()->get(Retention::class)->prune(60.0);

        self::assertSame(1, $pruned['jobs']);
        self::assertNull(self::jobRows()->find($old), 'the old import is gone');
        self::assertSame([0, 0], [$journal($old), $records($old)], 'with its journal and record rows');
        self::assertNotNull(self::jobRows()->find($held), 'an import a rollback names stays while the rollback does');
        self::assertNotNull(self::jobRows()->find($recent));
        self::assertNotNull(self::jobRows()->find($unfinished), 'an unfinished job is never pruned');

        $wpdb->update($wpdb->prefix . 'fluximporter_jobs', ['created_at' => $longAgo], ['id' => $heldBy]);
        $pruned = Plugin::getInstance()->container()->get(Retention::class)->prune(60.0);
        self::assertSame(2, $pruned['jobs'], 'the rollback and its import go together');
        self::assertNull(self::jobRows()->find($held));
        self::assertNull(self::jobRows()->find($heldBy));
        self::assertSame([0, 0, 0], [$journal($held), $records($held), $records($heldBy)]);
    }

    public function test_rollback_fires_restore_and_delete_hooks(): void
    {
        $templateId = $this->saveTemplate('Rollback hooks');
        $this->import($templateId, $this->upload("sku,name,price\nH0,Gone,1\nH1,Lamp,12\n"));
        $job = $this->import($templateId, $this->upload("sku,name,price\nH1,Lamp,13\nH2,Clock,7\n"));
        $gone = self::postFor('H0')->ID;
        $lamp = self::postFor('H1')->ID;
        $clock = self::postFor('H2')->ID;

        // What slice 8's missing phase will do: journal the entity it removes, then trash it.
        $journal = Plugin::getInstance()->container()->get(Journal::class);
        $template = Template::fromValidated(self::object(self::postsTemplate()));
        self::assertNull($journal->begin((int) $job['id'], 1000, $template, 'H0', $gone, Journal::REMOVE));
        wp_trash_post($gone);
        $journal->wrote((int) $job['id'], $template, 'H0', $gone);

        $written = [];
        $removed = [];
        $finished = [];
        $onWritten = static function (int $id, array $context) use (&$written): void {
            $written[] = [$id, $context['action'], $context['job_id'], $context['rollback_of'] ?? null];
        };
        $onRemoved = static function (int $id, array $context) use (&$removed): void {
            $removed[] = [$id, $context['action'], $context['key']];
        };
        $onFinished = static function (int $id, array $summary) use (&$finished): void {
            $finished[] = [$id, $summary['kind'], $summary['status']];
        };
        add_action(Hooks::RECORD_WRITTEN, $onWritten, 10, 2);
        add_action(Hooks::RECORD_REMOVED, $onRemoved, 10, 2);
        add_action(Hooks::JOB_FINISHED, $onFinished, 10, 2);
        try {
            $id = Plugin::getInstance()->container()->get(Rollback::class)->start((int) $job['id']);
            self::runner()->runToEnd($id);
            // A further step of the finished rollback announces nothing again.
            self::runner()->step($id);
        } finally {
            remove_action(Hooks::RECORD_WRITTEN, $onWritten, 10);
            remove_action(Hooks::RECORD_REMOVED, $onRemoved, 10);
            remove_action(Hooks::JOB_FINISHED, $onFinished, 10);
        }

        self::assertSame([
            [$gone, 'restore', $id, (int) $job['id']],
            [$lamp, 'restore', $id, (int) $job['id']],
        ], $written, 'the post brought back from Trash and the updated post are restored, newest first');
        self::assertSame([[$clock, 'trash', 'H2']], $removed, 'a created post goes to the Trash');
        self::assertSame([[$id, 'rollback', 'completed']], $finished);
        self::assertSame('publish', get_post_status($gone), 'brought back as it was');
        self::assertSame(
            ['toDelete' => 1, 'toRestore' => 1, 'toBringBack' => 1, 'kept' => 0, 'gone' => 0],
            self::runner()->get($id)['plan'],
        );
    }

    public function test_the_tick_finishes_a_rollback_in_the_background(): void
    {
        $templateId = $this->saveTemplate('Background');
        $job = $this->import($templateId, $this->upload("sku,name,price\nG1,Lamp,1\nG2,Clock,2\n"));
        $id = Plugin::getInstance()->container()->get(Rollback::class)->start((int) $job['id']);
        // The dialog closed before it stepped the rollback, and nobody is signed in.
        wp_set_current_user(0);
        $removedBy = [];
        $listen = static function () use (&$removedBy): void {
            $removedBy[] = get_current_user_id();
        };
        add_action(Hooks::RECORD_REMOVED, $listen);
        $c = Plugin::getInstance()->container();
        $jobs = new \FluxImporter\Schedules\RunnerJobs(
            self::runner(),
            self::jobRows(),
            $c->get(Retention::class),
        );
        try {
            $more = $jobs->stepRollbacks(20.0);
        } finally {
            remove_action(Hooks::RECORD_REMOVED, $listen);
        }

        self::assertFalse($more);
        self::assertSame('completed', self::runner()->get($id)['status']);
        self::assertSame('trash', get_post_status(self::trashed('G1')));
        self::assertSame([1, 1], $removedBy, 'as the user who started the rollback');
        self::assertSame(0, get_current_user_id());
        self::assertFalse($jobs->stepRollbacks(20.0), 'nothing is left to step');
    }

    public function test_dry_rollback_fires_no_hook(): void
    {
        $templateId = $this->saveTemplate('Quiet rollback');
        $this->import($templateId, $this->upload("sku,name,price\nQ1,Lamp,12\n"));
        $job = $this->import($templateId, $this->upload("sku,name,price\nQ1,Lamp,13\nQ2,Clock,7\n"));

        $fired = [];
        $listen = static function (int $id) use (&$fired): void {
            $fired[] = $id;
        };
        foreach ([Hooks::RECORD_WRITTEN, Hooks::RECORD_REMOVED, Hooks::JOB_FINISHED] as $hook) {
            add_action($hook, $listen);
        }
        try {
            $plan = Plugin::getInstance()->container()->get(Rollback::class)->plan((int) $job['id']);
        } finally {
            foreach ([Hooks::RECORD_WRITTEN, Hooks::RECORD_REMOVED, Hooks::JOB_FINISHED] as $hook) {
                remove_action($hook, $listen);
            }
        }

        self::assertSame(['toDelete' => 1, 'toRestore' => 1], array_slice($plan->toArray(), 0, 2));
        self::assertSame([], $fired);
        self::assertSame('13', get_post_meta(self::postFor('Q1')->ID, 'price', true));
    }

    /**
     * The post in the Trash with the key.
     */
    private static function trashed(string $key): int
    {
        $posts = get_posts([
            'post_type'        => 'post',
            'post_status'      => 'trash',
            'meta_key'         => '_flux_importer_key', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'fields'           => 'ids',
            'suppress_filters' => true,
        ]);
        self::assertCount(1, $posts);

        return (int) $posts[0];
    }

    /**
     * The template as the engine reads it.
     *
     * @param  array<string, mixed> $template
     * @return array<string, mixed>
     */
    private static function object(array $template): array
    {
        $plain = json_decode(JsonValue::encode($template), true);

        return is_array($plain) ? $plain : [];
    }
}
