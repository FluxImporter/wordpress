<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Api;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Plugin;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Template\Presets;
use FluxImporter\Tests\WordPress\TestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/presets` and `presets/apply` (Wave 1 design appendix §2.5, §2.6): the presets an add-on supplies
 * through `flux_importer/presets`, and a preset applied to an uploaded feed, first without a post type (the variant
 * and its source block, for Source) and then with one (the template, for Map). The add-on's `require` is asked first.
 */
final class PresetsEndpointTest extends TestCase
{
    private const PRESETS = __DIR__ . '/../../Fixtures/shared-presets/';

    private const FEEDS = __DIR__ . '/../../Fixtures/shared/presets/';

    /** @var list<callable> */
    private array $filters = [];

    /** @var list<string> */
    private array $files = [];

    /** @var list<string> */
    private array $wrong = [];

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        add_action('doing_it_wrong_run', [$this, 'noteWrong'], 10, 2);
        add_filter('doing_it_wrong_trigger_error', '__return_false');
    }

    protected function tearDown(): void
    {
        foreach ($this->filters as $filter) {
            remove_filter(Presets::FILTER, $filter);
        }
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        remove_action('doing_it_wrong_run', [$this, 'noteWrong'], 10);
        remove_filter('doing_it_wrong_trigger_error', '__return_false');
        parent::tearDown();
    }

    public function noteWrong(string $function, string $message): void
    {
        $this->wrong[] = $function . ': ' . $message;
    }

    public function test_without_an_add_on_there_are_no_presets(): void
    {
        $list = $this->call('GET', '/presets');
        $apply = $this->call('POST', '/presets/apply', ['preset' => 'rss', 'fileId' => $this->feed('rss2-basic')]);

        self::assertSame(404, $list->get_status());
        self::assertSame('NO_PRESETS', $list->get_data()['code']);
        self::assertSame(404, $apply->get_status());
        self::assertSame('NO_PRESETS', $apply->get_data()['code']);
    }

    public function test_lists_the_presets_an_add_on_supplies_without_asking_its_require(): void
    {
        $asked = 0;
        $require = static function () use (&$asked): ?WP_Error {
            $asked++;
            return new WP_Error('LICENCE_REQUIRED', 'Activate Flux Importer Pro', ['status' => 403]);
        };
        $this->supply([
            ['file' => self::preset('rss'), 'require' => $require],
            ['file' => ['id' => 'broken'], 'require' => $require],
            ['file' => self::preset('google-merchant'), 'require' => $require],
        ]);

        $list = $this->call('GET', '/presets');

        self::assertSame(200, $list->get_status());
        self::assertSame([
            [
                'id' => 'rss',
                'label' => 'RSS or Atom feed',
                'description' => 'Blog posts, news and podcasts from an RSS 2.0, RSS 1.0 (RDF) or Atom 1.0 feed.',
                'variants' => [
                    ['id' => 'rss2', 'label' => 'RSS 2.0'],
                    ['id' => 'rss1', 'label' => 'RSS 1.0 (RDF)'],
                    ['id' => 'atom', 'label' => 'Atom 1.0'],
                ],
            ],
            [
                'id' => 'google-merchant',
                'label' => 'Google Merchant feed',
                'description' => self::preset('google-merchant')['description'],
                'variants' => [['id' => 'rss2', 'label' => 'RSS 2.0'], ['id' => 'atom', 'label' => 'Atom']],
            ],
        ], $list->get_data()['items']);
        self::assertSame(0, $asked);
        self::assertCount(1, $this->wrong);
        // `_doing_it_wrong` takes escaped text.
        self::assertStringStartsWith(
            Presets::FILTER . ': The preset "broken" is left out',
            html_entity_decode($this->wrong[0], ENT_QUOTES),
        );
    }

    public function test_lists_the_presets_offered_for_the_source_kind(): void
    {
        $require = static fn (): ?WP_Error => null;
        $this->supply(array_map(
            static fn (string $id): array => ['file' => self::preset($id), 'require' => $require],
            ['rss', 'google-merchant', 'ghost'],
        ));
        $listed = function (array $query): array {
            $request = new WP_REST_Request('GET', '/flux-importer/v1/presets');
            $request->set_query_params($query);
            $answer = rest_ensure_response(rest_do_request($request));
            self::assertSame(200, $answer->get_status(), (string) wp_json_encode($answer->get_data()));

            return array_column($answer->get_data()['items'], 'id');
        };

        self::assertSame(['rss', 'google-merchant'], $listed(['sourceKind' => 'sftp']));
        self::assertSame(['rss', 'google-merchant', 'ghost'], $listed(['sourceKind' => 'ghost']));
        self::assertSame(['rss', 'google-merchant', 'ghost'], $listed([]));
    }

    public function test_a_source_kind_no_preset_is_offered_for_lists_none(): void
    {
        $this->supply([['file' => self::preset('ghost'), 'require' => static fn (): ?WP_Error => null]]);
        $request = new WP_REST_Request('GET', '/flux-importer/v1/presets');
        $request->set_query_params(['sourceKind' => 'url']);

        $answer = rest_ensure_response(rest_do_request($request));

        // Not NO_PRESETS: the add-on offers presets, only none for this source.
        self::assertSame(200, $answer->get_status());
        self::assertSame([], $answer->get_data()['items']);
    }

    public function test_presets_apply_calls_require_first_and_answers_its_wp_error(): void
    {
        $asked = 0;
        $this->supply([[
            'file' => self::preset('rss'),
            'require' => static function () use (&$asked): ?WP_Error {
                $asked++;
                return new WP_Error('LICENCE_REQUIRED', 'Activate Flux Importer Pro to use presets', ['status' => 403]);
            },
        ]]);

        // No data at all: the gate answers before the request is read any further.
        $refused = $this->call('POST', '/presets/apply', ['preset' => 'rss', 'fileId' => 999999]);

        self::assertSame(403, $refused->get_status());
        self::assertSame('LICENCE_REQUIRED', $refused->get_data()['code']);
        self::assertSame('Activate Flux Importer Pro to use presets', $refused->get_data()['message']);
        self::assertSame(['status' => 403, 'refusedBy' => 'extension'], $refused->get_data()['data']);
        self::assertSame(1, $asked);
    }

    public function test_a_refusal_without_a_status_is_a_403(): void
    {
        $this->supply([[
            'file' => self::preset('rss'),
            'require' => static fn (): WP_Error => new WP_Error('NOT_ACTIVATED', 'This site is not activated'),
        ]]);

        $refused = $this->call('POST', '/presets/apply', ['preset' => 'rss', 'fileId' => $this->feed('rss2-basic')]);

        self::assertSame(403, $refused->get_status());
        self::assertSame('NOT_ACTIVATED', $refused->get_data()['code']);
        self::assertSame('extension', $refused->get_data()['data']['refusedBy']);
    }

    public function test_applying_without_a_post_type_answers_the_variant_and_its_source_block(): void
    {
        $this->supply([['file' => self::preset('rss'), 'require' => static fn (): ?WP_Error => null]]);

        $answer = $this->call('POST', '/presets/apply', ['preset' => 'rss', 'fileId' => $this->feed('atom-basic')]);

        self::assertSame(200, $answer->get_status(), (string) wp_json_encode($answer->get_data()));
        self::assertSame([
            'preset' => ['id' => 'rss', 'label' => 'RSS or Atom feed'],
            'variant' => ['id' => 'atom', 'label' => 'Atom 1.0'],
            'source' => ['format' => 'xml', 'records' => 'feed/entry'],
        ], $answer->get_data());
    }

    public function test_applying_with_a_post_type_answers_the_template_and_the_unmatched_roles(): void
    {
        $this->supply([['file' => self::preset('rss'), 'require' => static fn (): ?WP_Error => null]]);
        $preset = self::preset('rss');

        $answer = $this->call('POST', '/presets/apply', [
            'preset' => 'rss',
            'fileId' => $this->feed('rss2-podcast'),
            'postType' => 'post',
        ]);

        self::assertSame(200, $answer->get_status(), (string) wp_json_encode($answer->get_data()));
        $data = $answer->get_data();
        self::assertSame(['id' => 'rss2', 'label' => 'RSS 2.0'], $data['variant']);
        $template = $data['template'];
        self::assertSame(['entity' => 'post', 'postType' => 'post'], $template['target']);
        self::assertSame(
            ['post_title', 'meta:source_url', 'post_excerpt', 'post_content', 'meta:updated', 'post_thumbnail'],
            array_keys($template['fields']),
        );
        self::assertSame(['category'], array_keys($template['taxonomies']));
        self::assertSame(['mode' => 'upsert'], $template['rules']);
        self::assertSame(['author', 'enclosure'], $data['unmatched']);
        self::assertSame([
            'author' => ['label' => 'Author', 'mapping' => $preset['variants'][0]['template']['fields']['author']],
            'enclosure' => ['label' => 'Enclosure', 'mapping' => $preset['variants'][0]['template']['fields']['enclosure']],
        ], $data['roles']);
    }

    public function test_a_post_type_without_featured_images_leaves_the_image_unmatched(): void
    {
        register_post_type('flux_note', ['public' => true, 'supports' => ['title', 'editor']]);
        $this->supply([['file' => self::preset('rss'), 'require' => static fn (): ?WP_Error => null]]);

        try {
            $answer = $this->call('POST', '/presets/apply', [
                'preset' => 'rss',
                'fileId' => $this->feed('rss2-basic'),
                'postType' => 'flux_note',
            ]);
        } finally {
            unregister_post_type('flux_note');
        }

        self::assertSame(200, $answer->get_status(), (string) wp_json_encode($answer->get_data()));
        self::assertArrayNotHasKey('post_thumbnail', $answer->get_data()['template']['fields']);
        $data = $answer->get_data();
        self::assertSame(['author', 'image', 'enclosure', 'categories'], $data['unmatched']);
        self::assertSame(['author', 'image', 'enclosure', 'categories'], array_keys($data['roles']));
        self::assertSame('Categories', $data['roles']['categories']['label']);
        self::assertSame(self::preset('rss')['variants'][0]['template']['taxonomies']['categories'], $data['roles']['categories']['mapping']);
    }

    public function test_a_feed_no_variant_reads_is_preset_no_match(): void
    {
        $this->supply([['file' => self::preset('google-merchant'), 'require' => static fn (): ?WP_Error => null]]);

        $answer = $this->call('POST', '/presets/apply', ['preset' => 'google-merchant', 'fileId' => $this->feed('rss2-basic')]);

        self::assertSame(400, $answer->get_status());
        self::assertSame('PRESET_NO_MATCH', $answer->get_data()['code']);
        self::assertSame(
            'This feed doesn\'t look like Google Merchant feed: none of RSS 2.0 or Atom found records',
            $answer->get_data()['message'],
        );
    }

    public function test_an_unknown_preset_missing_data_or_post_type_is_refused(): void
    {
        $this->supply([['file' => self::preset('rss'), 'require' => static fn (): ?WP_Error => null]]);

        $unknown = $this->call('POST', '/presets/apply', ['preset' => 'shopify', 'fileId' => $this->feed('rss2-basic')]);
        $noFile = $this->call('POST', '/presets/apply', ['preset' => 'rss', 'fileId' => 999999]);
        $noSource = $this->call('POST', '/presets/apply', ['preset' => 'rss', 'sourceId' => 'nope']);
        $noType = $this->call('POST', '/presets/apply', [
            'preset' => 'rss',
            'fileId' => $this->feed('rss2-basic'),
            'postType' => 'flux_nothing',
        ]);

        self::assertSame([404, 'PRESET_NOT_FOUND'], [$unknown->get_status(), $unknown->get_data()['code']]);
        self::assertSame([404, 'file_not_found'], [$noFile->get_status(), $noFile->get_data()['code']]);
        self::assertSame([404, 'source_not_found'], [$noSource->get_status(), $noSource->get_data()['code']]);
        self::assertSame([400, 'invalid_post_type'], [$noType->get_status(), $noType->get_data()['code']]);
    }

    public function test_the_routes_need_manage_options(): void
    {
        $this->supply([['file' => self::preset('rss'), 'require' => static fn (): ?WP_Error => null]]);
        wp_set_current_user(0);

        self::assertSame(401, $this->call('GET', '/presets')->get_status());
        self::assertSame(401, $this->call('POST', '/presets/apply', ['preset' => 'rss'])->get_status());
    }

    /**
     * @param list<mixed> $items
     */
    private function supply(array $items): void
    {
        $filter = static fn (array $presets): array => [...$presets, ...$items];
        add_filter(Presets::FILTER, $filter);
        $this->filters[] = $filter;
    }

    /**
     * A shipped preset as Pro loads it.
     *
     * @return array<string, mixed>
     */
    private static function preset(string $id): array
    {
        $preset = json_decode((string) file_get_contents(self::PRESETS . $id . '.json'), true);
        self::assertIsArray($preset);

        return $preset;
    }

    /**
     * A sample feed as an upload.
     */
    private function feed(string $name): int
    {
        $path = (string) tempnam(get_temp_dir(), 'preset-');
        copy(self::FEEDS . $name . '.xml', $path);
        $this->files[] = $path;

        return (int) Plugin::getInstance()->container()->get(FileRepository::class)->create([
            'name'     => $name . '.xml',
            'filename' => $name . '.xml',
            'path'     => $path,
            'type'     => 'application/xml',
            'size'     => (int) filesize($path),
        ]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function call(string $method, string $route, array $body = []): WP_REST_Response
    {
        $request = new WP_REST_Request($method, '/flux-importer/v1' . $route);
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) JsonValue::encode($body));
        }

        return rest_ensure_response(rest_do_request($request));
    }
}
