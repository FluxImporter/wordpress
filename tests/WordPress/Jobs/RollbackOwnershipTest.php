<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Importer\JobException;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Jobs\Rollback;
use FluxImporter\Plugin;
use FluxImporter\Tests\WordPress\TestCase;
use WP_Session_Tokens;

/**
 * A rollback changes only what the run owned (WordPress Ruling 30): a create the journal can't prove is never trashed,
 * created posts go to the Trash, and a created post, user or term others have built on is kept; a journal row that
 * can't be saved fails its record before the entity is touched; Resume and a rollback's mark never undo each other.
 */
final class RollbackOwnershipTest extends TestCase
{
    use JobFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function test_a_failed_create_keeps_the_post_a_later_import_made(): void
    {
        $templateId = $this->saveTemplate('Failed create');
        $refuse = static fn (): bool => true;
        add_filter('wp_insert_post_empty_content', $refuse);
        try {
            $failed = $this->import($templateId, $this->upload("sku,name,price\nO1,Lamp,1\n"));
        } finally {
            remove_filter('wp_insert_post_empty_content', $refuse);
        }
        self::assertSame(1, $failed['counters']['failed'], (string) wp_json_encode(self::rows((int) $failed['id'])));
        $this->import($templateId, $this->upload("sku,name,price\nO1,Lamp,2\n"));
        $later = self::postFor('O1')->ID;

        $plan = self::rollback()->plan((int) $failed['id']);
        self::assertSame(
            ['toDelete' => 0, 'toRestore' => 0, 'toBringBack' => 0, 'kept' => 0, 'gone' => 1],
            $plan->toArray(),
        );
        $done = self::runner()->runToEnd(self::rollback()->start((int) $failed['id']));

        self::assertSame('completed', $done['status']);
        self::assertSame('publish', get_post_status($later), 'the later import\'s post stays');
    }

    public function test_created_posts_go_to_the_trash_and_posts_others_built_on_are_kept(): void
    {
        $templateId = $this->saveTemplate('Built on');
        $job = $this->import(
            $templateId,
            $this->upload("sku,name,price\nB1,Plain,1\nB2,Discussed,2\nB3,In a menu,3\nB4,A parent,4\n"),
        );
        $plain = self::postFor('B1')->ID;
        $discussed = self::postFor('B2')->ID;
        $menued = self::postFor('B3')->ID;
        $parent = self::postFor('B4')->ID;
        wp_insert_comment(['comment_post_ID' => $discussed, 'comment_content' => 'Nice', 'comment_approved' => 1]);
        $item = (int) wp_insert_post(['post_type' => 'nav_menu_item', 'post_status' => 'publish', 'post_title' => '']);
        update_post_meta($item, '_menu_item_type', 'post_type');
        update_post_meta($item, '_menu_item_object_id', (string) $menued);
        wp_insert_post(['post_title' => 'Child', 'post_status' => 'publish', 'post_type' => 'post', 'post_parent' => $parent]);

        $done = self::runner()->runToEnd(self::rollback()->start((int) $job['id']));

        self::assertSame(
            ['toDelete' => 1, 'toRestore' => 0, 'toBringBack' => 0, 'kept' => 3, 'gone' => 0],
            $done['plan'],
        );
        self::assertSame('trash', get_post_status($plain), 'a created post goes to the Trash, not away for good');
        foreach ([$discussed, $menued, $parent] as $kept) {
            self::assertSame('publish', get_post_status($kept));
        }
        $codes = [];
        foreach (self::rows((int) $done['id']) as $row) {
            $codes[$row->entityId] = $row->errors[0]['code'] ?? $row->status;
        }
        self::assertSame('rollback_has_content', $codes[$discussed]);
        self::assertSame('rollback_has_content', $codes[$menued]);
        self::assertSame('rollback_has_content', $codes[$parent]);
    }

    public function test_created_users_and_terms_others_built_on_are_kept(): void
    {
        $users = $this->saveTemplate('Members', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'user'],
            'key'     => ['from' => 'sku'],
            'fields'  => [
                'user_login' => ['type' => 'text', 'from' => 'sku'],
                'first_name' => ['type' => 'text', 'from' => 'name'],
            ],
        ]);
        $prefix = 'own-' . wp_rand();
        $job = $this->import($users, $this->upload(
            "sku,name\n{$prefix}-quiet,Ann\n{$prefix}-signed-in,Bea\n{$prefix}-commenter,Cy\n",
        ));
        self::assertSame(3, $job['counters']['created']);
        $quiet = get_user_by('login', $prefix . '-quiet')->ID;
        $signedIn = get_user_by('login', $prefix . '-signed-in')->ID;
        $commenter = get_user_by('login', $prefix . '-commenter')->ID;
        WP_Session_Tokens::get_instance($signedIn)->create(time() + HOUR_IN_SECONDS);
        $post = (int) wp_insert_post(['post_title' => 'Talk', 'post_status' => 'publish']);
        wp_insert_comment(['comment_post_ID' => $post, 'user_id' => $commenter, 'comment_content' => 'Hi']);

        $done = self::runner()->runToEnd(self::rollback()->start((int) $job['id']));

        self::assertSame([1, 2], [$done['plan']['toDelete'], $done['plan']['kept']], 'to delete, kept');
        self::assertFalse(get_userdata($quiet), 'a created user nobody built on goes');
        self::assertNotFalse(get_userdata($signedIn), 'a user who signed in stays');
        self::assertNotFalse(get_userdata($commenter), 'a user who commented stays');

        $terms = $this->saveTemplate('Topics', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'term', 'taxonomy' => 'category'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['name' => ['type' => 'text', 'from' => 'name']],
        ]);
        $job = $this->import($terms, $this->upload("sku,name\nT1,{$prefix} empty\nT2,{$prefix} used\n"));
        $empty = (int) get_term_by('name', $prefix . ' empty', 'category')->term_id;
        $used = (int) get_term_by('name', $prefix . ' used', 'category')->term_id;
        wp_set_object_terms($post, [$used], 'category');

        $done = self::runner()->runToEnd(self::rollback()->start((int) $job['id']));

        self::assertSame([1, 1], [$done['plan']['toDelete'], $done['plan']['kept']], 'to delete, kept');
        self::assertNull(get_term($empty, 'category'), 'an unused created term goes');
        self::assertNotNull(get_term($used, 'category'), 'a term posts were filed under stays');
    }

    public function test_a_journal_row_that_cannot_be_saved_fails_the_record_first(): void
    {
        global $wpdb;
        $templateId = $this->saveTemplate('Journal refused');
        $this->import($templateId, $this->upload("sku,name,price\nN1,Lamp,1\n"));
        $post = self::postFor('N1')->ID;
        $table = $wpdb->prefix . 'fluximporter_journal';
        $break = static fn (string $sql): string => str_starts_with($sql, 'INSERT INTO ' . $table)
            ? 'INSERT INTO ' . $table . ' (no_such_column) VALUES (1)'
            : $sql;
        $job = self::runner()->create(
            $templateId,
            new \FluxImporter\Jobs\JobSource(\FluxImporter\Jobs\JobSource::FILE, $this->tempFile("sku,name,price\nN1,Lamp Two,2\n")),
            ['origin' => 'cli'],
        );
        add_filter('query', $break);
        $suppress = $wpdb->suppress_errors(true);
        try {
            $done = self::runner()->runToEnd($job);
        } finally {
            remove_filter('query', $break);
            $wpdb->suppress_errors($suppress);
        }

        self::assertSame(1, $done['counters']['failed']);
        $row = self::rows($job)[0];
        self::assertSame(RecordRow::FAILED, $row->status);
        self::assertSame('journal_not_saved', $row->errors[0]['code']);
        clean_post_cache($post);
        self::assertSame('Lamp', get_post($post)->post_title, 'the entity was not touched');
    }

    public function test_resume_never_drops_a_rollback_mark(): void
    {
        global $wpdb;
        $templateId = $this->saveTemplate('Resume race');
        $import = (int) $this->import($templateId, $this->upload("sku,name,price\nR1,Lamp,1\n"))['id'];
        $table = $wpdb->prefix . 'fluximporter_jobs';
        $wpdb->update($table, ['status' => 'failed'], ['id' => $import]);
        // A rollback marks the import between the resume's read and its write.
        $marked = false;
        $race = static function (string $sql) use (&$marked, $wpdb, $table, $import): string {
            if (! $marked && str_starts_with($sql, 'UPDATE ' . $table) && str_contains($sql, "'running'")) {
                $marked = true;
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$table} SET stats = %s, version = version + 1 WHERE id = %d",
                    (string) wp_json_encode(['journal' => true, 'rolledBackBy' => 424242]),
                    $import,
                ));
            }
            return $sql;
        };
        add_filter('query', $race);
        try {
            self::runner()->transition($import, 'resume');
            self::fail('The resume should be refused once the import is marked');
        } catch (JobException $e) {
            self::assertSame('invalid_transition', $e->errorCode);
        } finally {
            remove_filter('query', $race);
        }

        $row = (array) self::jobRows()->find($import);
        self::assertSame(424242, $row['stats']['rolledBackBy'] ?? null, 'the mark stays');
        self::assertSame('failed', $row['status']);
    }

    public function test_a_rollback_runs_only_while_its_import_names_it(): void
    {
        $templateId = $this->saveTemplate('Unmarked');
        $import = (int) $this->import($templateId, $this->upload("sku,name,price\nU1,Lamp,1\n"))['id'];
        $id = self::rollback()->start($import);
        $row = (array) self::jobRows()->find($import);
        self::jobRows()->writeAt($import, (int) $row['version'], ['stats' => ['rolledBackBy' => $id + 1] + $row['stats']]);

        $done = self::runner()->runToEnd($id);

        self::assertSame('failed', $done['status']);
        self::assertSame('rollback_not_marked', $done['error']['code']);
        self::assertSame('publish', get_post_status(self::postFor('U1')->ID), 'nothing was rolled back');
    }

    public function test_a_lost_race_to_mark_the_import_is_an_invalid_transition(): void
    {
        global $wpdb;
        $templateId = $this->saveTemplate('Lost race');
        $import = (int) $this->import($templateId, $this->upload("sku,name,price\nL1,Lamp,1\n"))['id'];
        $table = $wpdb->prefix . 'fluximporter_jobs';
        $bump = static function (string $sql) use ($wpdb, $table, $import): string {
            if (str_starts_with($sql, 'UPDATE ' . $table) && str_contains($sql, 'rolledBackBy')) {
                $wpdb->query($wpdb->prepare("UPDATE {$table} SET version = version + 1 WHERE id = %d", $import));
            }
            return $sql;
        };
        add_filter('query', $bump);
        try {
            self::rollback()->start($import);
            self::fail('The rollback should give up');
        } catch (JobException $e) {
            self::assertSame(['invalid_transition', 409], [$e->errorCode, $e->status]);
            self::assertArrayHasKey('reason', $e->data);
        } finally {
            remove_filter('query', $bump);
        }
        self::assertFalse(self::jobRows()->hasRollback($import), 'the rollback job went');
    }

    private static function rollback(): Rollback
    {
        return Plugin::getInstance()->container()->get(Rollback::class);
    }
}
