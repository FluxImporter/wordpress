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

    public function test_boot_registers_the_rest_api_hook(): void
    {
        Plugin::getInstance()->boot();

        $actions = array_column($GLOBALS['wp_test_calls']['add_action'] ?? [], 'hook');
        self::assertContains('rest_api_init', $actions);
    }

    public function test_boot_no_longer_registers_the_removed_post_status(): void
    {
        // Reconciliation and its `removed` status are gone (spec S14).
        Plugin::getInstance()->boot();

        foreach ($GLOBALS['wp_test_calls']['add_action'] as $call) {
            if ('init' === $call['hook']) {
                ($call['callback'])();
            }
        }

        self::assertArrayNotHasKey('register_post_status', $GLOBALS['wp_test_calls']);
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
            \FluxImporter\Storage\Repositories\TemplateRepository::class,
            $c->get(\FluxImporter\Storage\Repositories\TemplateRepository::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Storage\Repositories\FileRepository::class,
            $c->get(\FluxImporter\Storage\Repositories\FileRepository::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Storage\FileResolver::class,
            $c->get(\FluxImporter\Storage\FileResolver::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Template\TemplateValidator::class,
            $c->get(\FluxImporter\Template\TemplateValidator::class)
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
            \FluxImporter\Api\Endpoints\TemplatesEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\TemplatesEndpoint::class)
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
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\LayoutsEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\LayoutsEndpoint::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\OwnersEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\OwnersEndpoint::class)
        );
    }

    public function test_container_resolves_slice_d_services(): void
    {
        $c = Plugin::getInstance()->container();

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
            \FluxImporter\Jobs\JobRunner::class,
            $c->get(\FluxImporter\Jobs\JobRunner::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Cli\ImportCommand::class,
            $c->get(\FluxImporter\Cli\ImportCommand::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Jobs\JobRepository::class,
            $c->get(\FluxImporter\Jobs\JobRepository::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Jobs\RecordRepository::class,
            $c->get(\FluxImporter\Jobs\RecordRepository::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\JobsEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\JobsEndpoint::class)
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

    public function test_boot_wires_the_import_info_on_posts(): void
    {
        $GLOBALS['wp_test_calls'] = [];

        Plugin::getInstance()->boot();

        $wired = array_filter(
            $GLOBALS['wp_test_calls']['add_action'] ?? [],
            static fn (array $call): bool => 'admin_init' === $call['hook'],
        );
        self::assertNotEmpty($wired);
        $container = Plugin::getInstance()->container();
        self::assertInstanceOf(
            \FluxImporter\Admin\ImportMetaBox::class,
            $container->get(\FluxImporter\Admin\ImportMetaBox::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Admin\ImportListColumn::class,
            $container->get(\FluxImporter\Admin\ImportListColumn::class),
        );
    }

    public function test_boot_upgrades_the_schema_on_plugins_loaded(): void
    {
        // Activation hooks do not fire on an in-place plugin update, so a site left at
        // an older schema would INSERT into columns that do not exist yet.
        $GLOBALS['wp_test_options']['flux_importer_db_version'] = 5;
        $GLOBALS['wpdb'] = new \wpdb();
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
        self::assertSame(10, $GLOBALS['wp_test_options']['flux_importer_db_version']);
    }

    public function test_schema_upgrade_is_a_noop_when_already_current(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_db_version'] = 10;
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

    public function test_rest_controller_registers_the_template_and_job_routes(): void
    {
        $GLOBALS['wp_test_calls'] = [];

        Plugin::getInstance()->container()->get(RestController::class)->registerEndpoints();

        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/templates', $routes);
        self::assertContains('/templates/(?P<id>[A-Za-z0-9-]+)', $routes);
        self::assertContains('/jobs', $routes);
        self::assertContains('/jobs/(?P<id>\\d+)', $routes);
        self::assertContains('/jobs/(?P<id>\\d+)/run', $routes);
        self::assertContains('/sources', $routes);
        self::assertContains('/sources/(?P<id>[A-Za-z0-9-]+)', $routes);
        self::assertContains('/sources/(?P<id>[A-Za-z0-9-]+)/fetch', $routes);
        self::assertContains('/credentials', $routes);
        self::assertContains('/credentials/(?P<name>[^/]+)', $routes);
        self::assertNotContains('/importers', $routes);
        self::assertNotContains('/import/prepare/(?P<id>[a-z0-9-]+)', $routes);
    }
}
