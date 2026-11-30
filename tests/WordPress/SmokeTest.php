<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress;

use PHPUnit\Framework\TestCase;

final class SmokeTest extends TestCase
{
    public function test_plugin_is_active(): void
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';

        self::assertTrue(defined('FLUX_IMPORTER_PLUGIN_BASENAME'), 'The plugin file was not loaded.');
        self::assertTrue(is_plugin_active((string) constant('FLUX_IMPORTER_PLUGIN_BASENAME')));
    }

    public function test_parse_serialize_round_trip(): void
    {
        $blocks = [
            [
                'blockName' => 'core/paragraph',
                'attrs' => ['placeholder' => 'ends a comment --> early'],
                'innerBlocks' => [],
                'innerHTML' => '<p>Hello</p>',
                'innerContent' => ['<p>Hello</p>'],
            ],
        ];

        $markup = serialize_blocks($blocks);

        self::assertStringNotContainsString('comment --> early', $markup);
        self::assertSame($blocks, parse_blocks($markup));
    }

    public function test_rest_namespace_is_flux_importer_v1(): void
    {
        $namespaces = rest_get_server()->get_namespaces();

        self::assertContains('flux-importer/v1', $namespaces);
        self::assertNotContains('wp/v2/fluximporter', $namespaces);
    }
}
