<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\RecordRow;
use FluxImporter\Jobs\Rules;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * A re-import and an editor's change on a real WordPress, as the shared template format has it (template-format.md §1:
 * `rules` mean what they mean on EmDash). Without `rules.protectEdited` the feed's value is written over the editor's,
 * even when the source didn't change; with it the editor's value stays and the record warns `field_edited`. What kses
 * or slug uniquing makes of a written value is no editor's change, so it never makes an update of its own (spec J9).
 */
final class EditorChangesTest extends TestCase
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
     * @return array<string, mixed>
     */
    private static function protecting(bool $protect): array
    {
        return $protect ? ['rules' => ['protectEdited' => true]] + self::postsTemplate() : self::postsTemplate();
    }

    /**
     * Imports Desk at 10, then an editor renames it.
     *
     * @return array{0: string, 1: int}
     */
    private function editedDesk(string $key, bool $protect): array
    {
        $templateId = $this->saveTemplate('Editor changes ' . $key, self::protecting($protect));
        $this->import($templateId, $this->upload("sku,name,price\n{$key},Desk,10\n"));
        $desk = self::postFor($key)->ID;
        wp_update_post(['ID' => $desk, 'post_title' => 'Editor desk']);
        self::assertSame('Editor desk', get_post($desk)->post_title);

        return [$templateId, $desk];
    }

    public function test_a_source_that_did_not_change_overwrites_the_edit(): void
    {
        [$templateId, $desk] = $this->editedDesk('EA1', false);
        $csv = "sku,name,price\nEA1,Desk,10\n";

        $dry = $this->dryRun($templateId, $this->upload($csv));
        $planned = self::rows((int) $dry['id'])[0];
        self::assertSame([RecordRow::PLANNED, 'update'], [$planned->status, $planned->action]);
        self::assertSame(
            [['field' => 'post_title', 'before' => 'Editor desk', 'after' => 'Desk']],
            $planned->changes,
            'the dry run shows the title going back',
        );

        $job = $this->import($templateId, $this->upload($csv));
        self::assertSame(1, $job['counters']['updated']);
        $row = self::rows((int) $job['id'])[0];
        self::assertSame(['post_title'], array_column($row->changes, 'field'));
        self::assertSame([], $row->warnings);
        self::assertSame('Desk', get_post($desk)->post_title, 'the feed\'s title is written over the editor\'s');
        self::assertSame('10', get_post_meta($desk, 'price', true));

        $again = $this->import($templateId, $this->upload($csv));
        self::assertSame(1, $again['counters']['unchanged'], 'and the next run has nothing to write');
    }

    public function test_a_source_that_changed_another_field_overwrites_the_edit_too(): void
    {
        [$templateId, $desk] = $this->editedDesk('EB1', false);

        $job = $this->import($templateId, $this->upload("sku,name,price\nEB1,Desk,12\n"));
        self::assertSame(1, $job['counters']['updated']);
        $row = self::rows((int) $job['id'])[0];
        self::assertSame(['post_title', 'meta:price'], array_column($row->changes, 'field'));
        self::assertSame([], $row->warnings);
        self::assertSame('Desk', get_post($desk)->post_title);
        self::assertSame('12', get_post_meta($desk, 'price', true));
    }

    public function test_protect_edited_keeps_the_edit_when_the_source_did_not_change(): void
    {
        [$templateId, $desk] = $this->editedDesk('EA2', true);
        $csv = "sku,name,price\nEA2,Desk,10\n";
        $warning = [['field' => 'post_title', 'code' => 'field_edited', 'message' => Rules::FIELD_EDITED_MESSAGE]];

        $dry = $this->dryRun($templateId, $this->upload($csv));
        $planned = self::rows((int) $dry['id'])[0];
        self::assertSame([RecordRow::PLANNED, 'unchanged'], [$planned->status, $planned->action]);
        self::assertSame($warning, $planned->warnings, 'the dry run warns as the run will');

        $job = $this->import($templateId, $this->upload($csv));
        self::assertSame(1, $job['counters']['unchanged']);
        $row = self::rows((int) $job['id'])[0];
        self::assertSame([], $row->changes);
        self::assertSame($warning, $row->warnings);
        self::assertSame('Editor desk', get_post($desk)->post_title, 'the editor\'s title stays');

        $again = $this->import($templateId, $this->upload($csv));
        self::assertSame($warning, self::rows((int) $again['id'])[0]->warnings, 'on every run while the edit is there');
    }

    public function test_protect_edited_keeps_the_edit_when_the_source_changed_another_field(): void
    {
        [$templateId, $desk] = $this->editedDesk('EB2', true);

        $job = $this->import($templateId, $this->upload("sku,name,price\nEB2,Desk,12\n"));
        self::assertSame(1, $job['counters']['updated']);
        $row = self::rows((int) $job['id'])[0];
        self::assertSame(['meta:price'], array_column($row->changes, 'field'));
        self::assertSame(
            [['field' => 'post_title', 'code' => 'field_edited', 'message' => Rules::FIELD_EDITED_MESSAGE]],
            $row->warnings,
        );
        self::assertSame('Editor desk', get_post($desk)->post_title);
        self::assertSame('12', get_post_meta($desk, 'price', true));
    }

    public function test_an_editor_status_goes_back_to_the_mapped_status_unless_protected(): void
    {
        foreach ([[false, 'ES1'], [true, 'ES2']] as [$protect, $key]) {
            $template = self::protecting($protect);
            $template['fields']['post_status'] = ['type' => 'text', 'from' => 'status'];
            $templateId = $this->saveTemplate('Editor status ' . $key, $template);
            $csv = "sku,name,price,status\n{$key},Desk,10,draft\n";
            $this->import($templateId, $this->upload($csv));
            $desk = self::postFor($key)->ID;
            self::assertSame('draft', get_post_status($desk));

            // An editor schedules it.
            wp_update_post([
                'ID' => $desk,
                'post_status' => 'future',
                'post_date' => gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS),
                'post_date_gmt' => gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS),
                'edit_date' => true,
            ]);
            self::assertSame('future', get_post_status($desk));

            $job = $this->import($templateId, $this->upload($csv));
            $row = self::rows((int) $job['id'])[0];
            if ($protect) {
                self::assertSame('future', get_post_status($desk), 'protectEdited keeps the schedule');
                self::assertSame(['post_status'], array_column($row->warnings, 'field'));
            } else {
                self::assertSame('draft', get_post_status($desk), 'the mapped status is written again');
                self::assertSame(['post_status'], array_column($row->changes, 'field'));
            }
        }
    }

    public function test_what_kses_and_slug_uniquing_make_of_a_value_is_no_change(): void
    {
        $template = self::postsTemplate();
        $template['fields']['post_content'] = ['type' => 'text', 'from' => 'body'];
        $template['slug'] = ['from' => 'slug'];
        $templateId = $this->saveTemplate('Settled values', $template);
        $csv = "sku,name,price,body,slug\n"
            . "KS1,Desk,10,\"<p>Hi</p><iframe src='https://example.com/embed'></iframe>\",desk\n"
            . "KS2,Desk two,11,<p>Two</p>,desk\n";

        $this->import($templateId, $this->upload($csv));
        self::assertSame('<p>Hi</p>', self::postFor('KS1')->post_content, 'kses takes the iframe out');
        self::assertSame('desk', self::postFor('KS1')->post_name);
        self::assertSame('desk-2', self::postFor('KS2')->post_name, 'WordPress makes the second slug unique');

        foreach ([1, 2] as $run) {
            $job = $this->import($templateId, $this->upload($csv));
            self::assertSame(2, $job['counters']['unchanged'], 'run ' . $run . ' writes nothing');
        }
    }
}
