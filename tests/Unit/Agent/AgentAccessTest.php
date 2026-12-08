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

/**
 * Agent access (Task 19 fix round 1, Ruling 64): off by default, the abilities registered only while an
 * administrator's opt-in matches the tools, and a filter over both.
 */
final class AgentAccessTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'][AgentAccess::FILTER] = [];
    }

    public function test_off_by_default_registers_no_abilities(): void
    {
        $access = self::access();

        self::assertSame(AgentAccess::OFF, $access->state());
        self::assertFalse($access->enabled());
        self::assertSame([], self::registered($access));
    }

    public function test_on_registers_the_abilities(): void
    {
        $access = self::access();
        self::store()->update(['agent' => ['enabled' => true]]);
        $access->consent();

        self::assertSame(AgentAccess::ON, $access->state());
        self::assertTrue($access->enabled());
        self::assertCount(8, self::registered($access));
        self::assertSame(ToolCatalog::hash(), get_option(AgentAccess::OPTION));
    }

    public function test_a_changed_tool_catalog_turns_access_off(): void
    {
        $access = self::access();
        self::store()->update(['agent' => ['enabled' => true]]);
        // The opt-in was given for other tools: an update changed a name, a description or a schema.
        update_option(AgentAccess::OPTION, hash('sha256', 'the tools of an older release'));

        self::assertSame(AgentAccess::TOOLS_CHANGED, $access->state());
        self::assertFalse($access->enabled());
        self::assertSame([], self::registered($access));

        // Turning it on again opts in to the tools as they are now.
        $access->consent();
        self::assertSame(AgentAccess::ON, $access->state());
    }

    public function test_the_setting_without_an_opt_in_is_off(): void
    {
        self::store()->update(['agent' => ['enabled' => true]]);

        self::assertSame(AgentAccess::TOOLS_CHANGED, self::access()->state());
        self::assertFalse(self::access()->enabled());
    }

    public function test_the_filter_overrides_the_setting(): void
    {
        $access = self::access();
        $on = static fn (): bool => true;
        add_filter(AgentAccess::FILTER, $on);
        self::assertTrue($access->enabled());
        self::assertTrue($access->forced());
        self::assertCount(8, self::registered($access));
        remove_filter(AgentAccess::FILTER, $on);

        self::store()->update(['agent' => ['enabled' => true]]);
        $access->consent();
        $off = static fn (): bool => false;
        add_filter(AgentAccess::FILTER, $off);
        self::assertFalse($access->enabled());
        self::assertFalse($access->forced());
        self::assertSame([], self::registered($access));
        remove_filter(AgentAccess::FILTER, $off);

        self::assertNull($access->forced());
    }

    public function test_revoking_forgets_the_opt_in(): void
    {
        $access = self::access();
        self::store()->update(['agent' => ['enabled' => true]]);
        $access->consent();
        $access->revoke();

        self::assertFalse(get_option(AgentAccess::OPTION));
        self::assertFalse($access->enabled());
    }

    public function test_the_view_lists_the_tools_and_says_why_it_is_off(): void
    {
        $access = self::access();
        self::store()->update(['agent' => ['enabled' => true]]);
        update_option(AgentAccess::OPTION, 'stale');

        $view = $access->view();

        self::assertSame(AgentAccess::TOOLS_CHANGED, $view['state']);
        self::assertFalse($view['enabled']);
        self::assertNull($view['forced']);
        self::assertFalse($view['available'], 'the unit suite has no Abilities API');
        self::assertSame(array_keys(ToolCatalog::tools()), array_column($view['tools'], 'name'));
        self::assertSame('flux-importer/dry-run', $view['tools'][2]['ability']);
        self::assertNotSame('', $view['tools'][2]['label']);
    }

    public function test_the_catalog_hash_follows_every_part_of_a_tool(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', ToolCatalog::hash());
        self::assertSame(ToolCatalog::hash(), ToolCatalog::hash());
        self::assertNotSame(ToolCatalog::hash(), hash('sha256', (string) wp_json_encode([])));
    }

    private static function store(): SettingsStore
    {
        return new SettingsStore(new SettingsSchema(), []);
    }

    private static function access(): AgentAccess
    {
        return new AgentAccess(self::store());
    }

    /**
     * The abilities `Abilities` registers with `$access`, by name.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function registered(AgentAccess $access): array
    {
        $registered = [];
        $abilities = new Abilities(
            static fn (): AgentTools => self::fail('no tool runs'),
            $access,
            static function (string $name, array $args) use (&$registered): void {
                $registered[$name] = $args;
            },
            static function (string $slug, array $args) use (&$registered): void {
                $registered['category:' . $slug] = $args;
            },
        );
        $abilities->registerCategory();
        $abilities->registerAbilities();
        unset($registered['category:' . Abilities::CATEGORY]);

        return $registered;
    }
}
