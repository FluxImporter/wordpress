<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Cli\ImportCommand;
use FluxImporter\Plugin;
use FluxImporter\Tests\WordPress\TestCase;
use WP_Term;
use WP_User;

/**
 * Imported text that ends up as HTML (WordPress.org review, round 1): a post's content, excerpt and title, a term's
 * description and a user's biography always go through the `wp_kses_post` allowlist (the title through the inline
 * one), whoever runs the import and whatever `unfiltered_html` allows them. No `<script>`, no `<style>`, no event
 * handler and no `javascript:` URL reaches the database.
 */
final class ImportedHtmlTest extends TestCase
{
    use JobFixtures;

    private const UNSAFE = '<p class="x">Hello <strong>there</strong></p><script>alert(1)</script>'
        . '<style>body{display:none}</style><a href="javascript:alert(2)" onclick="alert(3)">link</a>'
        . '<img src="https://example.test/a.png" onerror="alert(4)" alt="a">';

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

    public function test_post_text_mappings_are_sanitised_for_a_user_with_unfiltered_html(): void
    {
        self::assertTrue(current_user_can('unfiltered_html'), 'the test needs an admin allowed unfiltered HTML');
        $job = $this->import($this->saveTemplate('Unsafe posts', self::postTemplate()), $this->upload(self::csv()));

        self::assertSame(1, $job['counters']['created'], (string) wp_json_encode($job));
        $post = self::postFor('h1');
        foreach (['post_content' => $post->post_content, 'post_excerpt' => $post->post_excerpt] as $field => $html) {
            self::assertSafe($html, $field);
            self::assertStringContainsString('<strong>there</strong>', $html, $field . ' keeps the allowed markup');
        }
        self::assertSafe($post->post_title, 'post_title');
        self::assertStringContainsString('<strong>there</strong>', $post->post_title);
        self::assertStringNotContainsString('<p', $post->post_title, 'a title keeps inline markup only');
    }

    public function test_an_update_is_sanitised_too(): void
    {
        $template = $this->saveTemplate('Unsafe updates', self::postTemplate());
        $this->import($template, $this->upload("sku,body\nh1,plain\n"));

        $job = $this->import($template, $this->upload(self::csv()));

        self::assertSame(1, $job['counters']['updated'], (string) wp_json_encode($job));
        self::assertSafe(self::postFor('h1')->post_content, 'post_content');
    }

    public function test_a_wp_cli_run_without_a_user_is_sanitised(): void
    {
        $template = $this->saveTemplate('Unsafe CLI', self::postTemplate());
        $file = $this->tempFile(self::csv());
        wp_set_current_user(0);

        $job = Plugin::getInstance()->container()->get(ImportCommand::class)->run([
            'template' => $template,
            'file' => $file,
        ]);

        self::assertSame('completed', $job['status'], (string) wp_json_encode($job));
        self::assertSafe(self::postFor('h1')->post_content, 'post_content');
    }

    public function test_a_term_description_is_sanitised(): void
    {
        $template = [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'term', 'taxonomy' => 'category'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'name' => ['type' => 'text', 'expr' => '"Term " & sku'],
                'description' => ['type' => 'text', 'from' => 'body'],
            ],
        ];

        $job = $this->import($this->saveTemplate('Unsafe terms', $template), $this->upload(self::csv()));

        self::assertSame(1, $job['counters']['created'], (string) wp_json_encode($job));
        $term = get_term_by('name', 'Term h1', 'category');
        self::assertInstanceOf(WP_Term::class, $term);
        self::assertSafe($term->description, 'description');
        self::assertStringContainsString('<strong>there</strong>', $term->description);
    }

    public function test_a_user_biography_is_sanitised(): void
    {
        $template = [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'user'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'user_login' => ['type' => 'text', 'expr' => '"flux-html-" & sku'],
                'user_email' => ['type' => 'text', 'expr' => '"flux-html-" & sku & "@example.test"'],
                'description' => ['type' => 'text', 'from' => 'body'],
            ],
        ];

        $job = $this->import($this->saveTemplate('Unsafe users', $template), $this->upload(self::csv()));

        self::assertSame(1, $job['counters']['created'], (string) wp_json_encode($job));
        $user = get_user_by('login', 'flux-html-h1');
        self::assertInstanceOf(WP_User::class, $user);
        self::assertSafe((string) get_user_meta($user->ID, 'description', true), 'description');
    }

    private static function assertSafe(string $html, string $field): void
    {
        foreach (['<script', '<style', 'onclick', 'onerror', 'javascript:'] as $needle) {
            self::assertStringNotContainsStringIgnoringCase($needle, $html, $field . ' still holds ' . $needle);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function postTemplate(): array
    {
        return [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'body'],
                'post_content' => ['type' => 'text', 'from' => 'body'],
                'post_excerpt' => ['type' => 'text', 'from' => 'body'],
            ],
        ];
    }

    private static function csv(): string
    {
        return "sku,body\nh1,\"" . str_replace('"', '""', self::UNSAFE) . "\"\n";
    }
}
