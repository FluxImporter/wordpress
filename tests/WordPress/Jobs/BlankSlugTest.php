<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Tests\WordPress\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A blank top-level `slug` on a real WordPress (template-format.md §1, ruling 12-24): every case of the shared
 * `slug-cases.json` imports as on EmDash, against no post (a create) and against a post whose slug is `kept-slug` and
 * whose title already matches (an update). A record that writes no slug leaves `post_name` to WordPress on a create,
 * so a draft keeps it empty until it is published, and keeps the post's own on an update.
 */
final class BlankSlugTest extends TestCase
{
    use JobFixtures;

    private const FIXTURE = __DIR__ . '/../../Fixtures/shared/slug-cases.json';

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
     * @param  array<string, mixed>|\stdClass $slug
     * @return array<string, mixed>
     */
    private static function template(array|\stdClass $slug): array
    {
        return [
            'version' => 1,
            'source'  => ['format' => 'json'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'k'],
            'slug'    => $slug,
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'title']],
        ];
    }

    /**
     * @param array<string, mixed> $record
     */
    private function json(array $record): int
    {
        return $this->upload(JsonValue::encode([$record]), 'records.json');
    }

    private static function postName(int $id): string
    {
        clean_post_cache($id);
        $post = get_post($id);
        self::assertNotNull($post);

        return $post->post_name;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $json = file_get_contents(self::FIXTURE);
        self::assertIsString($json);
        $cases = JsonValue::decode($json);
        $templates = JsonValue::decodeTemplate($json);
        self::assertIsArray($cases);
        self::assertIsArray($templates);

        $rows = [];
        foreach ($cases as $i => $case) {
            $case['slug'] = $templates[$i]['slug'];
            $input = array_key_exists('input', $case) ? JsonValue::encode($case['input']) : '(missing)';
            $rows[sprintf('%02d %s %s', $i, $input, null === $case['entry'] ? 'create' : 'update')] = [$case];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function test_slug_case(array $case): void
    {
        $existing = null;
        if (null !== $case['entry']) {
            $seeded = $this->saveTemplate('Slug seed', self::template(['from' => 's']));
            $seed = $this->import($seeded, $this->json(['k' => 'K1', 'title' => 'Desk', 's' => $case['entry']['slug']]));
            self::assertSame(1, $seed['counters']['created']);
            $existing = self::postFor('K1')->ID;
            self::assertSame('kept-slug', self::postName($existing));
        }

        $record = ['k' => 'K1', 'title' => 'Desk'];
        if (array_key_exists('input', $case)) {
            $record['v'] = $case['input'];
        }
        $templateId = $this->saveTemplate('Slug case', self::template($case['slug']));
        $job = $this->import($templateId, $this->json($record));
        $row = self::rows((int) $job['id'])[0];

        if (array_key_exists('error', $case)) {
            self::assertSame(1, $job['counters']['failed']);
            self::assertSame(
                [['slug', $case['error']['code']]],
                array_map(static fn (array $e): array => [$e['field'], $e['code']], $row->errors),
            );
            if (null !== $existing) {
                self::assertSame('kept-slug', self::postName($existing));
            }
            return;
        }

        self::assertSame([], $row->errors);
        self::assertSame($case['action'], $row->action);
        $changes = array_values(array_map(
            static fn (array $c): array => ['before' => $c['before'], 'after' => $c['after']],
            array_filter($row->changes, static fn (array $c): bool => 'slug' === $c['field']),
        ));
        self::assertSame(null === $case['change'] ? [] : [$case['change']], $changes);

        $id = self::postFor('K1')->ID;
        if (null === $case['output']) {
            $expected = null === $existing ? 'desk' : 'kept-slug';
            self::assertSame($expected, self::postName($id), 'WordPress makes the slug of a new post, an update keeps it');
        } else {
            // WordPress keeps slugs unique: the site's own "Hello world!" post holds `hello-world`.
            self::assertSame(wp_unique_post_slug($case['output'], $id, 'publish', 'post', 0), self::postName($id));
        }
    }

    public function test_a_draft_without_a_slug_keeps_post_name_empty_until_it_is_published(): void
    {
        $templateId = $this->saveTemplate('Blank slug drafts', self::template(['from' => 'v']));

        $job = $this->import($templateId, $this->json(['k' => 'D1', 'title' => 'Never Slugged', 'v' => '']), ['publish' => false]);

        self::assertSame(1, $job['counters']['created']);
        self::assertSame(0, $job['counters']['failed']);
        $draft = self::postFor('D1')->ID;
        self::assertSame('draft', get_post_status($draft));
        self::assertSame('', self::postName($draft), 'as WordPress leaves a draft it makes without a slug');

        $again = $this->import($templateId, $this->json(['k' => 'D1', 'title' => 'Never Slugged', 'v' => null]), ['publish' => false]);
        self::assertSame(1, $again['counters']['unchanged']);
        self::assertSame('', self::postName($draft));

        // Published as the editor does it, through wp_update_post (wp_publish_post only flips the status).
        wp_update_post(['ID' => $draft, 'post_status' => 'publish']);
        self::assertSame('never-slugged', self::postName($draft));
    }
}
