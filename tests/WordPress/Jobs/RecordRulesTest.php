<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\Fingerprints;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Jobs\Rules;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * The record rules on a real WordPress (parity slice 8, spec M1-M5): `rules.mode`'s skips are EmDash's `unchanged` with
 * a warning (Ruling 35), `updateFields` narrows updates, `protectEdited` keeps what an editor changed, and a record of
 * another owner takes the stamp away.
 */
final class RecordRulesTest extends TestCase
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

    /**
     * @param  array<string, mixed> $rules
     * @return array<string, mixed>
     */
    private static function ruled(array $rules): array
    {
        return ['rules' => $rules] + self::postsTemplate();
    }

    public function test_create_only_conflicts_on_existing(): void
    {
        $templateId = $this->saveTemplate('Create only', self::ruled(['mode' => 'create']));
        $this->import($templateId, $this->upload("sku,name,price\nCO1,Lamp,12\n"));
        $lamp = self::postFor('CO1')->ID;

        $csv = "sku,name,price\nCO1,Lamp Two,13\nCO2,Clock,7\n";
        $dry = $this->dryRun($templateId, $this->upload($csv));
        $planned = self::rows((int) $dry['id']);
        self::assertSame([RecordRow::PLANNED, 'unchanged'], [$planned[0]->status, $planned[0]->action]);
        self::assertSame([['code' => 'exists', 'message' => Rules::EXISTS_MESSAGE]], $planned[0]->warnings);
        self::assertSame(
            'Skipped: the entry exists and the import only creates entries (mode create)',
            Rules::EXISTS_MESSAGE,
            'EmDash\'s message, word for word',
        );

        $job = $this->import($templateId, $this->upload($csv));
        self::assertSame([1, 1, 0], [$job['counters']['created'], $job['counters']['unchanged'], $job['counters']['conflict']]);
        $rows = self::rows((int) $job['id']);
        self::assertSame(RecordRow::UNCHANGED, $rows[0]->status, 'an existing entity is skipped as unchanged (Ruling 35)');
        self::assertSame($lamp, $rows[0]->entityId);
        self::assertSame([['code' => 'exists', 'message' => Rules::EXISTS_MESSAGE]], $rows[0]->warnings);
        self::assertSame('Lamp', get_post($lamp)->post_title, 'and left as it is');
        self::assertSame('Clock', self::postFor('CO2')->post_title);
    }

    public function test_update_only_conflicts_on_missing(): void
    {
        $seed = $this->saveTemplate('Update only seed');
        $this->import($seed, $this->upload("sku,name,price\nUO1,Lamp,12\n"));
        $lamp = self::postFor('UO1')->ID;
        $templateId = $this->saveTemplate('Update only', self::ruled(['mode' => 'update']));

        $csv = "sku,name,price\nUO1,Lamp Two,13\nUO2,Clock,7\n";
        $dry = $this->dryRun($templateId, $this->upload($csv));
        $planned = self::rows((int) $dry['id']);
        self::assertSame([RecordRow::PLANNED, 'unchanged'], [$planned[1]->status, $planned[1]->action]);
        self::assertSame([['code' => 'not_found', 'message' => Rules::NOT_FOUND_MESSAGE]], $planned[1]->warnings);

        $job = $this->import($templateId, $this->upload($csv));
        self::assertSame([0, 1, 1], [$job['counters']['created'], $job['counters']['updated'], $job['counters']['unchanged']]);
        $rows = self::rows((int) $job['id']);
        self::assertSame(RecordRow::UNCHANGED, $rows[1]->status, 'a missing entity is skipped as unchanged (Ruling 35)');
        self::assertNull($rows[1]->entityId);
        self::assertSame([['code' => 'not_found', 'message' => Rules::NOT_FOUND_MESSAGE]], $rows[1]->warnings);
        self::assertSame(
            'Skipped: no entry has this key and the import only updates entries (mode update)',
            Rules::NOT_FOUND_MESSAGE,
        );
        self::assertSame([], self::postsFor('UO2'), 'nothing is created');
        self::assertSame('Lamp Two', get_post($lamp)->post_title);
    }

    public function test_update_fields_limit(): void
    {
        $templateId = $this->saveTemplate('Update fields', self::ruled(['updateFields' => ['meta:price']]));
        $first = $this->import($templateId, $this->upload("sku,name,price\nUF1,Lamp,12\n"));
        self::assertSame(1, $first['counters']['created'], 'a create writes every mapping');
        $lamp = self::postFor('UF1')->ID;
        self::assertSame(['Lamp', '12'], [get_post($lamp)->post_title, get_post_meta($lamp, 'price', true)]);
        $fingerprints = get_post_meta($lamp, Fingerprints::META_KEY, true);
        self::assertIsArray($fingerprints);

        $second = $this->import($templateId, $this->upload("sku,name,price\nUF1,Lamp Two,13\n"));
        self::assertSame(1, $second['counters']['updated']);
        self::assertSame(['meta:price'], array_column(self::rows((int) $second['id'])[0]->changes, 'field'));
        self::assertSame('Lamp', get_post($lamp)->post_title, 'an unlisted field is never updated');
        self::assertSame('13', get_post_meta($lamp, 'price', true));
        $after = get_post_meta($lamp, Fingerprints::META_KEY, true);
        self::assertIsArray($after);
        self::assertSame($fingerprints['post_title'], $after['post_title'], 'nor fingerprinted again');
        self::assertNotSame($fingerprints['meta:price'], $after['meta:price']);

        $third = $this->import($templateId, $this->upload("sku,name,price\nUF1,Lamp Three,13\n"));
        self::assertSame(1, $third['counters']['unchanged'], 'a change to an unlisted field alone changes nothing');
        self::assertSame('Lamp', get_post($lamp)->post_title);
    }

    public function test_protect_edited_skips_after_manual_edit(): void
    {
        $templateId = $this->saveTemplate('Protect edited', self::ruled(['protectEdited' => true]));
        $this->import($templateId, $this->upload("sku,name,price\nPE1,Lamp,12\n"));
        $lamp = self::postFor('PE1')->ID;

        // An editor renames it in the admin.
        wp_update_post(['ID' => $lamp, 'post_title' => 'Lamp (edited)']);

        $job = $this->import($templateId, $this->upload("sku,name,price\nPE1,Lamp Two,13\n"));
        self::assertSame(1, $job['counters']['updated'], 'the other field is still written');
        $row = self::rows((int) $job['id'])[0];
        self::assertSame(['meta:price'], array_column($row->changes, 'field'));
        self::assertSame(
            [['field' => 'post_title', 'code' => 'field_edited', 'message' => Rules::FIELD_EDITED_MESSAGE]],
            $row->warnings,
        );
        self::assertSame(
            'Not updated: the value was changed outside the import since the import last wrote it',
            Rules::FIELD_EDITED_MESSAGE,
        );
        self::assertSame('Lamp (edited)', get_post($lamp)->post_title, 'the editor\'s title stays');
        self::assertSame('13', get_post_meta($lamp, 'price', true));

        // An edit with nothing else to write leaves the record unchanged, with the warning.
        $again = $this->import($templateId, $this->upload("sku,name,price\nPE1,Lamp Two,13\n"));
        self::assertSame(1, $again['counters']['unchanged']);
        self::assertSame('field_edited', self::rows((int) $again['id'])[0]->warnings[0]['code'] ?? null);

        // Once the feed says what the editor wrote, protection lifts, and a later change is written.
        $this->import($templateId, $this->upload("sku,name,price\nPE1,Lamp (edited),13\n"));
        $lifted = $this->import($templateId, $this->upload("sku,name,price\nPE1,Lamp Three,13\n"));
        self::assertSame(1, $lifted['counters']['updated']);
        self::assertSame([], self::rows((int) $lifted['id'])[0]->warnings);
        self::assertSame('Lamp Three', get_post($lamp)->post_title);
    }

    public function test_a_record_of_another_owner_takes_the_stamp_away(): void
    {
        $owned = $this->saveTemplate('Owner A', self::ruled(['owner' => 'feed-a']));
        $this->import($owned, $this->upload("sku,name,price\nOW1,Lamp,12\nOW2,Clock,7\n"));
        $lamp = self::postFor('OW1')->ID;
        $clock = self::postFor('OW2')->ID;
        self::assertSame('feed-a', get_post_meta($lamp, '_flux_importer_id', true), 'a create stamps the owner');

        // Template B, with another owner, reads OW1 unchanged; template C, with none, is skipped by its mode on OW2.
        $other = $this->saveTemplate('Owner B', self::ruled(['owner' => 'feed-b']));
        $dry = $this->dryRun($other, $this->upload("sku,name,price\nOW1,Lamp,12\n"));
        self::assertSame('feed-a', get_post_meta($lamp, '_flux_importer_id', true), 'a dry run takes nothing away');
        $this->import($other, $this->upload("sku,name,price\nOW1,Lamp,12\n"));
        self::assertSame('', get_post_meta($lamp, '_flux_importer_id', true), 'an unchanged record of B takes it away');
        self::assertSame(RecordRow::PLANNED, self::rows((int) $dry['id'])[0]->status);

        $none = $this->saveTemplate('Owner none', self::ruled(['mode' => 'create']));
        $this->import($none, $this->upload("sku,name,price\nOW2,Clock,7\n"));
        self::assertSame('', get_post_meta($clock, '_flux_importer_id', true), 'so does a skip of a template without one');

        // An update by the owner's own template keeps no stamp it has lost, and never stamps again.
        $this->import($owned, $this->upload("sku,name,price\nOW1,Lamp Two,12\nOW2,Clock,7\n"));
        self::assertSame('', get_post_meta($lamp, '_flux_importer_id', true));
    }
}
