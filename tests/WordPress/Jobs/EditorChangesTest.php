<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Core\Container;
use FluxImporter\Destination\PrefixedFieldInterface;
use FluxImporter\Jobs\Owner;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Jobs\Rules;
use FluxImporter\Plugin;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Tests\WordPress\TestCase;
use ReflectionProperty;

/**
 * A re-import and an editor's change on a real WordPress, as the shared template format has it (template-format.md §1:
 * `rules` mean what they mean on EmDash). Without `rules.protectEdited` the feed's value is written over the editor's,
 * even when the source didn't change; with it the editor's value stays and the record warns `field_edited`. What kses
 * or slug uniquing makes of a written value is no editor's change, so it never makes an update of its own (spec J9),
 * and neither is what WordPress does to it later (a published slug made unique, its cron publishing a post).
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

    /**
     * @return list<array{field: string, code: string, message: string}>
     */
    private static function edited(string ...$fields): array
    {
        return array_map(
            static fn (string $field): array => [
                'field' => $field,
                'code' => 'field_edited',
                'message' => Rules::FIELD_EDITED_MESSAGE,
            ],
            $fields,
        );
    }

    /**
     * Moves the post's modified time, and its written state's, back a while: as if the import wrote it long ago, so an
     * editor's save now is seen to move it.
     */
    private static function writtenLongAgo(int $id): void
    {
        global $wpdb;
        $old = '2001-01-01 00:00:00';
        $wpdb->update($wpdb->posts, ['post_modified' => $old, 'post_modified_gmt' => $old], ['ID' => $id]);
        clean_post_cache($id);
        $written = Owner::written('post', $id);
        self::assertIsArray($written);
        $written[Owner::MODIFIED] = $old;
        update_post_meta($id, Owner::META_WRITTEN, $written);
    }

    public function test_a_draft_with_no_slug_or_date_gets_both_when_the_source_publishes_it(): void
    {
        // A WordPress to WordPress sync with the preset's keys: a draft's REST slug is blank and its date null.
        $template = self::protecting(true);
        $template['fields']['post_status'] = ['type' => 'text', 'from' => 'status'];
        $template['slug'] = ['from' => 'slug'];
        $template['publishedAt'] = ['from' => 'date'];
        $templateId = $this->saveTemplate('Draft then published', $template);
        $head = "sku,name,price,status,slug,date\n";
        $this->import($templateId, $this->upload($head . "WW1,Desk,10,draft,,\n"));
        $desk = self::postFor('WW1')->ID;
        self::assertSame('draft', get_post_status($desk));
        $written = Owner::written('post', $desk);
        self::assertIsArray($written);
        self::assertArrayNotHasKey('slug', $written, 'the create wrote no slug');
        self::assertArrayNotHasKey('publishedAt', $written, 'nor a date');

        $csv = $head . "WW1,Desk,10,publish,desk-from-source,2024-03-01T09:30:00Z\n";
        $job = $this->import($templateId, $this->upload($csv));
        $row = self::rows((int) $job['id'])[0];
        self::assertSame([], $row->warnings, 'nobody saved the post since, so neither is an editor\'s');
        self::assertEqualsCanonicalizing(['post_status', 'slug', 'publishedAt'], array_column($row->changes, 'field'));
        $post = get_post($desk);
        self::assertSame(['publish', 'desk-from-source', '2024-03-01 09:30:00'], [
            $post->post_status,
            $post->post_name,
            $post->post_date_gmt,
        ]);

        $again = $this->import($templateId, $this->upload($csv));
        self::assertSame(1, $again['counters']['unchanged']);
        self::assertSame([], self::rows((int) $again['id'])[0]->warnings);
    }

    public function test_a_mapping_added_to_a_protected_template_is_written_unless_the_post_was_saved_since(): void
    {
        $templateId = $this->saveTemplate('Grown template', self::protecting(true));
        $csv = "sku,name,price,color\nWG1,Desk,10,red\nWG2,Chair,5,blue\n";
        $this->import($templateId, $this->upload($csv));
        $desk = self::postFor('WG1')->ID;
        $chair = self::postFor('WG2')->ID;
        self::writtenLongAgo($desk);
        self::writtenLongAgo($chair);
        // An editor saves the chair, with a colour of their own; nobody touches the desk.
        wp_update_post(['ID' => $chair, 'post_excerpt' => 'Saved by an editor', 'meta_input' => ['color' => 'green']]);

        $templates = Plugin::getInstance()->container()->get(TemplateRepository::class);
        $row = $templates->find($templateId);
        self::assertIsArray($row);
        $grown = self::protecting(true);
        $grown['fields']['meta:color'] = ['type' => 'text', 'from' => 'color'];
        self::assertIsArray($templates->update($templateId, (int) $row['revision'], ['template' => $grown]));

        $job = $this->import($templateId, $this->upload($csv));
        $rows = self::rows((int) $job['id']);
        self::assertSame(['meta:color'], array_column($rows[0]->changes, 'field'));
        self::assertSame([], $rows[0]->warnings);
        self::assertSame('red', get_post_meta($desk, 'color', true), 'the new mapping is written');
        self::assertSame([], $rows[1]->changes);
        self::assertSame(self::edited('meta:color'), $rows[1]->warnings, 'a post saved since counts as edited');
        self::assertSame('green', get_post_meta($chair, 'color', true));

        // The feed changes the chair's price: that write's stamp makes the post read as unmoved again, and the
        // colour, which the import still hasn't written, stays the editor's (EmDash's `unconfirmed`).
        $priced = $this->import($templateId, $this->upload("sku,name,price,color\nWG1,Desk,10,red\nWG2,Chair,6,blue\n"));
        $row = self::rows((int) $priced['id'])[1];
        self::assertSame(['meta:price'], array_column($row->changes, 'field'));
        self::assertSame(self::edited('meta:color'), $row->warnings);
        self::assertSame(Owner::UNCONFIRMED, Owner::written('post', $chair)['meta:color'] ?? null);

        $third = $this->import($templateId, $this->upload("sku,name,price,color\nWG1,Desk,10,red\nWG2,Chair,6,blue\n"));
        $row = self::rows((int) $third['id'])[1];
        self::assertSame([], $row->changes);
        self::assertSame(self::edited('meta:color'), $row->warnings, 'still protected on the third run');
        self::assertSame('green', get_post_meta($chair, 'color', true), 'and the editor\'s colour is kept');
    }

    public function test_an_editor_slug_on_a_blank_slug_draft_survives_later_writes(): void
    {
        $template = self::protecting(true);
        $template['fields']['post_status'] = ['type' => 'text', 'from' => 'status'];
        $template['slug'] = ['from' => 'slug'];
        $templateId = $this->saveTemplate('Editor slug', $template);
        $head = "sku,name,price,status,slug\n";
        $this->import($templateId, $this->upload($head . "WB1,Desk,10,draft,\n"));
        $desk = self::postFor('WB1')->ID;
        self::writtenLongAgo($desk);
        // An editor gives the draft a slug of their own.
        wp_update_post(['ID' => $desk, 'post_name' => 'my-slug']);
        self::assertSame('my-slug', get_post($desk)->post_name);

        $renamed = $this->import($templateId, $this->upload($head . "WB1,Desk two,10,draft,\n"));
        self::assertSame(['post_title'], array_column(self::rows((int) $renamed['id'])[0]->changes, 'field'));
        self::assertSame(Owner::UNCONFIRMED, Owner::written('post', $desk)['slug'] ?? null, 'the stamp marks the slug');

        $published = $this->import($templateId, $this->upload($head . "WB1,Desk two,10,publish,source-slug\n"));
        $row = self::rows((int) $published['id'])[0];
        self::assertSame(['post_status'], array_column($row->changes, 'field'));
        self::assertSame(self::edited('slug'), $row->warnings);
        $post = get_post($desk);
        self::assertSame(['publish', 'my-slug'], [$post->post_status, $post->post_name], 'the editor\'s slug stays');
    }

    public function test_the_import_own_unpublish_is_no_edit(): void
    {
        $template = self::protecting(true);
        $template['rules']['owner'] = 'editor-changes';
        $template['rules']['missing'] = ['action' => 'unpublish', 'maxPercent' => 100];
        $template['slug'] = ['from' => 'slug'];
        $templateId = $this->saveTemplate('Unpublished then back', $template);
        $head = "sku,name,price,slug\n";
        $this->import($templateId, $this->upload($head . "WM1,Desk,10,\nWM2,Chair,5,\n"));
        $chair = self::postFor('WM2')->ID;
        self::writtenLongAgo($chair);

        $gone = $this->import($templateId, $this->upload($head . "WM1,Desk,10,\n"));
        self::assertSame(1, $gone['counters']['removed']);
        self::assertSame('draft', get_post_status($chair), 'the missing phase unpublished it');

        $back = $this->import($templateId, $this->upload($head . "WM1,Desk,10,\nWM2,Chair,5,chair-from-source\n"));
        $row = self::rows((int) $back['id'])[1];
        self::assertSame([], $row->warnings, 'only the import touched the post');
        self::assertEqualsCanonicalizing(['slug', 'post_status'], array_column($row->changes, 'field'));
        $post = get_post($chair);
        self::assertSame(['publish', 'chair-from-source'], [$post->post_status, $post->post_name]);
    }

    public function test_a_mapped_publish_status_leaves_an_editor_schedule_without_an_update(): void
    {
        $template = self::postsTemplate();
        $template['fields']['post_status'] = ['type' => 'text', 'from' => 'status'];
        $template['publishedAt'] = ['from' => 'date'];
        $templateId = $this->saveTemplate('Mapped publish', $template);
        $csv = "sku,name,price,status,date\nWP1,Desk,10,publish,2024-03-01T09:30:00Z\n";
        $this->import($templateId, $this->upload($csv));
        $desk = self::postFor('WP1')->ID;
        $week = gmdate('Y-m-d H:i:s', time() + WEEK_IN_SECONDS);
        wp_update_post([
            'ID' => $desk,
            'post_status' => 'future',
            'post_date' => $week,
            'post_date_gmt' => $week,
            'edit_date' => true,
        ]);

        $job = $this->import($templateId, $this->upload($csv));
        self::assertSame(1, $job['counters']['unchanged'], 'WordPress would keep it scheduled, so nothing is written');
        self::assertSame([], self::rows((int) $job['id'])[0]->changes);
        clean_post_cache($desk);
        self::assertSame(['future', $week], [get_post_status($desk), get_post($desk)->post_date_gmt]);
    }

    public function test_an_editor_change_to_publish_at_is_written_over(): void
    {
        $template = self::postsTemplate();
        $template['publishAt'] = ['from' => 'at'];
        $templateId = $this->saveTemplate('Publish at', $template);
        $at = time() + DAY_IN_SECONDS;
        $csv = "sku,name,price,at\nWA1,Desk,10," . gmdate('Y-m-d\TH:i:s\Z', $at) . "\n";
        $this->import($templateId, $this->upload($csv));
        $desk = self::postFor('WA1')->ID;
        self::assertSame('future', get_post_status($desk));
        $later = gmdate('Y-m-d H:i:s', $at + DAY_IN_SECONDS);
        wp_update_post(['ID' => $desk, 'post_date' => $later, 'post_date_gmt' => $later, 'edit_date' => true]);

        $job = $this->import($templateId, $this->upload($csv));
        self::assertSame(['publishAt'], array_column(self::rows((int) $job['id'])[0]->changes, 'field'));
        clean_post_cache($desk);
        self::assertSame(gmdate('Y-m-d H:i:s', $at), get_post($desk)->post_date_gmt, 'the feed\'s schedule is back');
    }

    public function test_protection_lifts_when_the_feed_adopts_the_editor_value(): void
    {
        [$templateId, $desk] = $this->editedDesk('WF1', true);

        $adopted = $this->import($templateId, $this->upload("sku,name,price\nWF1,Editor desk,10\n"));
        self::assertSame(1, $adopted['counters']['unchanged']);
        self::assertSame([], self::rows((int) $adopted['id'])[0]->warnings);

        $renamed = $this->import($templateId, $this->upload("sku,name,price\nWF1,Desk three,10\n"));
        self::assertSame(1, $renamed['counters']['updated']);
        self::assertSame('Desk three', get_post($desk)->post_title);
    }

    public function test_a_mapping_added_to_a_user_or_term_template_counts_as_edited(): void
    {
        $templates = Plugin::getInstance()->container()->get(TemplateRepository::class);
        $users = [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'user'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'user_login' => ['type' => 'text', 'from' => 'sku'],
                'user_email' => ['type' => 'text', 'expr' => 'sku & "@example.test"'],
            ],
            'rules' => ['protectEdited' => true],
        ];
        $terms = [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'term', 'taxonomy' => 'category'],
            'key' => ['from' => 'sku'],
            'fields' => ['name' => ['type' => 'text', 'from' => 'name']],
            'rules' => ['protectEdited' => true],
        ];
        $userTemplate = $this->saveTemplate('Grown users', $users);
        $termTemplate = $this->saveTemplate('Grown terms', $terms);
        $userCsv = "sku,name,about\nwg-user,Ada,Writes\n";
        $termCsv = "sku,name,about\nWG-TERM,Grown shelves,Wood\n";
        $this->import($userTemplate, $this->upload($userCsv));
        $this->import($termTemplate, $this->upload($termCsv));

        $users['fields']['description'] = ['type' => 'text', 'from' => 'about'];
        $terms['fields']['description'] = ['type' => 'text', 'from' => 'about'];
        foreach ([[$userTemplate, $users], [$termTemplate, $terms]] as [$id, $grown]) {
            $row = $templates->find($id);
            self::assertIsArray($row);
            self::assertIsArray($templates->update($id, (int) $row['revision'], ['template' => $grown]));
        }

        // Users and terms keep no modified time to vouch for them, so the new mapping counts as edited.
        $userJob = $this->import($userTemplate, $this->upload($userCsv));
        $termJob = $this->import($termTemplate, $this->upload($termCsv));
        self::assertSame(self::edited('description'), self::rows((int) $userJob['id'])[0]->warnings);
        self::assertSame(self::edited('description'), self::rows((int) $termJob['id'])[0]->warnings);
    }

    public function test_a_slug_wordpress_makes_unique_on_publishing_is_no_edit(): void
    {
        $taken = wp_insert_post(['post_title' => 'Desk', 'post_name' => 'desk', 'post_status' => 'publish']);
        self::assertIsInt($taken);
        foreach ([[false, 'WU1'], [true, 'WU2']] as [$protect, $key]) {
            $template = self::protecting($protect);
            $template['fields']['post_status'] = ['type' => 'text', 'from' => 'status'];
            $template['slug'] = ['from' => 'slug'];
            $templateId = $this->saveTemplate('Uniqued ' . $key, $template);
            $head = "sku,name,price,status,slug\n";
            $this->import($templateId, $this->upload($head . "{$key},Desk,10,draft,desk\n"));
            $desk = self::postFor($key)->ID;
            self::assertSame('desk', get_post($desk)->post_name, 'a draft\'s slug isn\'t made unique');

            $csv = $head . "{$key},Desk,10,publish,desk\n";
            $published = $this->import($templateId, $this->upload($csv));
            self::assertSame(['post_status'], array_column(self::rows((int) $published['id'])[0]->changes, 'field'));
            self::assertNotSame('desk', get_post($desk)->post_name, 'publishing made it unique');

            foreach ([1, 2] as $run) {
                $job = $this->import($templateId, $this->upload($csv));
                self::assertSame(1, $job['counters']['unchanged'], $key . ' run ' . $run);
                self::assertSame([], self::rows((int) $job['id'])[0]->warnings, $key . ' run ' . $run);
            }
        }
    }

    public function test_a_future_post_the_cron_published_is_no_edit(): void
    {
        global $wpdb;
        foreach ([[false, 'WC1'], [true, 'WC2']] as [$protect, $key]) {
            $template = self::protecting($protect);
            $template['fields']['post_status'] = ['type' => 'text', 'from' => 'status'];
            $template['fields']['post_date'] = ['type' => 'date', 'from' => 'date'];
            $templateId = $this->saveTemplate('Cron ' . $key, $template);
            $head = "sku,name,price,status,date\n";
            $ahead = gmdate('Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS);
            $this->import($templateId, $this->upload($head . "{$key},Desk,10,future,{$ahead}\n"));
            $desk = self::postFor($key)->ID;
            self::assertSame('future', get_post_status($desk));

            // Its time comes (the source's date has passed too), and WordPress's cron publishes it.
            $past = time() - HOUR_IN_SECONDS;
            $wpdb->update(
                $wpdb->posts,
                ['post_date' => gmdate('Y-m-d H:i:s', $past), 'post_date_gmt' => gmdate('Y-m-d H:i:s', $past)],
                ['ID' => $desk],
            );
            clean_post_cache($desk);
            wp_publish_post($desk);
            self::assertSame('publish', get_post_status($desk));

            $csv = $head . "{$key},Desk,10,future," . gmdate('Y-m-d\TH:i:s\Z', $past) . "\n";
            foreach ([1, 2] as $run) {
                $job = $this->import($templateId, $this->upload($csv));
                self::assertSame(1, $job['counters']['unchanged'], $key . ' run ' . $run);
                self::assertSame([], self::rows((int) $job['id'])[0]->warnings, $key . ' run ' . $run);
                self::assertSame('publish', get_post_status($desk));
            }
        }
    }

    public function test_an_editor_schedule_stays_while_the_published_date_is_the_same(): void
    {
        foreach ([[false, 'WS1'], [true, 'WS2']] as [$protect, $key]) {
            $template = self::protecting($protect);
            $template['publishedAt'] = ['from' => 'date'];
            $templateId = $this->saveTemplate('Scheduled ' . $key, $template);
            $csv = "sku,name,price,date\n{$key},Desk,10,2024-03-01T09:30:00Z\n";
            $this->import($templateId, $this->upload($csv), ['publish' => true]);
            $desk = self::postFor($key)->ID;
            self::assertSame('publish', get_post_status($desk));

            // An editor schedules it for next week, which on WordPress moves its date.
            $week = gmdate('Y-m-d H:i:s', time() + WEEK_IN_SECONDS);
            wp_update_post([
                'ID' => $desk,
                'post_status' => 'future',
                'post_date' => $week,
                'post_date_gmt' => $week,
                'edit_date' => true,
            ]);
            self::assertSame('future', get_post_status($desk));

            $job = $this->import($templateId, $this->upload($csv), ['publish' => true]);
            self::assertSame(1, $job['counters']['unchanged'], $key);
            self::assertSame([], self::rows((int) $job['id'])[0]->warnings, $key);
            clean_post_cache($desk);
            self::assertSame(['future', $week], [get_post_status($desk), get_post($desk)->post_date_gmt], $key);
        }
    }

    public function test_an_editor_change_to_terms_and_the_published_date_is_written_over(): void
    {
        wp_insert_term('Lamps', 'category', ['slug' => 'lamps']);
        wp_insert_term('Desks', 'category', ['slug' => 'desks']);
        $template = self::postsTemplate();
        $template['taxonomies'] = ['category' => ['from' => 'cat']];
        $template['publishedAt'] = ['from' => 'date'];
        $templateId = $this->saveTemplate('Terms and date', $template);
        $csv = "sku,name,price,cat,date\nWT1,Desk,10,desks,2024-03-01T09:30:00Z\n";
        $this->import($templateId, $this->upload($csv));
        $desk = self::postFor('WT1')->ID;

        wp_set_object_terms($desk, ['lamps'], 'category');
        wp_update_post([
            'ID' => $desk,
            'post_date' => '2023-01-01 10:00:00',
            'post_date_gmt' => '2023-01-01 10:00:00',
            'edit_date' => true,
        ]);

        $job = $this->import($templateId, $this->upload($csv));
        self::assertEqualsCanonicalizing(
            ['taxonomies.category', 'publishedAt'],
            array_column(self::rows((int) $job['id'])[0]->changes, 'field'),
        );
        self::assertSame(['desks'], wp_get_object_terms($desk, 'category', ['fields' => 'slugs']));
        clean_post_cache($desk);
        self::assertSame('2024-03-01 09:30:00', get_post($desk)->post_date_gmt);
    }

    public function test_an_editor_change_to_a_user_or_a_term_follows_the_same_rule(): void
    {
        foreach ([false, true] as $protect) {
            $suffix = $protect ? 'p' : 'o';
            $users = [
                'version' => 1,
                'source' => ['format' => 'csv'],
                'target' => ['entity' => 'user'],
                'key' => ['from' => 'sku'],
                'fields' => [
                    'user_login' => ['type' => 'text', 'from' => 'sku'],
                    'user_email' => ['type' => 'text', 'expr' => 'sku & "@example.test"'],
                    'display_name' => ['type' => 'text', 'from' => 'name'],
                ],
            ] + ($protect ? ['rules' => ['protectEdited' => true]] : []);
            $userTemplate = $this->saveTemplate('Users ' . $suffix, $users);
            $userCsv = "sku,name\nwu-{$suffix},Ada\n";
            $this->import($userTemplate, $this->upload($userCsv));
            $user = get_user_by('login', 'wu-' . $suffix);
            self::assertInstanceOf(\WP_User::class, $user);
            wp_update_user(['ID' => $user->ID, 'display_name' => 'Ada (edited)']);

            $terms = [
                'version' => 1,
                'source' => ['format' => 'csv'],
                'target' => ['entity' => 'term', 'taxonomy' => 'category'],
                'key' => ['from' => 'sku'],
                'fields' => ['name' => ['type' => 'text', 'from' => 'name']],
            ] + ($protect ? ['rules' => ['protectEdited' => true]] : []);
            $termTemplate = $this->saveTemplate('Terms ' . $suffix, $terms);
            $termCsv = "sku,name\nWT-{$suffix},Shelves {$suffix}\n";
            $this->import($termTemplate, $this->upload($termCsv));
            $term = get_term_by('name', 'Shelves ' . $suffix, 'category');
            self::assertInstanceOf(\WP_Term::class, $term);
            wp_update_term($term->term_id, 'category', ['name' => 'Shelves (edited) ' . $suffix]);

            $userJob = $this->import($userTemplate, $this->upload($userCsv));
            $termJob = $this->import($termTemplate, $this->upload($termCsv));
            $userRow = self::rows((int) $userJob['id'])[0];
            $termRow = self::rows((int) $termJob['id'])[0];
            $name = get_userdata($user->ID)->display_name;
            $label = get_term($term->term_id, 'category')->name;
            if ($protect) {
                self::assertSame(['Ada (edited)', 'Shelves (edited) p'], [$name, $label]);
                self::assertSame(self::edited('display_name'), $userRow->warnings);
                self::assertSame(self::edited('name'), $termRow->warnings);
            } else {
                self::assertSame(['Ada', 'Shelves o'], [$name, $label]);
                self::assertSame(['display_name'], array_column($userRow->changes, 'field'));
                self::assertSame(['name'], array_column($termRow->changes, 'field'));
            }
        }
    }

    public function test_an_entity_with_no_written_state_is_compared_until_one_is_kept(): void
    {
        $templateId = $this->saveTemplate('No written state', self::protecting(true));
        $csv = "sku,name,price\nWN1,Desk,10\n";
        $this->import($templateId, $this->upload($csv));
        $desk = self::postFor('WN1')->ID;
        // Written before the written state existed.
        delete_post_meta($desk, Owner::META_WRITTEN);

        $job = $this->import($templateId, $this->upload($csv));
        self::assertSame(1, $job['counters']['unchanged']);
        self::assertSame([], self::rows((int) $job['id'])[0]->warnings, 'the same values are no edit');
        $written = Owner::written('post', $desk);
        self::assertIsArray($written, 'the compare keeps a written state');
        self::assertArrayHasKey('post_title', $written);
        self::assertArrayHasKey('meta:price', $written);
    }

    public function test_protection_lifts_when_the_editor_puts_the_import_value_back(): void
    {
        [$templateId, $desk] = $this->editedDesk('WL1', true);
        $csv = "sku,name,price\nWL1,Desk,10\n";
        $warned = $this->import($templateId, $this->upload($csv));
        self::assertSame(self::edited('post_title'), self::rows((int) $warned['id'])[0]->warnings);

        wp_update_post(['ID' => $desk, 'post_title' => 'Desk']);
        $job = $this->import($templateId, $this->upload($csv));
        self::assertSame(1, $job['counters']['unchanged']);
        self::assertSame([], self::rows((int) $job['id'])[0]->warnings);

        $renamed = $this->import($templateId, $this->upload("sku,name,price\nWL1,Desk two,10\n"));
        self::assertSame(1, $renamed['counters']['updated'], 'and a later change at the source is written');
        self::assertSame('Desk two', get_post($desk)->post_title);
    }

    public function test_a_prefixed_field_added_to_a_protected_template_is_written_and_never_warned(): void
    {
        $crm = new class implements PrefixedFieldInterface {
            /** @var list<mixed> */
            public array $written = [];

            public function entityTypes(): array
            {
                return ['post'];
            }

            public function write(string $entity, int $id, string $name, mixed $value): void
            {
                $this->written[] = $value;
            }
        };
        $prefixes = static fn (): array => ['crm' => $crm];
        add_filter('flux_importer/field_prefixes', $prefixes);
        // The site's services were built before this test's destination was added: build them again with it.
        self::rebuild();
        try {
            $templateId = $this->saveTemplate('Prefixed field', self::protecting(true));
            $this->import($templateId, $this->upload("sku,name,price,note\nWX1,Desk,10,hello\n"));
            $desk = self::postFor('WX1')->ID;
            self::writtenLongAgo($desk);
            wp_update_post(['ID' => $desk, 'post_excerpt' => 'Saved by an editor']);

            $templates = Plugin::getInstance()->container()->get(TemplateRepository::class);
            $row = $templates->find($templateId);
            self::assertIsArray($row);
            $grown = self::protecting(true);
            $grown['fields']['crm:note'] = ['type' => 'text', 'from' => 'note'];
            self::assertIsArray($templates->update($templateId, (int) $row['revision'], ['template' => $grown]));

            // WordPress can't read the destination back, so a post saved since can't show it as an editor's: the
            // write that changes the price writes it too.
            $priced = $this->import($templateId, $this->upload("sku,name,price,note\nWX1,Desk,11,hello\n"));
            $row = self::rows((int) $priced['id'])[0];
            self::assertEqualsCanonicalizing(['meta:price', 'crm:note'], array_column($row->changes, 'field'));
            self::assertSame([], $row->warnings);
            self::assertSame(['hello'], $crm->written);
            self::assertNotSame(Owner::UNCONFIRMED, Owner::written('post', $desk)['crm:note'] ?? null);

            $same = $this->import($templateId, $this->upload("sku,name,price,note\nWX1,Desk,11,hello\n"));
            self::assertSame(1, $same['counters']['unchanged']);
            self::assertSame([], self::rows((int) $same['id'])[0]->warnings, 'no lasting warning');

            $noted = $this->import($templateId, $this->upload("sku,name,price,note\nWX1,Desk,11,bye\n"));
            $row = self::rows((int) $noted['id'])[0];
            self::assertSame(['crm:note'], array_column($row->changes, 'field'), 'written when the feed changes it');
            self::assertSame([], $row->warnings);
            self::assertSame(['hello', 'bye'], $crm->written);
        } finally {
            remove_filter('flux_importer/field_prefixes', $prefixes);
            self::rebuild();
        }
    }

    /**
     * Forgets the services the container built, and the REST server whose routes hold them, so the next request builds
     * them over the destinations registered now.
     */
    private static function rebuild(): void
    {
        global $wp_rest_server;
        (new ReflectionProperty(Container::class, 'resolved'))->setValue(Plugin::getInstance()->container(), []);
        $wp_rest_server = null;
    }

    public function test_a_mapped_status_the_import_unpublished_is_published_again_under_protection(): void
    {
        $template = self::protecting(true);
        $template['rules']['owner'] = 'editor-changes-status';
        $template['rules']['missing'] = ['action' => 'unpublish', 'maxPercent' => 100];
        $template['fields']['post_status'] = ['type' => 'text', 'from' => 'status'];
        $templateId = $this->saveTemplate('Mapped status unpublished then back', $template);
        $head = "sku,name,price,status\n";
        $this->import($templateId, $this->upload($head . "WN1,Desk,10,publish\nWN2,Chair,5,publish\n"));
        $chair = self::postFor('WN2')->ID;
        self::writtenLongAgo($chair);

        $gone = $this->import($templateId, $this->upload($head . "WN1,Desk,10,publish\n"));
        self::assertSame(1, $gone['counters']['removed']);
        self::assertSame('draft', get_post_status($chair), 'the missing phase unpublished it');

        $back = $this->import($templateId, $this->upload($head . "WN1,Desk,10,publish\nWN2,Chair,5,publish\n"));
        $row = self::rows((int) $back['id'])[1];
        self::assertSame([], $row->warnings, 'the draft is the import\'s own');
        self::assertSame(['post_status'], array_column($row->changes, 'field'));
        self::assertSame('publish', get_post_status($chair));
    }

    public function test_a_new_published_date_replaces_an_editor_schedule_unless_protected(): void
    {
        foreach ([[false, 'WY1'], [true, 'WY2']] as [$protect, $key]) {
            $template = self::protecting($protect);
            $template['publishedAt'] = ['from' => 'date'];
            $templateId = $this->saveTemplate('Rescheduled ' . $key, $template);
            $this->import(
                $templateId,
                $this->upload("sku,name,price,date\n{$key},Desk,10,2024-03-01T09:30:00Z\n"),
                ['publish' => true],
            );
            $desk = self::postFor($key)->ID;
            $week = gmdate('Y-m-d H:i:s', time() + WEEK_IN_SECONDS);
            wp_update_post([
                'ID' => $desk,
                'post_status' => 'future',
                'post_date' => $week,
                'post_date_gmt' => $week,
                'edit_date' => true,
            ]);

            // On WordPress the date is the schedule (§11.3), so the feed's new date replaces the editor's.
            $job = $this->import(
                $templateId,
                $this->upload("sku,name,price,date\n{$key},Desk,10,2024-04-01T09:30:00Z\n"),
                ['publish' => true],
            );
            $row = self::rows((int) $job['id'])[0];
            clean_post_cache($desk);
            $post = get_post($desk);
            if ($protect) {
                self::assertSame(self::edited('publishedAt'), $row->warnings, $key);
                self::assertSame(['future', $week], [$post->post_status, $post->post_date_gmt], $key);
            } else {
                self::assertSame(['publishedAt'], array_column($row->changes, 'field'), $key);
                self::assertSame([], $row->warnings, $key);
                self::assertSame(['publish', '2024-04-01 09:30:00'], [$post->post_status, $post->post_date_gmt], $key);
            }
        }
    }
}
