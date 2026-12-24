<?php

declare(strict_types=1);

namespace FluxImporter\Multisite;

use FluxImporter\Admin\ImportMetaBox;
use FluxImporter\Agent\AgentAccess;
use FluxImporter\Ai\AiRateLimit;
use FluxImporter\Importer\StepBudget;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Plugin;
use FluxImporter\Schedules\CronToken;
use FluxImporter\Schedules\RunnerJobs;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\OAuthTokenStore;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Template\PublishWarnings;
use WP_Site;
use wpdb;

// Cleanup reads and deletes the plugin's own rows once: there is nothing to cache, and no API for prefixed names.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * WordPress multisite (WordPress Task 32; spec "Platform notes" item 13, gap rows H1-H2). Every site of a network keeps
 * its own tables, options, WP-Cron events, locks and `uploads/…/flux-importer/` directory, exactly as a single site
 * does: the plugin's code reads them through `$wpdb->prefix`, the options API and `wp_upload_dir()`, which all follow
 * the current site. This class makes and removes them as sites come and go:
 *
 * - network activation installs the sites of the network until its time budget runs out. The rest install on their
 *   first request, where `plugins_loaded` runs `Migrator::run()` and `init` schedules the tick, as on an update;
 * - a site added while the plugin is network-active is installed on `wp_initialize_site`;
 * - a deleted site loses everything on `wp_uninitialize_site`, which `wp_delete_site()` fires while the site's options
 *   table and uploads still exist, and its tables again on `wp_delete_site`, in case that cleanup did not run;
 * - uninstall removes every site's data (`uninstall.php`), in passes that go on where the last one stopped on a
 *   network too large for one request (`uninstallNetwork()`), and the tables of sites deleted while the plugin wasn't
 *   loaded on them.
 *
 * Network admin screens are a non-goal (two-platforms spec).
 */
final class SiteLifecycle
{
    /** The longest network activation spends installing sites; the rest install on their first request. */
    public const NETWORK_BUDGET_SECONDS = 10.0;

    /** Sites read per query while walking a network. */
    private const PAGE = 100;

    /**
     * The network option that holds the last site network uninstall cleaned (`uninstallNetwork()`), so a pass that
     * runs out of time goes on from there.
     */
    public const UNINSTALL_CURSOR = 'flux_importer_uninstall_cursor';

    public function __construct(private readonly Migrator $migrator, private readonly string $basename)
    {
    }

    /**
     * The lifecycle of this plugin, named by its basename.
     */
    public static function forPlugin(Migrator $migrator): self
    {
        return new self($migrator, defined('FLUX_IMPORTER_PLUGIN_BASENAME') ? FLUX_IMPORTER_PLUGIN_BASENAME : '');
    }

    /**
     * Hooks the site lifecycle. Called on a multisite install only.
     */
    public function register(): void
    {
        // After core's own `wp_initialize_site` (10), which makes the site's tables and options.
        add_action('wp_initialize_site', [$this, 'initializeSite'], 20);
        // Before core's own `wp_uninitialize_site` (10), which drops the site's options table and its uploads.
        add_action('wp_uninitialize_site', [$this, 'uninitializeSite'], 5);
        add_action('wp_delete_site', [$this, 'deleteSite']);
    }

    /**
     * `wp_initialize_site`: installs a new site when the plugin is active on its whole network.
     */
    public function initializeSite(WP_Site $site): void
    {
        $active = get_network_option((int) $site->network_id, 'active_sitewide_plugins', []);
        if (! is_array($active) || ! isset($active[$this->basename])) {
            return;
        }
        self::inSite((int) $site->blog_id, fn () => $this->install());
    }

    /**
     * `wp_uninitialize_site`: removes everything the plugin keeps for the site being deleted.
     */
    public function uninitializeSite(WP_Site $site): void
    {
        self::inSite((int) $site->blog_id, static function (): void {
            if (self::hasData()) {
                self::removeSiteData();
            }
        });
    }

    /**
     * `wp_delete_site`: drops the deleted site's tables, which core leaves, by the site's table prefix.
     */
    public function deleteSite(WP_Site $site): void
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        Migrator::dropTables($wpdb->get_blog_prefix((int) $site->blog_id));
    }

    /**
     * Installs the current site: its tables and its recurring tick.
     */
    public function install(): void
    {
        $this->migrator->run();
        Plugin::scheduleTick();
    }

    /**
     * Network activation: installs the current network's sites, oldest first, until `$budget` seconds have passed
     * (at least one site). Returns how many it installed; the others install on their first request.
     */
    public function installNetwork(?float $budget = null): int
    {
        return self::eachSite(fn () => $this->install(), get_current_network_id(), $budget ?? self::budget());
    }

    /**
     * Uninstall on a network (`uninstall.php`): cleans every site of every network that has the plugin's data, by
     * site id, until `$budget` seconds have passed (at least one site; null: no limit), then drops the tables left by
     * sites that no longer exist. True when it got through; false when it stopped, and the next run goes on after the
     * last site it cleaned (`UNINSTALL_CURSOR`). A site whose cleanup dies is cleaned again from the start: its
     * database version goes last (`removeSiteData()`), so it still shows as one with data.
     */
    public static function uninstallNetwork(?float $budget): bool
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        $start = microtime(true);
        $after = (int) get_site_option(self::UNINSTALL_CURSOR, 0);
        $visited = 0;
        $page = "SELECT blog_id FROM {$wpdb->blogs} WHERE blog_id > %d ORDER BY blog_id ASC LIMIT %d";
        do {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- core's table
            $sql = (string) $wpdb->prepare($page, $after, self::PAGE); // @phpstan-ignore argument.type
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
            $ids = array_map('intval', $wpdb->get_col($sql));
            $read = count($ids);
            foreach ($ids as $id) {
                if (null !== $budget && $visited > 0 && microtime(true) - $start >= $budget) {
                    update_site_option(self::UNINSTALL_CURSOR, $after);
                    return false;
                }
                if (self::siteHasData($wpdb, $id)) {
                    self::inSite($id, static fn () => self::removeSiteData());
                    update_site_option(self::UNINSTALL_CURSOR, $id);
                }
                $after = $id;
                ++$visited;
            }
            self::flushRuntimeCache();
        } while (self::PAGE === $read);

        self::dropOrphanTables($wpdb);
        delete_site_option(self::UNINSTALL_CURSOR);

        return true;
    }

    /**
     * Network deactivation: removes every tick from each site of network `$networkId` that has one. No time budget,
     * and PHP's time limit is lifted where it can be. A request that still runs out of time (a web server's own limit)
     * leaves the plugin network-active, as WordPress saves the deactivation after this runs; deactivating it again
     * goes through the sites still holding a tick, as the others are skipped by a look at their `cron` option, without
     * switching to them. Returns how many sites it unscheduled.
     */
    public static function unscheduleNetwork(int $networkId): int
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        wp_raise_memory_limit('admin');
        if (function_exists('set_time_limit')) {
            set_time_limit(0); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a pass over every site
        }
        $done = 0;
        $offset = 0;
        do {
            $ids = get_sites([
                'fields'                 => 'ids',
                'number'                 => self::PAGE,
                'offset'                 => $offset,
                'orderby'                => 'id',
                'order'                  => 'ASC',
                'network_id'             => $networkId,
                'update_site_meta_cache' => false,
            ]);
            $ids = is_array($ids) ? $ids : [];
            $read = count($ids);
            $hook = '%' . $wpdb->esc_like(Scheduler::HOOK) . '%';
            foreach ($ids as $id) {
                $table = $wpdb->get_blog_prefix((int) $id) . 'options';
                $ticks = "SELECT 1 FROM {$table} WHERE option_name = 'cron' AND option_value LIKE %s";
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- core's table
                $sql = (string) $wpdb->prepare($ticks, $hook); // @phpstan-ignore argument.type
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
                if (null === $wpdb->get_var($sql)) {
                    continue;
                }
                self::inSite((int) $id, static fn (): int|false => wp_unschedule_hook(Scheduler::HOOK));
                ++$done;
            }
            $offset += $read;
            self::flushRuntimeCache();
        } while (self::PAGE === $read);

        return $done;
    }

    /**
     * The time a pass over a network's sites may take in a request: `NETWORK_BUDGET_SECONDS`, or less when PHP's
     * `max_execution_time` leaves less (`StepBudget`).
     */
    public static function budget(): float
    {
        return min(self::NETWORK_BUDGET_SECONDS, StepBudget::seconds());
    }

    /**
     * Runs `$fn` on each site, `$networkId`'s only or every network's when null, switching to the site and back even
     * when `$fn` throws. Stops once `$budget` seconds have passed, after at least one site; null runs them all.
     * Returns how many sites it ran on.
     *
     * @param callable(): mixed $fn
     */
    public static function eachSite(callable $fn, ?int $networkId, ?float $budget): int
    {
        $start = microtime(true);
        $done = 0;
        $offset = 0;
        do {
            $query = [
                'fields'                 => 'ids',
                'number'                 => self::PAGE,
                'offset'                 => $offset,
                'orderby'                => 'id',
                'order'                  => 'ASC',
                'update_site_meta_cache' => false,
            ];
            if (null !== $networkId) {
                $query['network_id'] = $networkId;
            }
            $ids = get_sites($query);
            $ids = is_array($ids) ? $ids : [];
            $read = count($ids);
            foreach ($ids as $id) {
                if (null !== $budget && $done > 0 && microtime(true) - $start >= $budget) {
                    return $done;
                }
                self::inSite((int) $id, $fn);
                ++$done;
            }
            $offset += $read;
            self::flushRuntimeCache();
        } while (self::PAGE === $read);

        return $done;
    }

    /**
     * Empties the in-memory object cache between pages of sites, so a pass over a large network doesn't grow with it.
     * A persistent cache keeps its data.
     */
    private static function flushRuntimeCache(): void
    {
        if (function_exists('wp_cache_supports') && wp_cache_supports('flush_runtime')) {
            wp_cache_flush_runtime();
        }
    }

    /**
     * Runs `$fn` with site `$id` switched in, and switches back even when it throws.
     *
     * @template T
     * @param  int           $id The site.
     * @param  callable(): T $fn The work.
     * @return T
     */
    public static function inSite(int $id, callable $fn): mixed
    {
        switch_to_blog($id);
        try {
            return $fn();
        } finally {
            restore_current_blog();
        }
    }

    /**
     * Whether the current site has anything of the plugin's: a database version, a failed migration, or a table.
     * Uninstall on a large network skips the sites the plugin never ran on with this.
     */
    public static function hasData(): bool
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        if (false !== get_option(Migrator::OPTION_NAME) || false !== get_option(Migrator::FAILURE_OPTION)) {
            return true;
        }
        $like = $wpdb->esc_like($wpdb->prefix . 'fluximporter_') . '%';
        $sql = (string) $wpdb->prepare('SHOW TABLES LIKE %s', $like);

        return null !== $wpdb->get_var($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
    }

    /**
     * Whether site `$id` has the plugin's database version, a failed migration or a table, read without switching to
     * it (which would load its options).
     */
    private static function siteHasData(wpdb $wpdb, int $id): bool
    {
        $prefix = $wpdb->get_blog_prefix($id);
        $sql = (string) $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix . 'fluximporter_') . '%');
        if (null !== $wpdb->get_var($sql)) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
            return true;
        }
        $sql = (string) $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix . 'options'));
        if (null === $wpdb->get_var($sql)) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
            return false;
        }
        $marks = "SELECT option_name FROM {$prefix}options WHERE option_name IN (%s, %s) LIMIT 1";
        $names = [Migrator::OPTION_NAME, Migrator::FAILURE_OPTION];
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- core's table
        $sql = (string) $wpdb->prepare($marks, ...$names); // @phpstan-ignore argument.type

        return null !== $wpdb->get_var($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
    }

    /**
     * Drops the plugin's tables of sites that no longer exist: one deleted while the plugin was active on it alone,
     * whose delete request did not load the plugin, keeps them.
     */
    private static function dropOrphanTables(wpdb $wpdb): void
    {
        $base = $wpdb->base_prefix;
        $like = $wpdb->esc_like($base) . '%' . $wpdb->esc_like('fluximporter_') . '%';
        $sql = (string) $wpdb->prepare('SHOW TABLES LIKE %s', $like);
        $names = $wpdb->get_col($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
        $ours = [...Migrator::TABLES, ...Migrator::LEGACY_TABLES];
        $pattern = '/^' . preg_quote($base, '/') . '(?:(\d+)_)?(fluximporter_[a-z_]+)$/';
        foreach ($names as $name) {
            if (1 !== preg_match($pattern, (string) $name, $m) || ! in_array($m[2], $ours, true)) {
                continue;
            }
            $id = '' === $m[1] ? 1 : (int) $m[1];
            $prefix = '' === $m[1] ? $base : $base . $m[1] . '_';
            if (null === get_site($id) && ! self::isInstall($wpdb, $prefix)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one of the plugin's tables, matched above
                $wpdb->query("DROP TABLE IF EXISTS `{$name}`");
            }
        }
    }

    /**
     * Whether the tables of `$prefix` are another WordPress install's in the same database (a prefix such as `wp_9_`
     * nested in this network's `wp_`): it has an options table of its own, which a deleted site never keeps.
     */
    private static function isInstall(wpdb $wpdb, string $prefix): bool
    {
        $sql = (string) $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix . 'options'));

        return null !== $wpdb->get_var($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
    }

    /**
     * Removes everything the plugin keeps for the current site: the source files uploaded to it, its tables, its
     * options (credentials, the cron token, the publish warnings, the database version), its locks and transients,
     * its WP-Cron events, its `uploads/…/flux-importer/` directory, and the keys it declares in the settings option it
     * shares with its predecessor. Imported content and its meta stay.
     *
     * The database version goes last: a cleanup that dies part way leaves the site showing as one with data
     * (`hasData()`), so the next uninstall pass cleans it again.
     */
    public static function removeSiteData(): void
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        $uploads = rtrim((string) wp_upload_dir(null, false)['basedir'], '/');

        self::deleteUploadedSources($wpdb, $uploads);
        Migrator::dropTables();

        $options = [CredentialStore::OPTION, CronToken::OPTION, Migrator::LOCK, AiRateLimit::OPTION];
        foreach ([...$options, AgentAccess::OPTION] as $name) {
            delete_option($name);
        }
        // Its own transients only, by name (through the API too, for a site whose transients live in an object cache)
        // and by the prefix of the re-import failures, one per user; another plugin's `flux_importer_…` ones stay.
        delete_transient(RunnerJobs::PRUNED_TRANSIENT);
        $failures = ImportMetaBox::FAILURE_TRANSIENT;
        // OAuth tokens, their locks and the sign-in state records all start with `flux_importer_oauth_`.
        $prefixes = [
            Scheduler::lockName(''),
            JobRunner::LOCK_PREFIX,
            OAuthTokenStore::OPTION_PREFIX,
            PublishWarnings::OPTION_PREFIX,
            '_transient_' . $failures,
        ];
        $prefixes[] = '_transient_timeout_' . $failures;
        foreach ($prefixes as $prefix) {
            $sql = $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", // @phpstan-ignore argument.type
                $wpdb->esc_like($prefix) . '%',
            );
            $wpdb->query((string) $sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');

        // Every tick: the recurring one and the single ones that continue work (slice 4, spec C19).
        wp_unschedule_hook(Scheduler::HOOK);

        // Fetched source files, the parts of fetches that never finished, and their index.php and .htaccess.
        self::removeDirectory($uploads . '/flux-importer');

        // flux_importer_settings is shared with the predecessor plugin. Every section this plugin
        // declares is removed — the ai section included, whose key names it shares with the
        // predecessor — and anything else stored under the option is left for whoever owns it.
        (new SettingsStore(new SettingsSchema()))->reset();

        delete_option(Migrator::FAILURE_OPTION);
        delete_option(Migrator::OPTION_NAME);
    }

    /**
     * Deletes the files uploaded as sources (`fluximporter_files`) that lie inside the site's uploads directory.
     */
    private static function deleteUploadedSources(wpdb $wpdb, string $uploads): void
    {
        $table = $wpdb->prefix . 'fluximporter_files';
        $sql = (string) $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table));
        if ($table !== $wpdb->get_var($sql)) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
            return;
        }
        $root = realpath($uploads);
        if (false === $root) {
            return;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table
        $rows = $wpdb->get_results("SELECT path FROM {$table}", ARRAY_A);
        foreach (is_array($rows) ? $rows : [] as $row) {
            $path = realpath((string) ($row['path'] ?? ''));
            if (false !== $path && is_file($path) && str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
                wp_delete_file($path);
            }
        }
    }

    /**
     * Deletes `$dir` and everything in it. Links are removed, never followed.
     */
    private static function removeDirectory(string $dir): void
    {
        if (is_link($dir) || ! is_dir($dir)) {
            return;
        }
        // scandir, not glob: its brace flag is undefined on some systems (musl, Solaris), and `*` alone skips dotfiles.
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
            $path = $dir . '/' . $name;
            if (is_dir($path) && ! is_link($path)) {
                self::removeDirectory($path);
            } else {
                wp_delete_file($path);
            }
        }
        rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions
    }
}
