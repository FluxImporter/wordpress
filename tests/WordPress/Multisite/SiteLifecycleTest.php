<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Multisite;

use FluxImporter\Multisite\SiteLifecycle;
use FluxImporter\Plugin;
use FluxImporter\Schedules\CronToken;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Tests\Support\LocalHttpServer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_REST_Request;

/**
 * Multisite (spec "Platform notes" item 13, gap rows H1-H2): each site of a network has its own tables, options,
 * WP-Cron events, locks and `uploads/…/flux-importer/` directory, made on network activation and on
 * `wp_initialize_site`, and removed on `wp_delete_site` and on uninstall.
 *
 * Runs only on a multisite install (`npm run test:wp:multisite`). Making a site creates tables, and MySQL commits on
 * DDL, so these tests don't run in a transaction: each one deletes the sites it made and undoes the network activation.
 */
final class SiteLifecycleTest extends TestCase
{
    private string $run = '';

    /** @var list<int> */
    private array $sites = [];

    /** @var list<int> */
    private array $users = [];

    /** @var array<int, string> Each site's uploaded source file. */
    private array $uploads = [];

    private ?LocalHttpServer $feed = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (! is_multisite()) {
            self::markTestSkipped('Needs a multisite install: run `npm run test:wp:multisite`.');
        }
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $this->run = 'ms' . bin2hex(random_bytes(3));
        wp_set_current_user(0);
    }

    protected function tearDown(): void
    {
        $this->feed?->stop();
        foreach (array_reverse($this->sites) as $site) {
            if (null !== get_site($site)) {
                wp_delete_site($site);
            }
        }
        foreach ($this->uploads as $upload) {
            if (is_file($upload)) {
                unlink($upload);
            }
        }
        if ([] !== $this->users) {
            require_once ABSPATH . 'wp-admin/includes/ms.php';
            foreach ($this->users as $user) {
                wpmu_delete_user($user);
            }
        }
        delete_site_option('flux_importer_uninstall_cursor');
        if (is_plugin_active_for_network(FLUX_IMPORTER_PLUGIN_BASENAME)) {
            deactivate_plugins(FLUX_IMPORTER_PLUGIN_BASENAME, true, true);
        }
        // The main site keeps the plugin active and installed, as wp-env left it.
        if (1 !== get_current_blog_id()) {
            throw new RuntimeException('A test left another site switched in.');
        }
        Plugin::getInstance()->container()->get(Migrator::class)->run();
        Plugin::scheduleTick();
        wp_set_current_user(0);
        parent::tearDown();
    }

    public function test_network_activation_creates_tables_on_every_site(): void
    {
        $a = $this->newSite('a');
        $b = $this->newSite('b');
        self::assertSame([], $this->tables($a), 'not network-active yet, so a new site gets nothing');

        $this->networkActivate();

        foreach ([1, $a, $b] as $site) {
            $this->assertInstalled($site);
        }
    }

    public function test_new_site_gets_tables_when_network_active(): void
    {
        $before = $this->newSite('before');
        self::assertSame([], $this->tables($before), 'active on the main site only: a new site gets nothing');
        self::assertFalse($this->inSite($before, static fn () => get_option(Migrator::OPTION_NAME)));

        $this->networkActivate();
        $after = $this->newSite('after');

        $this->assertInstalled($after);
    }

    public function test_deleted_site_tables_and_files_dropped(): void
    {
        $site = $this->newSite('gone');
        $this->install($site);
        $prefix = $GLOBALS['wpdb']->get_blog_prefix($site);
        $dir = $this->inSite($site, fn (): string => $this->fillSite());
        self::assertDirectoryExists($dir);
        self::assertSame($this->mainTables($prefix), $this->tables($site));

        self::assertTrue(wp_delete_site($site) instanceof \WP_Site);

        self::assertSame([], $this->tables($site), 'its fluximporter_ tables are dropped');
        self::assertDirectoryDoesNotExist($dir, 'its uploads/…/flux-importer/ directory is removed');
    }

    public function test_site_cleanup_removes_options_events_locks_and_files(): void
    {
        $site = $this->newSite('clean');
        $other = $this->newSite('kept');
        $this->install($site);
        $this->install($other);
        $dir = $this->inSite($site, fn (): string => $this->fillSite());
        $kept = $this->inSite($other, fn (): string => $this->fillSite());
        // Another plugin's transient whose name merely starts like the plugin's (a future Pro cache, say) stays.
        $this->inSite($site, static fn () => set_transient('flux_importer_pro_status', 'ok', HOUR_IN_SECONDS));

        // What `wp_delete_site` runs while the site's options table and uploads still exist.
        $this->inSite($site, static fn () => SiteLifecycle::removeSiteData());

        $left = $this->inSite($site, static function (): array {
            global $wpdb;
            wp_cache_flush();

            return [
                'options' => $wpdb->get_col(
                    "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%flux\\_importer\\_%'"
                    . " AND option_name <> 'flux_importer_settings' ORDER BY option_name",
                ),
                'tick'    => wp_next_scheduled(Scheduler::HOOK),
                'now'     => wp_next_scheduled(Scheduler::HOOK, ['now']),
            ];
        });
        self::assertSame(['_transient_flux_importer_pro_status', '_transient_timeout_flux_importer_pro_status'], $left['options'], 'its options, locks and transients are deleted; no one else\'s');
        self::assertFalse($left['tick'], 'its recurring tick is unscheduled');
        self::assertFalse($left['now'], 'its single ticks are unscheduled');
        self::assertSame([], $this->tables($site));
        self::assertDirectoryDoesNotExist($dir);
        self::assertFileDoesNotExist($this->uploads[$site], 'the source file uploaded to it is deleted');
        self::assertFileExists($this->uploads[$other]);
        self::assertFileExists($kept . '/staged/' . str_repeat('a', 32), 'the other site keeps its files');
        self::assertNotSame([], $this->tables($other), 'the other site keeps its tables');
        self::assertNotFalse($this->inSite($other, static fn () => get_option(CredentialStore::OPTION)));
    }

    public function test_cron_tick_runs_per_site(): void
    {
        $this->networkActivate();
        $a = $this->newSite('a');
        $b = $this->newSite('b');
        foreach ([$a, $b] as $site) {
            self::assertIsInt(
                $this->inSite($site, static fn () => wp_next_scheduled(Scheduler::HOOK)),
                "site {$site} has its own recurring tick in its own cron option",
            );
        }

        $this->feed = LocalHttpServer::start(
            "sku,name\n{$this->run}-1,Lamp\n{$this->run}-2,Clock\n",
            ['Content-Type' => 'text/csv'],
        );
        $scheduleA = $this->inSite($a, fn (): string => $this->dueSchedule());
        $scheduleB = $this->inSite($b, fn (): string => $this->dueSchedule());

        // Site A's schedule is locked in A's options table, which site B's tick never reads.
        $lock = Scheduler::lockName($scheduleA);
        $this->inSite($a, static fn () => add_option($lock, (time() + 600) . ':held', '', false));
        self::assertFalse($this->inSite($b, static fn () => get_option($lock)));

        $this->tickIn($b);
        self::assertSame(1, $this->jobCount($b), 'site B ran its own schedule');
        self::assertSame(2, $this->importedPosts($b), 'into its own posts');
        self::assertSame(0, $this->jobCount($a), "site B's tick left site A alone");
        self::assertSame(0, $this->importedPosts($a));

        $this->tickIn($a);
        self::assertSame(0, $this->jobCount($a), "site A's own lock holds its schedule back");

        $this->inSite($a, static fn () => delete_option($lock));
        $this->tickIn($a);
        self::assertSame(1, $this->jobCount($a), 'site A ran its schedule once its lock was gone');
        self::assertSame(2, $this->importedPosts($a));
        self::assertSame(1, $this->jobCount($b));
        self::assertNotSame($scheduleA, $scheduleB);
    }

    public function test_uninstall_drops_every_sites_tables(): void
    {
        $a = $this->newSite('a');
        $b = $this->newSite('b');
        foreach ([$a, $b] as $site) {
            $this->install($site);
            $this->inSite($site, fn (): string => $this->fillSite());
        }

        if (! defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', FLUX_IMPORTER_PLUGIN_BASENAME);
        }
        (static function (): void {
            include FLUX_IMPORTER_PLUGIN_DIR . 'uninstall.php';
        })();

        foreach ([1, $a, $b] as $site) {
            self::assertSame([], $this->tables($site), "site {$site} has no fluximporter_ tables left");
            self::assertFalse(
                $this->inSite($site, static fn () => get_option(Migrator::OPTION_NAME)),
                "site {$site} forgot its database version",
            );
            self::assertFalse(
                $this->inSite($site, static fn () => wp_next_scheduled(Scheduler::HOOK)),
                "site {$site} has no tick left",
            );
            self::assertDirectoryDoesNotExist($this->inSite($site, static fn (): string => self::filesDir()));
        }
    }

    public function test_single_site_activation_touches_one_site(): void
    {
        $one = $this->newSite('one');
        $other = $this->newSite('other');

        $this->inSite($one, static function (): void {
            $activated = activate_plugin(FLUX_IMPORTER_PLUGIN_BASENAME);
            if (null !== $activated) {
                throw new RuntimeException('Activation failed: ' . $activated->get_error_message());
            }
        });

        $this->assertInstalled($one);
        self::assertSame([], $this->tables($other), 'the other site gets no tables');
        self::assertFalse($this->inSite($other, static fn () => get_option(Migrator::OPTION_NAME)));
        self::assertFalse($this->inSite($other, static fn () => wp_next_scheduled(Scheduler::HOOK)));
        self::assertFalse(is_plugin_active_for_network(FLUX_IMPORTER_PLUGIN_BASENAME));
    }

    public function test_network_activation_stops_at_its_budget_and_skipped_sites_upgrade_on_their_next_request(): void
    {
        $a = $this->newSite('a');
        $b = $this->newSite('b');
        // Network-active without the activation's pass, as when it ran out of time before these sites.
        $this->markNetworkActive();

        self::assertSame(1, SiteLifecycle::forPlugin(new Migrator(FLUX_IMPORTER_DB_VERSION))->installNetwork(0.0));
        self::assertSame([], $this->tables($a), 'a zero budget installs the first site only');
        self::assertSame([], $this->tables($b));

        // The first request to the site, here a WP-Cron tick, brings its tables up to date.
        $this->tickIn($a);
        $this->assertInstalled($a);
        self::assertSame([], $this->tables($b), 'a site that has had no request yet still waits');
    }

    public function test_network_deactivation_unschedules_every_sites_tick(): void
    {
        $this->networkActivate();
        $a = $this->newSite('a');
        self::assertIsInt($this->inSite($a, static fn () => wp_next_scheduled(Scheduler::HOOK)));

        deactivate_plugins(FLUX_IMPORTER_PLUGIN_BASENAME, false, true);

        self::assertFalse($this->inSite($a, static fn () => wp_next_scheduled(Scheduler::HOOK)));
        self::assertNotSame([], $this->tables($a), 'deactivation keeps the data');
    }

    public function test_network_uninstall_resumes_where_it_stopped(): void
    {
        $a = $this->newSite('a');
        $b = $this->newSite('b');
        foreach ([$a, $b] as $site) {
            $this->install($site);
            $this->inSite($site, fn (): string => $this->fillSite());
        }

        // Out of time after the first site with data (the main site): it says so, and remembers where it stopped.
        self::assertFalse(SiteLifecycle::uninstallNetwork(0.0));
        self::assertSame([], $this->tables(1));
        self::assertNotSame([], $this->tables($a), 'not reached yet');
        self::assertSame(1, (int) get_site_option(SiteLifecycle::UNINSTALL_CURSOR));

        self::assertTrue(SiteLifecycle::uninstallNetwork(null));
        foreach ([$a, $b] as $site) {
            self::assertSame([], $this->tables($site));
            self::assertFalse($this->inSite($site, static fn () => get_option(Migrator::OPTION_NAME)));
        }
        self::assertFalse(get_site_option(SiteLifecycle::UNINSTALL_CURSOR), 'done: the cursor goes');
    }

    public function test_a_site_whose_cleanup_dies_is_cleaned_on_the_next_pass(): void
    {
        $site = $this->newSite('dies');
        $this->install($site);
        $dir = $this->inSite($site, fn (): string => $this->fillSite());
        $die = static function () use ($site): void {
            if ($site === get_current_blog_id()) {
                throw new RuntimeException('killed');
            }
        };
        add_filter('pre_unschedule_hook', $die);
        try {
            SiteLifecycle::uninstallNetwork(null);
            self::fail('The pass was not killed.');
        } catch (RuntimeException $e) {
            self::assertSame('killed', $e->getMessage());
        } finally {
            remove_filter('pre_unschedule_hook', $die);
        }
        self::assertSame(1, get_current_blog_id());
        // Killed half-way: the site keeps its database version, the marker the next pass looks for.
        self::assertNotFalse($this->inSite($site, static function () {
            wp_cache_flush();
            return get_option(Migrator::OPTION_NAME);
        }));

        self::assertTrue(SiteLifecycle::uninstallNetwork(null));
        self::assertDirectoryDoesNotExist($dir);
        self::assertFalse($this->inSite($site, static fn () => wp_next_scheduled(Scheduler::HOOK)));
        self::assertFalse($this->inSite($site, static fn () => get_option(Migrator::OPTION_NAME)));
    }

    public function test_uninstall_drops_the_tables_of_sites_that_no_longer_exist(): void
    {
        global $wpdb;
        $gone = 90000 + random_int(0, 9999);
        $table = $wpdb->base_prefix . $gone . '_fluximporter_templates';
        $wpdb->query("CREATE TABLE `{$table}` (id int)");
        self::assertNull(get_site($gone));

        self::assertTrue(SiteLifecycle::uninstallNetwork(null));

        self::assertSame([], $this->tables($gone), 'a deleted site\'s leftover tables go too');
    }

    public function test_switching_back_even_when_the_work_throws(): void
    {
        $site = $this->newSite('throws');

        try {
            SiteLifecycle::eachSite(static function () use ($site): void {
                if ($site === get_current_blog_id()) {
                    throw new RuntimeException('boom');
                }
            }, null, null);
            self::fail('The exception was swallowed.');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertSame(1, get_current_blog_id());
        self::assertFalse(ms_is_switched(), 'every switch was undone');
        self::assertSame($GLOBALS['wpdb']->get_blog_prefix(1), $GLOBALS['wpdb']->prefix);
    }

    public function test_migrator_tables_names_every_table_the_migration_creates(): void
    {
        global $wpdb;
        $tables = array_map(static fn (string $t): string => $wpdb->prefix . $t, Migrator::TABLES);
        sort($tables);

        self::assertSame($this->mainTables($wpdb->prefix), $tables);
    }

    // --- helpers -----------------------------------------------------------------------------------------------

    private function newSite(string $slug): int
    {
        $network = get_network();
        self::assertInstanceOf(\WP_Network::class, $network);
        $id = wp_insert_site([
            'domain'  => $network->domain,
            'path'    => $network->path . $this->run . '-' . $slug . '/',
            'title'   => $this->run . ' ' . $slug,
            'user_id' => 1,
        ]);
        if (! is_int($id)) {
            throw new RuntimeException('The site was not created: ' . $id->get_error_message());
        }
        $this->sites[] = $id;

        return $id;
    }

    /**
     * Runs `$fn` with `$site` switched in, and switches back even when it throws.
     *
     * @template T
     * @param  callable(): T $fn
     * @return T
     */
    private function inSite(int $site, callable $fn): mixed
    {
        switch_to_blog($site);
        try {
            return $fn();
        } finally {
            restore_current_blog();
        }
    }

    private function networkActivate(): void
    {
        $activated = activate_plugin(FLUX_IMPORTER_PLUGIN_BASENAME, '', true);
        if (null !== $activated) {
            throw new RuntimeException('Network activation failed: ' . $activated->get_error_message());
        }
    }

    private function markNetworkActive(): void
    {
        $active = (array) get_site_option('active_sitewide_plugins', []);
        $active[FLUX_IMPORTER_PLUGIN_BASENAME] = time();
        update_site_option('active_sitewide_plugins', $active);
    }

    /**
     * Installs the plugin's tables on `$site` the way a request to it does, without the lifecycle hooks.
     */
    private function install(int $site): void
    {
        $this->inSite($site, static fn () => (new Migrator(FLUX_IMPORTER_DB_VERSION))->run());
        self::assertNotSame([], $this->tables($site));
    }

    private function assertInstalled(int $site): void
    {
        $prefix = $GLOBALS['wpdb']->get_blog_prefix($site);
        self::assertSame($this->mainTables($prefix), $this->tables($site), "site {$site} has every table");
        self::assertSame(
            FLUX_IMPORTER_DB_VERSION,
            (int) $this->inSite($site, static fn () => get_option(Migrator::OPTION_NAME)),
            "site {$site} records its database version",
        );
        self::assertIsInt(
            $this->inSite($site, static fn () => wp_next_scheduled(Scheduler::HOOK)),
            "site {$site} has its tick",
        );
    }

    /**
     * The plugin's tables on `$site`, sorted. The LIKE can't reach another site's: `wp_2_` follows `wp_` with a digit.
     *
     * @return list<string>
     */
    private function tables(int $site): array
    {
        global $wpdb;
        $prefix = $wpdb->get_blog_prefix($site);
        $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix . 'fluximporter_') . '%'));
        sort($tables);

        return array_values($tables);
    }

    /**
     * The main site's tables, which wp-env's activation made, renamed to `$prefix`: what a fully installed site has.
     *
     * @return list<string>
     */
    private function mainTables(string $prefix): array
    {
        $main = $this->tables(1);
        self::assertNotSame([], $main, 'the main site is installed');
        $tables = array_map(
            static fn (string $t): string => $prefix . substr($t, strlen($GLOBALS['wpdb']->get_blog_prefix(1))),
            $main,
        );
        sort($tables);

        return $tables;
    }

    private static function filesDir(): string
    {
        return rtrim((string) wp_upload_dir()['basedir'], '/') . '/flux-importer';
    }

    /**
     * Gives the current site one of everything the plugin keeps per site, and returns its files directory.
     */
    private function fillSite(): string
    {
        CredentialStore::forSite()->set('api', 'Bearer secret', 'header', 'Authorization');
        (new CronToken())->create();
        add_option(Scheduler::lockName('0b6e1f8e-0000-4c4e-9a52-6c1b2f0d9a00'), (time() + 600) . ':x', '', false);
        add_option('flux_importer_job_lock_' . md5('t'), (time() + 600) . ':x', '', false);
        set_transient('flux_importer_retention_ran', 1, HOUR_IN_SECONDS);
        set_transient('flux_importer_reimport_1', ['message' => 'x'], 60);
        update_option(Migrator::FAILURE_OPTION, ['message' => 'x', 'at' => gmdate('c')], false);
        wp_schedule_single_event(time() + 3600, Scheduler::HOOK, ['now']);
        Plugin::scheduleTick();

        $dir = self::filesDir();
        foreach (['staged', 'parts'] as $sub) {
            wp_mkdir_p($dir . '/' . $sub);
            file_put_contents($dir . '/' . $sub . '/index.php', '<?php // Silence.');
            file_put_contents($dir . '/' . $sub . '/.htaccess', 'Require all denied');
        }
        file_put_contents($dir . '/staged/' . str_repeat('a', 32), "sku\n1\n");
        file_put_contents($dir . '/parts/' . str_repeat('b', 32) . '.part', 'sk');

        // A source file uploaded through the plugin, which lands in the uploads month folder.
        $upload = wp_upload_dir()['path'] . '/' . $this->run . '-source.csv';
        wp_mkdir_p(dirname($upload));
        file_put_contents($upload, "sku\n1\n");
        $GLOBALS['wpdb']->insert($GLOBALS['wpdb']->prefix . 'fluximporter_files', [
            'name'        => 'source.csv',
            'filename'    => basename($upload),
            'path'        => $upload,
            'type'        => 'text/csv',
            'size'        => 6,
            'uploaded_at' => current_time('mysql', true),
        ]);
        $this->uploads[get_current_blog_id()] = $upload;

        return $dir;
    }

    /**
     * A schedule on the current site, due now, reading the feed; returns its id.
     */
    private function dueSchedule(): string
    {
        $site = get_current_blog_id();
        $name = $this->run . '-' . $site;
        $owner = wp_insert_user([
            'user_login' => $name,
            'user_pass'  => wp_generate_password(),
            'user_email' => $name . '@example.com',
            'role'       => 'administrator',
        ]);
        self::assertIsInt($owner);
        $this->users[] = $owner;
        $template = (new TemplateRepository($GLOBALS['wpdb']))->create($name, '', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
        ]);
        self::assertIsArray($template);
        $source = Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => $name,
            'url'  => 'http://127.0.0.1:' . $this->feed?->port . '/feed.csv',
        ]);
        self::assertIsArray($source);

        wp_set_current_user($owner);
        $request = new WP_REST_Request('POST', '/flux-importer/v1/schedules');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode([
            'name'             => $name,
            'templateId'       => $template['id'],
            'templateRevision' => $template['revision'],
            'sourceId'         => $source['id'],
            'cron'             => '0 6 * * *',
        ]));
        $created = rest_ensure_response(rest_do_request($request));
        wp_set_current_user(0);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $id = (string) $created->get_data()['schedule']['id'];

        $schedules = Plugin::getInstance()->container()->get(ScheduleRepository::class);
        $row = $schedules->find($id);
        self::assertIsArray($row);
        self::assertNotNull($schedules->write($id, (int) $row['version'], [
            'nextRunAt' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 60),
        ]));

        return $id;
    }

    /**
     * Fires `flux_importer_tick` in a new PHP process booted for `$site`, as WP-Cron does on a request to that site.
     */
    private function tickIn(int $site): void
    {
        $s = get_site($site);
        self::assertInstanceOf(\WP_Site::class, $s);
        $code = sprintf(
            'define("DISABLE_WP_CRON", true); $_SERVER["HTTP_HOST"] = %s; $_SERVER["REQUEST_URI"] = %s; require %s;'
            . ' if (%d !== get_current_blog_id()) { fwrite(STDERR, "booted site " . get_current_blog_id()); exit(3); }'
            . ' do_action(%s); echo "ticked";',
            var_export($s->domain, true),
            var_export($s->path, true),
            var_export(getenv('FLUX_IMPORTER_WP_LOAD') ?: '/var/www/html/wp-load.php', true),
            $site,
            var_export(Scheduler::HOOK, true),
        );
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), "tick on site {$site}: {$out}{$err}");
        self::assertStringEndsWith('ticked', $out, "tick on site {$site}: {$err}");
        wp_cache_flush();
    }

    private function jobCount(int $site): int
    {
        global $wpdb;
        $table = $wpdb->get_blog_prefix($site) . 'fluximporter_jobs';

        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
    }

    private function importedPosts(int $site): int
    {
        return (int) $this->inSite($site, function (): int {
            global $wpdb;

            return (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s",
                '_flux_importer_key',
                $wpdb->esc_like($this->run) . '%',
            ));
        });
    }
}
