<?php

declare(strict_types=1);

namespace FluxImporter\Template;

use FluxImporter\Expressions\JsonValue;

/**
 * What the wizard's WordPress publish warning keeps for a saved template (connectors.md §2.18.5, D43), beside the
 * template and not in the template format, so a template file and an export never carry it:
 *
 * - **The inserted filter.** The wizard records the filter `status = 'publish' and protected = false` when it inserts
 *   it; never found by matching a filter's text. The record holds the text it inserted and lapses (is dropped) as soon
 *   as the template's `source.filter` is anything else, so editing it back doesn't bring it back.
 * - **The dismissal.** The admin dismissed the warning for this template.
 *
 * Both sit in one option, by template id, read with the template (`TemplatesEndpoint`).
 */
final class PublishWarnings
{
    public const OPTION = 'flux_importer_publish_warnings';

    /**
     * What the routes show: whether the template still carries the filter the wizard inserted, and whether the
     * warning was dismissed for it.
     *
     * @return array{filterInserted: bool, dismissed: bool}
     */
    public static function of(string $templateId, mixed $template): array
    {
        $entry = self::all()[$templateId] ?? [];
        $filter = $entry['filter'] ?? null;

        return [
            'filterInserted' => is_string($filter) && $filter === self::filterOf($template),
            'dismissed'      => true === ($entry['dismissed'] ?? false),
        ];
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
        $all = self::all();
        $entry = $all[$templateId] ?? [];
        if (array_key_exists('insertedFilter', $given)) {
            $entry['filter'] = is_string($given['insertedFilter'])
                && $given['insertedFilter'] === self::filterOf($template) ? $given['insertedFilter'] : null;
        }
        if (array_key_exists('dismissed', $given)) {
            $entry['dismissed'] = true === $given['dismissed'];
        }
        $all[$templateId] = $entry;
        self::write($all, $templateId, $template);
    }

    /**
     * Drops the record of a template whose `source.filter` is no longer the one the wizard inserted (a save that
     * changed it).
     */
    public static function lapse(string $templateId, mixed $template): void
    {
        $all = self::all();
        if (isset($all[$templateId])) {
            self::write($all, $templateId, $template);
        }
    }

    public static function forget(string $templateId): void
    {
        $all = self::all();
        if (isset($all[$templateId])) {
            unset($all[$templateId]);
            update_option(self::OPTION, $all, false);
        }
    }

    /**
     * @param array<string, array<string, mixed>> $all
     */
    private static function write(array $all, string $templateId, mixed $template): void
    {
        $entry = $all[$templateId];
        if (is_string($entry['filter'] ?? null) && $entry['filter'] !== self::filterOf($template)) {
            $entry['filter'] = null;
        }
        if (null === ($entry['filter'] ?? null) && true !== ($entry['dismissed'] ?? false)) {
            unset($all[$templateId]);
        } else {
            $all[$templateId] = $entry;
        }
        update_option(self::OPTION, $all, false);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function all(): array
    {
        $all = get_option(self::OPTION, []);

        return is_array($all) ? array_filter($all, 'is_array') : [];
    }

    private static function filterOf(mixed $template): ?string
    {
        $plain = json_decode(JsonValue::encode($template), true);
        $filter = is_array($plain) ? ($plain['source']['filter'] ?? null) : null;

        return is_string($filter) ? $filter : null;
    }
}
