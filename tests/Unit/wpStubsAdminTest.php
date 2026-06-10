<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class WpStubsAdminTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_current_screen'] = null;
    }

    public function test_add_menu_page_records_call_and_returns_hook_suffix(): void
    {
        $hook = add_menu_page('Flux', 'Flux', 'manage_options', 'flux-importer', static fn () => null, 'dashicons-download', 25);
        self::assertSame('toplevel_page_flux-importer', $hook);
        self::assertCount(1, $GLOBALS['wp_test_calls']['add_menu_page']);
        self::assertSame('flux-importer', $GLOBALS['wp_test_calls']['add_menu_page'][0]['menu_slug']);
    }

    public function test_wp_enqueue_script_and_style_record_calls(): void
    {
        wp_enqueue_script('flux-main', 'https://example.test/main.js', ['wp-element'], '1.0.0', true);
        wp_enqueue_style('flux-main', 'https://example.test/main.css', [], '1.0.0');
        self::assertCount(1, $GLOBALS['wp_test_calls']['wp_enqueue_script']);
        self::assertCount(1, $GLOBALS['wp_test_calls']['wp_enqueue_style']);
        self::assertSame(['wp-element'], $GLOBALS['wp_test_calls']['wp_enqueue_script'][0]['deps']);
    }

    public function test_wp_localize_script_records_data_payload(): void
    {
        wp_localize_script('flux-main', 'fluxImporterMain', ['restUrl' => 'x', 'restNonce' => 'y']);
        self::assertSame(
            ['restUrl' => 'x', 'restNonce' => 'y'],
            $GLOBALS['wp_test_calls']['wp_localize_script'][0]['data'],
        );
    }

    public function test_rest_url_and_wp_create_nonce_return_deterministic_strings(): void
    {
        self::assertSame('https://example.test/wp-json/wp/v2/fluximporter/', rest_url('wp/v2/fluximporter/'));
        self::assertSame('test-nonce-wp_rest', wp_create_nonce('wp_rest'));
    }

    public function test_get_current_screen_returns_seeded_object(): void
    {
        $GLOBALS['wp_test_current_screen'] = (object) ['id' => 'toplevel_page_flux-importer'];
        $screen = get_current_screen();
        self::assertNotNull($screen);
        self::assertSame('toplevel_page_flux-importer', $screen->id);
    }
}
