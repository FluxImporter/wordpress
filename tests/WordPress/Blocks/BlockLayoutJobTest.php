<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Blocks;

use FluxImporter\Jobs\RecordRow;
use FluxImporter\Jobs\Rollback;
use FluxImporter\Plugin;
use FluxImporter\Tests\Support\MediaServer;
use FluxImporter\Tests\WordPress\Jobs\JobFixtures;
use FluxImporter\Tests\WordPress\Media\MediaImporterTest;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * A `blocks` mapping through a job (parity slice 10, spec B1-B3, B10-B13; template-format.md §4): the layout is read
 * at job creation, filled for each record, written as serialized blocks, and checked against the media limit.
 */
final class BlockLayoutJobTest extends TestCase
{
    use JobFixtures;

    /** The synced pattern of template-format.md §4's example. */
    private const EXAMPLE = '<!-- wp:heading --><h2 class="wp-block-heading">{{name}}</h2><!-- /wp:heading -->' . "\n"
        . '<!-- wp:image {"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="{{image_url}}" '
        . 'alt="{{name}}"/></figure><!-- /wp:image -->' . "\n"
        . '<!-- wp:paragraph --><p>{{description}}</p><!-- /wp:paragraph -->' . "\n"
        . '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a '
        . 'class="wp-block-button__link wp-element-button" href="{{shop_url}}">Buy {{name}}</a></div>'
        . '<!-- /wp:button --></div><!-- /wp:buttons -->';

    private ?MediaServer $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        $this->server = MediaServer::start([
            '/img/lamp.png' => ['body' => MediaServer::png(200, 10, 10), 'headers' => ['Content-Type' => 'image/png']],
            '/img/desk.png' => ['body' => MediaServer::png(10, 10, 200), 'headers' => ['Content-Type' => 'image/png']],
        ]);
    }

    protected function tearDown(): void
    {
        try {
            MediaImporterTest::deleteImported();
            $this->server?->stop();
            $this->server = null;
            $this->removeTempFiles();
        } finally {
            parent::tearDown();
        }
    }

    private static function pattern(string $content, string $title = 'Product page'): int
    {
        $id = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => $title,
            'post_content' => wp_slash($content)]);
        self::assertIsInt($id);

        return $id;
    }

    /**
     * The template of template-format.md §4's example, with the pattern given.
     *
     * @return array<string, mixed>
     */
    private static function example(string $pattern, array $fields = []): array
    {
        return [
            'version' => 1,
            'source' => ['format' => 'csv', 'filter' => "status = 'active'"],
            'target' => ['entity' => 'post', 'postType' => 'page'],
            'key' => ['from' => 'sku'],
            'slug' => ['from' => 'name'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'name'],
                'post_content' => ['type' => 'blocks', 'layout' => ['pattern' => $pattern]],
                'meta:sku' => ['type' => 'text', 'from' => 'sku'],
            ] + $fields,
            'rules' => ['mode' => 'upsert', 'protectEdited' => true],
        ];
    }

    private function csv(string ...$rows): string
    {
        return "sku,name,status,image_url,description,shop_url\n" . implode("\n", $rows) . "\n";
    }

    private function row(string $sku, string $name, string $status = 'active', string $description = 'Bright'): string
    {
        $url = (string) $this->server?->url('/img/lamp.png');

        return implode(',', [$sku, $name, $status, $url, '"' . str_replace('"', '""', $description) . '"',
            'https://shop.test/' . strtolower($sku)]);
    }

    public function test_template_example_42_fills_page(): void
    {
        $pattern = (string) self::pattern(self::EXAMPLE);
        $templateId = $this->saveTemplate('Block layout example', self::example($pattern));
        $csv = $this->csv(
            $this->row('BL1', 'Lamp', 'active', 'A <b>bright</b> lamp --> {{sku}}'),
            $this->row('BL2', 'Old lamp', 'retired'),
        );

        $dry = $this->dryRun($templateId, $this->upload($csv));
        self::assertSame('completed', $dry['status'], (string) wp_json_encode($dry));
        self::assertSame(0, $this->server?->hits(), 'a dry run downloads nothing');

        $job = $this->import($templateId, $this->upload($csv));

        self::assertSame(['completed', 1, 1], [$job['status'], $job['counters']['created'], $job['counters']['filtered']],
            (string) wp_json_encode($job));
        $post = self::postFor('BL1');
        self::assertSame('page', $post->post_type);
        self::assertSame('Lamp', $post->post_title);
        $blocks = array_values(array_filter(parse_blocks($post->post_content), static fn (array $b): bool => null !== $b['blockName']));
        self::assertSame(['core/heading', 'core/image', 'core/paragraph', 'core/buttons'], array_column($blocks, 'blockName'));
        self::assertStringContainsString('<h2 class="wp-block-heading">Lamp</h2>', $post->post_content);
        $id = (int) ($blocks[1]['attrs']['id'] ?? 0);
        self::assertSame('attachment', get_post_type($id), 'the photo is in the media library');
        self::assertSame($post->ID, get_post($id)?->post_parent);
        self::assertStringContainsString('wp-image-' . $id, $post->post_content);
        self::assertStringContainsString('src="' . wp_get_attachment_url($id) . '"', $post->post_content);
        self::assertStringContainsString('<p>A &lt;b&gt;bright&lt;/b&gt; lamp --&gt; {{sku}}</p>', $post->post_content);
        self::assertStringContainsString('href="https://shop.test/bl1">Buy Lamp</a>', $post->post_content);
        self::assertSame('BL1', get_post_meta($post->ID, 'sku', true));
        self::assertSame([], self::postsFor('BL2'));

        $again = $this->import($templateId, $this->upload($csv));
        self::assertSame(1, $again['counters']['unchanged'], 'the same feed changes nothing');
        self::assertSame(1, $this->server?->hits('/img/lamp.png'), 'and downloads nothing again');
    }

    public function test_synced_pattern_copied_not_referenced(): void
    {
        $pattern = self::pattern('<!-- wp:paragraph --><p>{{name}}</p><!-- /wp:paragraph -->');
        $templateId = $this->saveTemplate('Block layout synced', self::example((string) $pattern));

        $job = $this->import($templateId, $this->upload($this->csv($this->row('BS1', 'Desk'))));

        self::assertSame(1, $job['counters']['created'], (string) wp_json_encode($job));
        $content = self::postFor('BS1')->post_content;
        self::assertSame('<!-- wp:paragraph --><p>Desk</p><!-- /wp:paragraph -->', $content);
        self::assertStringNotContainsString('wp:block', $content);
        self::assertSame('<!-- wp:paragraph --><p>{{name}}</p><!-- /wp:paragraph -->', get_post($pattern)?->post_content,
            'the pattern itself is untouched');
    }

    public function test_registered_pattern_by_name_and_a_missing_one_refused(): void
    {
        register_block_pattern('flux-test/card', [
            'title' => 'Card',
            'content' => '<!-- wp:heading --><h2 class="wp-block-heading">{{name}}</h2><!-- /wp:heading -->',
        ]);
        try {
            $templateId = $this->saveTemplate('Block layout registered', self::example('flux-test/card'));
            $job = $this->import($templateId, $this->upload($this->csv($this->row('BR1', 'Chair'))));
            self::assertSame(1, $job['counters']['created'], (string) wp_json_encode($job));
            self::assertStringContainsString('<h2 class="wp-block-heading">Chair</h2>', self::postFor('BR1')->post_content);
        } finally {
            unregister_block_pattern('flux-test/card');
        }

        $missing = $this->saveTemplate('Block layout missing', self::example('flux-test/none'));
        $created = $this->call('POST', '/jobs', ['templateId' => $missing, 'fileId' => $this->upload($this->csv()), 'dryRun' => true]);
        self::assertSame(422, $created->get_status());
        self::assertSame('template_not_runnable', $created->get_data()['code']);
        self::assertSame(
            [['path' => 'fields.post_content.layout.pattern', 'message' => 'fields.post_content.layout.pattern: Pattern '
                . '"flux-test/none" does not exist', 'code' => 'layout_not_found']],
            $created->get_data()['data']['problems'],
        );
    }

    public function test_sixth_image_context_refused(): void
    {
        $image = '<!-- wp:image --><figure class="wp-block-image"><img src="{{image_url}}" alt=""/></figure>'
            . '<!-- /wp:image -->';
        $pattern = (string) self::pattern($image . $image);
        $media = [];
        foreach (['a', 'b', 'c'] as $name) {
            $media['meta:photo_' . $name] = ['type' => 'image', 'from' => 'image_url'];
        }
        $five = $this->saveTemplate('Block layout five', self::example($pattern, $media));
        $created = $this->call('POST', '/jobs', ['templateId' => $five, 'fileId' => $this->upload($this->csv()), 'dryRun' => true]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));

        $media['meta:photo_d'] = ['type' => 'file', 'from' => 'image_url'];
        $six = $this->saveTemplate('Block layout six', self::example($pattern, $media));
        $refused = $this->call('POST', '/jobs', ['templateId' => $six, 'fileId' => $this->upload($this->csv()), 'dryRun' => true]);

        self::assertSame(422, $refused->get_status());
        self::assertSame('template_not_runnable', $refused->get_data()['code']);
        $problem = $refused->get_data()['data']['problems'][0];
        self::assertSame('fields.post_content.layout.pattern', $problem['path']);
        self::assertStringContainsString('2 image placeholders', $problem['message']);
        self::assertStringContainsString('4 image and file fields', $problem['message']);
    }

    public function test_filled_post_survives_kses_for_a_runner_without_unfiltered_html(): void
    {
        $pattern = (string) self::pattern(self::EXAMPLE);
        $templateId = $this->saveTemplate('Block layout kses', self::example($pattern));
        $description = 'Tom\'s "best" <script>x</script> & <b>lamp</b> --> {{name}}';
        $this->import($templateId, $this->upload($this->csv($this->row('BK1', 'Lamp', 'active', $description))));
        $admin = self::postFor('BK1')->post_content;

        $author = wp_insert_user(['user_login' => 'flux-author', 'user_pass' => wp_generate_password(), 'role' => 'author',
            'user_email' => 'flux-author@example.test']);
        self::assertIsInt($author);
        $dry = $this->dryRun($templateId, $this->upload($this->csv($this->row('BK2', 'Lamp', 'active', $description))));
        $started = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
        self::assertSame(201, $started->get_status());
        wp_set_current_user($author);
        self::assertFalse(current_user_can('unfiltered_html'));
        self::assertNotFalse(has_filter('content_save_pre', 'wp_filter_post_kses'), 'kses runs for this user');
        $job = self::runner()->runToEnd((int) $started->get_data()['id']);
        wp_set_current_user(1);

        self::assertSame(1, $job['counters']['created'] ?? null, (string) wp_json_encode($job));
        $filtered = self::postFor('BK2')->post_content;
        // kses rewrites a void tag's `/>` (as ` />` before WordPress 7.2, as `>` with its attributes in name order
        // from 7.2), which the editor reads the same; nothing else changes.
        self::assertSameHtml(
            str_replace('shop.test/bk1', 'shop.test/bk2', $admin),
            $filtered,
            'kses leaves the filled post as the importer wrote it',
        );
        self::assertSame($filtered, serialize_blocks(parse_blocks($filtered)));
        self::assertSame(
            array_column(parse_blocks($admin), 'attrs'),
            array_column(parse_blocks($filtered), 'attrs'),
            'the block attributes are untouched',
        );
        self::assertSame(RecordRow::CREATED, self::rows((int) $job['id'])[0]->status);
    }

    public function test_a_cover_alt_with_an_ampersand_under_kses_is_kept_as_kses_writes_it(): void
    {
        // Spec §5 (fix round 1, M2): kses writes a comment attribute's `&` as `&amp;` for a runner without
        // `unfiltered_html`, as when that user saves the block in the editor; the background image's alt still reads
        // right on the page.
        $cover = '<!-- wp:cover {"url":"https://cdn.test/wide.jpg","alt":"{{name}}","dimRatio":50} --><div '
            . 'class="wp-block-cover"><span aria-hidden="true" class="wp-block-cover__background has-background-dim">'
            . '</span><img class="wp-block-cover__image-background" alt="{{name}}" src="https://cdn.test/wide.jpg" '
            . 'data-object-fit="cover"/><div class="wp-block-cover__inner-container"><!-- wp:paragraph --><p>{{name}}</p>'
            . '<!-- /wp:paragraph --></div></div><!-- /wp:cover -->';
        $templateId = $this->saveTemplate('Block layout cover kses', self::example((string) self::pattern($cover)));
        $this->import($templateId, $this->upload($this->csv($this->row('CK1', 'Black & Decker'))));
        $author = wp_insert_user(['user_login' => 'flux-cover-author', 'user_pass' => wp_generate_password(),
            'role' => 'author', 'user_email' => 'flux-cover-author@example.test']);
        self::assertIsInt($author);
        $dry = $this->dryRun($templateId, $this->upload($this->csv($this->row('CK2', 'Black & Decker'))));
        $started = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
        wp_set_current_user($author);
        $job = self::runner()->runToEnd((int) $started->get_data()['id']);
        wp_set_current_user(1);
        self::assertSame(1, $job['counters']['created'] ?? null, (string) wp_json_encode($job));

        $alts = [];
        foreach (['CK1', 'CK2'] as $key) {
            $content = self::postFor($key)->post_content;
            $tags = new \WP_HTML_Tag_Processor($content);
            $tags->next_tag(['tag_name' => 'img']);
            $alts[$key] = [parse_blocks($content)[0]['attrs']['alt'] ?? null, $tags->get_attribute('alt')];
        }
        // kses runs on every import (WordPress.org review), an administrator's too: it encodes the comment attribute,
        // and the image's alt still reads right.
        self::assertSame(['Black &amp; Decker', 'Black & Decker'], $alts['CK1'], 'an administrator\'s import');
        self::assertSame(['Black &amp; Decker', 'Black & Decker'], $alts['CK2'], 'an author\'s import');
    }

    public function test_layout_fields_are_protected_and_rolled_back_like_any_field(): void
    {
        $pattern = (string) self::pattern('<!-- wp:paragraph --><p>{{description}}</p><!-- /wp:paragraph -->');
        $templateId = $this->saveTemplate('Block layout protect', self::example($pattern));
        $this->import($templateId, $this->upload($this->csv($this->row('BP1', 'Lamp', 'active', 'First'))));
        $post = self::postFor('BP1');
        self::assertSame('<!-- wp:paragraph --><p>First</p><!-- /wp:paragraph -->', $post->post_content);

        $changed = $this->import($templateId, $this->upload($this->csv($this->row('BP1', 'Lamp', 'active', 'Second'))));
        self::assertSame(1, $changed['counters']['updated'], (string) wp_json_encode($changed));
        self::assertSame('<!-- wp:paragraph --><p>Second</p><!-- /wp:paragraph -->', get_post($post->ID)?->post_content);

        $rollback = Plugin::getInstance()->container()->get(Rollback::class);
        $undone = self::runner()->runToEnd($rollback->start((int) $changed['id']));
        self::assertSame('completed', $undone['status'], (string) wp_json_encode($undone));
        self::assertSame('<!-- wp:paragraph --><p>First</p><!-- /wp:paragraph -->', get_post($post->ID)?->post_content,
            'the rollback puts the earlier post back');

        wp_update_post(['ID' => $post->ID, 'post_content' => '<!-- wp:paragraph --><p>Edited</p><!-- /wp:paragraph -->']);
        $kept = $this->import($templateId, $this->upload($this->csv($this->row('BP1', 'Lamp', 'active', 'Third'))));
        self::assertSame(1, $kept['counters']['unchanged'], (string) wp_json_encode($kept));
        self::assertSame('<!-- wp:paragraph --><p>Edited</p><!-- /wp:paragraph -->', get_post($post->ID)?->post_content,
            'protectEdited keeps the edit');
    }

    public function test_an_edit_of_a_filled_layout_is_written_over_without_protect_edited(): void
    {
        $pattern = (string) self::pattern('<!-- wp:paragraph --><p>{{description}}</p><!-- /wp:paragraph -->');
        $template = self::example($pattern);
        $template['rules'] = ['mode' => 'upsert'];
        $templateId = $this->saveTemplate('Block layout written over', $template);
        $csv = $this->csv($this->row('BO1', 'Lamp', 'active', 'First'));
        $this->import($templateId, $this->upload($csv));
        $post = self::postFor('BO1');

        wp_update_post(['ID' => $post->ID, 'post_content' => '<!-- wp:paragraph --><p>Edited</p><!-- /wp:paragraph -->']);
        $job = $this->import($templateId, $this->upload($csv));

        self::assertSame(1, $job['counters']['updated'], (string) wp_json_encode($job));
        self::assertSame(['post_content'], array_column(self::rows((int) $job['id'])[0]->changes, 'field'));
        self::assertSame('<!-- wp:paragraph --><p>First</p><!-- /wp:paragraph -->', get_post($post->ID)?->post_content);
    }
}
