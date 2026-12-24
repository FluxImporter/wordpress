<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Media\MediaUrl;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Template\MapContext;
use FluxImporter\Template\MappedRecord;
use FluxImporter\Template\Presets;
use FluxImporter\Template\SiteInterface;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateEngine;
use FluxImporter\Template\TemplateValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The preset mechanism (Wave 1 design appendix §2, `docs/shared/presets/README.md`): a preset file's problems, the
 * variant a staged sample matches, the source kinds it is offered for and the template it gives on a post type. The
 * shipped presets and the samples (feeds, and connector records as JSON lines) are the pinned shared copies
 * (`tests/Fixtures/shared-presets/`, `tests/Fixtures/shared/presets/`).
 */
final class PresetsTest extends TestCase
{
    private const PRESETS = __DIR__ . '/../../Fixtures/shared-presets/';

    private const FEEDS = __DIR__ . '/../../Fixtures/shared/presets/';

    /** The clock the feeds are read at: after every date in them, so none is in the future. */
    private const NOW = '2026-12-01T00:00:00Z';

    /** The presets over the CMS connectors, by the sample name prefix that picks each. */
    private const CMS_PRESETS = ['contentful', 'sanity', 'strapi', 'ghost'];

    /**
     * Values the expression engine (fluximporter/jsonata-php 0.2.2) reads as nothing where jsonata-js reads a value,
     * by feed: [record, role]. A list of indexes such as `[[0..9]]` selects nothing from a single value that isn't in
     * a list. The Merchant `gallery` role has no `wordpress` target, so this shows only when an admin maps it by
     * hand: then a product with one additional image gets no gallery. Remove an entry once the engine is fixed; the
     * test fails while an entry is stale.
     */
    private const ENGINE_GAPS = ['merchant-atom' => [[0, 'gallery']]];

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_test_filters'][Presets::FILTER]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function shippedPresets(): array
    {
        $rows = [];
        foreach ((array) glob(self::PRESETS . '*.json') as $file) {
            $rows[basename((string) $file, '.json')] = [(string) $file];
        }

        return $rows;
    }

    public function test_every_shipped_preset_is_pinned(): void
    {
        self::assertSame(
            ['contentful', 'ghost', 'google-merchant', 'rss', 'sanity', 'shopify', 'strapi', 'woocommerce', 'wordpress'],
            array_keys(self::shippedPresets()),
        );
    }

    #[DataProvider('shippedPresets')]
    public function test_a_shipped_preset_has_no_problems(string $file): void
    {
        $preset = self::preset(basename($file, '.json'));

        self::assertSame([], Presets::problems($preset));
        self::assertSame(basename($file, '.json'), $preset['id']);
    }

    public function test_a_preset_decoded_with_assoc_arrays_has_no_problems(): void
    {
        // Pro loads its files with json_decode(…, true): empty objects are empty arrays there.
        $preset = json_decode((string) file_get_contents(self::PRESETS . 'rss.json'), true);

        self::assertSame([], Presets::problems($preset));
    }

    /**
     * @return array<string, array{0: callable(array<string, mixed>): array<string, mixed>, 1: string}>
     */
    public static function brokenPresets(): array
    {
        return [
            'not an object' => [static fn (array $p): array => ['rss'], '(root): A preset is an object'],
            'wrong format' => [
                static fn (array $p): array => ['format' => 'fluximporter.template'] + $p,
                'format: Expected "fluximporter.preset"',
            ],
            'wrong format version' => [
                static fn (array $p): array => ['formatVersion' => 2] + $p,
                'formatVersion: Expected 1',
            ],
            'bad id' => [static fn (array $p): array => ['id' => 'RSS feed'] + $p, 'id: Use 1 to 64 characters of a-z, 0-9 and -'],
            'empty label' => [static fn (array $p): array => ['label' => ''] + $p, 'label: Use 1 to 100 characters'],
            'long description' => [
                static fn (array $p): array => ['description' => str_repeat('a', 301)] + $p,
                'description: Use 1 to 300 characters',
            ],
            'unknown key' => [static fn (array $p): array => $p + ['icon' => 'rss'], 'icon: Unknown key'],
            'sources not a list' => [
                static fn (array $p): array => ['sources' => 'url'] + $p,
                'sources: must list 1 to 16 source kinds',
            ],
            'null sources' => [
                static fn (array $p): array => ['sources' => null] + $p,
                'sources: must list 1 to 16 source kinds',
            ],
            'empty sources' => [
                static fn (array $p): array => ['sources' => []] + $p,
                'sources: must list 1 to 16 source kinds',
            ],
            '17 sources' => [
                static fn (array $p): array => ['sources' => array_fill(0, 17, 'url')] + $p,
                'sources: must list 1 to 16 source kinds',
            ],
            'bad source kind' => [
                static fn (array $p): array => ['sources' => ['url', 'SFTP']] + $p,
                'sources[1]: "SFTP" is not url, upload or a source kind',
            ],
            'source kind not text' => [
                static fn (array $p): array => ['sources' => [3]] + $p,
                'sources[0]: 3 is not url, upload or a source kind',
            ],
            'no variants' => [static fn (array $p): array => ['variants' => []] + $p, 'variants: Give 1 to 8 variants'],
            'nine variants' => [
                static fn (array $p): array => ['variants' => array_map(
                    static fn (int $i): array => ['id' => 'v' . $i] + $p['variants'][0],
                    range(1, 9),
                )] + $p,
                'variants: Give 1 to 8 variants',
            ],
            'repeated variant id' => [
                static fn (array $p): array => ['variants' => [$p['variants'][0], $p['variants'][0]]] + $p,
                'variants[1].id: "rss2" is given twice',
            ],
            'requires not paths' => [
                static fn (array $p): array => self::withVariant($p, ['requires' => ['', 3]]),
                'variants[0].requires: Give paths as text',
            ],
            'template sets collection' => [
                static fn (array $p): array => self::withTemplate($p, ['collection' => 'posts']),
                'variants[0].template.collection: A preset template takes no collection',
            ],
            'template sets target' => [
                static fn (array $p): array => self::withTemplate($p, ['target' => ['entity' => 'post', 'postType' => 'post']]),
                'variants[0].template.target: A preset template takes no target',
            ],
            'field not a role' => [
                static fn (array $p): array => self::withTemplate($p, ['fields' => ['teaser' => ['type' => 'text', 'from' => 'description']]]),
                'variants[0].template.fields.teaser: "teaser" is not a role in roles',
            ],
            'taxonomy not a taxonomy role' => [
                static fn (array $p): array => self::withTemplate($p, ['taxonomies' => ['tags' => ['from' => 'category']]]),
                'variants[0].template.taxonomies.tags: "tags" is not a taxonomy role in taxonomies',
            ],
            'invalid template' => [
                static fn (array $p): array => self::withTemplate($p, ['fields' => ['title' => ['type' => 'text', 'expr' => 'title(']]]),
                'variants[0].template.fields.title.expr: ',
            ],
            'bad role name' => [
                static fn (array $p): array => ['roles' => ['Title' => $p['roles']['title']] + $p['roles']] + $p,
                'roles.Title: A role is named like a field slug',
            ],
            'role without match' => [
                static fn (array $p): array => self::withRole($p, 'title', ['match' => []]),
                'roles.title.match: Give 1 to 12 names',
            ],
            'role with unknown key' => [
                static fn (array $p): array => self::withRole($p, 'title', ['emdash' => 'title']),
                'roles.title.emdash: Unknown key',
            ],
            'role mapped to a core field it can not be' => [
                static fn (array $p): array => self::withRole($p, 'title', ['wordpress' => 'post_name']),
                'roles.title.wordpress: Map to post_title, post_content, post_excerpt, post_thumbnail, post_status or a meta:<key>',
            ],
            'role mapped to an ACF field' => [
                static fn (array $p): array => self::withRole($p, 'title', ['wordpress' => 'acf:title']),
                'roles.title.wordpress: Map to post_title, post_content, post_excerpt, post_thumbnail, post_status or a meta:<key>',
            ],
            'match name over 100 characters' => [
                static fn (array $p): array => self::withRole($p, 'title', ['match' => ['title', str_repeat('a', 101)]]),
                'roles.title.match: Give 1 to 12 names of 1 to 100 characters',
            ],
            'empty taxonomies' => [
                static fn (array $p): array => ['taxonomies' => []] + $p,
                'taxonomies: Give at least one taxonomy role',
            ],
            'taxonomy role named like a role' => [
                static fn (array $p): array => ['taxonomies' => ['title' => $p['taxonomies']['categories']] + $p['taxonomies']] + $p,
                'taxonomies.title: "title" is also a role in roles',
            ],
            'template imports with another mode' => [
                static fn (array $p): array => self::withTemplate($p, ['rules' => ['mode' => 'create']]),
                'variants[0].template.rules.mode: A preset imports with "upsert"',
            ],
            'template sets rules.missing' => [
                static fn (array $p): array => self::withTemplate($p, ['rules' => ['mode' => 'upsert', 'missing' => ['action' => 'trash']]]),
                'variants[0].template.rules.missing: A preset never sets it',
            ],
            'taxonomy role mapped to a bad taxonomy name' => [
                static fn (array $p): array => ['taxonomies' => ['categories' => ['wordpress' => 'Post Tags'] + $p['taxonomies']['categories']]] + $p,
                'taxonomies.categories.wordpress: Use 1 to 32 characters of a-z, 0-9, _ and -',
            ],
        ];
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $break
     */
    #[DataProvider('brokenPresets')]
    public function test_a_broken_preset_has_a_problem(callable $break, string $problem): void
    {
        $problems = Presets::problems($break(self::preset('rss')));

        self::assertNotSame([], $problems);
        self::assertStringStartsWith($problem, $problems[0], implode("\n", $problems));
    }

    public function test_accepts_one_to_16_source_kinds(): void
    {
        foreach ([['url', 'upload', 'contentful'], array_fill(0, 16, 's3')] as $sources) {
            self::assertSame([], Presets::problems(['sources' => $sources] + self::preset('rss')));
        }
    }

    public function test_a_preset_without_sources_is_offered_for_every_source_and_one_with_them_only_for_those(): void
    {
        $everywhere = self::preset('rss');
        foreach (['url', 'upload', 'sftp', 's3', 'graphql', 'contentful'] as $kind) {
            self::assertTrue(Presets::offeredFor($everywhere, $kind), $kind);
        }
        $ghost = ['sources' => ['ghost']] + $everywhere;
        self::assertTrue(Presets::offeredFor($ghost, 'ghost'));
        self::assertFalse(Presets::offeredFor($ghost, 'url'));
        foreach (self::CMS_PRESETS as $id) {
            self::assertSame([$id], self::preset($id)['sources']);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: ?string}>
     */
    public static function feedVariants(): array
    {
        return [
            'rss2-basic' => ['rss2-basic', 'rss', 'rss2'],
            'rss2-no-guid' => ['rss2-no-guid', 'rss', 'rss2'],
            'rss2-dates' => ['rss2-dates', 'rss', 'rss2'],
            'rss2-podcast' => ['rss2-podcast', 'rss', 'rss2'],
            'rss1-rdf' => ['rss1-rdf', 'rss', 'rss1'],
            'atom-basic' => ['atom-basic', 'rss', 'atom'],
            'atom-xhtml' => ['atom-xhtml', 'rss', 'atom'],
            'not-a-feed' => ['not-a-feed', 'rss', null],
            'merchant-rss' => ['merchant-rss', 'google-merchant', 'rss2'],
            'merchant-atom' => ['merchant-atom', 'google-merchant', 'atom'],
            'merchant-prices' => ['merchant-prices', 'google-merchant', 'rss2'],
            'an RSS feed is no Merchant feed' => ['rss2-basic', 'google-merchant', null],
        ];
    }

    #[DataProvider('feedVariants')]
    public function test_a_feed_matches_its_variant(string $feed, string $presetId, ?string $variant): void
    {
        $preset = self::preset($presetId);

        $chosen = Presets::chooseVariant($preset, Presets::sample($preset, self::FEEDS . $feed . '.xml', new ReaderFactory()));

        self::assertSame($variant, $chosen['id'] ?? null);
    }

    public function test_the_first_variant_that_reads_records_and_finds_its_required_paths_wins(): void
    {
        $preset = self::preset('google-merchant');
        $records = ['rss2' => [['title' => 'No id']], 'atom' => [['title' => 'Also no id'], ['g:id' => 'A-1']]];

        self::assertSame('atom', Presets::chooseVariant($preset, $records)['id'] ?? null);
        self::assertNull(Presets::chooseVariant($preset, ['rss2' => [['g:id' => '  ']], 'atom' => []]));
        self::assertSame('rss2', Presets::chooseVariant($preset, ['rss2' => [['g:id' => 'R-1']], 'atom' => [['g:id' => 'A-1']]])['id'] ?? null);
    }

    public function test_a_required_path_has_a_value_as_emdash_reads_one(): void
    {
        $preset = self::preset('google-merchant');
        $chosen = static fn (mixed $id): ?string => Presets::chooseVariant($preset, ['rss2' => [['g:id' => $id]]])['id'] ?? null;

        self::assertNull($chosen(['', '  ']), 'a list of blanks has no value');
        self::assertNull($chosen([]));
        self::assertSame('rss2', $chosen(['', 'R-1']));
        self::assertSame('rss2', $chosen(['part' => '']), 'an object, even one of blanks, is a value');
    }

    public function test_no_match_names_the_preset_and_its_variants(): void
    {
        self::assertSame(
            'This feed doesn\'t look like RSS or Atom feed: none of RSS 2.0, RSS 1.0 (RDF) or Atom 1.0 found records',
            Presets::noMatchMessage(self::preset('rss')),
        );
    }

    public function test_merchant_prices_follow_the_contract(): void
    {
        $records = self::readFeed('merchant-prices', 'google-merchant');

        $prices = array_map(
            static fn (MappedRecord $r): array => [
                $r->key,
                $r->fields['price'] ?? null,
                $r->fields['currency'] ?? null,
                array_column($r->errors, 'code', 'field'),
            ],
            $records,
        );
        self::assertSame([
            ['P-1', 15, 'USD', []],
            ['P-2', null, 'USD', ['price' => 'invalid_number']],
            ['P-3', null, 'EUR', ['price' => 'invalid_number']],
            ['P-4', 1299, 'EUR', []],
            ['P-5', null, null, ['price' => 'invalid_number']],
            ['P-6', null, null, []],
            ['P-7', null, 'EUR', ['price' => 'invalid_number']],
        ], $prices);
    }

    public function test_merchant_rss_reads_categories_availability_currency_and_gallery(): void
    {
        $flat = self::readFeed('merchant-rss', 'google-merchant');
        $nested = self::readFeed('merchant-rss', 'google-merchant', ['product_categories' => true]);

        self::assertSame([['Home > Lighting > Lamps']], $flat[0]->taxonomies['product_categories']);
        self::assertSame([['Home', 'Lighting', 'Lamps']], $nested[0]->taxonomies['product_categories']);
        self::assertSame(['in_stock', 'out_of_stock', 'preorder'], array_map(
            static fn (MappedRecord $r): mixed => $r->fields['availability'],
            $flat,
        ));
        self::assertSame('USD', $flat[2]->fields['currency']);
        self::assertSame('Brass desk lamp, black shade', $flat[1]->fields['title']);
        self::assertSame(
            '<p><img src="https://shop.example.com/images/lamp-100-side.jpg"></p>'
            . '<p><img src="https://shop.example.com/images/lamp-100.jpg?size=large&amp;q=%2280%22"></p>',
            $flat[0]->fields['gallery'],
        );
        self::assertSame(10, substr_count((string) $flat[2]->fields['gallery'], '<img'));
    }

    public function test_rss_dates_follow_the_contract(): void
    {
        $records = self::readFeed('rss2-dates', 'rss');

        self::assertSame([
            'gmt' => '2026-11-20T09:30:00.000Z',
            'offset' => '2026-11-20T09:30:00.000Z',
            'est' => '2026-11-20T09:30:00.000Z',
            'one-digit-day' => '2026-11-06T09:30:00.000Z',
            'no-weekday' => '2026-11-20T09:30:00.000Z',
            'wrong-weekday' => '2026-11-20T09:30:00.000Z',
            'two-digit-year' => '2026-11-20T09:30:00.000Z',
            'not-a-date' => null,
        ], array_combine(
            array_map(static fn (MappedRecord $r): string => (string) $r->key, $records),
            array_map(static fn (MappedRecord $r): ?string => $r->publishedAt, $records),
        ));
        self::assertSame([['field' => 'publishedAt', 'code' => 'invalid_date']], array_map(
            static fn (array $e): array => ['field' => $e['field'], 'code' => $e['code']],
            $records[7]->errors,
        ));
    }

    public function test_rss2_basic_reads_guids_categories_and_images(): void
    {
        $records = self::readFeed('rss2-basic', 'rss');

        self::assertSame(
            ['https://blog.example.com/?p=101', 'https://blog.example.com/workshop-news/', 'https://blog.example.com/a-short-note/'],
            array_map(static fn (MappedRecord $r): ?string => $r->key, $records),
        );
        self::assertSame([['Guides'], ['Desk lamps']], $records[0]->taxonomies['categories']);
        self::assertSame('https://blog.example.com/media/desk-lamp-cover.jpg', $records[0]->fields['image']['url']);
        self::assertSame('https://blog.example.com/media/workshop.jpg', $records[1]->fields['image']['url']);
        self::assertSame('https://blog.example.com/media/note-thumb.png', $records[2]->fields['image']['url']);
        self::assertSame('Ada Lovelace', $records[0]->fields['author']);
        self::assertSame('editor@example.com (The Editor)', $records[1]->fields['author']);
    }

    public function test_atom_xhtml_content_is_left_empty(): void
    {
        $records = self::readFeed('atom-xhtml', 'rss');

        self::assertNull($records[0]->fields['content']);
        self::assertSame([], $records[0]->errors);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function expectedSamples(): array
    {
        $rows = [];
        foreach ((array) glob(self::FEEDS . '*.{xml,jsonl}', GLOB_BRACE) as $file) {
            $name = basename((string) $file);
            $rows[$name] = [pathinfo($name, PATHINFO_FILENAME), pathinfo($name, PATHINFO_EXTENSION)];
        }

        return $rows;
    }

    /**
     * The presets a sample is read with, as `docs/shared/fixtures/README.md` picks them: one, or all four CMS presets
     * for a `.jsonl` sample with none of their prefixes.
     *
     * @return list<string>
     */
    private static function samplePresets(string $name, string $extension): array
    {
        if ('xml' === $extension) {
            return [str_starts_with($name, 'merchant-') ? 'google-merchant' : 'rss'];
        }
        foreach (self::CMS_PRESETS as $id) {
            if (str_starts_with($name, $id . '-')) {
                return [$id];
            }
        }

        return self::CMS_PRESETS;
    }

    /**
     * The generated `<sample>.expected.json` (EmDash's engine, `docs/shared/fixtures/README.md`), one outcome or a list
     * of them: the variant chosen, or PRESET_NO_MATCH, and for each record its key, slug, publishedAt, each role's
     * value with no target (Portable Text as its text before conversion, media as the request's URL, key and, for an
     * attachment, filename, and an image's alt text) or error code, and each taxonomy role's term paths, split on
     * `hierarchy` when the mapping sets one.
     */
    #[DataProvider('expectedSamples')]
    public function test_a_sample_reads_as_its_expected_fixture(string $name, string $extension): void
    {
        $file = self::FEEDS . $name . '.' . $extension;
        $expected = json_decode((string) file_get_contents(self::FEEDS . $name . '.expected.json'), true);
        self::assertIsArray($expected);
        $presets = self::samplePresets($name, $extension);
        $outcomes = 1 === count($presets) ? [$expected] : $expected;
        self::assertSame($presets, array_column($outcomes, 'preset'));
        foreach ($outcomes as $outcome) {
            $this->assertOutcome($name, $file, $outcome);
        }
    }

    public function test_every_sample_with_an_expected_fixture_is_replayed(): void
    {
        $expected = array_map(
            static fn (string $f): string => basename($f, '.expected.json'),
            (array) glob(self::FEEDS . '*.expected.json'),
        );
        $samples = array_column(self::expectedSamples(), 0);
        sort($samples);
        sort($expected);

        self::assertSame($expected, $samples);
        self::assertContains('not-a-cms', $samples);
    }

    /**
     * WordPress reports a bad alt text on the image field, the expected files under `alt`.
     */
    public function test_an_alt_text_error_is_replayed_under_alt(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'preset-');
        file_put_contents($file, (string) json_encode([
            '_id' => 'p1',
            '_type' => 'post',
            '_createdAt' => '2026-11-01T09:00:00.000Z',
            'heroImage' => [
                'id' => 'contentful:1',
                'url' => 'https://images.example.com/a.jpg',
                'filename' => 'a.jpg',
                'description' => str_repeat('a', 1001),
            ],
        ]));
        try {
            $records = self::replay($file, 'contentful');
        } finally {
            unlink($file);
        }

        self::assertSame('a.jpg', $records[0]['fields']['image']['output']['filename']);
        self::assertSame(['error' => ['code' => 'alt_too_long']], $records[0]['fields']['image']['alt']);
    }

    /**
     * @param array<string, mixed> $expected One preset's outcome on a sample.
     */
    private function assertOutcome(string $name, string $file, array $expected): void
    {
        $preset = self::preset($expected['preset']);
        $variant = Presets::chooseVariant($preset, Presets::sample($preset, $file, new ReaderFactory()));
        if (array_key_exists('error', $expected)) {
            self::assertSame('PRESET_NO_MATCH', $expected['error']);
            self::assertNull($variant, $expected['preset']);
            return;
        }
        self::assertNotNull($variant);
        self::assertSame($expected['variant'], $variant['id']);
        $actual = self::replay($file, $expected['preset']);
        foreach (self::ENGINE_GAPS[$name] ?? [] as [$record, $role]) {
            self::assertSame(['output' => null], $actual[$record]['fields'][$role], 'stale ENGINE_GAPS entry');
            $actual[$record]['fields'][$role] = $expected['records'][$record]['fields'][$role];
        }
        self::assertSame($expected['records'], $actual);
    }

    /**
     * The sample's records in the shape of `<sample>.expected.json`.
     *
     * @return list<array<string, mixed>>
     */
    private static function replay(string $file, string $presetId): array
    {
        $preset = self::preset($presetId);
        $variant = Presets::chooseVariant($preset, Presets::sample($preset, $file, new ReaderFactory()));
        self::assertNotNull($variant, $file . ' matches no variant');
        $template = json_decode(JsonValue::encode($variant['template']), true);
        $hierarchical = array_map(
            static fn (array $mapping): bool => array_key_exists('hierarchy', $mapping),
            $template['taxonomies'] ?? [],
        );
        // Without its alt mappings, to tell a bad alt text from a bad image.
        $withoutAlt = array_map(
            static fn (array $mapping): array => array_diff_key($mapping, ['alt' => 1]),
            $template['fields'],
        );

        return array_map(
            static fn (MappedRecord $r, MappedRecord $bare): array => self::asExpected($r, $bare, $template),
            self::read($file, $template, $hierarchical),
            self::read($file, ['fields' => $withoutAlt] + $template, $hierarchical),
        );
    }

    public function test_maps_rss_roles_to_post_title_post_content_post_excerpt_and_post_thumbnail_on_a_post_type_with_thumbnails(): void
    {
        $preset = self::preset('rss');
        $variant = $preset['variants'][0];

        $applied = Presets::apply($preset, $variant, 'post', self::site(thumbnails: true, taxonomies: ['category', 'post_tag']));

        $fields = $applied['template']['fields'];
        self::assertSame(
            ['post_title', 'meta:source_url', 'post_excerpt', 'post_content', 'meta:updated', 'post_thumbnail'],
            array_keys($fields),
        );
        self::assertSame($variant['template']['fields']['title'], $fields['post_title']);
        self::assertSame($variant['template']['fields']['content'], $fields['post_content']);
        self::assertSame($variant['template']['fields']['summary'], $fields['post_excerpt']);
        self::assertSame($variant['template']['fields']['image'], $fields['post_thumbnail']);
        self::assertSame(['category' => $variant['template']['taxonomies']['categories']], $applied['template']['taxonomies']);
        self::assertSame(['entity' => 'post', 'postType' => 'post'], $applied['template']['target']);
        self::assertSame($variant['template']['source'], $applied['template']['source']);
        self::assertSame($variant['template']['key'], $applied['template']['key']);
        self::assertSame($variant['template']['slug'], $applied['template']['slug']);
        self::assertSame($variant['template']['publishedAt'], $applied['template']['publishedAt']);
        self::assertSame(['author', 'enclosure'], $applied['unmatched']);
        self::assertSame([], array_map('strval', (new TemplateValidator(self::site(true, ['category'])))->validate($applied['template'])));
    }

    public function test_leaves_post_thumbnail_unmatched_on_a_post_type_without_thumbnail_support(): void
    {
        $preset = self::preset('rss');

        $applied = Presets::apply($preset, $preset['variants'][0], 'page', self::site(thumbnails: false, taxonomies: []));

        self::assertArrayNotHasKey('post_thumbnail', $applied['template']['fields']);
        self::assertArrayNotHasKey('taxonomies', $applied['template']);
        self::assertSame(['author', 'image', 'enclosure', 'categories'], $applied['unmatched']);
        self::assertSame(['entity' => 'post', 'postType' => 'page'], $applied['template']['target']);
    }

    public function test_a_variant_s_missing_roles_are_neither_mapped_nor_unmatched(): void
    {
        $preset = self::preset('rss');
        $rss1 = $preset['variants'][1];

        $applied = Presets::apply($preset, $rss1, 'post', self::site(thumbnails: true, taxonomies: ['category']));

        self::assertSame(['author'], $applied['unmatched']);
        self::assertSame(['post_title', 'meta:source_url', 'post_excerpt', 'post_content', 'meta:updated'], array_keys($applied['template']['fields']));
    }

    public function test_merchant_roles_map_to_meta_and_leave_gallery_and_categories_unmatched(): void
    {
        $preset = self::preset('google-merchant');

        $applied = Presets::apply($preset, $preset['variants'][0], 'post', self::site(thumbnails: true, taxonomies: ['category']));

        self::assertSame([
            'post_title', 'post_content', 'meta:link', 'post_thumbnail', 'meta:price', 'meta:currency', 'meta:sale_price',
            'meta:availability', 'meta:brand', 'meta:gtin', 'meta:mpn', 'meta:condition', 'meta:product_type',
            'meta:item_group_id',
        ], array_keys($applied['template']['fields']));
        self::assertSame(['gallery', 'product_categories'], $applied['unmatched']);
        self::assertArrayNotHasKey('publishedAt', $applied['template']);
        self::assertSame([], array_map('strval', (new TemplateValidator(self::site(true, ['category'])))->validate($applied['template'])));
    }

    public function test_a_cms_preset_applies_to_posts(): void
    {
        foreach (self::CMS_PRESETS as $id) {
            $preset = self::preset($id);
            $site = self::site(thumbnails: true, taxonomies: ['category', 'post_tag']);

            $applied = Presets::apply($preset, $preset['variants'][0], 'post', $site);

            self::assertSame(['author'], $applied['unmatched'], $id);
            self::assertSame(['post_tag'], array_keys($applied['template']['taxonomies']), $id);
            self::assertArrayHasKey('post_thumbnail', $applied['template']['fields'], $id);
            $validator = new TemplateValidator(self::site(true, ['post_tag']));
            self::assertSame([], array_map('strval', $validator->validate($applied['template'])), $id);
        }
    }

    public function test_never_sets_rules_missing(): void
    {
        $preset = self::withTemplate(self::preset('rss'), [
            'rules' => ['mode' => 'upsert', 'missing' => ['action' => 'trash']],
        ]);

        $applied = Presets::apply($preset, $preset['variants'][0], 'post', self::site(thumbnails: true, taxonomies: []));

        self::assertSame(['mode' => 'upsert'], $applied['template']['rules']);
        foreach (array_keys(self::shippedPresets()) as $id) {
            $shipped = self::preset($id);
            foreach ($shipped['variants'] as $variant) {
                $rules = Presets::apply($shipped, $variant, 'post', self::site(true, ['category']))['template']['rules'];
                self::assertSame(['mode' => 'upsert'], $rules, $id . ' ' . $variant['id']);
            }
        }
    }

    public function test_the_filter_lists_valid_presets_and_leaves_out_broken_and_repeated_ones(): void
    {
        $require = static fn (): ?\WP_Error => null;
        add_filter(Presets::FILTER, static fn (array $presets): array => [
            ...$presets,
            ['file' => self::preset('rss'), 'require' => $require],
            ['file' => ['id' => 'broken'], 'require' => $require],
            ['file' => self::preset('rss'), 'require' => $require],
            ['file' => self::preset('google-merchant')],
            'not an item',
            ['file' => self::preset('google-merchant'), 'require' => $require],
        ]);

        $registered = Presets::registered();

        self::assertSame(['rss', 'google-merchant'], array_keys($registered));
        self::assertSame($require, $registered['rss']['require']);
        $wrong = $GLOBALS['wp_test_calls']['_doing_it_wrong'] ?? [];
        self::assertCount(4, $wrong);
        self::assertSame([Presets::FILTER], array_values(array_unique(array_column($wrong, 'function_name'))));
    }

    public function test_a_file_too_deep_to_normalise_is_left_out_with_a_notice(): void
    {
        $deep = 'leaf';
        for ($i = 0; $i < 1200; $i++) {
            $deep = [$deep];
        }
        $require = static fn (): ?\WP_Error => null;
        add_filter(Presets::FILTER, static fn (array $presets): array => [
            ...$presets,
            ['file' => ['deep' => $deep] + self::preset('rss'), 'require' => $require],
            ['file' => self::preset('google-merchant'), 'require' => $require],
        ]);

        self::assertSame(['google-merchant'], array_keys(Presets::registered()));
        self::assertCount(1, $GLOBALS['wp_test_calls']['_doing_it_wrong'] ?? []);
    }

    public function test_no_listener_lists_no_presets(): void
    {
        self::assertSame([], Presets::registered());
    }

    /**
     * A shipped preset as a template is read (`JsonValue::decodeTemplate`).
     *
     * @return array<string, mixed>
     */
    private static function preset(string $id): array
    {
        $preset = JsonValue::decodeTemplate((string) file_get_contents(self::PRESETS . $id . '.json'));
        self::assertIsArray($preset);

        return $preset;
    }

    /**
     * The sample's records mapped by a template with no target, at NOW. Portable Text is read as text: its conversion
     * needs WordPress's kses, and the shared fixtures compare the source as `value-cases.json` does.
     *
     * @param  array<string, mixed> $template
     * @param  array<string, bool>  $hierarchical
     * @return list<MappedRecord>
     */
    private static function read(string $file, array $template, array $hierarchical = []): array
    {
        foreach ($template['fields'] as $role => $mapping) {
            if ('portableText' === $mapping['type']) {
                $template['fields'][$role] = array_intersect_key($mapping, ['from' => 1, 'expr' => 1]) + ['type' => 'text'];
            }
        }
        $t = Template::fromValidated($template);
        $engine = new TemplateEngine();
        $context = new MapContext('UTC', (int) strtotime(self::NOW) * 1000, true, $hierarchical);
        $records = [];
        $reader = (new ReaderFactory())->for($template['source']['format']);
        foreach ($reader->records($file, $template['source'], []) as $record) {
            if ($record instanceof \FluxImporter\Sources\Readers\ReaderError) {
                continue;
            }
            $records[] = $engine->map($t, $record, $context);
        }

        return $records;
    }

    /**
     * A shipped XML feed's records under the variant of a preset it matches.
     *
     * @param  array<string, bool> $hierarchical
     * @return list<MappedRecord>
     */
    private static function readFeed(string $feed, string $presetId, array $hierarchical = []): array
    {
        $preset = self::preset($presetId);
        $file = self::FEEDS . $feed . '.xml';
        $variant = Presets::chooseVariant($preset, Presets::sample($preset, $file, new ReaderFactory()));
        self::assertNotNull($variant, $feed . ' matches no variant');

        return self::read($file, json_decode(JsonValue::encode($variant['template']), true), $hierarchical);
    }

    /**
     * A mapped record in the shape of `<sample>.expected.json`: each value `{output}` or `{error: {code}}`, an image
     * whose mapping has `alt` with `alt` after it.
     *
     * @param  MappedRecord         $bare     The same record mapped without its alt mappings.
     * @param  array<string, mixed> $template The variant's template.
     * @return array<string, mixed>
     */
    private static function asExpected(MappedRecord $r, MappedRecord $bare, array $template): array
    {
        $errors = array_column($bare->errors, 'code', 'field');
        $outcome = static fn (string $field, mixed $value): array => isset($errors[$field])
            ? ['error' => ['code' => $errors[$field]]]
            : ['output' => $value];
        $out = ['key' => $r->key];
        if (array_key_exists('slug', $template)) {
            $out['slug'] = $outcome('slug', $r->slug);
        }
        if (array_key_exists('publishedAt', $template)) {
            $out['publishedAt'] = $outcome('publishedAt', $r->publishedAt)
                + ($r->publishedAtNoTimezone ? ['noTimezone' => true] : []);
        }
        $altErrors = array_diff_key(array_column($r->errors, 'code', 'field'), $errors);
        $out['fields'] = [];
        foreach ($template['fields'] as $role => $mapping) {
            $value = $bare->fields[$role] ?? null;
            if (is_array($value) && is_string($value['url'] ?? null)) {
                // The URL and key, and an attachment's filename.
                $value = array_filter(
                    ['url' => $value['url'], 'key' => $value['key'], 'filename' => $value['filename']],
                    static fn (mixed $v): bool => null !== $v,
                );
            }
            $out['fields'][$role] = $outcome($role, $value);
            if (array_key_exists('alt', $mapping)) {
                $out['fields'][$role]['alt'] = isset($altErrors[$role])
                    ? ['error' => ['code' => $altErrors[$role]]]
                    : ['output' => $r->fields[$role]['alt'] ?? null];
            }
        }
        if (array_key_exists('taxonomies', $template)) {
            $out['taxonomies'] = [];
            foreach (array_keys($template['taxonomies']) as $role) {
                $terms = $r->taxonomies[$role] ?? null;
                $out['taxonomies'][$role] = $outcome(
                    'taxonomies.' . $role,
                    null === $terms ? null : array_map(static fn (array $path): array => ['path' => $path], $terms),
                );
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed> $preset
     * @param  array<string, mixed> $patch
     * @return array<string, mixed>
     */
    private static function withVariant(array $preset, array $patch): array
    {
        $preset['variants'][0] = $patch + $preset['variants'][0];

        return $preset;
    }

    /**
     * @param  array<string, mixed> $preset
     * @param  array<string, mixed> $patch
     * @return array<string, mixed>
     */
    private static function withTemplate(array $preset, array $patch): array
    {
        $preset['variants'][0]['template'] = $patch + $preset['variants'][0]['template'];

        return $preset;
    }

    /**
     * @param  array<string, mixed> $preset
     * @param  array<string, mixed> $patch
     * @return array<string, mixed>
     */
    private static function withRole(array $preset, string $role, array $patch): array
    {
        $preset['roles'][$role] = $patch + $preset['roles'][$role];

        return $preset;
    }

    /**
     * @param list<string> $taxonomies
     */
    private static function site(bool $thumbnails, array $taxonomies): SiteInterface
    {
        return new class ($thumbnails, $taxonomies) implements SiteInterface {
            /**
             * @param list<string> $taxonomies
             */
            public function __construct(private readonly bool $thumbnails, private readonly array $taxonomies)
            {
            }

            public function postTypeExists(string $postType): bool
            {
                return true;
            }

            public function taxonomyExists(string $taxonomy): bool
            {
                return in_array($taxonomy, $this->taxonomies, true);
            }

            public function taxonomiesOf(string $postType): array
            {
                return $this->taxonomies;
            }

            public function isHierarchical(string $taxonomy): bool
            {
                return 'category' === $taxonomy;
            }

            public function acfActive(): bool
            {
                return false;
            }

            public function supportsThumbnails(string $postType): bool
            {
                return $this->thumbnails;
            }

            public function layout(string $pattern): ?array
            {
                return null;
            }

            public function timezone(): string
            {
                return 'UTC';
            }

            public function isCapabilityMeta(string $key): bool
            {
                return false;
            }
        };
    }

    public function test_the_wordpress_preset_maps_post_status_and_keeps_its_published_date_expression(): void
    {
        // connectors.md §2.18.5 (D43): the wp_post_status role's WordPress target is post_status.
        $preset = self::preset('wordpress');
        $role = self::withRole($preset, 'title', ['wordpress' => 'post_status']);
        self::assertSame([], Presets::problems($role));

        $applied = Presets::apply($preset, $preset['variants'][0], 'post', self::site(thumbnails: true, taxonomies: ['category', 'post_tag']));

        self::assertSame(
            ['expr' => "protected = true or status = 'future' ? 'draft' : status"],
            array_diff_key((array) $applied['template']['fields']['post_status'], ['type' => true]),
        );
        self::assertSame(['expr' => "status = 'future' ? null : date_gmt"], $applied['template']['publishedAt']);
        self::assertSame(['mode' => 'upsert'], $applied['template']['rules']);
        self::assertSame([], $applied['unmatched']);
    }
}
