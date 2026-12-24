<?php

declare(strict_types=1);

namespace FluxImporter\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Readers\ReaderError;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Sources\Readers\SourcePaths;
use InvalidArgumentException;
use stdClass;
use Throwable;

// phpcs:disable Generic.Metrics.CyclomaticComplexity.MaxExceeded,Generic.Metrics.NestingLevel.MaxExceeded

/**
 * Presets (Wave 1 design appendix §2, `docs/shared/presets/README.md`): a mapping for a well-known feed shape that an
 * add-on supplies through the filter `flux_importer/presets`, as variants of a template keyed by roles. The free
 * plugin offers none of its own. Applying one gives an ordinary template: no template key records the preset.
 *
 * Each filter item is `['file' => <the preset file as an array>, 'require' => callable(): ?WP_Error]`. `require` is
 * the add-on's own check: `presets/apply` asks it first and answers its refusal. A preset with a
 * problem, a repeated id or no `require` is left out and logged with `_doing_it_wrong`, never fatally.
 */
final class Presets
{
    public const FILTER = 'flux_importer/presets';

    public const FORMAT = 'fluximporter.preset';

    /** The records each variant is tried on: the wizard's sample (`SampleEndpoint::SAMPLE_MAX`, EmDash's 20). */
    public const SAMPLE_MAX = 20;

    private const ID_RE = '/^[a-z0-9-]{1,64}$/D';

    private const KEYS = [
        'format', 'formatVersion', 'id', 'label', 'description', 'sources', 'variants', 'roles', 'taxonomies',
    ];

    /** The most source kinds a preset's `sources` lists (Wave 6 design appendix §3.1). */
    private const SOURCES_MAX = 16;

    private const VARIANT_KEYS = ['id', 'label', 'requires', 'template'];

    /** A role's key for its WordPress target, as the preset file spells it. */
    private const TARGET = 'wordpress'; // phpcs:ignore WordPress.WP.CapitalPDangit.Misspelled -- a key, not the name.

    private const ROLE_KEYS = ['label', 'match', self::TARGET];

    /** What a preset's template leaves to the site and the wizard. */
    private const NOT_IN_TEMPLATE = ['collection', 'locale', 'target', 'bylines', 'translationOf', 'publishAt'];

    /**
     * The WordPress core fields a role may name; anything else is a `meta:<key>`. `post_status` is the `wordpress`
     * preset's status role (connectors.md §2.18.5, D43), which overrides the job option `publish` for each record.
     */
    private const WORDPRESS_FIELDS = ['post_title', 'post_content', 'post_excerpt', 'post_thumbnail', 'post_status'];

    private const TARGET_RULE = 'Map to post_title, post_content, post_excerpt, post_thumbnail, post_status or a '
        . 'meta:<key>';

    /**
     * The valid presets the filter adds, by id, in the order added.
     *
     * @return array<string, array{file: array<string, mixed>, require: callable}>
     */
    public static function registered(): array
    {
        try {
            /** @var mixed $given */
            $given = apply_filters(self::FILTER, []);
        } catch (Throwable) {
            self::wrong('A listener failed, so no preset is listed');
            return [];
        }
        $presets = [];
        foreach (is_array($given) ? $given : [] as $i => $item) {
            if (! is_array($item) || ! array_key_exists('file', $item) || ! is_callable($item['require'] ?? null)) {
                self::wrong(sprintf('Item %s is left out: an item is {file, require}, with a callable require', $i));
                continue;
            }
            try {
                $file = self::normal($item['file']);
                $problems = self::problems($file);
            } catch (Throwable) {
                // Nested too deep, or holding a value JSON can't write.
                self::wrong(sprintf('Item %s is left out: its file can\'t be read as JSON', $i));
                continue;
            }
            $id = is_array($file) && is_string($file['id'] ?? null) ? $file['id'] : (string) $i;
            if ([] !== $problems) {
                self::wrong(sprintf('The preset "%s" is left out: %s', $id, $problems[0]));
                continue;
            }
            if (isset($presets[$id])) {
                self::wrong(sprintf('The preset "%s" is left out: another preset has its id', $id));
                continue;
            }
            /** @var array<string, mixed> $file */
            $presets[$id] = ['file' => $file, 'require' => $item['require']];
        }

        return $presets;
    }

    /**
     * Everything wrong with a preset file, each as `path: message`; empty for a valid one. Every variant's template
     * is checked as a template with no target (`TemplateValidator::validate`), its expressions compiled.
     *
     * @return list<string>
     */
    public static function problems(mixed $raw): array
    {
        $preset = self::object(self::normal($raw));
        if (null === $preset) {
            return ['(root): A preset is an object'];
        }
        $problems = self::unknownKeys($preset, self::KEYS, '');
        if (self::FORMAT !== ($preset['format'] ?? null)) {
            $problems[] = 'format: Expected "' . self::FORMAT . '"';
        }
        if (1 !== ($preset['formatVersion'] ?? null)) {
            $problems[] = 'formatVersion: Expected 1';
        }
        if (! self::isId($preset['id'] ?? null)) {
            $problems[] = 'id: Use 1 to 64 characters of a-z, 0-9 and -';
        }
        foreach (['label' => 100, 'description' => 300] as $key => $max) {
            if (! self::isText($preset[$key] ?? null, $max)) {
                $problems[] = sprintf('%s: Use 1 to %d characters', $key, $max);
            }
        }
        if (array_key_exists('sources', $preset)) {
            $problems = [...$problems, ...self::sourcesProblems($preset['sources'])];
        }
        $roles = self::object($preset['roles'] ?? null);
        if (null === $roles || [] === $roles) {
            $problems[] = 'roles: Give at least one role';
            $roles = [];
        }
        foreach ($roles as $name => $role) {
            $problems = [...$problems, ...self::roleProblems('roles.' . $name, (string) $name, $role, false)];
        }
        $taxonomies = [];
        if (array_key_exists('taxonomies', $preset)) {
            $taxonomies = self::object($preset['taxonomies']);
            if (null === $taxonomies || [] === $taxonomies) {
                $problems[] = 'taxonomies: Give at least one taxonomy role';
                $taxonomies = [];
            }
            foreach ($taxonomies as $name => $role) {
                $problems = [...$problems, ...self::roleProblems('taxonomies.' . $name, (string) $name, $role, true)];
            }
            // One name, one role: `unmatched` and the reply's `roles` are keyed by it.
            foreach (array_keys($taxonomies) as $name) {
                if (array_key_exists($name, $roles)) {
                    $problems[] = sprintf('taxonomies.%s: "%s" is also a role in roles', $name, $name);
                }
            }
        }
        $variants = $preset['variants'] ?? null;
        if (! is_array($variants) || ! array_is_list($variants) || count($variants) < 1 || count($variants) > 8) {
            return [...$problems, 'variants: Give 1 to 8 variants'];
        }
        $ids = [];
        foreach ($variants as $i => $variant) {
            $at = sprintf('variants[%d]', $i);
            $problems = [...$problems, ...self::variantProblems($at, $variant, $roles, $taxonomies)];
            $id = is_array($variant) ? ($variant['id'] ?? null) : null;
            if (is_string($id) && isset($ids[$id])) {
                $problems[] = sprintf('%s.id: "%s" is given twice', $at, $id);
            }
            if (is_string($id)) {
                $ids[$id] = true;
            }
        }

        return $problems;
    }

    /**
     * Whether the wizard offers a preset for a source of `$sourceKind` (`url`, `upload` or a provider's kind): always
     * without `sources`, else when they list it. Only a filter on the list: `presets/apply` doesn't ask it.
     *
     * @param array<string, mixed> $preset A preset without problems.
     */
    public static function offeredFor(array $preset, string $sourceKind): bool
    {
        return ! isset($preset['sources']) || in_array($sourceKind, $preset['sources'], true);
    }

    /**
     * The first `SAMPLE_MAX` records of the staged file as each variant's `source` block reads it, by variant id. A
     * variant whose block can't read the file has no records.
     *
     * @param  array<string, mixed> $preset A preset without problems.
     * @return array<string, list<mixed>>
     */
    public static function sample(array $preset, string $path, ReaderFactory $readers): array
    {
        $out = [];
        foreach ($preset['variants'] as $variant) {
            $source = self::plain($variant['template']['source'] ?? ['format' => 'csv']);
            $records = [];
            try {
                $reader = $readers->for(is_string($source['format'] ?? null) ? $source['format'] : 'csv');
                foreach ($reader->records($path, $source, []) as $value) {
                    if ($value instanceof ReaderError) {
                        if ($value->fatal) {
                            break;
                        }
                        continue;
                    }
                    $records[] = $value;
                    if (count($records) >= self::SAMPLE_MAX) {
                        break;
                    }
                }
            } catch (InvalidArgumentException) {
                $records = [];
            }
            $out[(string) $variant['id']] = $records;
        }

        return $out;
    }

    /**
     * The variant a staged feed matches (appendix §2.3): the first, in order, that read at least one record and finds
     * a value for each of its `requires` paths in at least one of them; null when none does (`PRESET_NO_MATCH`).
     *
     * @param  array<string, mixed>       $preset           A preset without problems.
     * @param  array<string, list<mixed>> $recordsByVariant Each variant's sampled records, by variant id.
     * @return array<string, mixed>|null
     */
    public static function chooseVariant(array $preset, array $recordsByVariant): ?array
    {
        foreach ($preset['variants'] as $variant) {
            $records = $recordsByVariant[(string) $variant['id']] ?? [];
            if ([] === $records) {
                continue;
            }
            $source = self::plain($variant['template']['source'] ?? []);
            $format = is_string($source['format'] ?? null) ? $source['format'] : 'csv';
            $found = true;
            foreach ($variant['requires'] ?? [] as $path) {
                $has = false;
                foreach ($records as $record) {
                    if (self::hasValue(SourcePaths::resolve($record, (string) $path, $format))) {
                        $has = true;
                        break;
                    }
                }
                if (! $has) {
                    $found = false;
                    break;
                }
            }
            if ($found) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * `PRESET_NO_MATCH`'s message: "This feed doesn't look like <preset label>: none of <variant labels> found
     * records".
     *
     * @param array<string, mixed> $preset
     */
    public static function noMatchMessage(array $preset): string
    {
        $labels = array_map(static fn (array $v): string => (string) $v['label'], $preset['variants']);
        $last = array_pop($labels);
        $list = [] === $labels ? (string) $last : implode(', ', $labels) . ' or ' . $last;

        return sprintf('This feed doesn\'t look like %s: none of %s found records', (string) $preset['label'], $list);
    }

    /**
     * The template a preset's variant gives on a post type (appendix §2.4, "WordPress"). Each role the variant maps
     * whose `wordpress` target is valid there takes that target: `post_thumbnail` needs `thumbnail` support, and a
     * target already taken by an earlier role is left to it. A taxonomy role takes its `wordpress` taxonomy when it is
     * registered for the post type. Every other role the variant maps is unmatched, field roles first, each in the
     * order the preset lists them. `source`, `key`, `slug` and `publishedAt` are the variant's; `rules` is always
     * `{mode: "upsert"}`, never `missing`, so items that leave a feed are left alone. The match names are EmDash's
     * only: WordPress has no field names to score.
     *
     * @param  array<string, mixed> $preset  A preset without problems.
     * @param  array<string, mixed> $variant One of its variants.
     * @return array{template: array<string, mixed>, unmatched: list<string>}
     */
    public static function apply(array $preset, array $variant, string $postType, ?SiteInterface $site = null): array
    {
        $site ??= new WordPressSite();
        $variantTemplate = self::object($variant['template']) ?? [];
        $mapped = self::object($variantTemplate['fields'] ?? null) ?? [];
        $mappedTaxonomies = self::object($variantTemplate['taxonomies'] ?? null) ?? [];
        $thumbnails = $site->supportsThumbnails($postType);
        $registered = $site->taxonomiesOf($postType);

        $fields = [];
        $unmatched = [];
        foreach (self::object($preset['roles']) ?? [] as $role => $definition) {
            $role = (string) $role;
            if (! array_key_exists($role, $mapped)) {
                continue;
            }
            $target = $definition[self::TARGET] ?? null;
            if (
                ! is_string($target)
                || array_key_exists($target, $fields)
                || ('post_thumbnail' === $target && ! $thumbnails)
            ) {
                $unmatched[] = $role;
                continue;
            }
            $fields[$target] = $mapped[$role];
        }
        $taxonomies = [];
        foreach (self::object($preset['taxonomies'] ?? null) ?? [] as $role => $definition) {
            $role = (string) $role;
            if (! array_key_exists($role, $mappedTaxonomies)) {
                continue;
            }
            $taxonomy = $definition[self::TARGET] ?? null;
            if (
                ! is_string($taxonomy)
                || array_key_exists($taxonomy, $taxonomies)
                || ! in_array($taxonomy, $registered, true)
            ) {
                $unmatched[] = $role;
                continue;
            }
            $taxonomies[$taxonomy] = $mappedTaxonomies[$role];
        }

        $template = [
            'version' => 1,
            'source'  => $variantTemplate['source'] ?? ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => $postType],
            'key'     => $variantTemplate['key'],
        ];
        if (array_key_exists('slug', $variantTemplate)) {
            $template['slug'] = $variantTemplate['slug'];
        }
        $template['fields'] = [] === $fields ? JsonValue::emptyObject() : $fields;
        if ([] !== $taxonomies) {
            $template['taxonomies'] = $taxonomies;
        }
        if (array_key_exists('publishedAt', $variantTemplate)) {
            $template['publishedAt'] = $variantTemplate['publishedAt'];
        }
        $template['rules'] = ['mode' => 'upsert'];

        return ['template' => $template, 'unmatched' => $unmatched];
    }

    /**
     * 1 to 16 source kinds; `url` and `upload` match the kind rule too.
     *
     * @return list<string>
     */
    private static function sourcesProblems(mixed $sources): array
    {
        if (
            ! is_array($sources) || ! array_is_list($sources) || [] === $sources
            || count($sources) > self::SOURCES_MAX
        ) {
            return [sprintf('sources: must list 1 to %d source kinds', self::SOURCES_MAX)];
        }
        $problems = [];
        foreach ($sources as $i => $kind) {
            if (! is_string($kind) || 1 !== preg_match(ProviderRegistry::KIND, $kind)) {
                $problems[] = sprintf(
                    'sources[%d]: %s is not url, upload or a source kind',
                    $i,
                    JsonValue::encode($kind),
                );
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>|null $roles
     * @param  array<string, mixed>|null $taxonomies
     * @return list<string>
     */
    private static function variantProblems(string $at, mixed $raw, ?array $roles, ?array $taxonomies): array
    {
        $variant = self::object($raw);
        if (null === $variant) {
            return [$at . ': A variant is an object'];
        }
        $problems = self::unknownKeys($variant, self::VARIANT_KEYS, $at);
        if (! self::isId($variant['id'] ?? null)) {
            $problems[] = $at . '.id: Use 1 to 64 characters of a-z, 0-9 and -';
        }
        if (! self::isText($variant['label'] ?? null, 100)) {
            $problems[] = $at . '.label: Use 1 to 100 characters';
        }
        $requires = $variant['requires'] ?? [];
        if (
            ! is_array($requires)
            || ! array_is_list($requires)
            || [] !== array_filter($requires, static fn (mixed $p): bool => ! is_string($p) || '' === $p)
        ) {
            $problems[] = $at . '.requires: Give paths as text';
        }
        $template = self::object($variant['template'] ?? null);
        if (null === $template) {
            return [...$problems, $at . '.template: A variant has a template object'];
        }
        $at .= '.template';
        foreach (self::NOT_IN_TEMPLATE as $key) {
            if (array_key_exists($key, $template)) {
                $problems[] = sprintf('%s.%s: A preset template takes no %s', $at, $key, $key);
            }
        }
        // A preset imports with upsert and never removes what leaves the feed.
        $rules = self::object($template['rules'] ?? null) ?? [];
        if (array_key_exists('mode', $rules) && 'upsert' !== $rules['mode']) {
            $problems[] = $at . '.rules.mode: A preset imports with "upsert"';
        }
        if (array_key_exists('missing', $rules)) {
            $problems[] = $at . '.rules.missing: A preset never sets it';
        }
        foreach (array_keys(self::object($template['fields'] ?? null) ?? []) as $name) {
            if (! array_key_exists((string) $name, $roles ?? [])) {
                $problems[] = sprintf('%s.fields.%s: "%s" is not a role in roles', $at, $name, $name);
            }
        }
        foreach (array_keys(self::object($template['taxonomies'] ?? null) ?? []) as $name) {
            if (! array_key_exists((string) $name, $taxonomies ?? [])) {
                $problems[] = sprintf('%s.taxonomies.%s: "%s" is not a taxonomy role in taxonomies', $at, $name, $name);
            }
        }
        foreach ((new TemplateValidator())->validate(self::normal($template)) as $problem) {
            $problems[] = '' === $problem->path ? $at . ': ' . $problem->message : $at . '.' . $problem;
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function roleProblems(string $at, string $name, mixed $raw, bool $taxonomy): array
    {
        $problems = [];
        if (1 !== preg_match(TemplateValidator::SLUG_RE, $name)) {
            $problems[] = $at . ': A role is named like a field slug (a-z, then a-z, 0-9 and _, at most 63)';
        }
        $role = self::object($raw);
        if (null === $role) {
            return [...$problems, $at . ': A role is an object'];
        }
        $problems = [...$problems, ...self::unknownKeys($role, self::ROLE_KEYS, $at)];
        if (! self::isText($role['label'] ?? null, 100)) {
            $problems[] = $at . '.label: Use 1 to 100 characters';
        }
        $match = $role['match'] ?? null;
        if (
            ! is_array($match)
            || ! array_is_list($match)
            || count($match) < 1
            || count($match) > 12
            || [] !== array_filter($match, static fn (mixed $m): bool => ! self::isText($m, 100))
        ) {
            $problems[] = $at . '.match: Give 1 to 12 names of 1 to 100 characters';
        }
        if (! array_key_exists(self::TARGET, $role)) {
            return $problems;
        }
        $target = $role[self::TARGET];
        $at .= '.' . self::TARGET;
        if ($taxonomy) {
            if (! is_string($target) || 1 !== preg_match(TemplateValidator::TAXONOMY_NAME_RE, $target)) {
                $problems[] = $at . ': Use 1 to 32 characters of a-z, 0-9, _ and -';
            }
            return $problems;
        }
        $valid = is_string($target) && (
            in_array($target, self::WORDPRESS_FIELDS, true)
            || (str_starts_with($target, 'meta:') && FieldTarget::parse($target, 'post', []) instanceof FieldTarget)
        );
        if (! $valid) {
            $problems[] = $at . ': ' . self::TARGET_RULE;
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed> $object
     * @param  list<string>         $known
     * @return list<string>
     */
    private static function unknownKeys(array $object, array $known, string $at): array
    {
        $problems = [];
        foreach (array_keys($object) as $key) {
            if (! in_array((string) $key, $known, true)) {
                $problems[] = ('' === $at ? '' : $at . '.') . $key . ': Unknown key';
            }
        }

        return $problems;
    }

    /**
     * Whether a sampled value counts as there: not null, not blank text, not an empty list.
     */
    private static function hasValue(mixed $value): bool
    {
        if (null === $value) {
            return false;
        }
        if (is_string($value)) {
            return '' !== ValueConverters::jsTrim($value);
        }
        if (is_array($value) && array_is_list($value)) {
            // As EmDash: a list has a value when one of its items has; any object is a value.
            return [] !== array_filter($value, self::hasValue(...));
        }

        return true;
    }

    private static function isId(mixed $value): bool
    {
        return is_string($value) && 1 === preg_match(self::ID_RE, $value);
    }

    private static function isText(mixed $value, int $max): bool
    {
        if (! is_string($value)) {
            return false;
        }
        $length = ValueConverters::utf16Length($value);

        return $length >= 1 && $length <= $max;
    }

    /**
     * An object as a PHP array: a non-list array, or an empty one (a file decoded with `json_decode(…, true)` has
     * no empty objects); an empty `stdClass` is empty. Null for anything else.
     *
     * @return array<string, mixed>|null
     */
    private static function object(mixed $value): ?array
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        if (! is_array($value) || ([] !== $value && array_is_list($value))) {
            return null;
        }
        $out = [];
        foreach ($value as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }

    /**
     * A preset or template as a template is read (`JsonValue::decodeTemplate`), whatever form it came in.
     */
    private static function normal(mixed $value): mixed
    {
        if (! is_array($value) && ! $value instanceof stdClass) {
            return $value;
        }

        return JsonValue::decodeTemplate(JsonValue::encode($value));
    }

    /**
     * @return array<string, mixed>
     */
    private static function plain(mixed $value): array
    {
        $plain = json_decode(JsonValue::encode($value), true);

        return is_array($plain) ? $plain : [];
    }

    private static function wrong(string $message): void
    {
        _doing_it_wrong(esc_html(self::FILTER), esc_html($message), '1.1.0');
    }
}
