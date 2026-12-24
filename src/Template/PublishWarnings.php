<?php

declare(strict_types=1);

namespace FluxImporter\Template;

use FluxImporter\Expressions\JsonValue;

/**
 * The WordPress publish warning (connectors.md §2.18.5, D43): what the wizard keeps beside a saved template, and the
 * warning every job for a saved `wordpress` source carries when it publishes unguarded.
 *
 * Kept beside the template, never in the template format, so a template file and an export never carry it:
 *
 * - **The inserted filter.** The wizard records the filter it inserts (`status = 'publish' and protected = false`,
 *   combined with a filter already there); never found by matching a filter's text. The record holds the text it
 *   inserted and counts only while the template's `source.filter` is exactly that text; a save that changes the filter
 *   (`TemplatesEndpoint::update`, the only route that writes a template's filter today) drops it, so editing it back
 *   doesn't bring it back. A path that writes templates without going through `lapse()` still can't make a changed
 *   filter count, since `of()` compares on every read.
 * - **The dismissal.** The admin dismissed the warning for this template.
 *
 * Each template's record is its own option (`OPTION_PREFIX` and the template id), so two templates saved at once never
 * drop each other's.
 *
 * **The job warning.** `forJob()` gives `TEXT` for a job that publishes posts (a mapped `post_status` that can give
 * `publish`, which overrides the job option; else the job option `publish` or `publishAt`) unless the template carries
 * the inserted filter and `rules.missing: {action: "unpublish"}` and the job runs that rule (a schedule's or an agent's
 * `missing: false` doesn't), or the warning was dismissed for the template. `JobRunner::create()` adds it to the
 * warnings of every job and dry run of a saved `wordpress` source: the wizard's, a schedule's, an agent's and a re-run.
 * The wizard (`wizard/state.js`) and the schedule dialog read the same rule from `imports/publishWarning.js`.
 */
final class PublishWarnings
{
    public const OPTION_PREFIX = 'flux_importer_publish_warning_';

    /**
     * The source kinds whose jobs carry the warning (ruling 12-24: `shopify` and `woocommerce` join in Wave 5C).
     * Mirrors `PUBLISH_WARNING_KINDS` in `imports/publishWarning.js`.
     */
    public const KINDS = ['wordpress'];

    /**
     * The filter the wizard offers and inserts, by source kind (connectors.md §2.18.5); a kind of `KINDS` without one
     * has no guard to offer. Mirrors `GUARD_FILTERS` in `imports/publishWarning.js`.
     */
    public const FILTERS = ['wordpress' => "status = 'publish' and protected = false"];

    /** The warning, verbatim from connectors.md §2.18.5. */
    public const TEXT = 'This job publishes WordPress posts. Posts that are private, protected or drafts at the '
        . 'source, now or later, can be published here. Use the wizard\'s filter and unpublish rule, or keep '
        . 'publish off (on WordPress, map the status to draft).';

    /**
     * What the routes show: whether the template still carries the filter the wizard inserted, and whether the
     * warning was dismissed for it.
     *
     * @return array{filterInserted: bool, dismissed: bool}
     */
    public static function of(string $templateId, mixed $template): array
    {
        $entry = self::entry($templateId);
        $filter = $entry['filter'] ?? null;

        return [
            'filterInserted' => is_string($filter) && $filter === self::plain($template)['source']['filter'],
            'dismissed'      => true === ($entry['dismissed'] ?? false),
        ];
    }

    /**
     * The warning a job of the template carries, or null (see the class docblock). `$templateId` `''` is a one-off
     * run, which has no record and runs no missing phase.
     */
    public static function forJob(string $templateId, mixed $template, bool $publish, bool $runsMissing): ?string
    {
        $plain = self::plain($template);
        if (! self::publishes($plain, $publish)) {
            return null;
        }
        $record = '' === $templateId
            ? ['filterInserted' => false, 'dismissed' => false]
            : self::of($templateId, $template);
        $guarded = $record['filterInserted'] && $runsMissing
            && 'unpublish' === ($plain['rules']['missing']['action'] ?? null);

        return $guarded || $record['dismissed'] ? null : self::TEXT;
    }

    /**
     * Whether a job of the template publishes posts: a mapped `post_status` that can give `publish` (any mapping but a
     * text constant other than `publish`), else the job option or `publishAt`. Mirrors `publishes()` in
     * `imports/publishWarning.js`.
     *
     * @param array<string, mixed> $plain The template as plain arrays.
     */
    public static function publishes(array $plain, bool $publish): bool
    {
        if ('post' !== ($plain['target']['entity'] ?? null)) {
            return false;
        }
        $status = $plain['fields']['post_status'] ?? null;
        if (is_array($status)) {
            if (array_key_exists('from', $status) || ! is_string($status['expr'] ?? null)) {
                return true;
            }
            if (1 === preg_match('/^\s*([\'"])([^\'"]*)\1\s*$/D', $status['expr'], $m)) {
                return 'publish' === $m[2];
            }

            return true;
        }

        return $publish || null !== ($plain['publishAt'] ?? null);
    }

    /**
     * Why a request's `publishWarning` can't be saved, or null: an object with an optional `insertedFilter` (text or
     * null) and an optional `dismissed` (true or false).
     */
    public static function problem(mixed $given): ?string
    {
        $message = 'publishWarning is an object with an optional insertedFilter (text or null) and an optional '
            . 'dismissed (true or false)';
        if ($given instanceof \stdClass) {
            $given = get_object_vars($given);
        }
        if (! is_array($given) || ([] !== $given && array_is_list($given))) {
            return $message;
        }
        foreach ($given as $key => $value) {
            $fits = match ($key) {
                'insertedFilter' => null === $value || is_string($value),
                'dismissed'      => is_bool($value),
                default          => false,
            };
            if (! $fits) {
                return $message;
            }
        }

        return null;
    }

    /**
     * Saves what a request says (checked with `problem()`) for the template as saved. A filter is recorded only when
     * the template holds exactly that filter; a key the request leaves out keeps its stored value. Then lapses a
     * record the template no longer carries.
     *
     * @param array<string, mixed> $given
     */
    public static function save(string $templateId, mixed $template, array $given): void
    {
        $entry = self::entry($templateId);
        if (array_key_exists('insertedFilter', $given)) {
            $inserted = $given['insertedFilter'];
            $entry['filter'] = is_string($inserted) && $inserted === self::plain($template)['source']['filter']
                ? $inserted
                : null;
        }
        if (array_key_exists('dismissed', $given)) {
            $entry['dismissed'] = true === $given['dismissed'];
        }
        self::write($templateId, $entry, $template);
    }

    /**
     * Drops the record of a template whose `source.filter` is no longer the one the wizard inserted (a save that
     * changed it).
     */
    public static function lapse(string $templateId, mixed $template): void
    {
        $entry = self::entry($templateId);
        if ([] !== $entry) {
            self::write($templateId, $entry, $template);
        }
    }

    public static function forget(string $templateId): void
    {
        delete_option(self::OPTION_PREFIX . $templateId);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function write(string $templateId, array $entry, mixed $template): void
    {
        if (is_string($entry['filter'] ?? null) && $entry['filter'] !== self::plain($template)['source']['filter']) {
            $entry['filter'] = null;
        }
        if (null === ($entry['filter'] ?? null) && true !== ($entry['dismissed'] ?? false)) {
            self::forget($templateId);

            return;
        }
        // Autoloaded: the templates list reads one per row.
        update_option(self::OPTION_PREFIX . $templateId, $entry, true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function entry(string $templateId): array
    {
        $entry = get_option(self::OPTION_PREFIX . $templateId, []);

        return is_array($entry) ? $entry : [];
    }

    /**
     * The template as plain arrays, with `source.filter` read as text or null.
     *
     * @return array<string, mixed>
     */
    private static function plain(mixed $template): array
    {
        $plain = json_decode(JsonValue::encode($template), true);
        $plain = is_array($plain) ? $plain : [];
        $filter = is_array($plain['source'] ?? null) ? ($plain['source']['filter'] ?? null) : null;
        $plain['source'] = (is_array($plain['source'] ?? null) ? $plain['source'] : []) + ['filter' => null];
        $plain['source']['filter'] = is_string($filter) ? $filter : null;

        return $plain;
    }
}
