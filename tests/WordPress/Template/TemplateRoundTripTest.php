<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Plugin;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\TemplateFiles;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\WordPress\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Templates moving between platforms as files (spec T1-T5, T12): EmDash's file imported, re-mapped and exported
 * again, and the file this plugin writes for EmDash's side of the round trip.
 */
final class TemplateRoundTripTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    public function test_emdash_file_round_trips(): void
    {
        $emdash = self::emdashFile();

        $imported = $this->call('POST', '/templates/import', ['file' => $emdash]);
        self::assertSame(201, $imported->get_status(), (string) wp_json_encode($imported->get_data()));
        $row = $imported->get_data()['template'];
        self::assertTrue($row['needsRemap']);
        self::assertTrue($row['remap']['target']);
        self::assertSame(array_keys($emdash['template']['fields']), array_column($row['remap']['fields'], 'key'));

        $renames = [
            'title'           => 'post_title',
            'excerpt'         => 'post_excerpt',
            'reading_minutes' => 'meta:reading_minutes',
            'featured'        => 'meta:featured',
            'content'         => 'post_content',
        ];
        $target = ['entity' => 'post', 'postType' => 'post'];
        $saved = $this->call('PATCH', '/templates/' . $row['id'], [
            'revision' => 1,
            'remap'    => ['target' => $target, 'fields' => $renames],
        ]);
        self::assertSame(200, $saved->get_status(), (string) wp_json_encode($saved->get_data()));
        self::assertFalse($saved->get_data()['template']['needsRemap']);
        self::assertNull($saved->get_data()['template']['remap']);
        self::assertSame(2, $saved->get_data()['template']['revision']);
        // WordPress has no taxonomy named "tag": the site check says so, and the template keeps it.
        self::assertSame(
            ['taxonomies.tag: Taxonomy "tag" does not exist'],
            $saved->get_data()['check']['problems'],
        );

        $exported = $this->call('GET', '/templates/' . $row['id'] . '/export');
        self::assertSame(200, $exported->get_status());
        self::assertSame('fluximporter-template-posts-from-csv.json', $exported->get_data()['filename']);
        $file = self::decoded($exported->get_data()['file']);

        self::assertSame(array_keys($emdash), array_keys($file));
        self::assertSame(['plugin' => 'flux-importer', 'version' => FLUX_IMPORTER_VERSION], $file['generator']);
        foreach (['format', 'formatVersion', 'name', 'description'] as $key) {
            self::assertSame($emdash[$key], $file[$key], $key);
        }
        $theirs = $emdash['template'];
        $ours = $file['template'];
        self::assertSame($target, $ours['target']);
        self::assertSame('posts', $ours['collection']);
        self::assertSame('en', $ours['locale']);
        // Only the fields' keys (and the updateFields entries naming them) and target differ.
        self::assertSame(array_values($renames), array_keys($ours['fields']));
        foreach ($renames as $from => $to) {
            self::assertSame(JsonValue::encode($theirs['fields'][$from]), JsonValue::encode($ours['fields'][$to]), $from);
        }
        self::assertSame(
            array_map(static fn (string $f): string => $renames[$f] ?? $f, $theirs['rules']['updateFields']),
            $ours['rules']['updateFields'],
        );
        $rest = static function (array $t): array {
            unset($t['fields'], $t['target'], $t['rules']['updateFields']);
            return $t;
        };
        self::assertSame(JsonValue::encode($rest($theirs)), JsonValue::encode($rest($ours)));
    }

    public function test_updateFields_rewritten_with_remap(): void
    {
        $emdash = self::emdashFile();
        $target = ['entity' => 'post', 'postType' => 'post'];
        $fields = [
            'title'           => 'post_title',
            'excerpt'         => null,
            'reading_minutes' => 'meta:minutes',
            'featured'        => 'meta:featured',
            'content'         => 'post_content',
        ];

        $first = $this->call('POST', '/templates/import', [
            'file'  => $emdash,
            'name'  => 'Posts, some fields',
            'remap' => ['target' => $target, 'fields' => $fields],
        ]);
        self::assertSame(201, $first->get_status(), (string) wp_json_encode($first->get_data()));
        self::assertFalse($first->get_data()['template']['needsRemap']);
        self::assertSame(
            ['post_title', 'meta:minutes', 'taxonomies.category'],
            $first->get_data()['template']['template']['rules']['updateFields'],
        );

        // Dropping every field and taxonomy the list names asks which fields to update instead of widening it.
        $none = ['title' => null, 'excerpt' => null, 'reading_minutes' => null] + $fields;
        $asked = $this->call('POST', '/templates/import', [
            'file'  => $emdash,
            'name'  => 'Posts, no updates',
            'remap' => ['target' => $target, 'fields' => $none, 'taxonomies' => ['category' => null]],
        ]);
        self::assertSame(400, $asked->get_status());
        self::assertSame('remap_update_fields', $asked->get_data()['code']);

        $chosen = $this->call('POST', '/templates/import', [
            'file'  => $emdash,
            'name'  => 'Posts, no updates',
            'remap' => [
                'target'       => $target,
                'fields'       => $none,
                'taxonomies'   => ['category' => null],
                'updateFields' => ['meta:featured'],
            ],
        ]);
        self::assertSame(201, $chosen->get_status(), (string) wp_json_encode($chosen->get_data()));
        self::assertSame(['meta:featured'], $chosen->get_data()['template']['template']['rules']['updateFields']);
        self::assertSame(['tag'], array_keys($chosen->get_data()['template']['template']['taxonomies']));
    }

    public function test_published_at_carries_over_both_ways(): void
    {
        $emdash = self::emdashFile();
        $publishedAt = ['from' => 'date_gmt', 'format' => 'yyyy-MM-dd HH:mm:ss', 'tz' => 'UTC'];
        $emdash['template']['publishedAt'] = $publishedAt;
        $emdash['template']['rules']['updateFields'][] = 'publishedAt';
        $renames = [
            'title'           => 'post_title',
            'excerpt'         => 'post_excerpt',
            'reading_minutes' => 'meta:reading_minutes',
            'featured'        => 'meta:featured',
            'content'         => 'post_content',
        ];

        // EmDash to WordPress: nothing is asked about it, and it stays as written.
        $imported = $this->call('POST', '/templates/import', [
            'file'  => $emdash,
            'name'  => 'Dated posts',
            'remap' => ['target' => ['entity' => 'post', 'postType' => 'post'], 'fields' => $renames],
        ]);
        self::assertSame(201, $imported->get_status(), (string) wp_json_encode($imported->get_data()));
        $template = $imported->get_data()['template'];
        self::assertSame($publishedAt, $template['template']['publishedAt']);
        self::assertContains('publishedAt', $template['template']['rules']['updateFields']);

        // WordPress to EmDash: the file keeps it as written.
        $exported = $this->call('GET', '/templates/' . $template['id'] . '/export');
        $file = self::decoded($exported->get_data()['file']);
        self::assertSame($publishedAt, $file['template']['publishedAt']);
        self::assertContains('publishedAt', $file['template']['rules']['updateFields']);

        // A user target can't take it (template-format.md §11.2): the re-map offers to drop it, entry and all.
        $users = ['title' => 'user_login', 'excerpt' => 'description', 'reading_minutes' => 'meta:minutes', 'featured' => null, 'content' => null];
        $remap = ['target' => ['entity' => 'user'], 'fields' => $users, 'taxonomies' => ['category' => null, 'tag' => null]];
        $refused = $this->call('POST', '/templates/import', ['file' => $emdash, 'name' => 'Dated users', 'remap' => $remap]);
        self::assertSame(400, $refused->get_status());
        self::assertSame(
            ['remap.publishedAt: publishedAt applies only to a post target; answer null to drop it'],
            $refused->get_data()['data']['problems'],
        );
        $dropped = $this->call('POST', '/templates/import', [
            'file'  => $emdash,
            'name'  => 'Dated users',
            'remap' => $remap + ['publishedAt' => null],
        ]);
        self::assertSame(201, $dropped->get_status(), (string) wp_json_encode($dropped->get_data()));
        self::assertArrayNotHasKey('publishedAt', $dropped->get_data()['template']['template']);
        self::assertNotContains('publishedAt', $dropped->get_data()['template']['template']['rules']['updateFields']);
    }

    public function test_wordpress_export_fixture_written(): void
    {
        $emdash = self::emdashFile();
        $repository = Plugin::getInstance()->container()->get(TemplateRepository::class);
        $row = $repository->create($emdash['name'], $emdash['description'], self::roundTripTemplate($emdash['template']));
        self::assertIsArray($row);
        $this->assertExportMatchesFixture((string) $row['id'], 'wordpress-posts-csv', 'Posts from WordPress, again');
    }

    /**
     * The child-records template (template-format.md §13), saved as the wizard saves it: the file it exports is the one
     * EmDash's re-map test imports.
     */
    public function test_wordpress_child_records_export_fixture_written(): void
    {
        register_post_type('course', ['public' => true, 'supports' => ['title', 'custom-fields']]);
        register_post_type('session', ['public' => true, 'supports' => ['title', 'custom-fields']]);
        try {
            $saved = $this->call('POST', '/templates', [
                'name'        => 'Courses from WordPress',
                'description' => 'Course posts with their sessions as posts of their own.',
                'template'    => [
                    'version'  => 1,
                    'source'   => ['format' => 'json', 'records' => 'courses'],
                    'target'   => ['entity' => 'post', 'postType' => 'course'],
                    'key'      => ['from' => 'id'],
                    'fields'   => ['post_title' => ['type' => 'text', 'from' => 'title']],
                    'children' => [
                        'sessions' => [
                            'from'    => 'sessions',
                            'target'  => ['entity' => 'post', 'postType' => 'session'],
                            'key'     => ['expr' => "\$parent.id & '-' & id"],
                            'fields'  => [
                                'post_title'     => ['type' => 'text', 'expr' => "\$parent.title & ', ' & starts"],
                                'meta:starts_at' => ['type' => 'date', 'from' => 'starts'],
                                'meta:seats'     => ['type' => 'number', 'from' => 'seats'],
                            ],
                            'parent'  => 'meta:_course_id',
                            'missing' => 'trash',
                        ],
                    ],
                ],
            ]);
            self::assertSame(201, $saved->get_status(), (string) wp_json_encode($saved->get_data()));

            $this->assertExportMatchesFixture(
                (string) $saved->get_data()['template']['id'],
                'wordpress-courses-json',
                'Courses from WordPress, again',
            );
        } finally {
            unregister_post_type('course');
            unregister_post_type('session');
        }
    }

    /**
     * Exports the template with a fixed clock and version, and checks the file is one this plugin reads back and is
     * the shared fixture `templates/<name>.json`, key order included.
     */
    private function assertExportMatchesFixture(string $id, string $name, string $reimportAs): void
    {
        $repository = Plugin::getInstance()->container()->get(TemplateRepository::class);
        $files = new TemplateFiles(
            $repository,
            Plugin::getInstance()->container()->get(ScheduleRepository::class),
            Plugin::getInstance()->container()->get(TemplateValidator::class),
            static fn (): float => (float) strtotime('2026-11-30T12:00:00Z'),
            '0.0.0-fixture',
        );

        $file = $files->export($id)['file'];
        $out = self::fixtures() . 'out/' . $name . '.json';
        wp_mkdir_p(dirname($out));
        $pretty = (string) json_encode(
            json_decode(JsonValue::encode($file)),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        file_put_contents($out, $pretty . "\n");

        // What was written is a template file this plugin reads back, valid and needing no re-map.
        $read = JsonValue::decodeTemplate((string) file_get_contents($out));
        self::assertIsArray($read);
        self::assertSame([], Plugin::getInstance()->container()->get(TemplateValidator::class)->validate($read['template']));
        $again = $files->import($read, $reimportAs);
        self::assertFalse($again->needsRemap);
        self::assertSame(['flux-importer', '0.0.0-fixture'], [$read['generator']['plugin'], $read['generator']['version']]);
        self::assertSame('2026-11-30T12:00:00.000Z', $read['exportedAt']);

        // And it is the file the emdash repo pins for EmDash's re-map test.
        $shared = self::fixtures() . 'shared/templates/' . $name . '.json';
        self::assertFileExists($shared, 'sync the emdash fixture that holds this export');
        self::assertSame(
            JsonValue::encode(JsonValue::decodeTemplate((string) file_get_contents($shared))),
            JsonValue::encode($read),
        );
    }

    /** `tests/Fixtures/`, without `..`, which `wp_mkdir_p()` refuses. */
    private static function fixtures(): string
    {
        return dirname(__DIR__, 2) . '/Fixtures/';
    }

    /**
     * Slice 1's round-trip template (`RoundTripTest::remap`): the EmDash posts template with WordPress targets.
     *
     * @param  array<string, mixed> $template
     * @return array<string, mixed>
     */
    private static function roundTripTemplate(array $template): array
    {
        $names = [
            'title'           => 'post_title',
            'excerpt'         => 'post_excerpt',
            'reading_minutes' => 'meta:reading_minutes',
            'featured'        => 'meta:featured',
            'content'         => 'post_content',
        ];
        $fields = [];
        foreach ($template['fields'] as $name => $mapping) {
            $fields[$names[$name]] = $mapping;
        }
        $template['fields'] = $fields;
        $template['taxonomies'] = [
            'category' => $template['taxonomies']['category'],
            'post_tag' => $template['taxonomies']['tag'],
        ];
        $template['rules']['updateFields'] = array_map(
            static fn (string $f): string => $names[$f] ?? $f,
            $template['rules']['updateFields'],
        );
        $template['target'] = ['entity' => 'post', 'postType' => 'post'];
        $template['bylines'] = ['from' => 'author'];

        return $template;
    }

    /**
     * @return array<string, mixed>
     */
    private static function emdashFile(): array
    {
        $file = JsonValue::decodeTemplate((string) file_get_contents(self::fixtures() . 'shared/templates/emdash-posts-csv.json'));
        self::assertIsArray($file);

        return $file;
    }

    /**
     * A route's JSON as a client reads it.
     *
     * @return array<string, mixed>
     */
    private static function decoded(mixed $value): array
    {
        $decoded = JsonValue::decodeTemplate((string) wp_json_encode($value));
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function call(string $method, string $route, array $body = []): WP_REST_Response
    {
        $path = (string) strtok($route, '?');
        $request = new WP_REST_Request($method, '/flux-importer/v1' . $path);
        $query = (string) parse_url($route, PHP_URL_QUERY);
        if ('' !== $query) {
            parse_str($query, $params);
            $request->set_query_params($params);
        }
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_ensure_response(rest_do_request($request));
    }
}
