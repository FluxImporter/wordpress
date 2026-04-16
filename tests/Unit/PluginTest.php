<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit;

use FluxImporter\Api\RestController;
use FluxImporter\Core\Container;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Core\SourceRegistry;
use FluxImporter\Plugin;
use FluxImporter\Storage\Database\Migrator;
use PHPUnit\Framework\TestCase;

final class PluginTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public function get_charset_collate(): string
            {
                return '';
            }
        };

        // Reset singleton between tests.
        $ref = new \ReflectionProperty(Plugin::class, 'instance');
        $ref->setValue(null, null);
    }

    public function test_get_instance_returns_same_object(): void
    {
        self::assertSame(Plugin::getInstance(), Plugin::getInstance());
    }

    public function test_boot_registers_init_and_rest_api_hooks(): void
    {
        Plugin::getInstance()->boot();

        $actions = array_column($GLOBALS['wp_test_calls']['add_action'] ?? [], 'hook');
        self::assertContains('init', $actions);
        self::assertContains('rest_api_init', $actions);
    }

    public function test_boot_registers_removed_post_status_on_init(): void
    {
        Plugin::getInstance()->boot();

        $initHook = null;
        foreach ($GLOBALS['wp_test_calls']['add_action'] as $call) {
            if ('init' === $call['hook'] && 20 === $call['priority']) {
                $initHook = $call['callback'];
                break;
            }
        }

        self::assertNotNull($initHook);
        ($initHook)();

        $statuses = array_column($GLOBALS['wp_test_calls']['register_post_status'] ?? [], 'status');
        self::assertContains('removed', $statuses);
    }

    public function test_container_exposes_core_services(): void
    {
        $plugin = Plugin::getInstance();
        $plugin->boot();

        self::assertInstanceOf(Container::class, $plugin->container());
        self::assertInstanceOf(Migrator::class, $plugin->container()->get(Migrator::class));
        self::assertInstanceOf(RestController::class, $plugin->container()->get(RestController::class));
        self::assertInstanceOf(SourceFactory::class, $plugin->container()->get(SourceFactory::class));
        self::assertInstanceOf(SourceRegistry::class, $plugin->container()->get(SourceRegistry::class));
    }
}
