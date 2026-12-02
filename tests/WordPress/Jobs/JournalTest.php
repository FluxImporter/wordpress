<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\Journal;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Plugin;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * The run journal (spec R1-R5): one row per real import and entity, written ahead of the first write (first touch
 * wins) and finished after it; nothing for dry runs or unchanged records; a snapshot over 1 MiB refuses the record.
 */
final class JournalTest extends TestCase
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

    public function test_first_touch_wins_and_the_write_is_fingerprinted(): void
    {
        $templateId = $this->saveTemplate('First touch');
        $job = $this->import($templateId, $this->upload("sku,name,price\nJ1,Lamp,1\nJ1,Lamp,2\n"));
        $post = self::postFor('J1')->ID;

        $rows = self::journal()->next((int) $job['id'], false, 0, 10);
        self::assertCount(1, $rows, 'a key the feed names twice has one journal row');
        self::assertSame([Journal::CREATE, $post, 0, null], [
            $rows[0]['kind'],
            $rows[0]['objectId'],
            $rows[0]['seq'],
            $rows[0]['prior'],
        ]);
        self::assertIsArray($rows[0]['written']);
        self::assertArrayHasKey('modified', $rows[0]['written'], 'a created post is fingerprinted with its last save');
        self::assertArrayHasKey('meta.price', $rows[0]['written']);
        self::assertArrayNotHasKey('meta._flux_importer_fp', $rows[0]['written']);
    }

    public function test_an_update_keeps_what_the_entity_held(): void
    {
        $templateId = $this->saveTemplate('Prior values');
        $this->import($templateId, $this->upload("sku,name,price\nJ2,Lamp,12\n"));
        $job = $this->import($templateId, $this->upload("sku,name,price\nJ2,Lamp Two,13\n"));

        $row = self::journal()->next((int) $job['id'], false, 0, 10)[0];
        self::assertSame(Journal::UPDATE, $row['kind']);
        self::assertIsArray($row['prior']);
        self::assertSame('Lamp', $row['prior']['core']['post_title']);
        self::assertSame(['12'], $row['prior']['meta']['price']);
        self::assertSame(['J2'], $row['prior']['meta']['_flux_importer_key']);
        self::assertArrayNotHasKey('modified', (array) $row['written'], 'an update is compared by its parts only');
    }

    public function test_dry_runs_and_unchanged_records_journal_nothing(): void
    {
        $templateId = $this->saveTemplate('Nothing');
        $dry = $this->dryRun($templateId, $this->upload("sku,name,price\nJ3,Lamp,1\n"));
        $this->import($templateId, $this->upload("sku,name,price\nJ3,Lamp,1\n"));
        $same = $this->import($templateId, $this->upload("sku,name,price\nJ3,Lamp,1\n"));

        self::assertSame(1, $same['counters']['unchanged']);
        self::assertSame(0, self::journal()->count((int) $dry['id']));
        self::assertSame(0, self::journal()->count((int) $same['id']));
        self::assertTrue($same['journal'], 'a real import keeps a journal, empty or not');
        self::assertFalse($dry['journal']);
    }

    public function test_a_snapshot_over_the_limit_refuses_the_record(): void
    {
        $templateId = $this->saveTemplate('Too large');
        $this->import($templateId, $this->upload("sku,name,price\nJ4,Lamp,1\n"));
        $post = self::postFor('J4')->ID;
        add_post_meta($post, 'price', str_repeat('x', Journal::MAX_BYTES + 1));

        $job = $this->import($templateId, $this->upload("sku,name,price\nJ4,Lamp Two,2\n"));

        self::assertSame(1, $job['counters']['failed']);
        $row = self::rows((int) $job['id'])[0];
        self::assertSame(RecordRow::FAILED, $row->status);
        self::assertSame('journal_too_large', $row->errors[0]['code']);
        self::assertSame('Lamp', get_post($post)->post_title, 'nothing was written');
        self::assertSame(0, self::journal()->count((int) $job['id']));
    }

    private static function journal(): Journal
    {
        return Plugin::getInstance()->container()->get(Journal::class);
    }
}
