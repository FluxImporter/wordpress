<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress;

use FluxImporter\Cli\ImportCommand;
use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Importer\JobRunner;
use FluxImporter\Plugin;
use FluxImporter\Queue\ChunkQueueInterface;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Storage\Repositories\LogRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\TemplateValidator;
use WP_Post;

/**
 * The EmDash posts template (`tests/Fixtures/shared/templates/emdash-posts-csv.json`), re-mapped to WordPress posts and
 * run through `wp flux-importer import` against the CSV it was exported with (spec §4).
 */
final class RoundTripTest extends TestCase
{
    private const NOW_MS = 1780272000000;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        update_option('timezone_string', 'Europe/Bucharest');
        // The test site's sample post holds the slug the first record asks for.
        $sample = get_page_by_path('hello-world', OBJECT, 'post');
        if ($sample instanceof WP_Post) {
            wp_delete_post($sample->ID, true);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    public function test_emdash_csv_posts_template_imports_and_runs(): void
    {
        $fixtures = dirname(__DIR__) . '/Fixtures/shared/templates/';
        $file = json_decode((string) file_get_contents($fixtures . 'emdash-posts-csv.json'), true);
        self::assertIsArray($file);
        $file['template'] = self::remap($file['template']);
        $templateFile = $this->temp('template-', (string) wp_json_encode($file));
        $csv = $this->temp('posts-', (string) file_get_contents($fixtures . 'posts.csv'));

        $command = self::command();
        $lines = [];
        $first = $command->run(['template' => $templateFile, 'file' => $csv], static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSame('completed', $first['status'], implode("\n", $lines));
        self::assertSame(['created' => 3, 'updated' => 0, 'skipped' => 0, 'failed' => 0], self::counts($first));
        self::assertNotSame([], array_filter($lines, static fn (string $l): bool => str_contains($l, 'bylines')
            || str_contains($l, 'translationOf') || str_contains($l, 'Created')));

        $hello = self::post('101');
        self::assertSame('Hello world', $hello->post_title);
        self::assertSame('hello-world', $hello->post_name);
        self::assertSame('The first post.', $hello->post_excerpt);
        self::assertStringContainsString('<h1>Hello</h1>', $hello->post_content);
        self::assertStringContainsString('<strong>first</strong>', $hello->post_content);
        self::assertSame('publish', $hello->post_status);
        self::assertSame('2026-03-01 09:30:00', $hello->post_date);
        self::assertSame('2026-03-01 07:30:00', $hello->post_date_gmt);
        self::assertSame('3', get_post_meta($hello->ID, 'reading_minutes', true));
        self::assertSame('1', get_post_meta($hello->ID, 'featured', true));
        self::assertSame(['Notes', 'World'], self::termNames($hello->ID, 'category'));
        $world = get_term_by('name', 'World', 'category');
        self::assertNotFalse($world);
        self::assertSame('News', get_term($world->parent, 'category')->name ?? null);
        self::assertSame(['intro', 'welcome'], self::termNames($hello->ID, 'post_tag'));

        $second = self::post('102');
        // Now is pinned to 2026-06-01, so 2026-12-24 is always to come.
        self::assertSame('future', $second->post_status);
        self::assertSame('2026-12-24 18:00:00', $second->post_date);
        self::assertSame('0', get_post_meta($second->ID, 'featured', true));
        self::assertSame(['Local'], self::termNames($second->ID, 'category'));
        self::assertSame([], self::termNames($second->ID, 'post_tag'));

        $quotes = self::post('103');
        self::assertSame('Quotes, "commas" and é', $quotes->post_title);
        self::assertSame('quotes-commas-and-e', $quotes->post_name);
        self::assertSame('publish', $quotes->post_status);
        self::assertSame('', get_post_meta($quotes->ID, 'reading_minutes', true));
        self::assertSame(['Notes'], self::termNames($quotes->ID, 'category'));
        self::assertSame(['welcome'], self::termNames($quotes->ID, 'post_tag'));

        // Running it again updates the same three posts.
        $again = $command->run(['template' => $templateFile, 'file' => $csv], static function (): void {
        });
        self::assertSame(['created' => 0, 'updated' => 3, 'skipped' => 0, 'failed' => 0], self::counts($again));
        self::assertSame($hello->ID, self::post('101')->ID);
    }

    /**
     * The EmDash template with WordPress field targets: what the re-map step does in the other direction.
     *
     * @param  array<string, mixed> $template
     * @return array<string, mixed>
     */
    private static function remap(array $template): array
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
     * `wp flux-importer import` with now pinned to 2026-06-01T00:00:00Z.
     */
    private static function command(): ImportCommand
    {
        $c = Plugin::getInstance()->container();
        $runner = new JobRunner(
            $c->get(TemplateRepository::class),
            $c->get(LogRepository::class),
            $c->get(ChunkQueueInterface::class),
            $c->get(ChunkedProcessor::class),
            new ReaderFactory(),
            $c->get(TemplateValidator::class),
            $c->get(SettingsStore::class),
            static fn (): int => self::NOW_MS,
        );

        return new ImportCommand($c->get(TemplateRepository::class), $runner, $c->get(TemplateValidator::class));
    }

    private static function post(string $key): WP_Post
    {
        $posts = get_posts([
            'post_type'   => 'post',
            'post_status' => 'any',
            'meta_key'    => Migrator::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value'  => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
        ]);
        self::assertCount(1, $posts, 'One post for key ' . $key);

        return $posts[0];
    }

    /**
     * @return list<string>
     */
    private static function termNames(int $postId, string $taxonomy): array
    {
        $names = wp_get_object_terms($postId, $taxonomy, ['fields' => 'names', 'orderby' => 'name']);
        $names = is_array($names) ? array_values(array_map('strval', $names)) : [];
        sort($names);

        return array_values(array_diff($names, ['Uncategorized']));
    }

    /**
     * @param  array<string, mixed> $result
     * @return array<string, int>
     */
    private static function counts(array $result): array
    {
        $stats = $result['stats'] ?? [];

        return [
            'created' => (int) ($stats['created'] ?? -1),
            'updated' => (int) ($stats['updated'] ?? -1),
            'skipped' => (int) ($stats['skipped'] ?? -1),
            'failed'  => (int) ($stats['failed'] ?? -1),
        ];
    }

    private function temp(string $prefix, string $bytes): string
    {
        $file = (string) tempnam(get_temp_dir(), 'flux-' . $prefix);
        file_put_contents($file, $bytes);
        $this->files[] = $file;

        return $file;
    }
}
