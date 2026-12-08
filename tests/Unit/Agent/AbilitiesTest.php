<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Agent;

use FluxImporter\Agent\Abilities;
use FluxImporter\Agent\AgentAccess;
use FluxImporter\Agent\AgentTools;
use FluxImporter\Agent\ToolCatalog;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use PHPUnit\Framework\TestCase;
use WP_Error;

/**
 * Parity slice 14 (spec D2): the tools as abilities where the Abilities API exists, and nothing where it doesn't.
 */
final class AbilitiesTest extends TestCase
{
    public function test_nothing_is_registered_without_the_abilities_api(): void
    {
        $abilities = new Abilities(static fn (): AgentTools => self::fail('no tool runs'), self::access(true));
        $abilities->hook();
        // The unit suite, like WordPress 6.5 to 6.8, has no wp_register_ability: both calls do nothing.
        $abilities->registerCategory();
        $abilities->registerAbilities();

        $hooks = array_column($GLOBALS['wp_test_calls']['add_action'] ?? [], 'hook');
        self::assertContains('wp_abilities_api_categories_init', $hooks);
        self::assertContains('wp_abilities_api_init', $hooks);
        self::assertFalse(function_exists('wp_register_ability'));
    }

    public function test_every_tool_is_an_ability_with_its_schema_and_annotations(): void
    {
        $registered = [];
        $categories = [];
        $abilities = new Abilities(
            static fn (): AgentTools => self::fail('no tool runs'),
            self::access(true),
            static function (string $name, array $args) use (&$registered): void {
                $registered[$name] = $args;
            },
            static function (string $slug, array $args) use (&$categories): void {
                $categories[$slug] = $args;
            },
        );
        $abilities->registerCategory();
        $abilities->registerAbilities();

        self::assertSame(['flux-importer'], array_keys($categories));
        self::assertCount(8, $registered);
        foreach (ToolCatalog::tools() as $tool => $spec) {
            $args = $registered[$spec['ability']];
            self::assertSame('flux-importer', $args['category']);
            self::assertEquals($spec['input'], $args['input_schema']);
            self::assertSame($spec['description'], $args['description']);
            self::assertNotSame('', $args['label']);
            self::assertArrayNotHasKey('output_schema', $args);
            self::assertTrue($args['meta']['show_in_rest']);
            self::assertTrue($args['meta']['mcp']['public']);
            self::assertSame($spec['readonly'], $args['meta']['annotations']['readonly'], $tool);
            self::assertSame($spec['destructive'], $args['meta']['annotations']['destructive'], $tool);
        }
        $start = $registered['flux-importer/start-import']['meta']['annotations'];
        // Destructive and idempotent would make the run controller want DELETE (spec D2).
        self::assertArrayNotHasKey('idempotent', $start);
        self::assertTrue($start['destructive']);

        $GLOBALS['wp_test_current_user_can'] = false;
        self::assertFalse(($registered['flux-importer/list-templates']['permission_callback'])());
        $GLOBALS['wp_test_current_user_can'] = true;
        self::assertTrue(($registered['flux-importer/list-templates']['permission_callback'])());
    }

    public function test_a_refusal_is_a_wp_error_with_status_and_details(): void
    {
        $GLOBALS['wp_test_current_user_can'] = false;
        // The tools refuse before they read anything, so they need no repositories here.
        $error = (new Abilities(static function (): AgentTools {
            return (new \ReflectionClass(AgentTools::class))->newInstanceWithoutConstructor();
        }, self::access(true)))->execute('list_templates', []);

        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame('forbidden', $error->get_error_code());
        self::assertSame(['status' => 403], $error->get_error_data());
    }

    public function test_an_object_schema_defaults_to_an_object(): void
    {
        $json = (string) wp_json_encode(ToolCatalog::inputSchema('list_templates'));

        self::assertStringContainsString('"default":{}', $json);
    }

    /**
     * Agent access as the filter sets it.
     */
    private static function access(bool $on): AgentAccess
    {
        $GLOBALS['wp_test_filters'][AgentAccess::FILTER] = [];
        add_filter(AgentAccess::FILTER, static fn (): bool => $on);

        return new AgentAccess(new SettingsStore(new SettingsSchema(), []));
    }
}
