<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Blocks;

use FluxImporter\Blocks\BlockLayout;
use FluxImporter\Blocks\Contexts;
use FluxImporter\Tests\WordPress\TestCase;
use InvalidArgumentException;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET flux-importer/v1/layouts` (spec B15) and where a layout comes from (`BlockLayout`, spec B2).
 */
final class LayoutsEndpointTest extends TestCase
{
    private const CARD = '<!-- wp:paragraph --><p>{{ name }}</p><!-- /wp:paragraph -->'
        . '<!-- wp:image {"id":1} --><figure class="wp-block-image"><img src="{{ image }}" alt="{{ name }}"/></figure>'
        . '<!-- /wp:image -->'
        . '<!-- wp:group --><div class="wp-block-group"><!-- wp:separator --><hr class="wp-block-separator"/>'
        . '<!-- /wp:separator --></div><!-- /wp:group -->'
        . '<!-- wp:html --><div>{{ raw }}</div><!-- /wp:html -->';

    protected function tearDown(): void
    {
        if (\WP_Block_Patterns_Registry::get_instance()->is_registered('flux-test/listed')) {
            unregister_block_pattern('flux-test/listed');
        }
        wp_set_current_user(0);
        parent::tearDown();
    }

    public function test_lists_synced_unsynced_and_registered_patterns_with_their_placeholders(): void
    {
        $synced = $this->block('Card', self::CARD);
        $unsynced = $this->block('Plain', '<!-- wp:heading --><h2>{{ title }}</h2><!-- /wp:heading -->');
        update_post_meta($unsynced, 'wp_pattern_sync_status', 'unsynced');
        $trashed = $this->block('Gone', self::CARD, 'trash');
        register_block_pattern('flux-test/listed', ['title' => 'Listed', 'content' => self::CARD]);

        self::assertSame(401, $this->layouts()->get_status(), 'only a user who may import');
        wp_set_current_user(1);
        $response = $this->layouts(['limit' => 200]);
        self::assertSame(200, $response->get_status());
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertFalse($data['hasMore']);
        self::assertSame(count($data['items']), $data['total']);

        $byPattern = array_column($data['items'], null, 'pattern');
        self::assertArrayNotHasKey((string) $trashed, $byPattern, 'the Trash is not listed');
        $card = $byPattern[(string) $synced];
        self::assertSame(
            ['pattern' => (string) $synced, 'title' => 'Card', 'kind' => 'synced', 'placeholders' => ['name', 'image'],
                'images' => 1],
            array_diff_key($card, array_flip(['unsupported', 'partialLinks', 'partialImages', 'nested'])),
        );
        self::assertSame('{"core\\/html":["raw"]}', wp_json_encode($card['unsupported']), 'left as written, by block');
        self::assertSame('unsynced', $byPattern[(string) $unsynced]['kind']);
        self::assertSame(['title'], $byPattern[(string) $unsynced]['placeholders']);
        self::assertSame(0, $byPattern[(string) $unsynced]['images']);
        self::assertSame('{}', wp_json_encode($byPattern[(string) $unsynced]['unsupported']), 'an object, never []');
        self::assertSame('registered', $byPattern['flux-test/listed']['kind']);
        self::assertSame('Listed', $byPattern['flux-test/listed']['title']);
        self::assertSame(['name', 'image'], $byPattern['flux-test/listed']['placeholders']);

        $positions = array_flip(array_column($data['items'], 'pattern'));
        self::assertLessThan($positions['flux-test/listed'], $positions[(string) $synced], 'synced patterns first');
    }

    public function test_pages_through_every_pattern(): void
    {
        // Fix round 1, M6: the route never says there are no more patterns when there are.
        $made = [];
        foreach (['C', 'A', 'B'] as $title) {
            $made[$title] = (string) $this->block('Paged ' . $title, self::CARD);
        }
        register_block_pattern('flux-test/listed', ['title' => 'Listed', 'content' => self::CARD]);
        wp_set_current_user(1);
        // The run's first REST request registers a few more of core's patterns; count from then on.
        $this->layouts(['limit' => 1]);

        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $query = ['limit' => 10] + (null === $cursor ? [] : ['cursor' => $cursor]);
            $data = $this->layouts($query)->get_data();
            self::assertIsArray($data);
            self::assertLessThanOrEqual(10, count($data['items']));
            $total ??= $data['total'];
            self::assertSame($total, $data['total'], 'the same total on every page');
            array_push($seen, ...array_column($data['items'], 'pattern'));
            $cursor = $data['hasMore'] ? $data['cursor'] : null;
            self::assertTrue(! $data['hasMore'] || is_string($data['cursor']));
        } while (null !== $cursor && ++$pages < 100);

        self::assertSame($total, count($seen));
        self::assertSame($seen, array_values(array_unique($seen)), 'no pattern twice');
        $synced = array_values(array_intersect($seen, $made));
        self::assertSame([$made['A'], $made['B'], $made['C']], $synced, 'synced patterns by title');
        self::assertContains('flux-test/listed', $seen);
        self::assertSame(
            array_column($this->layouts(['limit' => 2])->get_data()['items'], 'pattern'),
            array_column($this->layouts(['limit' => 2, 'cursor' => 'x'])->get_data()['items'], 'pattern'),
            'a cursor that is not one reads from the start, as the jobs list does',
        );
    }

    public function test_lists_partial_urls_and_nested_patterns(): void
    {
        $inner = $this->block('Inner', '<!-- wp:paragraph --><p>{{price}}</p><!-- /wp:paragraph -->');
        $outer = $this->block('Outer', '<!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link '
            . 'wp-element-button" href="https://shop.test/{{sku}}">Buy</a></div><!-- /wp:button -->'
            . '<!-- wp:block {"ref":' . $inner . '} /-->');
        wp_set_current_user(1);

        $item = array_column($this->layouts()->get_data()['items'], null, 'pattern')[(string) $outer];

        self::assertSame('{"core\\/button":["sku"]}', wp_json_encode($item['partialLinks']));
        self::assertSame('{}', wp_json_encode($item['partialImages']));
        self::assertSame('{"' . $inner . '":["price"]}', wp_json_encode($item['nested']));
    }

    public function test_block_layout_finds_only_live_synced_patterns_and_registered_names(): void
    {
        $live = $this->block('Live', self::CARD);
        $draft = $this->block('Draft', self::CARD, 'draft');
        $trashed = $this->block('Trashed', self::CARD, 'trash');
        $page = (int) wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Page',
            'post_content' => self::CARD]);

        // As saved (kses writes ` />` for a user without `unfiltered_html`).
        self::assertSame(get_post_field('post_content', $live), BlockLayout::find((string) $live));
        self::assertStringContainsString('<p>{{ name }}</p>', (string) BlockLayout::find((string) $live));
        self::assertSame(
            get_post_field('post_content', $draft),
            BlockLayout::find((string) $draft),
            'a draft pattern is still the site\'s',
        );
        self::assertNull(BlockLayout::find((string) $trashed));
        self::assertNull(BlockLayout::find((string) $page), 'a page is not a pattern');
        self::assertNull(BlockLayout::find('999999'));
        self::assertNull(BlockLayout::find('flux-test/listed'));

        register_block_pattern('flux-test/listed', ['title' => 'Listed', 'content' => self::CARD]);
        self::assertSame(self::CARD, BlockLayout::find('flux-test/listed'));
        $blocks = BlockLayout::load('flux-test/listed');
        self::assertSame(['core/paragraph', 'core/image', 'core/group', 'core/html'], array_column($blocks, 'blockName'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Pattern "flux-test/none" does not exist');
        BlockLayout::load('flux-test/none');
    }

    public function test_contexts_name_the_supported_blocks(): void
    {
        foreach (['core/paragraph', 'core/heading', 'core/button', 'core/image', 'core/media-text', 'core/cover'] as $b) {
            self::assertTrue(Contexts::supports($b), $b);
        }
        foreach (['core/html', 'core/shortcode', 'core/group', 'core/block', 'acme/card'] as $block) {
            self::assertFalse(Contexts::supports($block), $block);
        }
        self::assertSame(1, preg_match(Contexts::ONE_PLACEHOLDER, ' {{ a.b }} '));
        self::assertSame(0, preg_match(Contexts::ONE_PLACEHOLDER, 'x {{ a }}'));
        self::assertSame(2, preg_match_all(Contexts::PLACEHOLDER, '{{a}} and {{ b.c }}'));
    }

    private function block(string $title, string $content, string $status = 'publish'): int
    {
        $id = wp_insert_post(['post_type' => 'wp_block', 'post_status' => $status, 'post_title' => $title,
            'post_content' => $content], true);
        self::assertIsInt($id);

        return $id;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function layouts(array $query = []): WP_REST_Response
    {
        $request = new WP_REST_Request('GET', '/flux-importer/v1/layouts');
        $request->set_query_params($query);

        return rest_ensure_response(rest_do_request($request));
    }
}
