<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\Fingerprints;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * The dry run (parity slice 6, spec J8-J11): it plans every record and writes nothing; a real run starts only from a
 * finished one; and a second run of the same source finds every record unchanged, from cron as from the wizard.
 */
final class DryRunTest extends TestCase
{
    use JobFixtures;

    private const CSV = "sku,name,price\nA1,Lamp,12\nA2,Clock,7\nA3,Board,3\n";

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

    public function test_writes_nothing(): void
    {
        global $wpdb;
        $template = self::postsTemplate();
        $template['taxonomies'] = ['category' => ['from' => 'name', 'create' => true]];
        $templateId = $this->saveTemplate('Dry', $template);
        $fileId = $this->upload(self::CSV);
        $posts = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts}");
        $meta = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta}");
        $terms = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->terms}");
        $fired = 0;
        $count = static function () use (&$fired): void {
            ++$fired;
        };
        add_action('save_post', $count);
        add_action('flux_importer/record_written', $count);
        add_action('flux_importer/job_finished', $count);
        try {
            $dry = $this->dryRun($templateId, $fileId);
        } finally {
            remove_action('save_post', $count);
            remove_action('flux_importer/record_written', $count);
            remove_action('flux_importer/job_finished', $count);
        }

        self::assertSame('completed', $dry['status']);
        self::assertTrue($dry['dryRun']);
        self::assertSame(3, $dry['counters']['created']);
        self::assertSame(
            [$posts, $meta, $terms, 0],
            [
                (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts}"),
                (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta}"),
                (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->terms}"),
                $fired,
            ],
            'a dry run writes no post, meta or term and fires nothing',
        );
        $rows = self::rows((int) $dry['id']);
        self::assertSame([RecordRow::PLANNED], array_values(array_unique(array_map(static fn (RecordRow $r): string => $r->status, $rows))));
        self::assertSame('Lamp (new term)', $rows[0]->changes[array_search('taxonomies.category', array_column($rows[0]->changes, 'field'), true)]['after'][0]);
    }

    public function test_plan_create_update_unchanged_with_changes(): void
    {
        $templateId = $this->saveTemplate('Plan');
        $first = $this->import($templateId, $this->upload(self::CSV));
        self::assertSame(['completed', 3], [$first['status'], $first['counters']['created']]);

        $dry = $this->dryRun($templateId, $this->upload("sku,name,price\nA1,Lamp,12\nA2,Clock,8\nA4,Chair,40\n"));
        self::assertSame(
            ['created' => 1, 'updated' => 1, 'unchanged' => 1],
            array_intersect_key($dry['counters'], ['created' => 0, 'updated' => 0, 'unchanged' => 0]),
        );
        $rows = self::rows((int) $dry['id']);
        self::assertSame(['unchanged', 'update', 'create'], array_map(static fn (RecordRow $r): ?string => $r->action, $rows));
        self::assertSame([], $rows[0]->changes);
        self::assertSame([['field' => 'meta:price', 'before' => '7', 'after' => 8]], $rows[1]->changes);
        self::assertSame(self::postFor('A2')->ID, $rows[1]->entityId);
        self::assertNull($rows[2]->entityId);
        self::assertSame(['post_title', 'meta:price'], array_column($rows[2]->changes, 'field'));
        self::assertSame('7', get_post_meta(self::postFor('A2')->ID, 'price', true), 'the dry run changed nothing');

        $changed = $this->call('GET', '/jobs/' . $dry['id'] . '/records?filter=change')->get_data();
        self::assertSame([1, 2], array_column($changed['items'], 'seq'));
        self::assertSame(['A2', 'A4'], array_column($changed['items'], 'sourceKey'));
        self::assertSame(2, $changed['total']);
    }

    public function test_real_run_needs_finished_dry_run(): void
    {
        $templateId = $this->saveTemplate('Gate');
        $fileId = $this->upload(self::CSV);

        $real = $this->call('POST', '/jobs', ['templateId' => $templateId, 'fileId' => $fileId]);
        self::assertSame([409, 'dry_run_required'], [$real->get_status(), $real->get_data()['code']]);

        $created = $this->call('POST', '/jobs', ['templateId' => $templateId, 'fileId' => $fileId, 'dryRun' => true]);
        $id = (int) $created->get_data()['id'];
        $early = $this->call('POST', '/jobs/' . $id . '/start');
        self::assertSame([409, 'dry_run_incomplete', 'created'], [
            $early->get_status(),
            $early->get_data()['code'],
            $early->get_data()['data']['jobStatus'],
        ]);
        $dry = $this->drive($id);

        $started = $this->call('POST', '/jobs/' . $id . '/start');
        self::assertSame(201, $started->get_status());
        $job = $started->get_data();
        self::assertSame([false, $id, 3], [$job['dryRun'], $job['dryRunOf'], $job['recordTotal']]);
        $again = $this->call('POST', '/jobs/' . $id . '/start');
        self::assertSame([200, $job['id']], [$again->get_status(), $again->get_data()['id']], 'starting twice returns the same job');

        $notDry = $this->call('POST', '/jobs/' . $job['id'] . '/start');
        self::assertSame([400, 'not_a_dry_run'], [$notDry->get_status(), $notDry->get_data()['code']]);
        self::assertSame('completed', $this->drive((int) $job['id'])['status']);
        self::assertSame('Lamp', self::postFor('A1')->post_title);

        $empty = $this->dryRun($templateId, $this->upload("sku,name,price\n"));
        $none = $this->call('POST', '/jobs/' . $empty['id'] . '/start');
        self::assertSame([409, 'dry_run_empty'], [$none->get_status(), $none->get_data()['code']]);

        $stale = $this->dryRun($templateId, $fileId);
        $template = self::postsTemplate();
        $template['fields']['meta:sku'] = ['type' => 'text', 'from' => 'sku'];
        $saved = $this->call('PATCH', '/templates/' . $templateId, ['template' => $template, 'revision' => 1]);
        self::assertSame(200, $saved->get_status(), (string) wp_json_encode($saved->get_data()));
        $changed = $this->call('POST', '/jobs/' . $stale['id'] . '/start');
        self::assertSame([409, 'template_changed'], [$changed->get_status(), $changed->get_data()['code']]);
    }

    public function test_unchanged_source_is_unchanged_from_cron_as_from_wizard(): void
    {
        $prefix = 'cron-' . bin2hex(random_bytes(4));
        // The cron run is another process, with DOING_CRON defined, which sees only what is committed.
        $undo = $this->commitForChildren($prefix);
        $taken = 0;
        try {
            $template = self::postsTemplate();
            // Content WordPress filters for a user without unfiltered_html, and a slug it renames on a clash.
            $template['fields']['post_content'] = ['type' => 'text', 'from' => 'body'];
            $template['slug'] = ['from' => 'slug'];
            $templateId = $this->saveTemplate($prefix, $template);
            $taken = (int) wp_insert_post(['post_title' => 'Taken', 'post_name' => $prefix, 'post_status' => 'publish']);
            $csv = "sku,name,price,body,slug\n"
                . "{$prefix}-1,Lamp,12,\"<p>Hi</p><iframe src=\"\"https://example.com/\"\"></iframe>\",{$prefix}\n"
                . "{$prefix}-2,Clock,7,<p>Plain</p>,{$prefix}-clock\n";

            $first = $this->import($templateId, $this->upload($csv));
            self::assertSame(['completed', 2, 0], [$first['status'], $first['counters']['created'], $first['counters']['failed']]);
            $lamp = self::postFor($prefix . '-1');
            self::assertNotSame($prefix, $lamp->post_name, 'WordPress renamed the clashing slug');
            self::assertStringContainsString('<iframe', $lamp->post_content, 'the administrator may post an iframe');
            self::assertIsArray(get_post_meta($lamp->ID, Fingerprints::META_KEY, true));

            // The same file from a schedule: WP-Cron, with no user, in a process of its own.
            $out = self::child(
                sprintf(
                    'wp_set_current_user(0); $r = \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\JobRunner::class);'
                    . ' $id = $r->create(%s, new \FluxImporter\Jobs\JobSource("file", %s), ["origin" => "schedule"]);'
                    . ' $job = $r->runToEnd($id); echo json_encode([wp_doing_cron(), current_user_can("unfiltered_html"),'
                    . ' $job["status"], $job["counters"]]);',
                    var_export($templateId, true),
                    var_export($this->tempFile($csv), true),
                ),
                'define("DOING_CRON", true);',
            );
            $cron = json_decode($out, true);
            self::assertIsArray($cron, $out);
            [$doingCron, $unfiltered, $status, $counters] = $cron;
            self::assertSame([true, false, 'completed'], [$doingCron, $unfiltered, $status]);
            self::assertSame(
                ['created' => 0, 'updated' => 0, 'unchanged' => 2, 'failed' => 0],
                array_intersect_key($counters, ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 0]),
            );
            self::assertSame($lamp->post_content, get_post($lamp->ID)->post_content);

            // And a dry run from the wizard plans nothing either.
            $dry = $this->dryRun($templateId, $this->upload($csv));
            self::assertSame(2, $dry['counters']['unchanged']);
        } finally {
            if ($taken > 0) {
                wp_delete_post($taken, true);
            }
            $undo();
        }
    }
}
