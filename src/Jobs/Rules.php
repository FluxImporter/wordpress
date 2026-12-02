<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

/**
 * EmDash's record rules (`engine/rules.ts`, `engine/jobs.ts`; parity slice 8, spec M1, M2, M4, M7): the `rules.mode`
 * skip, `updateFields` narrowing, which mappings `protectEdited` keeps, and the missing phase's limit. Every function
 * answers each case of the shared `rules-cases.json` as EmDash does.
 *
 * @phpstan-type Change array{field: string, before: mixed, after: mixed}
 * @phpstan-type Warning array{field: string, code: string, message: string}
 */
final class Rules
{
    public const EXISTS_MESSAGE = 'Skipped: the entry exists and the import only creates entries (mode create)';

    public const NOT_FOUND_MESSAGE = 'Skipped: no entry has this key and the import only updates entries (mode update)';

    public const FIELD_EDITED_MESSAGE =
        'Not updated: the value was changed outside the import since the import last wrote it';

    /** The missing phase's limit when neither the template nor the job sets one. */
    public const MAX_PERCENT_DEFAULT = 25;

    /**
     * Why `rules.mode` skips the record (Ruling 35), or null: `update` with no entity, or `create` with an entity that
     * isn't the record's own (its earlier row `writing`, or naming that entity).
     *
     * @return array{code: string, message: string}|null
     */
    public static function modeSkip(
        string $mode,
        int|string|null $entity,
        ?string $priorStatus,
        int|string|null $priorEntity
    ): ?array {
        if ('update' === $mode && null === $entity) {
            return ['code' => 'not_found', 'message' => self::NOT_FOUND_MESSAGE];
        }
        if ('create' !== $mode || null === $entity) {
            return null;
        }
        $own = null !== $priorStatus && (RecordRow::WRITING === $priorStatus || $priorEntity === $entity);

        return $own ? null : ['code' => 'exists', 'message' => self::EXISTS_MESSAGE];
    }

    /**
     * The mapping names an update of an existing entity plans, compares and writes (`narrowRecord`): those
     * `updateFields` lists, and `publishAt` always; every name when it lists none.
     *
     * @param  list<string>      $names
     * @param  list<string>|null $listed
     * @return list<string>
     */
    public static function narrow(array $names, ?array $listed): array
    {
        if (null === $listed) {
            return $names;
        }

        return array_values(array_filter(
            $names,
            static fn (string $name): bool => 'publishAt' === $name || in_array($name, $listed, true),
        ));
    }

    /**
     * The mappings edited since the import last wrote them (`editedMappings`): the written state keeps no fingerprint
     * for the name, or one other than the entity's value now. With no written state at all, every name.
     *
     * @param  list<string>               $names
     * @param  array<string, string>|null $written
     * @param  array<string, string>      $current
     * @return list<string>
     */
    public static function edited(array $names, ?array $written, array $current): array
    {
        $edited = [];
        foreach ($names as $name) {
            $stored = $written[$name] ?? null;
            if (null === $stored || $stored !== ($current[$name] ?? null)) {
                $edited[] = $name;
            }
        }

        return $edited;
    }

    /**
     * Whether two fingerprint maps hold the same names with the same fingerprints (`sameFields`); null is empty.
     *
     * @param array<string, string>|null $a
     * @param array<string, string>      $b
     */
    public static function sameFields(?array $a, array $b): bool
    {
        $left = $a ?? [];
        if (count($left) !== count($b)) {
            return false;
        }
        foreach ($b as $key => $value) {
            if (! array_key_exists($key, $left) || $left[$key] !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * The plan without the guarded mappings' changes (`protectPlan`): each guarded name of the record, `slug` first,
     * gets the `field_edited` warning; an update left without changes is `unchanged`. `publishAt` is no mapping a
     * change can be guarded by.
     *
     * @param  array{action: string, changes: list<Change>} $plan
     * @param  list<string>                                 $names   The record's mapping names, in its order.
     * @param  list<string>                                 $guarded
     * @return array{
     *     plan: array{action: string, changes: list<Change>},
     *     protected: list<string>,
     *     warnings: list<Warning>
     * }
     */
    public static function protect(array $plan, array $names, array $guarded): array
    {
        $ordered = array_merge(
            array_values(array_filter($names, static fn (string $n): bool => 'slug' === $n)),
            array_values(array_filter($names, static fn (string $n): bool => 'slug' !== $n)),
        );
        $protected = array_values(array_filter($ordered, static fn (string $n): bool => in_array($n, $guarded, true)));
        $warnings = array_map(
            static fn (string $field): array => [
                'field' => $field,
                'code' => 'field_edited',
                'message' => self::FIELD_EDITED_MESSAGE,
            ],
            $protected,
        );
        if ([] === $protected) {
            return ['plan' => $plan, 'protected' => $protected, 'warnings' => $warnings];
        }
        $changes = array_values(array_filter(
            $plan['changes'],
            static fn (array $c): bool => 'publishAt' === $c['field'] || ! in_array($c['field'], $protected, true),
        ));
        $action = 'update' === $plan['action'] && [] === $changes ? 'unchanged' : $plan['action'];

        return [
            'plan' => ['action' => $action, 'changes' => $changes],
            'protected' => $protected,
            'warnings' => $warnings,
        ];
    }

    /**
     * The missing phase's limit for a job (`missingLimitOf`): null when the template has no `rules.missing`, false
     * when the job option turns it off, else the option's `maxPercent`, the template's, or 25.
     *
     * @param  array<string, mixed>|null $rule   The template's `rules.missing`.
     * @param  mixed                     $option The job option `missing`: false, `{maxPercent}` or null.
     * @return array{maxPercent: int}|false|null
     */
    public static function missingLimit(?array $rule, mixed $option): array|false|null
    {
        if (null === $rule) {
            return null;
        }
        if (false === $option) {
            return false;
        }
        if (is_array($option) && is_int($option['maxPercent'] ?? null)) {
            return ['maxPercent' => $option['maxPercent']];
        }

        return ['maxPercent' => is_int($rule['maxPercent'] ?? null) ? $rule['maxPercent'] : self::MAX_PERCENT_DEFAULT];
    }
}
