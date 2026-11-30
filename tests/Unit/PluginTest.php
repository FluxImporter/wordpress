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
        global $wpdb;
        $wpdb = new \wpdb();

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

    public function test_container_resolves_slice_b2_services(): void
    {
        $c = Plugin::getInstance()->container();

        self::assertInstanceOf(
            \FluxImporter\Storage\Repositories\ImporterRepository::class,
            $c->get(\FluxImporter\Storage\Repositories\ImporterRepository::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Storage\Repositories\FileRepository::class,
            $c->get(\FluxImporter\Storage\Repositories\FileRepository::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Storage\Repositories\LogRepository::class,
            $c->get(\FluxImporter\Storage\Repositories\LogRepository::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Storage\FileResolver::class,
            $c->get(\FluxImporter\Storage\FileResolver::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Core\ImporterValidator::class,
            $c->get(\FluxImporter\Core\ImporterValidator::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Detectors\DetectorRegistry::class,
            $c->get(\FluxImporter\Detectors\DetectorRegistry::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Detectors\DetectorFactory::class,
            $c->get(\FluxImporter\Detectors\DetectorFactory::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\ImportersEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\ImportersEndpoint::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\FileUploadEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\FileUploadEndpoint::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\FileDeleteEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\FileDeleteEndpoint::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\DetectRecordPathEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\DetectRecordPathEndpoint::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\PreviewRecordsEndpoint::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Services\RecordFilter::class,
            $c->get(\FluxImporter\Api\Services\RecordFilter::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\FilterRecordsEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\FilterRecordsEndpoint::class)
        );
    }

    public function test_container_resolves_slice_d_services(): void
    {
        $c = Plugin::getInstance()->container();

        self::assertInstanceOf(
            \FluxImporter\Queue\ChunkQueueFactory::class,
            $c->get(\FluxImporter\Queue\ChunkQueueFactory::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Queue\ChunkQueueInterface::class,
            $c->get(\FluxImporter\Queue\ChunkQueueInterface::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Importer\ImportBudget::class,
            $c->get(\FluxImporter\Importer\ImportBudget::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Importer\MappingTransforms::class,
            $c->get(\FluxImporter\Importer\MappingTransforms::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Destination\PostDestination::class,
            $c->get(\FluxImporter\Destination\PostDestination::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Importer\ImportEngine::class,
            $c->get(\FluxImporter\Importer\ImportEngine::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Importer\ReconciliationService::class,
            $c->get(\FluxImporter\Importer\ReconciliationService::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Importer\ChunkedProcessor::class,
            $c->get(\FluxImporter\Importer\ChunkedProcessor::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\PrepareImportEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\PrepareImportEndpoint::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\ProcessImportEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\ProcessImportEndpoint::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\ImportControlEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\ImportControlEndpoint::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\ImportStatusEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\ImportStatusEndpoint::class)
        );
    }

    public function test_container_resolves_slice_e_services(): void
    {
        $container = \FluxImporter\Plugin::getInstance()->container();

        self::assertInstanceOf(
            \FluxImporter\Destination\DestinationRegistry::class,
            $container->get(\FluxImporter\Destination\DestinationRegistry::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Destination\DestinationFactory::class,
            $container->get(\FluxImporter\Destination\DestinationFactory::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Destination\UserDestination::class,
            $container->get(\FluxImporter\Destination\UserDestination::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Destination\TermDestination::class,
            $container->get(\FluxImporter\Destination\TermDestination::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\DestinationEndpoint::class,
            $container->get(\FluxImporter\Api\Endpoints\DestinationEndpoint::class),
        );
    }

    public function test_container_resolves_slice_f_admin_services(): void
    {
        $container = \FluxImporter\Plugin::getInstance()->container();

        self::assertInstanceOf(
            \FluxImporter\Admin\MenuRegistrar::class,
            $container->get(\FluxImporter\Admin\MenuRegistrar::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Admin\AssetEnqueuer::class,
            $container->get(\FluxImporter\Admin\AssetEnqueuer::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Admin\ImportsPageController::class,
            $container->get(\FluxImporter\Admin\ImportsPageController::class),
        );
    }

    public function test_boot_wires_admin_menu_and_admin_enqueue_scripts(): void
    {
        $GLOBALS['wp_test_calls'] = [];

        Plugin::getInstance()->boot();

        $actions = array_column($GLOBALS['wp_test_calls']['add_action'] ?? [], 'hook');
        self::assertContains('admin_menu', $actions);
        self::assertContains('admin_enqueue_scripts', $actions);
    }

    public function test_container_resolves_create_import_page_controller(): void
    {
        $container = \FluxImporter\Plugin::getInstance()->container();
        self::assertInstanceOf(
            \FluxImporter\Admin\CreateImportPageController::class,
            $container->get(\FluxImporter\Admin\CreateImportPageController::class),
        );
    }

    public function test_container_provides_the_edit_page_controller(): void
    {
        $c = Plugin::getInstance()->container();

        self::assertInstanceOf(
            \FluxImporter\Admin\EditImportPageController::class,
            $c->get(\FluxImporter\Admin\EditImportPageController::class),
        );
    }

    public function test_boot_upgrades_the_schema_on_plugins_loaded(): void
    {
        // Activation hooks do not fire on an in-place plugin update, so a site left at
        // an older schema would INSERT into columns that do not exist yet.
        $GLOBALS['wp_test_options']['flux_importer_db_version'] = 4;
        Plugin::getInstance()->boot();

        $callback = null;
        foreach ($GLOBALS['wp_test_calls']['add_action'] as $call) {
            if ('plugins_loaded' === $call['hook']) {
                $callback = $call['callback'];
                break;
            }
        }
        self::assertNotNull($callback, 'boot() must hook plugins_loaded');

        ($callback)();

        self::assertArrayHasKey('dbDelta', $GLOBALS['wp_test_calls']);
        self::assertSame(5, $GLOBALS['wp_test_options']['flux_importer_db_version']);
    }

    public function test_schema_upgrade_is_a_noop_when_already_current(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_db_version'] = 5;
        Plugin::getInstance()->boot();

        foreach ($GLOBALS['wp_test_calls']['add_action'] as $call) {
            if ('plugins_loaded' === $call['hook']) {
                ($call['callback'])();
            }
        }

        self::assertArrayNotHasKey('dbDelta', $GLOBALS['wp_test_calls']);
    }

    public function test_container_resolves_slice_o_settings_services(): void
    {
        $c = Plugin::getInstance()->container();

        self::assertInstanceOf(
            \FluxImporter\Settings\SettingsSchema::class,
            $c->get(\FluxImporter\Settings\SettingsSchema::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Settings\SettingsStore::class,
            $c->get(\FluxImporter\Settings\SettingsStore::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Settings\SettingsValidator::class,
            $c->get(\FluxImporter\Settings\SettingsValidator::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\SettingsEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\SettingsEndpoint::class),
        );
    }

    public function test_rest_controller_registers_the_settings_routes(): void
    {
        $GLOBALS['wp_test_calls'] = [];

        Plugin::getInstance()->container()->get(RestController::class)->registerEndpoints();

        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/settings', $routes);
        self::assertContains('/settings/reset', $routes);
    }

    public function test_container_provides_the_settings_page_controller(): void
    {
        $c = Plugin::getInstance()->container();

        self::assertInstanceOf(
            \FluxImporter\Admin\SettingsPageController::class,
            $c->get(\FluxImporter\Admin\SettingsPageController::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Admin\MenuRegistrar::class,
            $c->get(\FluxImporter\Admin\MenuRegistrar::class),
        );
    }

    public function test_container_resolves_slice_p_and_slice_q_ai_services(): void
    {
        $c = Plugin::getInstance()->container();

        self::assertInstanceOf(\FluxImporter\Ai\ProviderRegistry::class, $c->get(\FluxImporter\Ai\ProviderRegistry::class));
        self::assertInstanceOf(\FluxImporter\Ai\AiClientFactory::class, $c->get(\FluxImporter\Ai\AiClientFactory::class));
        self::assertInstanceOf(
            \FluxImporter\Ai\FieldMappingSuggester::class,
            $c->get(\FluxImporter\Ai\FieldMappingSuggester::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Destination\DestinationFields::class,
            $c->get(\FluxImporter\Destination\DestinationFields::class),
        );
        self::assertInstanceOf(\FluxImporter\Ai\SetupDetector::class, $c->get(\FluxImporter\Ai\SetupDetector::class));
        self::assertInstanceOf(
            \FluxImporter\Importer\SourceFieldPaths::class,
            $c->get(\FluxImporter\Importer\SourceFieldPaths::class),
        );
        self::assertInstanceOf(\FluxImporter\Api\Endpoints\AiEndpoint::class, $c->get(\FluxImporter\Api\Endpoints\AiEndpoint::class));
        self::assertInstanceOf(\FluxImporter\Admin\AssetEnqueuer::class, $c->get(\FluxImporter\Admin\AssetEnqueuer::class));
    }

    public function test_rest_controller_registers_the_ai_routes(): void
    {
        $GLOBALS['wp_test_calls'] = [];

        Plugin::getInstance()->container()->get(RestController::class)->registerEndpoints();

        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/ai/providers', $routes);
        self::assertContains('/ai/suggest-mappings', $routes);
        self::assertContains('/settings/ai/test', $routes);
        self::assertContains('/ai/detect-setup', $routes);
    }
}
