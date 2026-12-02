<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Blocks;

use FluxImporter\Blocks\Contexts;
use FluxImporter\Blocks\FillContext;
use FluxImporter\Blocks\FillResult;
use FluxImporter\Blocks\PlaceholderFiller;
use FluxImporter\Jobs\Journal;
use FluxImporter\Media\MediaImporter;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Url\CurlTransport;
use FluxImporter\Tests\Support\MediaServer;
use FluxImporter\Tests\WordPress\Media\MediaImporterTest;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Filling a block layout (parity slice 10, spec B4-B11; template-format.md §4): each supported context gets the
 * record's value escaped for it (D5), anything else stays as written, and the result serializes into the same tree.
 */
final class PlaceholderFillerTest extends TestCase
{
    private ?MediaServer $server = null;

    protected function tearDown(): void
    {
        try {
            MediaImporterTest::deleteImported();
            $this->server?->stop();
            $this->server = null;
        } finally {
            parent::tearDown();
        }
    }

    /**
     * @param array<string, mixed> $record
     */
    private static function fill(string $layout, array $record, ?FillContext $ctx = null): FillResult
    {
        return (new PlaceholderFiller())->fill(
            parse_blocks($layout),
            $record,
            'json',
            $ctx ?? new FillContext(0, null, true),
        );
    }

    private static function html(FillResult $result): string
    {
        return serialize_blocks($result->blocks);
    }

    /**
     * Each `<img>` of the HTML: its `src`, `alt` and `class`, as the browser reads them.
     *
     * @return list<array{src: mixed, alt: mixed, class: mixed}>
     */
    private static function images(string $html): array
    {
        $images = [];
        $tags = new \WP_HTML_Tag_Processor($html);
        while ($tags->next_tag(['tag_name' => 'img'])) {
            $images[] = [
                'src' => $tags->get_attribute('src'),
                'alt' => $tags->get_attribute('alt'),
                'class' => $tags->get_attribute('class'),
            ];
        }

        return $images;
    }

    private static function media(): MediaImporter
    {
        global $wpdb;

        return (new MediaImporter(new UrlGuard(true), new CurlTransport(), new Journal($wpdb)))
            ->session(0, false, 1, (int) wp_max_upload_size(), microtime(true) + 60);
    }

    public function test_escapes_html_and_comment_close(): void
    {
        $layout = '<!-- wp:heading --><h2 class="wp-block-heading">{{name}}</h2><!-- /wp:heading -->'
            . "\n\n" . '<!-- wp:paragraph --><p>Say: {{ desc }}!</p><!-- /wp:paragraph -->'
            . "\n\n" . '<!-- wp:image --><figure class="wp-block-image"><img alt="{{name}}"/></figure><!-- /wp:image -->'
            . "\n\n" . '<!-- wp:cover {"alt":"{{name}}","dimRatio":50,"isDark":false} --><div class="wp-block-cover '
            . 'is-light"><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div '
            . 'class="wp-block-cover__inner-container"><!-- wp:paragraph --><p>{{name}}</p><!-- /wp:paragraph --></div>'
            . '</div><!-- /wp:cover -->';
        $value = '<b>x</b> --> {{other}}';

        $result = self::fill($layout, ['name' => $value, 'desc' => '"Tom\'s" &amp; ' . $value, 'other' => 'LEAKED']);
        $html = self::html($result);

        self::assertNull($result->error);
        self::assertSame([], $result->warnings);
        $text = '&lt;b&gt;x&lt;/b&gt; --&gt; {{other}}';
        self::assertStringContainsString('<h2 class="wp-block-heading">' . $text . '</h2>', $html);
        self::assertStringContainsString('<p>Say: &quot;Tom&#039;s&quot; &amp;amp; ' . $text . '!</p>', $html);
        self::assertStringContainsString('<img alt="' . $text . '"/>', $html);
        self::assertStringNotContainsString('LEAKED', $html, 'an inserted value is never scanned again');
        self::assertStringNotContainsString('<b>', $html);
        self::assertSame($value, $result->blocks[6]['attrs']['alt'], 'a comment attribute holds the text');
        self::assertSame(10, substr_count($html, '-->'), 'only the block delimiters close a comment');
        self::assertSame($result->blocks, parse_blocks($html), 'the saved post parses into the filled tree');
    }

    public function test_missing_value_leaves_block_empty_not_placeholder(): void
    {
        $layout = '<!-- wp:paragraph --><p>{{missing}}</p><!-- /wp:paragraph -->'
            . '<!-- wp:paragraph --><p>{{ blank }}</p><!-- /wp:paragraph -->'
            . '<!-- wp:paragraph --><p>{{nothing}}</p><!-- /wp:paragraph -->'
            . '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>{{count}} and {{on}}</li>'
            . '<!-- /wp:list-item --></ul><!-- /wp:list -->'
            . '<!-- wp:image --><figure class="wp-block-image"><img src="{{photo}}" alt="{{missing}}"/></figure>'
            . '<!-- /wp:image -->';

        $result = self::fill($layout, ['blank' => '   ', 'nothing' => null, 'count' => 0, 'on' => true, 'photo' => '']);
        $html = self::html($result);

        self::assertNull($result->error);
        self::assertSame([], $result->warnings);
        self::assertStringNotContainsString('{{', $html);
        self::assertSame(3, substr_count($html, '<p></p>'), 'the blocks stay, empty');
        self::assertStringContainsString('<li>0 and true</li>', $html, 'numbers and booleans insert their text');
        self::assertMatchesRegularExpression('#<figure class="wp-block-image"><img\s+alt=""/></figure>#', $html, 'no image');
        self::assertSame($result->blocks, parse_blocks($html));
    }

    public function test_object_value_fails_not_scalar(): void
    {
        $result = self::fill(
            '<!-- wp:paragraph --><p>{{a}} {{price}}</p><!-- /wp:paragraph -->',
            ['a' => 'x', 'price' => ['amount' => 3]],
        );

        self::assertSame(['code' => 'not_scalar', 'message' => 'Expected a single value, found an object or array'], $result->error);
    }

    public function test_link_context_refuses_javascript_url(): void
    {
        $layout = '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button">'
            . '<a class="wp-block-button__link wp-element-button" href="{{url}}">Buy</a></div><!-- /wp:button -->'
            . '<!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" '
            . 'href="{{shop}}">Shop</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
            . '<!-- wp:paragraph --><p>Mail <a href="{{mail}}">us</a> or <a href="{{rel}}">here</a></p>'
            . '<!-- /wp:paragraph -->';

        $result = self::fill($layout, [
            'url' => 'javascript:alert(1)',
            'shop' => ' https://shop.test/a?b=1&c=2 ',
            'mail' => 'mailto:hi@shop.test',
            'rel' => '/relative',
        ]);
        $html = self::html($result);

        self::assertNull($result->error);
        self::assertStringNotContainsString('javascript', $html);
        self::assertMatchesRegularExpression('#<a class="wp-block-button__link wp-element-button"\s*>Buy</a>#', $html, 'no href');
        $hrefs = [];
        $tags = new \WP_HTML_Tag_Processor($html);
        while ($tags->next_tag(['tag_name' => 'a'])) {
            $hrefs[] = $tags->get_attribute('href');
        }
        // WordPress 6.5 escapes an attribute with esc_attr(), later versions a URL with esc_url(): both read the same.
        self::assertSame([null, 'https://shop.test/a?b=1&c=2', 'mailto:hi@shop.test', null], $hrefs);
        self::assertSame(['link_dropped', 'link_dropped'], array_column($result->warnings, 'code'));
        self::assertStringContainsString('"javascript:alert(1)"', $result->warnings[0]['message']);
        self::assertSame($result->blocks, parse_blocks($html));
    }

    public function test_image_context_imports_media_and_sets_id_and_class(): void
    {
        $this->server = MediaServer::start([
            '/img/lamp.png' => ['body' => MediaServer::png(200, 10, 10), 'headers' => ['Content-Type' => 'image/png']],
            '/img/desk.png' => ['body' => MediaServer::png(10, 10, 200), 'headers' => ['Content-Type' => 'image/png']],
        ]);
        $layout = '<!-- wp:image {"sizeSlug":"large"} --><figure class="wp-block-image size-large">'
            . '<img src="{{photo}}" alt="{{name}}"/></figure><!-- /wp:image -->'
            . '<!-- wp:media-text {"mediaType":"image"} --><div class="wp-block-media-text is-stacked-on-mobile">'
            . '<figure class="wp-block-media-text__media"><img src="{{ side }}" alt=""/></figure><div '
            . 'class="wp-block-media-text__content"><!-- wp:paragraph --><p>{{name}}</p><!-- /wp:paragraph --></div>'
            . '</div><!-- /wp:media-text -->'
            . '<!-- wp:cover {"url":"{{photo}}","alt":"{{name}}","dimRatio":50} --><div class="wp-block-cover">'
            . '<span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><img '
            . 'class="wp-block-cover__image-background" alt="{{name}}" src="{{photo}}" data-object-fit="cover"/><div '
            . 'class="wp-block-cover__inner-container"><!-- wp:paragraph --><p>In</p><!-- /wp:paragraph --></div>'
            . '</div><!-- /wp:cover -->';
        $record = [
            'name' => 'Lamp',
            'photo' => $this->server->url('/img/lamp.png'),
            'side' => $this->server->url('/img/desk.png'),
        ];

        $dry = self::fill($layout, $record, new FillContext(0, self::media(), true));
        self::assertSame([$record['photo'], $record['side']], $dry->pending, 'a lookup only: the misses wait');
        self::assertSame(0, $this->server->hits(), 'nothing is downloaded');
        self::assertStringContainsString('src="' . $record['photo'] . '"', self::html($dry));

        $result = self::fill($layout, $record, new FillContext(0, self::media(), false));
        $html = self::html($result);

        self::assertNull($result->error);
        self::assertSame([], $result->warnings, (string) wp_json_encode($result->warnings));
        self::assertSame([], $result->pending);
        self::assertCount(2, $result->attachments);
        [$lamp, $desk] = $result->attachments;
        $lampUrl = (string) wp_get_attachment_url($lamp);
        self::assertSame($lamp, $result->blocks[0]['attrs']['id']);
        $images = self::images($html);
        self::assertSame(['src' => $lampUrl, 'alt' => 'Lamp', 'class' => 'wp-image-' . $lamp], $images[0]);
        self::assertSame($desk, $result->blocks[1]['attrs']['mediaId']);
        self::assertSame(
            ['src' => (string) wp_get_attachment_url($desk), 'alt' => '', 'class' => 'wp-image-' . $desk . ' size-full'],
            $images[1],
        );
        self::assertSame(['url' => $lampUrl, 'alt' => 'Lamp', 'dimRatio' => 50, 'id' => $lamp], $result->blocks[2]['attrs']);
        self::assertSame(
            ['src' => $lampUrl, 'alt' => 'Lamp', 'class' => 'wp-block-cover__image-background wp-image-' . $lamp],
            $images[2],
        );
        self::assertSame('Lamp', get_post_meta($lamp, '_wp_attachment_image_alt', true), 'a new image takes the alt');
        self::assertSame($result->blocks, parse_blocks($html));
    }

    public function test_an_image_that_cannot_be_imported_leaves_the_block_without_one(): void
    {
        $layout = '<!-- wp:image --><figure class="wp-block-image"><img src="{{photo}}" alt="x"/></figure>'
            . '<!-- /wp:image --><!-- wp:media-text {"mediaType":"image","mediaId":7} --><div class="wp-block-media-text">'
            . '<figure class="wp-block-media-text__media"><img src="{{photo}}" alt="" class="wp-image-7 size-full"/>'
            . '</figure><div class="wp-block-media-text__content"></div></div><!-- /wp:media-text -->';

        $result = self::fill($layout, ['photo' => 'ftp://files.test/x.png'], new FillContext(0, self::media(), false));
        $html = self::html($result);

        self::assertNull($result->error);
        self::assertSame(['image_dropped', 'image_dropped'], array_column($result->warnings, 'code'));
        self::assertStringStartsWith('invalid_media_url: ftp://files.test/x.png: ', $result->warnings[0]['message']);
        self::assertMatchesRegularExpression('#<figure class="wp-block-image"><img\s+alt="x"/></figure>#', $html);
        self::assertStringContainsString('<figure class="wp-block-media-text__media"></figure>', $html);
        self::assertArrayNotHasKey('mediaId', $result->blocks[1]['attrs']);
        self::assertSame($result->blocks, parse_blocks($html));
    }

    public function test_unsupported_context_left_as_written(): void
    {
        $layout = '<!-- wp:html --><p>{{name}}</p><!-- /wp:html -->'
            . '<!-- wp:paragraph {"className":"{{name}}"} --><p class="{{name}}"><span title="{{name}}">{{name}}</span>'
            . '<!-- {{name}} --></p><!-- /wp:paragraph -->'
            . '<!-- wp:image --><figure class="wp-block-image"><img src="https://cdn.test/{{sku}}.jpg" alt=""/></figure>'
            . '<!-- /wp:image -->'
            . '<!-- wp:group --><div class="wp-block-group">{{name}}<!-- wp:paragraph --><p>{{name}}</p>'
            . '<!-- /wp:paragraph --></div><!-- /wp:group -->';

        $result = self::fill($layout, ['name' => 'Lamp', 'sku' => '7']);
        $html = self::html($result);

        self::assertNull($result->error);
        self::assertSame(
            '<!-- wp:html --><p>{{name}}</p><!-- /wp:html -->'
            . '<!-- wp:paragraph {"className":"{{name}}"} --><p class="{{name}}"><span title="{{name}}">Lamp</span>'
            . '<!-- {{name}} --></p><!-- /wp:paragraph -->'
            . '<!-- wp:image --><figure class="wp-block-image"><img src="https://cdn.test/{{sku}}.jpg" alt=""/></figure>'
            . '<!-- /wp:image -->'
            . '<!-- wp:group --><div class="wp-block-group">{{name}}<!-- wp:paragraph --><p>Lamp</p>'
            . '<!-- /wp:paragraph --></div><!-- /wp:group -->',
            $html,
        );
        $scan = Contexts::scan(parse_blocks($layout));
        self::assertSame(['name'], $scan['placeholders']);
        self::assertSame(0, $scan['images']);
        self::assertSame([
            'core/html' => ['name'],
            'core/paragraph' => ['name', 'name', 'name', 'name'],
            'core/image' => ['sku'],
            'core/group' => ['name'],
        ], $scan['unsupported']);
    }
}
