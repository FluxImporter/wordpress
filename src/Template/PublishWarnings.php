<?php

declare(strict_types=1);

namespace FluxImporter\Template;

use FluxImporter\Expressions\JsonValue;

/**
 * The publish warning (connectors.md §2.18.5, D43, D50): what the wizard keeps beside a saved template, and the
 * warning every job for a saved `wordpress`, `shopify` or `woocommerce` source carries when it publishes unguarded,
 * worded for the source's resource (`GUARDS`).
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
 * **The job warning.** `forJob()` gives the guard's text for a job that publishes posts (a mapped `post_status` that
 * can give `publish`, which overrides the job option; else the job option `publish` or `publishAt`) unless the
 * template carries the inserted filter and `rules.missing: {action: "unpublish"}` and the job runs that rule (a
 * schedule's or an agent's `missing: false` doesn't), or the warning was dismissed for the template.
 * `JobRunner::create()` adds it to the warnings of every job and dry run of a saved source of `KINDS`: the wizard's,
 * a schedule's, an agent's and a re-run.
 * The wizard (`wizard/state.js`) and the schedule dialog read the same rule from `imports/publishWarning.js`.
 */
final class PublishWarnings
{
    public const OPTION_PREFIX = 'flux_importer_publish_warning_';

    /**
     * The source kinds whose jobs carry the warning (D43; D50 adds `shopify` and `woocommerce`). Mirrors
     * `PUBLISH_WARNING_KINDS` in `imports/publishWarning.js`.
     */
    public const KINDS = ['wordpress', 'shopify', 'woocommerce'];

    /** The key of a kind's guard that holds for every resource (a `wordpress` source has no `resource`). */
    public const ANY_RESOURCE = '*';

    /** The resource a source reads when its config names none (Shopify and WooCommerce both). */
    public const DEFAULT_RESOURCE = 'products';

    /** What every warning ends with, verbatim from connectors.md §2.18.5 (D50). */
    public const ADVICE = 'Use the wizard\'s filter and unpublish rule, or keep publish off (on WordPress, map the '
        . 'status to draft).';

    /** The `wordpress` warning, verbatim from connectors.md §2.18.5. */
    public const TEXT = 'This job publishes WordPress posts. Posts that are private, protected or drafts at the '
        . 'source, now or later, can be published here. ' . self::ADVICE;

    /**
     * Each guard by source kind and then by the source's `config.resource` (`resourceOf()`; `ANY_RESOURCE` for every
     * one): the filter the wizard offers and inserts, and the warning a job carries without it (connectors.md
     * §2.18.5, D43, D50). A kind's resource without one (Shopify collections, WooCommerce categories: no status at the
     * source) has no filter and no warning. Mirrors `PUBLISH_GUARDS` in `imports/publishWarning.js`.
     */
    public const GUARDS = [
        'wordpress'   => [
            self::ANY_RESOURCE => ['filter' => "status = 'publish' and protected = false", 'text' => self::TEXT],
        ],
        'shopify'     => [
            'products' => [
                'filter' => "status = 'ACTIVE'",
                'text'   => 'This job publishes Shopify products. Products that aren\'t active at the source, now or '
                    . 'later, can be published here. ' . self::ADVICE,
            ],
            'articles' => [
                'filter' => 'isPublished = true',
                'text'   => 'This job publishes Shopify articles. Articles that are hidden at the source, now or '
                    . 'later, can be published here. ' . self::ADVICE,
            ],
            'pages'    => [
                'filter' => 'isPublished = true',
                'text'   => 'This job publishes Shopify pages. Pages that are hidden at the source, now or later, can '
                    . 'be published here. ' . self::ADVICE,
            ],
        ],
        'woocommerce' => [
            'products' => [
                'filter' => "status = 'publish'",
                'text'   => 'This job publishes WooCommerce products. Products that are private, drafts or pending at '
                    . 'the source, now or later, can be published here. ' . self::ADVICE,
            ],
        ],
    ];

    /**
     * The resource a source's config reads: its `resource` when it is text, else `products`.
     */
    public static function resourceOf(mixed $config): string
    {
        $resource = is_array($config) ? ($config['resource'] ?? null) : null;

        return is_string($resource) ? $resource : self::DEFAULT_RESOURCE;
    }

    /**
     * The guard of a source of `$kind` reading `$resource`, or null when it has none.
     *
     * @return array{filter: string, text: string}|null
     */
    public static function guardOf(string $kind, string $resource): ?array
    {
        $byResource = self::GUARDS[$kind] ?? null;
        if (null === $byResource) {
            return null;
        }

        return $byResource[$resource] ?? $byResource[self::ANY_RESOURCE] ?? null;
    }

    /**
     * Whether `$filter` is `$guard`, alone or after a filter the wizard kept (`(<kept>) and <guard>`, as
     * `guardedFilter()` in `imports/publishWarning.js` writes it).
     */
    public static function carries(?string $filter, string $guard): bool
    {
        return null !== $filter && ($filter === $guard || str_ends_with($filter, ') and ' . $guard));
    }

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
     * The warning a job of the template carries, or null (see the class docblock): the guard's text for a source of
     * `$kind` reading `$resource`, none when that resource has no guard. The inserted filter guards only when it
     * carries that resource's own filter. `$templateId` `''` is a one-off run, which has no record and runs no missing
     * phase.
     */
    public static function forJob(
        string $templateId,
        mixed $template,
        bool $publish,
        bool $runsMissing,
        string $kind = 'wordpress', // phpcs:ignore WordPress.WP.CapitalPDangit.Misspelled -- the source kind.
        string $resource = self::DEFAULT_RESOURCE
    ): ?string {
        $guard = self::guardOf($kind, $resource);
        $plain = self::plain($template);
        if (null === $guard || ! self::publishes($plain, $publish)) {
            return null;
        }
        $record = '' === $templateId
            ? ['filterInserted' => false, 'dismissed' => false]
            : self::of($templateId, $template);
        $guarded = $record['filterInserted'] && self::carries($plain['source']['filter'], $guard['filter'])
            && $runsMissing && 'unpublish' === ($plain['rules']['missing']['action'] ?? null);

        return $guarded || $record['dismissed'] ? null : $guard['text'];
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
