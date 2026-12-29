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
        add_action('rest_api_init', [$this, 'registerRestRoutes']);
        add_action('admin_menu', [$this, 'registerAdminMenu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets']);
        add_action('admin_notices', [$this, 'migrationNotice']);
        // WordPress Task 31: the import meta box and the Last import column, built only on admin requests.
        add_action('admin_init', [$this, 'registerPostImportInfo'], 0);
        // Wave 5: the OAuth callback, `admin-post.php?action=flux_importer_oauth`, for a signed-in user only.
        add_action('admin_post_' . \FluxImporter\Security\OAuthStart::ACTION, [$this, 'oauthCallback']);
        if (defined('WP_CLI') && WP_CLI && class_exists(\WP_CLI::class)) {
            \WP_CLI::add_command('flux-importer import', $this->container->get(\FluxImporter\Cli\ImportCommand::class));
            \WP_CLI::add_command('flux-importer fetch', $this->container->get(\FluxImporter\Cli\FetchCommand::class));
            \WP_CLI::add_command(
                'flux-importer cron-token',
                $this->container->get(\FluxImporter\Cli\CronTokenCommand::class),
            );
            // Parity slice 14: the agent tools.
            \WP_CLI::add_command('flux-importer agent', $this->container->get(\FluxImporter\Cli\AgentCommand::class));
        }
        // Parity slice 14: the agent tools as abilities, where the Abilities API exists (WordPress 6.9+).
        $this->container->get(\FluxImporter\Agent\Abilities::class)->hook();
        // The interval is Scheduler::INTERVAL_SECONDS, 300.
        add_filter('cron_schedules', [self::class, 'cronSchedules']); // phpcs:ignore WordPress.WP.CronInterval
        add_action(\FluxImporter\Schedules\Scheduler::HOOK, [$this, 'tick']);
        add_action('init', [self::class, 'scheduleTick']);
        // Parity slice 15 (review I3): a child's link lookup key follows its link, whatever writes it.
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, [\FluxImporter\Jobs\Owner::class, 'metaChanged'], 10, 3);
        }
        // A rollback keeps the imported users who have signed in (WordPress Ruling 30).
        add_action('wp_login', [self::class, 'signedIn'], 10, 2);
        add_action('after_password_reset', [\FluxImporter\Jobs\Revert::class, 'signedIn']);
        // WordPress Task 27, fix round 1: a scheduled job that ends outside its schedule's launch is told too.
        add_action(\FluxImporter\Jobs\Hooks::JOB_FINISHED, [$this, 'runEnded'], 10, 2);
        // WordPress Task 32: sites added to and deleted from a network.
        if (is_multisite()) {
            $this->container->get(\FluxImporter\Multisite\SiteLifecycle::class)->register();
        }
    }

    /**
     * `flux_importer/job_finished`: tells a schedule's recipients about its job's run that ended outside the
     * schedule's launch (`Notifier::runEnded`).
     *
     * @param int                  $jobId   The job whose run ended.
     * @param array<string, mixed> $summary The hook's summary of the job.
     */
    public function runEnded(int $jobId, array $summary): void
    {
        $this->container->get(\FluxImporter\Notifications\Notifier::class)->runEnded($jobId, $summary);
    }

    /**
     * `wp_login`: notes an imported user's sign-in for the rollback (`Revert::SIGNED_IN`).
     */
    public static function signedIn(string $login, mixed $user): void
    {
        unset($login);
        \FluxImporter\Jobs\Revert::signedIn($user);
    }

    /**
     * Adds the tick's five-minute recurrence (slice 4, spec C6).
     *
     * @param  array<string, array{interval: int, display: string}> $schedules
     * @return array<string, array{interval: int, display: string}>
     */
    public static function cronSchedules(array $schedules): array
    {
        $schedules[\FluxImporter\Schedules\Scheduler::INTERVAL] = [
            'interval' => \FluxImporter\Schedules\Scheduler::INTERVAL_SECONDS,
            'display'  => __('Every five minutes (Flux Importer)', 'flux-importer'),
        ];

        return $schedules;
    }

    /**
     * Schedules the recurring tick when it is missing (spec C19): activation adds it, and this puts it back.
     */
    public static function scheduleTick(): void
    {
        if (false === wp_next_scheduled(\FluxImporter\Schedules\Scheduler::HOOK)) {
            wp_schedule_event(
                time(),
                \FluxImporter\Schedules\Scheduler::INTERVAL,
                \FluxImporter\Schedules\Scheduler::HOOK,
            );
        }
    }

    /**
     * `flux_importer_tick`: one tick of the schedules (slice 4).
     */
    public function tick(): void
    {
        $this->container->get(\FluxImporter\Schedules\Scheduler::class)->tick();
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

    /**
     * Says why the last database update stopped (Migrator::FAILURE_OPTION), on every admin screen, to those who can
     * act on it, until an attempt succeeds. Each request tries again. It can be dismissed (wordpress.org's rule for
     * notices); being an error that needs action, it comes back on the next screen while the update still fails.
     */
    public function migrationNotice(): void
    {
        $failure = get_option(Migrator::FAILURE_OPTION);
        if (! is_array($failure) || ! current_user_can('manage_options')) {
            return;
        }
        printf(
            '<div class="notice notice-error is-dismissible"><p>%s</p></div>',
            esc_html(sprintf(
                /* translators: %s: why the update stopped. */
                __('Flux Importer could not finish updating its database and will try again: %s', 'flux-importer'),
                (string) ($failure['message'] ?? ''),
            )),
        );
    }

    /**
     * `admin_init`, first: the import meta box and its re-import action, and the Last import column.
     */
    public function registerPostImportInfo(): void
    {
        $this->container->get(\FluxImporter\Admin\ImportMetaBox::class)->register();
        $this->container->get(\FluxImporter\Admin\ImportListColumn::class)->hook();
    }

    /**
     * `admin_post_flux_importer_oauth` (connectors.md §10.3): built only when a provider calls back.
     */
    public function oauthCallback(): void
    {
        $this->container->get(\FluxImporter\Security\OAuthCallback::class)->handle();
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

    /**
     * The admin theme's version for the browser's cache: the plugin's version and the stylesheet's modification time,
     * so a changed `theme.css` is never served from an old cache entry, in development as in a release.
     */
    private static function themeVersion(): string
    {
        $version = defined('FLUX_IMPORTER_VERSION') ? (string) FLUX_IMPORTER_VERSION : '';
        $file = defined('FLUX_IMPORTER_PLUGIN_DIR') ? FLUX_IMPORTER_PLUGIN_DIR . 'assets/admin/css/theme.css' : '';
        $changed = '' !== $file && is_file($file) ? filemtime($file) : false;

        return false === $changed ? $version : ltrim($version . '.' . $changed, '.');
    }

    private function registerCoreServices(): void
    {
        $version = defined('FLUX_IMPORTER_DB_VERSION') ? (int) FLUX_IMPORTER_DB_VERSION : 10;

        $this->container->set(
            Migrator::class,
            static fn (): Migrator => new Migrator(currentVersion: $version),
        );

        $this->container->set(
            \FluxImporter\Multisite\SiteLifecycle::class,
            static fn (Container $c): \FluxImporter\Multisite\SiteLifecycle =>
                \FluxImporter\Multisite\SiteLifecycle::forPlugin($c->get(Migrator::class)),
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
            \FluxImporter\Storage\Repositories\FileRepository::class,
            static fn (): \FluxImporter\Storage\Repositories\FileRepository =>
                new \FluxImporter\Storage\Repositories\FileRepository($wpdbRef),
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
                    $c->get(\FluxImporter\Agent\AgentAccess::class),
                ),
        );

        $this->container->set(
            \FluxImporter\Ai\CoreAi::class,
            static fn (): \FluxImporter\Ai\CoreAi => new \FluxImporter\Ai\CoreAi(),
        );
        $this->container->set(
            \FluxImporter\Destination\DestinationFields::class,
            static fn (): \FluxImporter\Destination\DestinationFields =>
                new \FluxImporter\Destination\DestinationFields(),
        );
        $this->container->set(
            \FluxImporter\Ai\FieldMappingSuggester::class,
            static fn (Container $c): \FluxImporter\Ai\FieldMappingSuggester =>
                new \FluxImporter\Ai\FieldMappingSuggester(
                    $c->get(\FluxImporter\Ai\CoreAi::class),
                    new \FluxImporter\Ai\MappingProvider($c->get(\FluxImporter\Ai\CoreAi::class)),
                    new \FluxImporter\Ai\AiRateLimit($wpdbRef),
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
                    $c->get(\FluxImporter\Ai\CoreAi::class),
                    $c->get(\FluxImporter\Ai\FieldMappingSuggester::class),
                    $c->get(\FluxImporter\Settings\SettingsStore::class),
                    $c->get(SourceFactory::class),
                    $c->get(\FluxImporter\Storage\FileResolver::class),
                    $c->get(\FluxImporter\Ai\SetupDetector::class),
                    $c->get(\FluxImporter\Importer\SourceFieldPaths::class),
                    $c->get(\FluxImporter\Template\TemplateValidator::class),
                ),
        );

        $this->container->set(
            \FluxImporter\Storage\Repositories\TemplateRepository::class,
            static fn (): \FluxImporter\Storage\Repositories\TemplateRepository =>
                new \FluxImporter\Storage\Repositories\TemplateRepository($wpdbRef),
        );
        $this->container->set(
            \FluxImporter\Template\TemplateValidator::class,
            static fn (): \FluxImporter\Template\TemplateValidator => new \FluxImporter\Template\TemplateValidator(),
        );
        $this->container->set(
            \FluxImporter\Jobs\JobRepository::class,
            static fn (): \FluxImporter\Jobs\JobRepository => new \FluxImporter\Jobs\JobRepository($wpdbRef),
        );
        $this->container->set(
            \FluxImporter\Jobs\RecordRepository::class,
            static fn (): \FluxImporter\Jobs\RecordRepository => new \FluxImporter\Jobs\RecordRepository($wpdbRef),
        );
        $this->container->set(
            \FluxImporter\Jobs\Journal::class,
            static fn (): \FluxImporter\Jobs\Journal => new \FluxImporter\Jobs\Journal($wpdbRef),
        );
        $this->container->set(
            \FluxImporter\Jobs\JobRunner::class,
            static function (Container $c) use ($wpdbRef): \FluxImporter\Jobs\JobRunner {
                $terms = new \FluxImporter\Importer\TermResolver();
                $writer = new \FluxImporter\Importer\RecordWriter($terms);

                return new \FluxImporter\Jobs\JobRunner(
                    $c->get(\FluxImporter\Storage\Repositories\TemplateRepository::class),
                    $c->get(\FluxImporter\Jobs\JobRepository::class),
                    $c->get(\FluxImporter\Jobs\RecordRepository::class),
                    new \FluxImporter\Jobs\RecordPlanner($writer, $terms),
                    $writer,
                    new \FluxImporter\Template\TemplateEngine(),
                    new \FluxImporter\Sources\Readers\ReaderFactory(),
                    $c->get(\FluxImporter\Template\TemplateValidator::class),
                    $c->get(\FluxImporter\Storage\Repositories\FileRepository::class),
                    $c->get(\FluxImporter\Storage\Repositories\SourceRepository::class),
                    $c->get(\FluxImporter\Sources\StagedFiles::class),
                    new \FluxImporter\Schedules\OptionLock(
                        $wpdbRef,
                        null,
                        \FluxImporter\Jobs\JobRunner::LOCK_TTL_SECONDS,
                    ),
                    $c->get(\FluxImporter\Jobs\Journal::class),
                    new \FluxImporter\Jobs\Revert(
                        $writer,
                        $c->get(\FluxImporter\Jobs\Journal::class),
                        $c->get(\FluxImporter\Jobs\RecordRepository::class),
                    ),
                    null,
                    new \FluxImporter\Media\MediaImporter(
                        \FluxImporter\Security\UrlGuard::forSite(),
                        new \FluxImporter\Sources\Url\WpHttpTransport(),
                        $c->get(\FluxImporter\Jobs\Journal::class),
                    ),
                    null,
                    // Wave 3: a saved source's provider refreshes the job's expiring attachment links.
                    static fn (string $sourceId, int $made): \FluxImporter\Media\AttachmentRefresher => $c
                        ->get(\FluxImporter\Sources\Provider\FetchRunner::class)
                        ->refresher($sourceId, $made),
                    // Wave 7: a saved source's provider supplies the headers of downloads that need its credentials.
                    static fn (
                        string $sourceId,
                        \Closure $clock,
                        float $mediaDeadline,
                        float $stopAt
                    ): \FluxImporter\Media\DownloadAuthoriser => $c
                        ->get(\FluxImporter\Sources\Provider\FetchRunner::class)
                        ->authoriser($sourceId, $clock, $mediaDeadline, $stopAt),
                );
            },
        );
        $this->container->set(
            \FluxImporter\Jobs\Rollback::class,
            static fn (Container $c): \FluxImporter\Jobs\Rollback => new \FluxImporter\Jobs\Rollback(
                $c->get(\FluxImporter\Jobs\JobRepository::class),
                $c->get(\FluxImporter\Jobs\JobRunner::class),
                $c->get(\FluxImporter\Jobs\Journal::class),
                $c->get(\FluxImporter\Schedules\ScheduleRepository::class),
            ),
        );
        $this->container->set(
            \FluxImporter\Jobs\Retention::class,
            static fn (Container $c): \FluxImporter\Jobs\Retention => new \FluxImporter\Jobs\Retention(
                $c->get(\FluxImporter\Jobs\JobRepository::class),
                $c->get(\FluxImporter\Jobs\RecordRepository::class),
                $c->get(\FluxImporter\Jobs\Journal::class),
                $c->get(\FluxImporter\Jobs\JobRunner::class),
                notifications: $c->get(\FluxImporter\Notifications\NotificationRepository::class),
            ),
        );
        $this->container->set(
            \FluxImporter\Template\TemplateFiles::class,
            static fn (Container $c): \FluxImporter\Template\TemplateFiles => new \FluxImporter\Template\TemplateFiles(
                $c->get(\FluxImporter\Storage\Repositories\TemplateRepository::class),
                $c->get(\FluxImporter\Schedules\ScheduleRepository::class),
                $c->get(\FluxImporter\Template\TemplateValidator::class),
            ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\TemplatesEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\TemplatesEndpoint =>
                new \FluxImporter\Api\Endpoints\TemplatesEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\TemplateRepository::class),
                    $c->get(\FluxImporter\Template\TemplateValidator::class),
                    $c->get(\FluxImporter\Template\TemplateFiles::class),
                    new \FluxImporter\Sources\Readers\ReaderFactory(),
                    $c->get(\FluxImporter\Storage\Repositories\FileRepository::class),
                    $c->get(\FluxImporter\Storage\Repositories\SourceRepository::class),
                    $c->get(\FluxImporter\Sources\StagedFiles::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\LayoutsEndpoint::class,
            static fn (): \FluxImporter\Api\Endpoints\LayoutsEndpoint =>
                new \FluxImporter\Api\Endpoints\LayoutsEndpoint(),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\OwnersEndpoint::class,
            static fn (): \FluxImporter\Api\Endpoints\OwnersEndpoint =>
                new \FluxImporter\Api\Endpoints\OwnersEndpoint(),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\SampleEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\SampleEndpoint =>
                new \FluxImporter\Api\Endpoints\SampleEndpoint(
                    new \FluxImporter\Sources\Readers\ReaderFactory(),
                    $c->get(\FluxImporter\Template\TemplateValidator::class),
                    $c->get(\FluxImporter\Storage\Repositories\FileRepository::class),
                    $c->get(\FluxImporter\Storage\Repositories\SourceRepository::class),
                    $c->get(\FluxImporter\Sources\StagedFiles::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\JobsEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\JobsEndpoint =>
                new \FluxImporter\Api\Endpoints\JobsEndpoint(
                    $c->get(\FluxImporter\Jobs\JobRunner::class),
                    $c->get(\FluxImporter\Jobs\RecordRepository::class),
                    $c->get(\FluxImporter\Jobs\Rollback::class),
                    $c->get(\FluxImporter\Notifications\NotificationRepository::class),
                    new \FluxImporter\Jobs\LogCsv(
                        $c->get(\FluxImporter\Jobs\JobRepository::class),
                        $c->get(\FluxImporter\Jobs\RecordRepository::class),
                        $c->get(\FluxImporter\Jobs\Journal::class),
                    ),
                ),
        );
        $this->registerSourceServices();
        $this->registerScheduleServices();
        $this->registerAgentServices();
        $this->container->set(
            \FluxImporter\Cli\ImportCommand::class,
            static fn (Container $c): \FluxImporter\Cli\ImportCommand =>
                new \FluxImporter\Cli\ImportCommand(
                    $c->get(\FluxImporter\Storage\Repositories\TemplateRepository::class),
                    $c->get(\FluxImporter\Jobs\JobRunner::class),
                    $c->get(\FluxImporter\Template\TemplateValidator::class),
                    $c->get(\FluxImporter\Jobs\RecordRepository::class),
                ),
        );

        $endpoints = [
            \FluxImporter\Api\Endpoints\TemplatesEndpoint::class,
            \FluxImporter\Api\Endpoints\JobsEndpoint::class,
            \FluxImporter\Api\Endpoints\SourcesEndpoint::class,
            \FluxImporter\Api\Endpoints\CredentialsEndpoint::class,
            \FluxImporter\Security\OAuthStart::class,
            \FluxImporter\Security\OAuthComplete::class,
            \FluxImporter\Api\Endpoints\OwnersEndpoint::class,
            // Before SchedulesEndpoint: its `schedules/<id>` would take `schedules/trigger` as an id.
            \FluxImporter\Schedules\TriggerEndpoint::class,
            \FluxImporter\Api\Endpoints\SchedulesEndpoint::class,
            \FluxImporter\Schedules\CronEndpoint::class,
            \FluxImporter\Api\Endpoints\FileUploadEndpoint::class,
            \FluxImporter\Api\Endpoints\FileDeleteEndpoint::class,
            \FluxImporter\Api\Endpoints\DetectRecordPathEndpoint::class,
            \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint::class,
            \FluxImporter\Api\Endpoints\FilterRecordsEndpoint::class,
            \FluxImporter\Api\Endpoints\TransformsEndpoint::class,
            \FluxImporter\Api\Endpoints\PreviewMappingEndpoint::class,
            \FluxImporter\Api\Endpoints\DestinationEndpoint::class,
            \FluxImporter\Api\Endpoints\SettingsEndpoint::class,
            \FluxImporter\Api\Endpoints\AiEndpoint::class,
            \FluxImporter\Api\Endpoints\LayoutsEndpoint::class,
            \FluxImporter\Api\Endpoints\SampleEndpoint::class,
            \FluxImporter\Api\Endpoints\AgentEndpoint::class,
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
            \FluxImporter\Admin\SettingsPageController::class,
            static fn (): \FluxImporter\Admin\SettingsPageController =>
                new \FluxImporter\Admin\SettingsPageController(),
        );
        $this->container->set(
            \FluxImporter\Admin\MenuRegistrar::class,
            static fn (Container $c): \FluxImporter\Admin\MenuRegistrar =>
                new \FluxImporter\Admin\MenuRegistrar(
                    $c->get(\FluxImporter\Admin\ImportsPageController::class),
                    $c->get(\FluxImporter\Admin\SettingsPageController::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Admin\AssetEnqueuer::class,
            static fn (Container $c): \FluxImporter\Admin\AssetEnqueuer => new \FluxImporter\Admin\AssetEnqueuer(
                buildDir: defined('FLUX_IMPORTER_BUILD_DIR') ? FLUX_IMPORTER_BUILD_DIR : __DIR__ . '/../build/',
                buildUrl: defined('FLUX_IMPORTER_BUILD_URL') ? FLUX_IMPORTER_BUILD_URL : '',
                themeUrl: defined('FLUX_IMPORTER_PLUGIN_URL')
                    ? FLUX_IMPORTER_PLUGIN_URL . 'assets/admin/css/theme.css'
                    : '',
                themeVersion: self::themeVersion(),
                ai: $c->get(\FluxImporter\Ai\CoreAi::class),
            ),
        );
        // WordPress Task 31: import info on posts.
        $this->container->set(
            \FluxImporter\Admin\ImportMetaBox::class,
            static fn (Container $c): \FluxImporter\Admin\ImportMetaBox => new \FluxImporter\Admin\ImportMetaBox(
                $c->get(\FluxImporter\Jobs\RecordRepository::class),
                $c->get(\FluxImporter\Jobs\JobRepository::class),
                $c->get(\FluxImporter\Jobs\JobRunner::class),
            ),
        );
        $this->container->set(
            \FluxImporter\Admin\ImportListColumn::class,
            static fn (Container $c): \FluxImporter\Admin\ImportListColumn => new \FluxImporter\Admin\ImportListColumn(
                $c->get(\FluxImporter\Jobs\RecordRepository::class),
                $c->get(\FluxImporter\Settings\SettingsStore::class),
            ),
        );
    }

    /**
     * The agent tools and their surfaces (parity slice 14): abilities, the REST route and the WP-CLI command, each
     * building the tools only when called.
     */
    private function registerAgentServices(): void
    {
        $this->container->set(
            \FluxImporter\Agent\AgentAccess::class,
            static fn (Container $c): \FluxImporter\Agent\AgentAccess => new \FluxImporter\Agent\AgentAccess(
                $c->get(\FluxImporter\Settings\SettingsStore::class),
            ),
        );
        $this->container->set(
            \FluxImporter\Agent\AgentTools::class,
            static fn (Container $c): \FluxImporter\Agent\AgentTools => new \FluxImporter\Agent\AgentTools(
                $c->get(\FluxImporter\Jobs\JobRunner::class),
                $c->get(\FluxImporter\Jobs\JobRepository::class),
                $c->get(\FluxImporter\Jobs\RecordRepository::class),
                $c->get(\FluxImporter\Storage\Repositories\TemplateRepository::class),
                $c->get(\FluxImporter\Storage\Repositories\SourceRepository::class),
                $c->get(\FluxImporter\Schedules\ScheduleRepository::class),
                $c->get(\FluxImporter\Sources\Provider\FetchRunner::class),
                $c->get(\FluxImporter\Sources\StagedFiles::class),
            ),
        );
        $tools = static fn (Container $c): \Closure => static fn (): \FluxImporter\Agent\AgentTools =>
            $c->get(\FluxImporter\Agent\AgentTools::class);
        $this->container->set(
            \FluxImporter\Agent\Abilities::class,
            static fn (Container $c): \FluxImporter\Agent\Abilities => new \FluxImporter\Agent\Abilities(
                $tools($c),
                $c->get(\FluxImporter\Agent\AgentAccess::class),
            ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\AgentEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\AgentEndpoint =>
                new \FluxImporter\Api\Endpoints\AgentEndpoint(
                    $tools($c),
                    static fn (): bool => $c->get(\FluxImporter\Agent\AgentAccess::class)->enabled(),
                ),
        );
        $this->container->set(
            \FluxImporter\Cli\AgentCommand::class,
            static fn (Container $c): \FluxImporter\Cli\AgentCommand => new \FluxImporter\Cli\AgentCommand($tools($c)),
        );
    }

    /**
     * URL sources, credentials and fetch steps (parity slice 3).
     */
    private function registerSourceServices(): void
    {
        /** @var \wpdb $wpdb */
        global $wpdb;
        $wpdbRef = $wpdb;
        $this->container->set(
            \FluxImporter\Storage\Repositories\SourceRepository::class,
            static fn (): \FluxImporter\Storage\Repositories\SourceRepository =>
                new \FluxImporter\Storage\Repositories\SourceRepository($wpdbRef),
        );
        $this->container->set(
            \FluxImporter\Sources\StagedFiles::class,
            static fn (): \FluxImporter\Sources\StagedFiles => \FluxImporter\Sources\StagedFiles::forSite(),
        );
        $this->container->set(
            \FluxImporter\Security\OAuthTokenStore::class,
            static fn (): \FluxImporter\Security\OAuthTokenStore => \FluxImporter\Security\OAuthTokenStore::forSite(),
        );
        $this->container->set(
            \FluxImporter\Security\CredentialStore::class,
            static fn (Container $c): \FluxImporter\Security\CredentialStore =>
                new \FluxImporter\Security\CredentialStore(
                    static fn (): \FluxImporter\Security\SecretBox => \FluxImporter\Security\SecretBox::fromWordPress(),
                    $c->get(\FluxImporter\Security\OAuthTokenStore::class),
                ),
        );
        // Wave 5, train 5A: the OAuth sign-in (connectors.md §10.3), dormant until Flux Importer Pro registers its
        // protocol.
        $this->container->set(
            \FluxImporter\Security\OAuthStates::class,
            static fn (): \FluxImporter\Security\OAuthStates => new \FluxImporter\Security\OAuthStates($wpdbRef),
        );
        $this->container->set(
            \FluxImporter\Security\OAuthStart::class,
            static fn (Container $c): \FluxImporter\Security\OAuthStart => new \FluxImporter\Security\OAuthStart(
                $c->get(\FluxImporter\Security\CredentialStore::class),
                $c->get(\FluxImporter\Security\OAuthTokenStore::class),
                $c->get(\FluxImporter\Security\OAuthStates::class),
            ),
        );
        $this->container->set(
            \FluxImporter\Security\OAuthComplete::class,
            static fn (Container $c): \FluxImporter\Security\OAuthComplete => new \FluxImporter\Security\OAuthComplete(
                $c->get(\FluxImporter\Security\CredentialStore::class),
                $c->get(\FluxImporter\Security\OAuthTokenStore::class),
                $c->get(\FluxImporter\Security\OAuthStates::class),
            ),
        );
        $this->container->set(
            \FluxImporter\Security\OAuthCallback::class,
            static fn (Container $c): \FluxImporter\Security\OAuthCallback => new \FluxImporter\Security\OAuthCallback(
                $c->get(\FluxImporter\Security\OAuthStates::class),
                $c->get(\FluxImporter\Security\CredentialStore::class),
            ),
        );
        $this->container->set(
            \FluxImporter\Sources\Provider\ProviderRegistry::class,
            static fn (): \FluxImporter\Sources\Provider\ProviderRegistry =>
                \FluxImporter\Sources\Provider\ProviderRegistry::forSite(new \FluxImporter\Sources\Url\UrlProvider(
                    \FluxImporter\Security\UrlGuard::forSite(),
                    new \FluxImporter\Sources\Url\WpHttpTransport(),
                )),
        );
        $this->container->set(
            \FluxImporter\Sources\Provider\FetchRunner::class,
            static fn (Container $c): \FluxImporter\Sources\Provider\FetchRunner =>
                new \FluxImporter\Sources\Provider\FetchRunner(
                    $c->get(\FluxImporter\Storage\Repositories\SourceRepository::class),
                    $c->get(\FluxImporter\Sources\Provider\ProviderRegistry::class),
                    $c->get(\FluxImporter\Security\CredentialStore::class),
                    $c->get(\FluxImporter\Sources\StagedFiles::class),
                    null,
                    null,
                    null,
                    $c->get(\FluxImporter\Security\OAuthTokenStore::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\SourcesEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\SourcesEndpoint =>
                new \FluxImporter\Api\Endpoints\SourcesEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\SourceRepository::class),
                    $c->get(\FluxImporter\Sources\Provider\ProviderRegistry::class),
                    $c->get(\FluxImporter\Security\CredentialStore::class),
                    $c->get(\FluxImporter\Sources\Provider\FetchRunner::class),
                    $c->get(\FluxImporter\Schedules\ScheduleRepository::class),
                    $c->get(\FluxImporter\Template\TemplateValidator::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\CredentialsEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\CredentialsEndpoint =>
                new \FluxImporter\Api\Endpoints\CredentialsEndpoint(
                    $c->get(\FluxImporter\Security\CredentialStore::class),
                    $c->get(\FluxImporter\Storage\Repositories\SourceRepository::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Cli\FetchCommand::class,
            static fn (Container $c): \FluxImporter\Cli\FetchCommand =>
                new \FluxImporter\Cli\FetchCommand(
                    $c->get(\FluxImporter\Storage\Repositories\SourceRepository::class),
                    $c->get(\FluxImporter\Sources\Provider\FetchRunner::class),
                    $c->get(\FluxImporter\Storage\Repositories\TemplateRepository::class),
                ),
        );
    }

    /**
     * Schedules, their tick and the real-cron endpoint (parity slice 4).
     */
    private function registerScheduleServices(): void
    {
        /** @var \wpdb $wpdb */
        global $wpdb;
        $wpdbRef = $wpdb;
        $this->container->set(
            \FluxImporter\Schedules\ScheduleRepository::class,
            static fn (): \FluxImporter\Schedules\ScheduleRepository =>
                new \FluxImporter\Schedules\ScheduleRepository($wpdbRef),
        );
        $this->container->set(
            \FluxImporter\Schedules\OptionLock::class,
            static fn (): \FluxImporter\Schedules\OptionLock => new \FluxImporter\Schedules\OptionLock($wpdbRef),
        );
        $this->container->set(
            \FluxImporter\Schedules\CronToken::class,
            static fn (): \FluxImporter\Schedules\CronToken => new \FluxImporter\Schedules\CronToken(),
        );
        $this->container->set(
            \FluxImporter\Schedules\RunnerJobs::class,
            static fn (Container $c): \FluxImporter\Schedules\RunnerJobs => new \FluxImporter\Schedules\RunnerJobs(
                $c->get(\FluxImporter\Jobs\JobRunner::class),
                $c->get(\FluxImporter\Jobs\JobRepository::class),
                $c->get(\FluxImporter\Jobs\Retention::class),
            ),
        );
        $this->container->set(
            \FluxImporter\Schedules\Scheduler::class,
            static fn (Container $c): \FluxImporter\Schedules\Scheduler => new \FluxImporter\Schedules\Scheduler(
                $c->get(\FluxImporter\Schedules\ScheduleRepository::class),
                $c->get(\FluxImporter\Storage\Repositories\TemplateRepository::class),
                $c->get(\FluxImporter\Storage\Repositories\SourceRepository::class),
                $c->get(\FluxImporter\Sources\Provider\FetchRunner::class),
                $c->get(\FluxImporter\Sources\StagedFiles::class),
                $c->get(\FluxImporter\Schedules\RunnerJobs::class),
                $c->get(\FluxImporter\Schedules\OptionLock::class),
                notifier: $c->get(\FluxImporter\Notifications\Notifier::class),
            ),
        );
        // WordPress Task 27: run notifications.
        $this->container->set(
            \FluxImporter\Notifications\NotificationRepository::class,
            static fn (): \FluxImporter\Notifications\NotificationRepository =>
                new \FluxImporter\Notifications\NotificationRepository($wpdbRef),
        );
        $this->container->set(
            \FluxImporter\Notifications\Notifier::class,
            static fn (Container $c): \FluxImporter\Notifications\Notifier => new \FluxImporter\Notifications\Notifier(
                $c->get(\FluxImporter\Schedules\ScheduleRepository::class),
                $c->get(\FluxImporter\Jobs\JobRepository::class),
                $c->get(\FluxImporter\Jobs\RecordRepository::class),
                $c->get(\FluxImporter\Storage\Repositories\SourceRepository::class),
                $c->get(\FluxImporter\Notifications\NotificationRepository::class),
            ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\SchedulesEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\SchedulesEndpoint =>
                new \FluxImporter\Api\Endpoints\SchedulesEndpoint(
                    $c->get(\FluxImporter\Schedules\ScheduleRepository::class),
                    $c->get(\FluxImporter\Storage\Repositories\TemplateRepository::class),
                    $c->get(\FluxImporter\Storage\Repositories\SourceRepository::class),
                    $c->get(\FluxImporter\Template\TemplateValidator::class),
                    $c->get(\FluxImporter\Schedules\Scheduler::class),
                    $c->get(\FluxImporter\Jobs\JobRepository::class),
                    $c->get(\FluxImporter\Notifications\NotificationRepository::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Schedules\CronEndpoint::class,
            static fn (Container $c): \FluxImporter\Schedules\CronEndpoint => new \FluxImporter\Schedules\CronEndpoint(
                $c->get(\FluxImporter\Schedules\Scheduler::class),
                $c->get(\FluxImporter\Schedules\CronToken::class),
            ),
        );
        // WordPress Task 29: the push trigger.
        $this->container->set(
            \FluxImporter\Schedules\TriggerEndpoint::class,
            static fn (Container $c): \FluxImporter\Schedules\TriggerEndpoint =>
                new \FluxImporter\Schedules\TriggerEndpoint(
                    $c->get(\FluxImporter\Schedules\ScheduleRepository::class),
                    $c->get(\FluxImporter\Schedules\RunnerJobs::class),
                    $c->get(\FluxImporter\Storage\Repositories\TemplateRepository::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Cli\CronTokenCommand::class,
            static fn (Container $c): \FluxImporter\Cli\CronTokenCommand =>
                new \FluxImporter\Cli\CronTokenCommand($c->get(\FluxImporter\Schedules\CronToken::class)),
        );
    }
}
