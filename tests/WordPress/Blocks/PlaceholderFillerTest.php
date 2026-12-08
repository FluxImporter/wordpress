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
use PHPUnit\Framework\Attributes\DataProvider;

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
            . '<figure class="wp-block-media-text__media"><a href="{{link}}"><img src="{{photo}}" alt="Detail of {{name}}" '
            . 'class="wp-image-7 size-full"/></a></figure><div class="wp-block-media-text__content"></div></div>'
            . '<!-- /wp:media-text -->';

        // The alt is filled before the image is dropped: the removal must not overlap its edit (fix round 1 walk).
        $result = self::fill(
            $layout,
            ['photo' => 'ftp://files.test/x.png', 'name' => 'Lamp', 'link' => 'https://shop.test/lamp'],
            new FillContext(0, self::media(), false),
        );
        $html = self::html($result);

        self::assertNull($result->error);
        self::assertSame(['image_dropped', 'image_dropped'], array_column($result->warnings, 'code'));
        self::assertStringStartsWith('invalid_media_url: ftp://files.test/x.png: ', $result->warnings[0]['message']);
        self::assertMatchesRegularExpression('#<figure class="wp-block-image"><img\s+alt="x"/></figure>#', $html);
        self::assertStringContainsString(
            '<figure class="wp-block-media-text__media"><a href="https://shop.test/lamp"></a></figure><div '
            . 'class="wp-block-media-text__content"></div></div><!-- /wp:media-text -->',
            $html,
            'media-text\'s save() keeps the link, with no image in it',
        );
        self::assertArrayNotHasKey('mediaId', $result->blocks[1]['attrs']);
        // With `mediaType` left as `image`, save() before WordPress 6.6 writes `<img alt="">` and the editor calls
        // the block invalid; without it, every version writes the empty figure above.
        self::assertArrayNotHasKey('mediaType', $result->blocks[1]['attrs']);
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

    /** Optional parts of core blocks, each holding a placeholder (fix round 1, I1). */
    private const OPTIONAL = '<!-- wp:image {"sizeSlug":"large","linkDestination":"custom"} --><figure class="wp-block-image '
        . 'size-large"><a href="{{link}}"><img src="https://cdn.test/a.jpg" alt=""/></a><figcaption '
        . 'class="wp-element-caption">{{credit}}</figcaption></figure><!-- /wp:image -->'
        . '<!-- wp:table --><figure class="wp-block-table"><table><tbody><tr><td>{{name}}</td></tr></tbody></table>'
        . '<figcaption class="wp-element-caption">{{credit}}</figcaption></figure><!-- /wp:table -->'
        . '<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>{{name}}</p><!-- /wp:paragraph -->'
        . '<cite>{{author}}</cite></blockquote><!-- /wp:quote -->'
        . '<!-- wp:pullquote --><figure class="wp-block-pullquote"><blockquote><p>{{name}}</p><cite>{{author}}</cite>'
        . '</blockquote></figure><!-- /wp:pullquote -->'
        . '<!-- wp:details --><details class="wp-block-details"><summary>{{question}}</summary><!-- wp:paragraph -->'
        . '<p>{{name}}</p><!-- /wp:paragraph --></details><!-- /wp:details -->'
        . '<!-- wp:media-text {"mediaType":"image"} --><div class="wp-block-media-text is-stacked-on-mobile"><figure '
        . 'class="wp-block-media-text__media"><a href="{{link}}"><img src="https://cdn.test/b.jpg" alt=""/></a></figure>'
        . '<div class="wp-block-media-text__content"><!-- wp:paragraph --><p>{{name}}</p><!-- /wp:paragraph --></div>'
        . '</div><!-- /wp:media-text -->';

    public function test_empty_optional_parts_are_left_out_as_save_writes_them(): void
    {
        // What each block's `save()` writes for an empty caption, citation or summary and for no link: no
        // figcaption or cite, "Details", and the image without its <a>.
        $result = self::fill(self::OPTIONAL, ['name' => 'Lamp', 'link' => '/relative', 'credit' => ' ']);
        $html = self::html($result);

        self::assertNull($result->error);
        self::assertSame(['link_dropped', 'link_dropped'], array_column($result->warnings, 'code'));
        self::assertSame(
            '<!-- wp:image {"sizeSlug":"large","linkDestination":"custom"} --><figure class="wp-block-image size-large">'
            . '<img src="https://cdn.test/a.jpg" alt=""/></figure><!-- /wp:image -->'
            . '<!-- wp:table --><figure class="wp-block-table"><table><tbody><tr><td>Lamp</td></tr></tbody></table>'
            . '</figure><!-- /wp:table -->'
            . '<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>Lamp</p><!-- /wp:paragraph -->'
            . '</blockquote><!-- /wp:quote -->'
            . '<!-- wp:pullquote --><figure class="wp-block-pullquote"><blockquote><p>Lamp</p></blockquote></figure>'
            . '<!-- /wp:pullquote -->'
            . '<!-- wp:details --><details class="wp-block-details"><summary>Details</summary><!-- wp:paragraph -->'
            . '<p>Lamp</p><!-- /wp:paragraph --></details><!-- /wp:details -->'
            . '<!-- wp:media-text {"mediaType":"image"} --><div class="wp-block-media-text is-stacked-on-mobile"><figure '
            . 'class="wp-block-media-text__media"><img src="https://cdn.test/b.jpg" alt=""/></figure>'
            . '<div class="wp-block-media-text__content"><!-- wp:paragraph --><p>Lamp</p><!-- /wp:paragraph --></div>'
            . '</div><!-- /wp:media-text -->',
            $html,
        );
        self::assertSame($result->blocks, parse_blocks($html));

        $full = self::html(self::fill(self::OPTIONAL, [
            'name' => 'Lamp',
            'link' => 'https://shop.test/lamp',
            'credit' => 'Photo: Ana',
            'author' => 'Ion',
            'question' => 'Size?',
        ]));
        foreach ([
            '<a href="https://shop.test/lamp"><img src="https://cdn.test/a.jpg" alt=""/></a>',
            '<figcaption class="wp-element-caption">Photo: Ana</figcaption></figure><!-- /wp:image -->',
            '<figcaption class="wp-element-caption">Photo: Ana</figcaption></figure><!-- /wp:table -->',
            '<!-- /wp:paragraph --><cite>Ion</cite></blockquote><!-- /wp:quote -->',
            '<p>Lamp</p><cite>Ion</cite></blockquote>',
            '<summary>Size?</summary>',
            '<a href="https://shop.test/lamp"><img src="https://cdn.test/b.jpg" alt=""/></a></figure>',
        ] as $kept) {
            self::assertStringContainsString($kept, $full);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeLinks(): array
    {
        $links = [
            'mixed case' => 'JaVaScRiPt:alert(1)',
            'control character' => "\x01javascript:alert(1)",
            'leading space' => ' javascript:alert(1)',
            'entity' => 'java&#115;cript:alert(1)',
            'protocol-relative' => '//evil.test/x',
            'backslash' => 'https:/\\evil.test',
            'data' => 'data:text/html,<script>alert(1)</script>',
            'vbscript' => 'vbscript:msgbox(1)',
        ];

        return array_map(static fn (string $link): array => [$link], $links);
    }

    #[DataProvider('unsafeLinks')]
    public function test_a_link_that_is_not_an_absolute_web_url_inserts_nothing(string $link): void
    {
        $layout = '<!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" '
            . 'href="{{url}}">Buy</a></div><!-- /wp:button -->'
            . '<!-- wp:paragraph --><p>See <a href="{{url}}">this</a></p><!-- /wp:paragraph -->';

        $result = self::fill($layout, ['url' => $link]);
        $html = self::html($result);

        self::assertSame(['link_dropped', 'link_dropped'], array_column($result->warnings, 'code'));
        self::assertStringNotContainsString('href', $html);
        self::assertStringNotContainsStringIgnoringCase('script', $html);
        self::assertStringNotContainsString('evil', $html);
        self::assertSame($result->blocks, parse_blocks($html));
    }

    public function test_an_image_takes_the_url_of_its_size(): void
    {
        $image = imagecreatetruecolor(400, 300);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        $this->server = MediaServer::start([
            '/img/big.png' => ['body' => $png, 'headers' => ['Content-Type' => 'image/png']],
        ]);
        $layout = '<!-- wp:image {"sizeSlug":"thumbnail"} --><figure class="wp-block-image size-thumbnail">'
            . '<img src="{{photo}}" alt=""/></figure><!-- /wp:image -->'
            . '<!-- wp:image {"sizeSlug":"huge"} --><figure class="wp-block-image size-huge">'
            . '<img src="{{photo}}" alt=""/></figure><!-- /wp:image -->'
            . '<!-- wp:media-text {"mediaType":"image","mediaSizeSlug":"medium"} --><div class="wp-block-media-text">'
            . '<figure class="wp-block-media-text__media"><img src="{{photo}}" alt=""/></figure><div '
            . 'class="wp-block-media-text__content"></div></div><!-- /wp:media-text -->';

        $result = self::fill($layout, ['photo' => $this->server->url('/img/big.png')], new FillContext(0, self::media(), false));

        self::assertSame([], $result->warnings, (string) wp_json_encode($result->warnings));
        [$id] = $result->attachments;
        $srcs = array_column(self::images(self::html($result)), 'src');
        self::assertSame(
            [
                wp_get_attachment_image_url($id, 'thumbnail'),
                wp_get_attachment_url($id),
                wp_get_attachment_image_url($id, 'medium'),
            ],
            $srcs,
            'the size the block names, or full size when the site has no such size',
        );
        self::assertStringContainsString('-150x150.png', (string) $srcs[0]);
        self::assertNotSame($srcs[0], $srcs[2]);
    }

    public function test_a_video_cover_is_not_an_image_context(): void
    {
        $layout = '<!-- wp:cover {"url":"{{clip}}","backgroundType":"video","dimRatio":50} --><div class="wp-block-cover">'
            . '<span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><video '
            . 'class="wp-block-cover__video-background intrinsic-ignore" autoplay muted loop playsinline src="{{clip}}" '
            . 'data-object-fit="cover"></video><div class="wp-block-cover__inner-container"><!-- wp:paragraph -->'
            . '<p>{{name}}</p><!-- /wp:paragraph --></div></div><!-- /wp:cover -->';

        $result = self::fill($layout, ['clip' => 'https://cdn.test/a.mp4', 'name' => 'Lamp'], new FillContext(0, self::media(), false));

        self::assertNull($result->error);
        self::assertSame([], $result->warnings);
        self::assertSame([], $result->attachments);
        self::assertSame(str_replace('<p>{{name}}</p>', '<p>Lamp</p>', $layout), self::html($result));
        $scan = Contexts::scan(parse_blocks($layout));
        self::assertSame(0, $scan['images']);
        self::assertSame(['core/cover' => ['clip', 'clip']], $scan['unsupported']);
    }

    public function test_scan_lists_partial_urls_and_nested_patterns(): void
    {
        $nested = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Inner',
            'post_content' => '<!-- wp:paragraph --><p>{{name}} for {{price}}</p><!-- /wp:paragraph -->']);
        self::assertIsInt($nested);
        register_block_pattern('flux-test/inner', ['title' => 'Inner', 'content' => '<!-- wp:heading --><h2>{{ sku }}</h2>'
            . '<!-- /wp:heading -->']);
        $layout = '<!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" '
            . 'href="https://shop.test/{{sku}}">Buy {{name}}</a></div><!-- /wp:button -->'
            . '<!-- wp:image --><figure class="wp-block-image"><img src="https://cdn.test/{{sku}}.jpg" alt=""/></figure>'
            . '<!-- /wp:image -->'
            . '<!-- wp:cover {"url":"https://cdn.test/{{sku}}-wide.jpg","dimRatio":50} --><div class="wp-block-cover">'
            . '<span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><img '
            . 'class="wp-block-cover__image-background" alt="" src="https://cdn.test/{{sku}}-wide.jpg" '
            . 'data-object-fit="cover"/><div class="wp-block-cover__inner-container"></div></div><!-- /wp:cover -->'
            . '<!-- wp:block {"ref":' . $nested . '} /-->'
            . '<!-- wp:block {"ref":' . $nested . '} /-->'
            . '<!-- wp:pattern {"slug":"flux-test/inner"} /-->'
            . '<!-- wp:block {"ref":999999} /-->';

        try {
            $scan = Contexts::scan(parse_blocks($layout));
        } finally {
            unregister_block_pattern('flux-test/inner');
        }

        self::assertSame(['sku', 'name'], $scan['placeholders']);
        self::assertSame(['core/button' => ['sku']], $scan['partialLinks']);
        self::assertSame(['core/image' => ['sku'], 'core/cover' => ['sku', 'sku']], $scan['partialImages']);
        self::assertSame(['core/image' => ['sku'], 'core/cover' => ['sku', 'sku']], $scan['unsupported']);
        self::assertSame([(string) $nested => ['name', 'price'], 'flux-test/inner' => ['sku']], $scan['nested']);
    }
}
