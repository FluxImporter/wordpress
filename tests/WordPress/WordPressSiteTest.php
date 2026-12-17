<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress;

use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Template\WordPressSite;

/**
 * The site facts the validator checks a template against (spec S1), read from real WordPress.
 */
final class WordPressSiteTest extends TestCase
{
    public function test_reads_post_types_and_taxonomies(): void
    {
        $site = new WordPressSite();

        self::assertTrue($site->postTypeExists('post'));
        self::assertFalse($site->postTypeExists('flux_nope'));
        self::assertTrue($site->taxonomyExists('category'));
        self::assertContains('post_tag', $site->taxonomiesOf('post'));
        self::assertTrue($site->isHierarchical('category'));
        self::assertFalse($site->isHierarchical('post_tag'));
        self::assertFalse($site->acfActive());
    }

    public function test_timezone_is_the_name_or_the_offset(): void
    {
        update_option('timezone_string', 'Europe/Bucharest');
        self::assertSame('Europe/Bucharest', (new WordPressSite())->timezone());

        update_option('timezone_string', '');
        update_option('gmt_offset', 5.5);
        self::assertSame('+05:30', (new WordPressSite())->timezone());

        update_option('gmt_offset', 0);
        self::assertSame('UTC', (new WordPressSite())->timezone());
    }

    public function test_check_site_finds_what_this_site_lacks(): void
    {
        $t = Template::fromValidated([
            'version' => 1,
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'id'],
            'fields' => ['acf:hero' => ['type' => 'text', 'from' => 'hero']],
            'taxonomies' => ['category' => ['from' => 'c'], 'flux_missing' => ['from' => 'm']],
        ]);

        $problems = array_map('strval', (new TemplateValidator(new WordPressSite(), []))->checkSite($t));

        self::assertSame([
            'taxonomies.flux_missing: Taxonomy "flux_missing" does not exist',
            'fields.acf:hero: Advanced Custom Fields is not active',
        ], $problems);
    }

    public function test_capability_meta_under_this_database_prefix(): void
    {
        global $wpdb;
        $site = new WordPressSite();
        $base = $wpdb->base_prefix;

        foreach ([$base . 'capabilities', $base . 'user_level', $base . '2_capabilities', strtoupper($base) . 'USER_LEVEL'] as $key) {
            self::assertTrue($site->isCapabilityMeta($key), $key);
        }
        self::assertTrue($site->isCapabilityMeta($base . '\\capabilities'), 'as WordPress stores it');
        foreach (['capabilities', 'nickname', $base . 'capabilities_old', 'session_tokens', $base . 'myplugin_capabilities', $base . 'x_user_level'] as $key) {
            self::assertFalse($site->isCapabilityMeta($key), $key);
        }
    }

    public function test_capability_meta_refuses_when_the_backstop_query_fails(): void
    {
        global $wpdb;
        $site = new WordPressSite();
        $break = static fn (string $query): string => str_starts_with($query, 'SELECT ') && str_contains($query, ' IN (')
            ? 'SELECT flux_no_such_column FROM flux_no_such_table'
            : $query;
        add_filter('query', $break);
        $suppressed = $wpdb->suppress_errors(true);
        try {
            self::assertTrue($site->isCapabilityMeta('flux_fail_closed_probe'), 'a failed query refuses the key');
        } finally {
            $wpdb->suppress_errors($suppressed);
            remove_filter('query', $break);
        }

        self::assertFalse($site->isCapabilityMeta('flux_fail_closed_probe'), 'the failure is not remembered');
    }
}
