<?php

declare(strict_types=1);

namespace FluxImporter;

use FluxImporter\Api\RestController;
use FluxImporter\Core\Container;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Core\SourceRegistry;
use FluxImporter\Storage\Database\Migrator;

final class Plugin
{
    private static ?Plugin $instance = null;

    private readonly Container $container;

    private function __construct()
    {
        $this->container = new Container();
        $this->registerCoreServices();
    }

    public static function getInstance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function container(): Container
    {
        return $this->container;
    }

    public function boot(): void
    {
        add_action('plugins_loaded', [$this, 'upgradeSchema']);
        add_action('init', [$this, 'registerRemovedPostStatus'], 20);
        add_action('rest_api_init', [$this, 'registerRestRoutes']);
        add_action('admin_menu', [$this, 'registerAdminMenu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets']);
    }

    /**
     * Brings the schema up to date on an in-place plugin update.
     *
     * WordPress fires the activation hook on activate, not on update, so a site that
     * updated from an older release would otherwise keep the old tables while the
     * repository writes to columns added since. Migrator::run() is a no-op once the
     * stored version matches, so this costs one option read per request.
     */
    public function upgradeSchema(): void
    {
        $this->container->get(Migrator::class)->run();
    }

    public function registerRemovedPostStatus(): void
    {
        register_post_status('removed', [
            'label'                     => __('Removed', 'flux-importer'),
            'public'                    => false,
            'internal'                  => true,
            'exclude_from_search'       => true,
            'show_in_admin_all_list'    => false,
            'show_in_admin_status_list' => false,
        ]);
    }

    public function registerRestRoutes(): void
    {
        $this->container->get(RestController::class)->registerEndpoints();
    }

    public function registerAdminMenu(): void
    {
        $this->container->get(\FluxImporter\Admin\MenuRegistrar::class)->register();
    }

    public function enqueueAdminAssets(string $hookSuffix): void
    {
        $this->container->get(\FluxImporter\Admin\AssetEnqueuer::class)->enqueue($hookSuffix);
    }

    private function registerCoreServices(): void
    {
        $version = defined('FLUX_IMPORTER_DB_VERSION') ? (int) FLUX_IMPORTER_DB_VERSION : 5;

        $this->container->set(
            Migrator::class,
            static fn (): Migrator => new Migrator(currentVersion: $version),
        );

        $this->container->set(
            SourceFactory::class,
            static fn (): SourceFactory => new SourceFactory(),
        );

        $this->container->set(
            SourceRegistry::class,
            static fn (): SourceRegistry => SourceRegistry::getInstance(),
        );

        $this->container->set(
            \FluxImporter\Utils\FilesystemReader::class,
            static fn (): \FluxImporter\Utils\FilesystemReader => new \FluxImporter\Utils\FilesystemReader(),
        );
        $this->container->set(
            \FluxImporter\Detectors\JsonRecordDetector::class,
            static fn (): \FluxImporter\Detectors\JsonRecordDetector =>
                new \FluxImporter\Detectors\JsonRecordDetector(),
        );
        $this->container->set(
            \FluxImporter\Detectors\CsvRecordDetector::class,
            static fn (): \FluxImporter\Detectors\CsvRecordDetector => new \FluxImporter\Detectors\CsvRecordDetector(),
        );
        $this->container->set(
            \FluxImporter\Detectors\XmlRecordDetector::class,
            static fn (Container $c): \FluxImporter\Detectors\XmlRecordDetector =>
                new \FluxImporter\Detectors\XmlRecordDetector(
                    $c->get(\FluxImporter\Utils\FilesystemReader::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Detectors\FileRecordDetector::class,
            static fn (Container $c): \FluxImporter\Detectors\FileRecordDetector =>
                new \FluxImporter\Detectors\FileRecordDetector(
                    $c->get(\FluxImporter\Detectors\XmlRecordDetector::class),
                    $c->get(\FluxImporter\Detectors\JsonRecordDetector::class),
                    $c->get(\FluxImporter\Detectors\CsvRecordDetector::class),
                    $c->get(\FluxImporter\Utils\FilesystemReader::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Detectors\ApiRecordDetector::class,
            static fn (Container $c): \FluxImporter\Detectors\ApiRecordDetector =>
                new \FluxImporter\Detectors\ApiRecordDetector(
                    $c->get(\FluxImporter\Detectors\JsonRecordDetector::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Detectors\DetectorRegistry::class,
            static fn (): \FluxImporter\Detectors\DetectorRegistry =>
                \FluxImporter\Detectors\DetectorRegistry::getInstance(),
        );
        $this->container->set(
            \FluxImporter\Detectors\DetectorFactory::class,
            static fn (Container $c): \FluxImporter\Detectors\DetectorFactory =>
                new \FluxImporter\Detectors\DetectorFactory(
                    $c->get(\FluxImporter\Detectors\DetectorRegistry::class),
                    [
                        \FluxImporter\Detectors\ApiRecordDetector::class
                            => static fn () => $c->get(\FluxImporter\Detectors\ApiRecordDetector::class),
                        \FluxImporter\Detectors\XmlRecordDetector::class
                            => static fn () => $c->get(\FluxImporter\Detectors\XmlRecordDetector::class),
                        \FluxImporter\Detectors\CsvRecordDetector::class
                            => static fn () => $c->get(\FluxImporter\Detectors\CsvRecordDetector::class),
                        \FluxImporter\Detectors\FileRecordDetector::class
                            => static fn () => $c->get(\FluxImporter\Detectors\FileRecordDetector::class),
                    ],
                ),
        );

        /** @var \wpdb $wpdb */
        global $wpdb;
        $wpdbRef = $wpdb;
        $this->container->set(
            \FluxImporter\Storage\Repositories\ImporterRepository::class,
            static fn (): \FluxImporter\Storage\Repositories\ImporterRepository =>
                new \FluxImporter\Storage\Repositories\ImporterRepository($wpdbRef),
        );
        $this->container->set(
            \FluxImporter\Storage\Repositories\FileRepository::class,
            static fn (): \FluxImporter\Storage\Repositories\FileRepository =>
                new \FluxImporter\Storage\Repositories\FileRepository($wpdbRef),
        );
        $this->container->set(
            \FluxImporter\Storage\Repositories\LogRepository::class,
            static fn (): \FluxImporter\Storage\Repositories\LogRepository =>
                new \FluxImporter\Storage\Repositories\LogRepository($wpdbRef),
        );
        $this->container->set(
            \FluxImporter\Storage\FileResolver::class,
            static fn (Container $c): \FluxImporter\Storage\FileResolver =>
                new \FluxImporter\Storage\FileResolver(
                    $c->get(\FluxImporter\Storage\Repositories\FileRepository::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Services\RecordFilter::class,
            static fn (): \FluxImporter\Api\Services\RecordFilter =>
                new \FluxImporter\Api\Services\RecordFilter(),
        );
        $this->container->set(
            \FluxImporter\Core\ImporterValidator::class,
            static fn (Container $c): \FluxImporter\Core\ImporterValidator =>
                new \FluxImporter\Core\ImporterValidator(
                    $c->get(SourceFactory::class),
                    $c->get(SourceRegistry::class),
                ),
        );

        $this->container->set(
            \FluxImporter\Api\Endpoints\ImportersEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\ImportersEndpoint =>
                new \FluxImporter\Api\Endpoints\ImportersEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\ImporterRepository::class),
                    $c->get(\FluxImporter\Core\ImporterValidator::class),
                    $c->get(\FluxImporter\Storage\FileResolver::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\FileUploadEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\FileUploadEndpoint =>
                new \FluxImporter\Api\Endpoints\FileUploadEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\FileRepository::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\FileDeleteEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\FileDeleteEndpoint =>
                new \FluxImporter\Api\Endpoints\FileDeleteEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\FileRepository::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\DetectRecordPathEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\DetectRecordPathEndpoint =>
                new \FluxImporter\Api\Endpoints\DetectRecordPathEndpoint(
                    $c->get(\FluxImporter\Detectors\DetectorFactory::class),
                    $c->get(\FluxImporter\Storage\FileResolver::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint =>
                new \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint(
                    $c->get(SourceFactory::class),
                    $c->get(\FluxImporter\Storage\FileResolver::class),
                    $c->get(\FluxImporter\Api\Services\RecordFilter::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\FilterRecordsEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\FilterRecordsEndpoint =>
                new \FluxImporter\Api\Endpoints\FilterRecordsEndpoint(
                    $c->get(\FluxImporter\Api\Services\RecordFilter::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\TransformsEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\TransformsEndpoint =>
                new \FluxImporter\Api\Endpoints\TransformsEndpoint(
                    $c->get(\FluxImporter\Importer\MappingTransforms::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\PreviewMappingEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\PreviewMappingEndpoint =>
                new \FluxImporter\Api\Endpoints\PreviewMappingEndpoint(
                    $c->get(SourceFactory::class),
                    $c->get(\FluxImporter\Storage\FileResolver::class),
                    $c->get(\FluxImporter\Api\Services\RecordFilter::class),
                    new \FluxImporter\Importer\MappingPreviewer(
                        $c->get(\FluxImporter\Importer\MappingTransforms::class),
                    ),
                ),
        );

        $this->container->set(
            \FluxImporter\Queue\ChunkQueueFactory::class,
            static fn (Container $c): \FluxImporter\Queue\ChunkQueueFactory =>
                new \FluxImporter\Queue\ChunkQueueFactory($c->get(\FluxImporter\Settings\SettingsStore::class)),
        );
        $this->container->set(
            \FluxImporter\Queue\ChunkQueueInterface::class,
            static fn (Container $c): \FluxImporter\Queue\ChunkQueueInterface =>
                $c->get(\FluxImporter\Queue\ChunkQueueFactory::class)->create(),
        );
        $this->container->set(
            \FluxImporter\Importer\ImportBudget::class,
            static fn (): \FluxImporter\Importer\ImportBudget =>
                new \FluxImporter\Importer\ImportBudget(),
        );
        $this->container->set(
            \FluxImporter\Importer\MappingTransforms::class,
            static fn (): \FluxImporter\Importer\MappingTransforms =>
                new \FluxImporter\Importer\MappingTransforms(),
        );
        $this->container->set(
            \FluxImporter\Destination\PostDestination::class,
            static fn (): \FluxImporter\Destination\PostDestination =>
                new \FluxImporter\Destination\PostDestination(),
        );
        $this->container->set(
            \FluxImporter\Destination\UserDestination::class,
            static fn (): \FluxImporter\Destination\UserDestination =>
                new \FluxImporter\Destination\UserDestination(),
        );
        $this->container->set(
            \FluxImporter\Destination\TermDestination::class,
            static fn (): \FluxImporter\Destination\TermDestination =>
                new \FluxImporter\Destination\TermDestination(),
        );
        $this->container->set(
            \FluxImporter\Destination\DestinationRegistry::class,
            static fn (): \FluxImporter\Destination\DestinationRegistry =>
                \FluxImporter\Destination\DestinationRegistry::getInstance(),
        );
        $this->container->set(
            \FluxImporter\Destination\DestinationFactory::class,
            static fn (Container $c): \FluxImporter\Destination\DestinationFactory =>
                new \FluxImporter\Destination\DestinationFactory(
                    $c->get(\FluxImporter\Destination\DestinationRegistry::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Importer\ImportEngine::class,
            static fn (Container $c): \FluxImporter\Importer\ImportEngine =>
                new \FluxImporter\Importer\ImportEngine(
                    $c->get(\FluxImporter\Importer\MappingTransforms::class),
                    $c->get(\FluxImporter\Destination\DestinationFactory::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Importer\ReconciliationService::class,
            static fn (): \FluxImporter\Importer\ReconciliationService =>
                new \FluxImporter\Importer\ReconciliationService(),
        );
        $this->container->set(
            \FluxImporter\Importer\ChunkedProcessor::class,
            static fn (Container $c): \FluxImporter\Importer\ChunkedProcessor =>
                new \FluxImporter\Importer\ChunkedProcessor(
                    $c->get(\FluxImporter\Queue\ChunkQueueInterface::class),
                    $c->get(\FluxImporter\Importer\ImportEngine::class),
                    $c->get(\FluxImporter\Importer\ImportBudget::class),
                ),
        );

        $this->container->set(
            \FluxImporter\Api\Endpoints\PrepareImportEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\PrepareImportEndpoint =>
                new \FluxImporter\Api\Endpoints\PrepareImportEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\ImporterRepository::class),
                    $c->get(\FluxImporter\Storage\Repositories\LogRepository::class),
                    $c->get(SourceFactory::class),
                    $c->get(\FluxImporter\Storage\FileResolver::class),
                    $c->get(\FluxImporter\Core\ImporterValidator::class),
                    $c->get(\FluxImporter\Api\Services\RecordFilter::class),
                    $c->get(\FluxImporter\Importer\ReconciliationService::class),
                    $c->get(\FluxImporter\Queue\ChunkQueueInterface::class),
                    $c->get(\FluxImporter\Settings\SettingsStore::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\ProcessImportEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\ProcessImportEndpoint =>
                new \FluxImporter\Api\Endpoints\ProcessImportEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\ImporterRepository::class),
                    $c->get(\FluxImporter\Storage\Repositories\LogRepository::class),
                    $c->get(\FluxImporter\Importer\ChunkedProcessor::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\ImportControlEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\ImportControlEndpoint =>
                new \FluxImporter\Api\Endpoints\ImportControlEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\LogRepository::class),
                    $c->get(\FluxImporter\Queue\ChunkQueueInterface::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\ImportStatusEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\ImportStatusEndpoint =>
                new \FluxImporter\Api\Endpoints\ImportStatusEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\LogRepository::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\ActiveRunEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\ActiveRunEndpoint =>
                new \FluxImporter\Api\Endpoints\ActiveRunEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\ImporterRepository::class),
                    $c->get(\FluxImporter\Storage\Repositories\LogRepository::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\DestinationEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\DestinationEndpoint =>
                new \FluxImporter\Api\Endpoints\DestinationEndpoint(
                    $c->get(\FluxImporter\Destination\DestinationRegistry::class),
                    $c->get(\FluxImporter\Destination\DestinationFields::class),
                ),
        );

        $this->container->set(
            \FluxImporter\Settings\SettingsSchema::class,
            static fn (): \FluxImporter\Settings\SettingsSchema => new \FluxImporter\Settings\SettingsSchema(),
        );
        $this->container->set(
            \FluxImporter\Settings\SettingsStore::class,
            static fn (Container $c): \FluxImporter\Settings\SettingsStore =>
                new \FluxImporter\Settings\SettingsStore($c->get(\FluxImporter\Settings\SettingsSchema::class)),
        );
        $this->container->set(
            \FluxImporter\Settings\SettingsValidator::class,
            static fn (Container $c): \FluxImporter\Settings\SettingsValidator =>
                new \FluxImporter\Settings\SettingsValidator(
                    $c->get(\FluxImporter\Settings\SettingsSchema::class),
                    $c->get(\FluxImporter\Settings\SettingsStore::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\SettingsEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\SettingsEndpoint =>
                new \FluxImporter\Api\Endpoints\SettingsEndpoint(
                    $c->get(\FluxImporter\Settings\SettingsSchema::class),
                    $c->get(\FluxImporter\Settings\SettingsStore::class),
                    $c->get(\FluxImporter\Settings\SettingsValidator::class),
                ),
        );

        $this->container->set(
            \FluxImporter\Ai\ProviderRegistry::class,
            static fn (): \FluxImporter\Ai\ProviderRegistry => new \FluxImporter\Ai\ProviderRegistry(),
        );
        $this->container->set(
            \FluxImporter\Destination\DestinationFields::class,
            static fn (): \FluxImporter\Destination\DestinationFields =>
                new \FluxImporter\Destination\DestinationFields(),
        );
        $this->container->set(
            \FluxImporter\Ai\AiClientFactory::class,
            static fn (Container $c): \FluxImporter\Ai\AiClientFactory =>
                new \FluxImporter\Ai\AiClientFactory(
                    $c->get(\FluxImporter\Settings\SettingsStore::class),
                    $c->get(\FluxImporter\Ai\ProviderRegistry::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Ai\FieldMappingSuggester::class,
            static fn (Container $c): \FluxImporter\Ai\FieldMappingSuggester =>
                new \FluxImporter\Ai\FieldMappingSuggester(
                    $c->get(\FluxImporter\Importer\MappingTransforms::class),
                    $c->get(\FluxImporter\Destination\DestinationFields::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Ai\SetupDetector::class,
            static fn (Container $c): \FluxImporter\Ai\SetupDetector =>
                new \FluxImporter\Ai\SetupDetector($c->get(\FluxImporter\Destination\DestinationFields::class)),
        );
        $this->container->set(
            \FluxImporter\Importer\SourceFieldPaths::class,
            static fn (): \FluxImporter\Importer\SourceFieldPaths => new \FluxImporter\Importer\SourceFieldPaths(),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\AiEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\AiEndpoint =>
                new \FluxImporter\Api\Endpoints\AiEndpoint(
                    $c->get(\FluxImporter\Ai\ProviderRegistry::class),
                    $c->get(\FluxImporter\Ai\AiClientFactory::class),
                    $c->get(\FluxImporter\Ai\FieldMappingSuggester::class),
                    $c->get(\FluxImporter\Settings\SettingsStore::class),
                    $c->get(SourceFactory::class),
                    $c->get(\FluxImporter\Storage\FileResolver::class),
                    $c->get(\FluxImporter\Ai\SetupDetector::class),
                    $c->get(\FluxImporter\Importer\SourceFieldPaths::class),
                ),
        );

        $endpoints = [
            \FluxImporter\Api\Endpoints\ImportersEndpoint::class,
            \FluxImporter\Api\Endpoints\FileUploadEndpoint::class,
            \FluxImporter\Api\Endpoints\FileDeleteEndpoint::class,
            \FluxImporter\Api\Endpoints\DetectRecordPathEndpoint::class,
            \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint::class,
            \FluxImporter\Api\Endpoints\FilterRecordsEndpoint::class,
            \FluxImporter\Api\Endpoints\TransformsEndpoint::class,
            \FluxImporter\Api\Endpoints\PreviewMappingEndpoint::class,
            \FluxImporter\Api\Endpoints\PrepareImportEndpoint::class,
            \FluxImporter\Api\Endpoints\ProcessImportEndpoint::class,
            \FluxImporter\Api\Endpoints\ImportControlEndpoint::class,
            \FluxImporter\Api\Endpoints\ImportStatusEndpoint::class,
            \FluxImporter\Api\Endpoints\ActiveRunEndpoint::class,
            \FluxImporter\Api\Endpoints\DestinationEndpoint::class,
            \FluxImporter\Api\Endpoints\SettingsEndpoint::class,
            \FluxImporter\Api\Endpoints\AiEndpoint::class,
        ];
        $this->container->set(
            RestController::class,
            static fn (Container $c): RestController => new RestController($c, $endpoints),
        );

        $this->container->set(
            \FluxImporter\Admin\ImportsPageController::class,
            static fn (): \FluxImporter\Admin\ImportsPageController
                => new \FluxImporter\Admin\ImportsPageController(),
        );
        $this->container->set(
            \FluxImporter\Admin\CreateImportPageController::class,
            static fn (): \FluxImporter\Admin\CreateImportPageController
                => new \FluxImporter\Admin\CreateImportPageController(),
        );
        $this->container->set(
            \FluxImporter\Admin\RunImportPageController::class,
            static fn (): \FluxImporter\Admin\RunImportPageController
                => new \FluxImporter\Admin\RunImportPageController(),
        );
        $this->container->set(
            \FluxImporter\Admin\EditImportPageController::class,
            static fn (): \FluxImporter\Admin\EditImportPageController
                => new \FluxImporter\Admin\EditImportPageController(),
        );
        $this->container->set(
            \FluxImporter\Admin\SettingsPageController::class,
            static fn (): \FluxImporter\Admin\SettingsPageController =>
                new \FluxImporter\Admin\SettingsPageController(),
        );
        $this->container->set(
            \FluxImporter\Admin\MenuRegistrar::class,
            static fn (Container $c): \FluxImporter\Admin\MenuRegistrar =>
                new \FluxImporter\Admin\MenuRegistrar(
                    $c->get(\FluxImporter\Admin\ImportsPageController::class),
                    $c->get(\FluxImporter\Admin\CreateImportPageController::class),
                    $c->get(\FluxImporter\Admin\RunImportPageController::class),
                    $c->get(\FluxImporter\Admin\EditImportPageController::class),
                    $c->get(\FluxImporter\Admin\SettingsPageController::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Admin\AssetEnqueuer::class,
            static fn (Container $c): \FluxImporter\Admin\AssetEnqueuer => new \FluxImporter\Admin\AssetEnqueuer(
                buildDir: defined('FLUX_IMPORTER_BUILD_DIR') ? FLUX_IMPORTER_BUILD_DIR : __DIR__ . '/../build/',
                buildUrl: defined('FLUX_IMPORTER_BUILD_URL') ? FLUX_IMPORTER_BUILD_URL : '',
                settings: $c->get(\FluxImporter\Settings\SettingsStore::class),
            ),
        );
    }
}
