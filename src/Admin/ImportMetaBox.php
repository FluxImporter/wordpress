<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

use DateTimeZone;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Importer\JobException;
use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Jobs\Retention;
use FluxImporter\Storage\Database\Migrator;
use WP_Post;

/**
 * The import meta box on a post's edit screen (WordPress Task 31; spec "Platform notes", item 9; EmDash Task 35's entry
 * panel, `admin/entry/ImportPanel.tsx`): which template imported the post, its last run and that run's outcome, the
 * schedule that ran it, the record key, a link to the run log, and "Re-import this post".
 *
 * It shows on posts Flux owns (the owner meta, `Migrator::META_OWNER`) to those who can manage the importer. It is a
 * classic meta box in the side context, so the block editor shows it in its settings sidebar.
 *
 * "Re-import this post" is a nonce'd `admin-post.php` link. It starts a dry run of the post's record alone (`onlyKey`)
 * from its source's last fetch (`reuseStaged`), as the Jobs tab's "Dry run the whole file again" does (WordPress Task
 * 30), and opens the dry run's plan on the Imports page, where Run import imports it.
 */
final class ImportMetaBox
{
    public const ID = 'flux-importer-import';

    /** The `admin-post.php` action, and the nonce's action with the post's id after an underscore. */
    public const ACTION = 'flux_importer_reimport';

    /** The query argument a refused re-import comes back to the post with. */
    public const FAILED_ARG = 'flux_importer_reimport_failed';

    /** Why the user's last re-import was refused, for the box to say once: `{post, message}`. */
    public const FAILURE_TRANSIENT = 'flux_importer_reimport_';

    public function __construct(
        private readonly RecordRepository $records,
        private readonly JobRepository $jobs,
        private readonly JobRunner $runner
    ) {
    }

    public function register(): void
    {
        add_action('add_meta_boxes', [$this, 'add'], 10, 2);
        add_action('admin_post_' . self::ACTION, [$this, 'handleReimport']);
    }

    /**
     * `add_meta_boxes`: the box, on a post Flux owns, for someone who can manage the importer.
     */
    public function add(string $postType, mixed $post): void
    {
        if (! $post instanceof WP_Post || ! current_user_can('manage_options') || ! self::owned($post->ID)) {
            return;
        }
        add_meta_box(
            self::ID,
            __('Import', 'flux-importer'),
            [$this, 'render'],
            $postType,
            'side',
            'default',
            ['__block_editor_compatible_meta_box' => true, '__back_compat_meta_box' => false],
        );
    }

    /**
     * Whether Flux owns the post: a template with `rules.owner` created it.
     */
    public static function owned(int $postId): bool
    {
        return '' !== (string) get_post_meta($postId, Migrator::META_OWNER, true);
    }

    public function render(WP_Post $post): void
    {
        $info = $this->records->latestForEntities('post', [$post->ID])[$post->ID] ?? null;
        echo '<div class="flux-importer-import">';
        $this->failure($post->ID);
        if (null === $info) {
            printf('<p>%s</p></div>', esc_html(sprintf(
                /* translators: %d: how many days import logs are kept. */
                __('No import of this post is on record. Import logs are deleted after %d days.', 'flux-importer'),
                Retention::DAYS,
            )));
            return;
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- importedHtml escapes every part.
        printf('<p>%s</p>', self::importedHtml($info));
        if (null !== $info['schedule']) {
            printf(
                '<p>%s</p>',
                /* translators: %s: the schedule's name. */
                esc_html(sprintf(__('Run by the schedule %s', 'flux-importer'), $info['schedule'])),
            );
        }
        if (null !== $info['key']) {
            printf(
                '<p>%s <code>%s</code></p>',
                esc_html__('Record key', 'flux-importer'),
                esc_html($info['key']),
            );
        }
        printf(
            '<p><a href="%s">%s</a></p>',
            esc_url(self::jobUrl($info['jobId'])),
            esc_html__('Open the run log', 'flux-importer'),
        );
        $this->reimportPart($post->ID, $info);
        echo '</div>';
    }

    /**
     * `admin-post.php?action=flux_importer_reimport`: checks the nonce and `manage_options`, starts the dry run and
     * opens its plan; a refusal goes back to the post, which says why.
     */
    public function handleReimport(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce names the post, checked next.
        $postId = isset($_GET['post']) ? absint(wp_unslash($_GET['post'])) : 0;
        check_admin_referer(self::ACTION . '_' . $postId);
        if (! current_user_can('manage_options')) {
            wp_die(
                esc_html__('Sorry, you are not allowed to re-import posts.', 'flux-importer'),
                '',
                ['response' => 403],
            );
        }
        try {
            $dryRun = $this->reimport($postId);
        } catch (JobException $e) {
            set_transient(
                self::FAILURE_TRANSIENT . get_current_user_id(),
                ['post' => $postId, 'message' => $e->getMessage()],
                10 * MINUTE_IN_SECONDS,
            );
            $back = add_query_arg(
                ['post' => $postId, 'action' => 'edit', self::FAILED_ARG => '1'],
                admin_url('post.php'),
            );
            wp_safe_redirect($back);
            exit;
        }
        wp_safe_redirect(admin_url('admin.php?page=flux-importer&tab=jobs&plan=' . $dryRun));
        exit;
    }

    /**
     * Starts the dry run of the post's record alone from its source's last fetch, and returns its id: the template's
     * latest revision (a one-off import's own template) and the import's publish choice, as the Jobs tab's re-run reads
     * them (`rerunInput`). After a rollback, the import it undid gives the source and the publish choice.
     *
     * @throws JobException When the post has no import to run again, or the runner refuses it.
     */
    public function reimport(int $postId): int
    {
        $info = self::owned($postId) ? ($this->records->latestForEntities('post', [$postId])[$postId] ?? null) : null;
        if (null === $info) {
            throw new JobException('not_imported', 'No import of this post is on record', 404);
        }
        $job = $this->jobs->find($info['jobId']);
        $import = null !== $job && 'rollback' === $job['kind'] ? $this->jobs->find((int) $job['sourceRef']) : $job;
        if (null === $import || JobSource::SOURCE !== $import['sourceKind'] || '' === $import['sourceRef']) {
            throw new JobException('no_source', 'Re-import needs a saved source; this post came from a file', 409);
        }
        if (null === $info['key']) {
            throw new JobException('no_key', 'The post\'s record has no key to import again', 409);
        }
        $options = [
            'dryRun' => true,
            'reuseStaged' => true,
            'onlyKey' => $info['key'],
            'publish' => (bool) $import['publish'],
            'origin' => 'wizard',
        ];
        $templateId = (string) $import['templateId'];
        if ('' === $templateId) {
            $options['template'] = JsonValue::decodeTemplate((string) $import['template']);
        }

        $source = new JobSource(JobSource::SOURCE, (string) $import['sourceRef']);

        return $this->runner->create($templateId, $source, $options);
    }

    /**
     * "Imported by …, last run … · …", for a saved template, a one-off import or a deleted template.
     *
     * @param array<string, mixed> $info
     * @phpstan-param array{templateId: string, template: ?string, at: string, status: string} $info
     */
    public static function importedLine(array $info): string
    {
        return self::imported($info, false);
    }

    /**
     * The same line as markup, escaped, with the outcome as a status pill (`statusHtml`).
     *
     * @param array<string, mixed> $info
     * @phpstan-param array{templateId: string, template: ?string, at: string, status: string} $info
     */
    public static function importedHtml(array $info): string
    {
        return self::imported($info, true);
    }

    /**
     * A record's status in words, escaped, in a pill the post screens' few rules colour
     * (`AssetEnqueuer::POST_INFO_CSS`). The words always show; the colour only repeats them.
     */
    public static function statusHtml(string $status): string
    {
        return sprintf(
            '<span class="flux-importer-status is-%s">%s</span>',
            esc_attr(sanitize_html_class($status)),
            esc_html(self::status($status)),
        );
    }

    /**
     * @param array<string, mixed> $info
     * @phpstan-param array{templateId: string, template: ?string, at: string, status: string} $info
     */
    private static function imported(array $info, bool $html): string
    {
        $text = $html
            ? static fn (string $words): string => esc_html($words)
            : static fn (string $words): string => $words;
        $when = $text(self::when($info['at'], time()));
        $status = $html ? self::statusHtml($info['status']) : self::status($info['status']);
        if ('' === $info['templateId']) {
            return sprintf(
                $text(
                    /* translators: 1: when the last run handled the post, such as "Today 10:14 UTC", 2: its outcome. */
                    __('Imported by a one-off import, last run %1$s · %2$s', 'flux-importer'),
                ),
                $when,
                $status,
            );
        }
        if (null === $info['template']) {
            return sprintf(
                $text(
                    /* translators: 1: when the last run handled the post, such as "Today 10:14 UTC", 2: its outcome. */
                    __('Imported by a deleted template, last run %1$s · %2$s', 'flux-importer'),
                ),
                $when,
                $status,
            );
        }

        return sprintf(
            $text(
                /* translators: 1: a template's name, 2: a time, such as "Today 10:14 UTC", 3: an outcome. */
                __('Imported by %1$s, last run %2$s · %3$s', 'flux-importer'),
            ),
            $text($info['template']),
            $when,
            $status,
        );
    }

    /**
     * A time as the Imports page says it, in UTC: "Today 10:14 UTC", "Yesterday 10:14 UTC", or the day and month, with
     * the year when it isn't this year ("24 Nov 10:14 UTC").
     */
    public static function when(string $iso, int $now): string
    {
        $at = strtotime($iso);
        if (false === $at) {
            return $iso;
        }
        $utc = new DateTimeZone('UTC');
        $time = gmdate('H:i', $at);
        $day = static fn (int $time): int => (int) strtotime(gmdate('Y-m-d', $time) . ' UTC');
        $days = (int) round(($day($now) - $day($at)) / DAY_IN_SECONDS);
        if (0 === $days) {
            /* translators: %s: a time such as "18:38". */
            return sprintf(__('Today %s UTC', 'flux-importer'), $time);
        }
        if (1 === $days) {
            /* translators: %s: a time such as "18:38". */
            return sprintf(__('Yesterday %s UTC', 'flux-importer'), $time);
        }
        $date = (string) wp_date(gmdate('Y', $at) === gmdate('Y', $now) ? 'j M' : 'j M Y', $at, $utc);

        /* translators: 1: a date such as "24 Nov", 2: a time such as "18:38". */
        return sprintf(__('%1$s %2$s UTC', 'flux-importer'), $date, $time);
    }

    /**
     * A record's status in words, as the run log names it.
     */
    public static function status(string $status): string
    {
        return match ($status) {
            'writing' => __('Writing', 'flux-importer'),
            'created' => __('Created', 'flux-importer'),
            'updated' => __('Updated', 'flux-importer'),
            'unchanged' => __('Unchanged', 'flux-importer'),
            'locked' => __('Locked', 'flux-importer'),
            'conflict' => __('Conflict', 'flux-importer'),
            'failed' => __('Failed', 'flux-importer'),
            'planned' => __('Planned', 'flux-importer'),
            'filtered' => __('Filtered', 'flux-importer'),
            'reverted' => __('Reverted', 'flux-importer'),
            'removed' => __('Removed', 'flux-importer'),
            default => $status,
        };
    }

    /**
     * The job's row on the Imports page's Jobs tab, as the run emails link it.
     */
    public static function jobUrl(int $jobId): string
    {
        return admin_url('admin.php?page=flux-importer&tab=jobs&job=' . $jobId);
    }

    /**
     * Re-import, or why it can't be offered.
     *
     * @param int                  $postId The post.
     * @param array<string, mixed> $info   Its latest import.
     * @phpstan-param array{jobId: int, kind: string, templateId: string, template: ?string, sourceKind: string,
     *     sourceRef: string} $info
     */
    private function reimportPart(int $postId, array $info): void
    {
        if ('' !== $info['templateId'] && null === $info['template']) {
            // Its saved template is gone: a re-import could only be refused.
            printf(
                '<p>%s</p>',
                esc_html__('Its template was deleted: start a new import to import this post again.', 'flux-importer'),
            );
            return;
        }
        $import = 'rollback' === $info['kind'] ? $this->jobs->find((int) $info['sourceRef']) : null;
        $sourceKind = 'rollback' === $info['kind'] ? (string) ($import['sourceKind'] ?? '') : $info['sourceKind'];
        if (JobSource::SOURCE !== $sourceKind) {
            printf('<p>%s</p>', esc_html__(
                'Re-import needs a saved source, and this post came from an uploaded file. Start a new import instead.',
                'flux-importer',
            ));
            return;
        }
        printf('<p>%s</p>', esc_html__(
            'Dry runs this post\'s record from the source\'s last fetch. Nothing changes until you run the import.',
            'flux-importer',
        ));
        $url = add_query_arg(
            ['action' => self::ACTION, 'post' => $postId, '_wpnonce' => wp_create_nonce(self::ACTION . '_' . $postId)],
            admin_url('admin-post.php'),
        );
        printf(
            '<p><a class="button" href="%s">%s</a></p>',
            esc_url($url),
            esc_html__('Re-import this post', 'flux-importer'),
        );
    }

    /**
     * Why the last re-import of this post was refused, once, when the redirect back says one was.
     */
    private function failure(int $postId): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only says whether to look; nothing changes.
        if (! isset($_GET[self::FAILED_ARG])) {
            return;
        }
        $key = self::FAILURE_TRANSIENT . get_current_user_id();
        $failure = get_transient($key);
        if (! is_array($failure) || $postId !== (int) ($failure['post'] ?? 0)) {
            return;
        }
        delete_transient($key);
        printf(
            '<div class="notice notice-error inline" role="alert"><p>%s</p></div>',
            esc_html(sprintf(
                /* translators: %s: why the dry run was refused. */
                __('The dry run could not start: %s', 'flux-importer'),
                (string) ($failure['message'] ?? ''),
            )),
        );
    }
}
