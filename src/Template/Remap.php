<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Template;

use FluxImporter\Expressions\JsonValue;
use stdClass;

// phpcs:disable Generic.Metrics.CyclomaticComplexity.MaxExceeded

/**
 * The re-map step of template import, EmDash's `engine/remap.ts` turned round (template-format.md §6, "EmDash to
 * WordPress"; spec T3, T4). A template made on EmDash has no `target`, and its `fields` keys are collection field
 * slugs; one that went to EmDash and back keeps `target` but maps `title`. `needs()` says what to ask; `apply()`
 * rewrites the body with the answers, `rules.updateFields` included. `target` stands where EmDash has `collection`
 * and `locale`, which WordPress keeps unchanged.
 */
final class Remap
{
    /** EmDash's `remapName`: an answer is 1 to 200 characters. */
    private const NAME_MAX = 200;

    private const ENTITIES = ['post', 'user', 'term'];

    /**
     * What the re-map step asks of `$body`, or null when nothing: `target` when it has none, or when a file another
     * platform wrote names a post type or taxonomy this site lacks, and then every field; with a target kept, each
     * field key of another platform's file that is no WordPress target of its entity; and each taxonomy name
     * WordPress's rule refuses. Anything that isn't an object is left to the template checks.
     *
     * @return array{target: bool, fields: list<array{key: string, type: string, reason: string}>,
     *               taxonomies: list<string>, updateFields: list<string>|null}|null
     */
    public static function needs(mixed $body, bool $foreign, TemplateValidator $validator): ?array
    {
        $body = self::object($body);
        if (null === $body) {
            return null;
        }
        $target = ! array_key_exists('target', $body);
        $entity = null;
        $given = $target ? null : self::object($body['target']);
        if (null !== $given && in_array($given['entity'] ?? null, self::ENTITIES, true)) {
            $entity = (string) $given['entity'];
            $target = $foreign && ! $validator->siteHasTarget($given);
        }
        $fields = [];
        foreach (self::object($body['fields'] ?? null) ?? [] as $key => $mapping) {
            $key = (string) $key;
            $asked = $target
                || ($foreign && null !== $entity && null !== $validator->fieldTargetProblem($key, $entity));
            if ($asked) {
                $type = self::object($mapping)['type'] ?? null;
                $fields[] = ['key' => $key, 'type' => is_string($type) ? $type : '', 'reason' => 'remap'];
            }
        }
        $taxonomies = [];
        foreach (array_keys(self::object($body['taxonomies'] ?? null) ?? []) as $name) {
            $name = (string) $name;
            if (1 !== preg_match(TemplateValidator::TAXONOMY_NAME_RE, $name)) {
                $taxonomies[] = $name;
            }
        }
        if (! $target && [] === $fields && [] === $taxonomies) {
            return null;
        }
        $update = self::object($body['rules'] ?? null)['updateFields'] ?? null;
        $strings = is_array($update) && array_is_list($update)
            && [] === array_filter($update, static fn (mixed $f): bool => ! is_string($f));

        return [
            'target'       => $target,
            'fields'       => $fields,
            'taxonomies'   => $taxonomies,
            'updateFields' => $strings ? $update : null,
        ];
    }

    /**
     * One problem per need, at the path the answer fixes, code `remap` (spec T5).
     *
     * @param  array{target: bool, fields: list<array{key: string, type: string, reason: string}>,
     *               taxonomies: list<string>, updateFields: list<string>|null} $needs
     * @return list<Problem>
     */
    public static function problems(array $needs): array
    {
        $problems = [];
        if ($needs['target']) {
            $problems[] = new Problem(
                'target',
                'Choose what this template imports into: posts, users or terms',
                'remap',
            );
        }
        foreach ($needs['fields'] as $field) {
            // A reference links the template's own post type on WordPress (template-format.md §6; parity slice 11).
            $problems[] = new Problem(
                'fields.' . $field['key'],
                'reference' === $field['type']
                    ? 'Choose where this field is written on WordPress. A reference there links posts of the '
                        . 'template\'s own post type, not the collection it linked before'
                    : 'Choose where this field is written on WordPress',
                'remap',
            );
        }
        foreach ($needs['taxonomies'] as $name) {
            $problems[] = new Problem(
                'taxonomies.' . $name,
                'Choose a WordPress taxonomy for it: names are 1-32 characters of a-z, 0-9, _ and -',
                'remap',
            );
        }

        return $problems;
    }

    /**
     * `$body` with the answers (EmDash `applyRemap`): `target` set, each field and taxonomy renamed, replaced or
     * dropped in order, `publishedAt` dropped when the answers say so (it applies only to a post target,
     * template-format.md §11.2), and `rules.updateFields` rewritten to match. The other keys, `publishedAt` included,
     * carry over. The result still has to pass the template checks.
     *
     * @param  array<int|string, mixed>  $body
     * @param  array<string, mixed>|null $needs What `needs()` asked, so an unanswered need is refused.
     * @return array<int|string, mixed>
     * @throws TemplateError `validation_error` for answers of the wrong shape or that don't fit, `invalid_template`
     *     when two answers land on one key, `remap_update_fields` when no `updateFields` entry is left.
     */
    public static function apply(array $body, mixed $remap, ?array $needs): array
    {
        $answers = self::answers($remap);
        $problems = self::answerProblems($body, $answers, $needs);
        if ([] !== $problems) {
            throw new TemplateError(
                'validation_error',
                'The re-map doesn\'t fit this template: ' . implode('; ', $problems),
                400,
                ['problems' => $problems],
            );
        }
        $fieldAnswers = $answers['fields'];
        $fields = self::renamed('fields', $body['fields'] ?? null, static function (
            string $key,
            mixed $mapping
        ) use (
            $fieldAnswers,
        ): ?array {
            if (! array_key_exists($key, $fieldAnswers)) {
                return [$key, $mapping];
            }
            $answer = $fieldAnswers[$key];
            if (null === $answer) {
                return null;
            }

            return is_string($answer) ? [$answer, $mapping] : [$answer['to'], $answer['mapping']];
        });
        $taxonomyAnswers = $answers['taxonomies'];
        $newName = static fn (string $name): ?string => array_key_exists($name, $taxonomyAnswers)
            ? $taxonomyAnswers[$name]
            : $name;

        $out = $body;
        $out['target'] = $answers['target'];
        $out['fields'] = $fields;
        $dropPublishedAt = $answers['dropPublishedAt'] && array_key_exists('publishedAt', $body);
        if ($dropPublishedAt) {
            unset($out['publishedAt']);
        }
        if (array_key_exists('taxonomies', $body)) {
            $out['taxonomies'] = self::renamed('taxonomies', $body['taxonomies'], static function (
                string $name,
                mixed $mapping
            ) use ($newName): ?array {
                $to = $newName($name);

                return null === $to ? null : [$to, $mapping];
            });
        }
        $rules = self::object($body['rules'] ?? null);
        $listed = $rules['updateFields'] ?? null;
        if (null !== $answers['updateFields']) {
            $rules ??= [];
            $rules['updateFields'] = $answers['updateFields'];
            $out['rules'] = $rules;
        } elseif (null !== $rules && is_array($listed) && array_is_list($listed)) {
            $updateFields = [];
            foreach ($listed as $entry) {
                if (! is_string($entry)) {
                    $updateFields[] = $entry;
                } elseif (str_starts_with($entry, 'taxonomies.')) {
                    $to = $newName(substr($entry, strlen('taxonomies.')));
                    if (null !== $to) {
                        $updateFields[] = 'taxonomies.' . $to;
                    }
                } elseif ('publishedAt' === $entry && $dropPublishedAt) {
                    continue;
                } elseif (! array_key_exists($entry, $fieldAnswers)) {
                    $updateFields[] = $entry;
                } elseif (null !== $fieldAnswers[$entry]) {
                    $answer = $fieldAnswers[$entry];
                    $updateFields[] = is_string($answer) ? $answer : $answer['to'];
                }
            }
            if ([] !== $listed && [] === $updateFields) {
                throw new TemplateError(
                    'remap_update_fields',
                    'Choose which fields to update: every entry of rules.updateFields was dropped',
                    400,
                );
            }
            $rules['updateFields'] = $updateFields;
            $out['rules'] = $rules;
        }

        return $out;
    }

    /**
     * The answers in a fixed form, or `validation_error` with zod-like problems (EmDash's `templateRemap` schema).
     *
     * @return array{target: array<int|string, mixed>|stdClass,
     *               fields: array<string, string|null|array{to: string, mapping: mixed}>,
     *               taxonomies: array<string, string|null>, updateFields: list<string>|null,
     *               dropPublishedAt: bool}
     */
    private static function answers(mixed $remap): array
    {
        $problems = [];
        $r = self::object($remap);
        if (null === $r) {
            self::refuse(['remap: Invalid input: expected object, received ' . self::kind($remap)]);
        }
        $target = $r['target'] ?? null;
        if (! array_key_exists('target', $r)) {
            $problems[] = 'remap.target: Invalid input: expected object, received undefined';
        } elseif (null === self::object($target)) {
            $problems[] = 'remap.target: Invalid input: expected object, received ' . self::kind($target);
        }
        $fields = [];
        $given = self::object($r['fields'] ?? null);
        if (null === $given) {
            $received = array_key_exists('fields', $r) ? self::kind($r['fields']) : 'undefined';
            $problems[] = 'remap.fields: Invalid input: expected record, received ' . $received;
        }
        foreach ($given ?? [] as $key => $answer) {
            $key = (string) $key;
            $replacement = self::object($answer);
            if (null === $answer || self::name($answer)) {
                $fields[$key] = $answer;
            } elseif (
                null !== $replacement
                && self::name($replacement['to'] ?? null)
                && null !== self::object($replacement['mapping'] ?? null)
            ) {
                $fields[$key] = ['to' => (string) $replacement['to'], 'mapping' => $replacement['mapping']];
            } else {
                $problems[] = 'remap.fields.' . $key . ': Invalid input';
            }
        }
        $taxonomies = [];
        if (array_key_exists('taxonomies', $r) && null !== $r['taxonomies']) {
            $named = self::object($r['taxonomies']);
            if (null === $named) {
                $problems[] = 'remap.taxonomies: Invalid input: expected record, received '
                    . self::kind($r['taxonomies']);
            }
            foreach ($named ?? [] as $name => $answer) {
                if (null === $answer || self::name($answer)) {
                    $taxonomies[(string) $name] = $answer;
                } else {
                    $problems[] = 'remap.taxonomies.' . $name . ': Invalid input';
                }
            }
        }
        if (array_key_exists('publishedAt', $r) && null !== $r['publishedAt']) {
            $problems[] = 'remap.publishedAt: Invalid input: expected null, to drop publishedAt';
        }
        $updateFields = null;
        if (array_key_exists('updateFields', $r) && null !== $r['updateFields']) {
            $list = $r['updateFields'];
            $ok = is_array($list) && array_is_list($list) && [] !== $list
                && count($list) <= TemplateValidator::MAX_UPDATE_FIELDS
                && [] === array_filter($list, static fn (mixed $f): bool => ! self::name($f));
            if ($ok) {
                $updateFields = array_map('strval', $list);
            } else {
                $problems[] = sprintf(
                    'remap.updateFields: Invalid input: expected 1 to %d names of 1 to %d characters',
                    TemplateValidator::MAX_UPDATE_FIELDS,
                    self::NAME_MAX,
                );
            }
        }
        if ([] !== $problems) {
            self::refuse($problems);
        }

        return [
            'target'       => $target instanceof stdClass ? $target : (array) $target,
            'fields'       => $fields,
            'taxonomies'   => $taxonomies,
            'updateFields' => $updateFields,
            'dropPublishedAt' => array_key_exists('publishedAt', $r),
        ];
    }

    /**
     * EmDash's `answerProblems`: answers for keys the template doesn't map, and needs left unanswered.
     *
     * @param  array<int|string, mixed>                                                       $body
     * @param  array{target: array<int|string, mixed>|stdClass, fields: array<string, mixed>,
     *               taxonomies: array<string, mixed>, dropPublishedAt: bool} $answers
     * @param  array<string, mixed>|null                                                      $needs
     * @return list<string>
     */
    private static function answerProblems(array $body, array $answers, ?array $needs): array
    {
        $problems = [];
        $mapped = self::object($body['fields'] ?? null) ?? [];
        $named = self::object($body['taxonomies'] ?? null) ?? [];
        foreach (array_keys($answers['fields']) as $key) {
            if (! array_key_exists($key, $mapped)) {
                $problems[] = sprintf('remap.fields.%s: the template maps no field "%s"', $key, $key);
            }
        }
        foreach (array_keys($answers['taxonomies']) as $name) {
            if (! array_key_exists($name, $named)) {
                $problems[] = sprintf('remap.taxonomies.%s: the template maps no taxonomy "%s"', $name, $name);
            }
        }
        foreach (is_array($needs['fields'] ?? null) ? $needs['fields'] : [] as $field) {
            if (! array_key_exists((string) $field['key'], $answers['fields'])) {
                $problems[] = sprintf(
                    'remap.fields.%s: answer with the WordPress target it writes to, or null to drop it',
                    $field['key'],
                );
            }
        }
        foreach (is_array($needs['taxonomies'] ?? null) ? $needs['taxonomies'] : [] as $name) {
            if (! array_key_exists((string) $name, $answers['taxonomies'])) {
                $problems[] = sprintf(
                    'remap.taxonomies.%s: answer with a WordPress taxonomy, or null to drop it',
                    $name,
                );
            }
        }
        $target = $answers['target'] instanceof stdClass ? get_object_vars($answers['target']) : $answers['target'];
        $entity = is_array($target) ? ($target['entity'] ?? null) : null;
        if (
            array_key_exists('publishedAt', $body) && ! $answers['dropPublishedAt']
            && in_array($entity, ['user', 'term'], true)
        ) {
            // template-format.md §11.2: publishedAt applies only to a post target, so the step offers to drop it.
            $problems[] = 'remap.publishedAt: publishedAt applies only to a post target; answer null to drop it';
        }

        return $problems;
    }

    /**
     * The entries of `$map` under their new keys, in their order; two entries under one key are `invalid_template`.
     * An empty result is an empty object, as `{}` is in JSON.
     *
     * @param callable(string, mixed): (array{0: string, 1: mixed}|null) $rename
     * @return array<int|string, mixed>|stdClass
     */
    private static function renamed(string $block, mixed $map, callable $rename): array|stdClass
    {
        $out = [];
        $from = [];
        foreach (self::object($map) ?? [] as $key => $value) {
            $key = (string) $key;
            $entry = $rename($key, $value);
            if (null === $entry) {
                continue;
            }
            [$to, $next] = $entry;
            if (array_key_exists($to, $from)) {
                throw new TemplateError('invalid_template', 'The template is invalid', 400, ['problems' => [
                    sprintf('%s.%s: the re-map maps "%s" and "%s" here', $block, $to, $from[$to], $key),
                ]]);
            }
            $from[$to] = $key;
            $out[$to] = $next;
        }

        return [] === $out ? JsonValue::emptyObject() : $out;
    }

    private static function name(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }
        $length = ValueConverters::utf16Length($value);

        return $length >= 1 && $length <= self::NAME_MAX;
    }

    /**
     * @param list<string> $problems
     */
    private static function refuse(array $problems): never
    {
        throw new TemplateError('validation_error', 'The re-map is invalid', 400, ['problems' => $problems]);
    }

    /**
     * A JSON object as a PHP array (a `stdClass` from `JsonValue::decodeTemplate` included), or null. `[]` is a list,
     * as the validator reads it.
     *
     * @return array<int|string, mixed>|null
     */
    private static function object(mixed $value): ?array
    {
        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }

        return is_array($value) && ! array_is_list($value) ? $value : null;
    }

    private static function kind(mixed $value): string
    {
        return match (true) {
            null === $value => 'null',
            is_bool($value) => 'boolean',
            is_int($value), is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) && array_is_list($value) => 'array',
            default => 'object',
        };
    }
}
