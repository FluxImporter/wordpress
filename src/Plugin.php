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
        add_action('init', [$this, 'registerRemovedPostStatus'], 20);
        add_action('rest_api_init', [$this, 'registerRestRoutes']);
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

    private function registerCoreServices(): void
    {
        $version = defined('FLUX_IMPORTER_DB_VERSION') ? (int) FLUX_IMPORTER_DB_VERSION : 3;

        $this->container->set(
            Migrator::class,
            static fn (): Migrator => new Migrator(currentVersion: $version),
        );

        $this->container->set(
            RestController::class,
            static fn (Container $c): RestController => new RestController($c, []),
        );

        $this->container->set(
            SourceFactory::class,
            static fn (): SourceFactory => new SourceFactory(),
        );

        $this->container->set(
            SourceRegistry::class,
            static fn (): SourceRegistry => SourceRegistry::getInstance(),
        );
    }
}
