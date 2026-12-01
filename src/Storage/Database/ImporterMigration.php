<?php

declare(strict_types=1);

namespace FluxImporter\Storage\Database;

use FluxImporter\Template\FieldTarget;
use FluxImporter\Template\FilterMigration;
use FluxImporter\Template\TemplateValidator;

// phpcs:disable Generic.Metrics.CyclomaticComplexity.MaxExceeded,Generic.Metrics.NestingLevel.MaxExceeded

/**
 * One row of the rewrite's `fluximporter_importers` as a template (spec §3): every column, `source_config` key and
 * `field_mapping` rule lands in the template or in a note, and nothing is dropped silently. The caller stores the
 * result with the row itself as `original`.
 */
final class ImporterMigration
{
    /** The `source_config` keys the conversion reads or notes on purpose; any other key gets its own note. */
    private const SOURCE_KEYS = [
        'file_type', 'dataPath', 'data_path', 'recordPath', 'element_path', 'delimiter', 'enclosure', 'has_header',
        'file_id', 'path', 'url', 'method', 'headers', 'query', 'body', 'auth', 'pagination',
    ];

    private const API_KEYS = ['url', 'method', 'headers', 'query', 'body', 'auth', 'pagination'];

    /** `field_mapping` keys that are settings, not rules (MappingPreviewer::RESERVED_KEYS). */
    private const RESERVED = [
        'post_type', 'unique_fields', 'unique_field', 'content_template', 'title_source', 'filters', 'filter_logic',
        'importer_id',
    ];

    /** The rewrite's core field names that WordPress's field targets spell differently. */
    private const RENAMED = ['term_name' => 'name', 'term_description' => 'description', 'term_parent' => 'parent'];

    /** The rewrite's slug fields, which become the top-level `slug`. */
    private const SLUGS = ['post' => 'post_name', 'user' => 'user_nicename', 'term' => 'term_slug'];

    /** Where the rewrite's title and `content_template` went, by entity. */
    private const TITLE = ['post' => 'post_title', 'user' => 'display_name', 'term' => 'name'];

    private const CONTENT = ['post' => 'post_content', 'user' => 'description', 'term' => 'description'];

    /** @var list<array{path: string, code: string, message: string}> */
    private array $notes = [];

    /**
     * @param  array<string, mixed> $row The importer row, its JSON columns decoded.
     * @return array{
     *     name: string,
     *     description: string,
     *     template: array<string, mixed>,
     *     notes: list<array{path: string, code: string, message: string}>,
     *     filterRewriteNeeded: bool,
     *     delimiter: ?string
     * }
     */
    public static function convert(array $row): array
    {
        return (new self())->run($row);
    }

    /**
     * The importer's unique fields, in the order its identity joined them: `unique_fields`, else the one
     * `unique_field` of the row or of the mapping.
     *
     * @param  array<string, mixed> $row
     * @return list<string>
     */
    public static function keyFields(array $row): array
    {
        $mapping = self::map($row['field_mapping'] ?? null);
        if (is_array($mapping['unique_fields'] ?? null) && [] !== $mapping['unique_fields']) {
            return array_values(array_map('strval', $mapping['unique_fields']));
        }
        foreach ([$row['unique_field'] ?? '', $mapping['unique_field'] ?? ''] as $field) {
            if ('' !== (string) $field) {
                return [(string) $field];
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed> $row
     * @return array{
     *     name: string,
     *     description: string,
     *     template: array<string, mixed>,
     *     notes: list<array{path: string, code: string, message: string}>,
     *     filterRewriteNeeded: bool,
     *     delimiter: ?string
     * }
     */
    private function run(array $row): array
    {
        $this->notes = [];
        $config = self::map($row['source_config'] ?? null);
        $mapping = self::map($row['field_mapping'] ?? null);
        $settings = self::map($row['settings'] ?? null);
        $entity = (string) ($row['entity_type'] ?? 'post');
        if (! in_array($entity, ['post', 'user', 'term'], true)) {
            $this->note('target.entity', 'unknown_entity', sprintf(
                'The importer wrote "%s" entries, which templates have no target for; set target.entity',
                $entity,
            ));
            $entity = 'post';
        }

        [$source, $delimiter] = $this->source((string) ($row['source_type'] ?? ''), $config);
        $format = (string) $source['format'];
        $template = [
            'version' => 1,
            'source'  => $source,
            'target'  => $this->target($entity, $row, $mapping, $settings),
        ];

        $key = $this->key($row, $format);
        if (null !== $key) {
            $template['key'] = $key;
        }

        $fields = [];
        $taxonomies = [];
        $slug = null;
        foreach ($mapping as $src => $rule) {
            $src = (string) $src;
            if (in_array($src, self::RESERVED, true)) {
                continue;
            }
            $this->rule($src, $rule, $entity, $format, $fields, $taxonomies, $slug);
        }
        $this->title($mapping, $entity, $format, $fields);
        $this->content($mapping, $entity, $fields);
        if (null !== $slug) {
            $template['slug'] = $slug;
        }
        $template['fields'] = [] === $fields ? new \stdClass() : $fields;
        if ([] === $fields) {
            $this->note('fields', 'no_fields', 'The importer mapped no field that converts; map at least one');
        }
        if ([] !== $taxonomies) {
            $template['taxonomies'] = $taxonomies;
        }

        $rewrite = $this->filter($mapping, $row, $config, $template);
        $template['rules'] = ['owner' => (string) ($row['id'] ?? '')];

        return [
            'name'                => (string) ($row['name'] ?? ''),
            'description'         => (string) ($row['description'] ?? ''),
            'template'            => $template,
            'notes'               => $this->notes,
            'filterRewriteNeeded' => $rewrite,
            'delimiter'           => $delimiter,
        ];
    }

    /**
     * @param  array<string, mixed> $config
     * @return array{0: array<string, mixed>, 1: ?string}
     */
    private function source(string $type, array $config): array
    {
        $fileType = strtolower((string) ($config['file_type'] ?? ''));
        $format = match (true) {
            'file' === $type && in_array($fileType, ['csv', 'json', 'xml'], true) => $fileType,
            'csv' === $type, 'xml' === $type => $type,
            'api' === $type => 'json',
            default => null,
        };
        if (null === $format) {
            $this->note('source.format', 'unknown_source', sprintf(
                'The source type "%s"%s has no template format; source.format is csv until you set it',
                $type,
                '' === $fileType ? '' : ' (file type "' . $fileType . '")',
            ));
            $format = 'csv';
        }
        if ('api' === $type) {
            $this->note('source', 'url_source', 'URL sources arrive with a later version; the request settings are '
                . 'kept in the migration notes');
        }
        $source = ['format' => $format];

        $dataPath = $config['dataPath'] ?? $config['data_path'] ?? null;
        if (is_string($dataPath) && '' !== $dataPath) {
            if ('json' === $format) {
                $source['records'] = $dataPath;
            } else {
                $this->note('source.records', 'records_not_converted', sprintf(
                    'The data path "%s" applies to JSON only',
                    $dataPath,
                ));
            }
        }
        $recordPath = $config['recordPath'] ?? $config['element_path'] ?? null;
        if ('xml' === $format) {
            $records = is_string($recordPath) ? self::xmlRecords($recordPath) : null;
            if (null !== $records) {
                $source['records'] = $records;
            } else {
                $this->note('source.records', 'records_not_converted', sprintf(
                    'The record path %s is not a plain element path; set source.records, as in "feed/item"',
                    is_string($recordPath) ? '"' . $recordPath . '"' : '(the default /*/*)',
                ));
            }
        } elseif (is_string($recordPath) && '' !== $recordPath) {
            $this->note('source.records', 'records_not_converted', sprintf(
                'The record path "%s" applies to XML only',
                $recordPath,
            ));
        }

        $delimiter = null;
        if (isset($config['delimiter']) && ',' !== (string) $config['delimiter']) {
            $delimiter = (string) $config['delimiter'];
            $this->note('source', 'delimiter', sprintf(
                'The CSV delimiter "%s" is a source setting: pass it to each job (--delimiter or "delimiter")',
                $delimiter,
            ));
        }
        if (isset($config['enclosure']) && '"' !== (string) $config['enclosure']) {
            $this->note('source', 'enclosure', sprintf(
                'The enclosure "%s" is not supported: the reader always quotes with "',
                (string) $config['enclosure'],
            ));
        }
        if (array_key_exists('has_header', $config) && false === (bool) $config['has_header']) {
            $this->note('source', 'no_header', 'CSV files without a header row are not supported: add one');
        }
        if (isset($config['file_id'])) {
            $this->note('source', 'file', sprintf(
                'The importer read upload %s; a job names its file',
                (string) $config['file_id'],
            ));
        }
        if (isset($config['path'])) {
            $this->note('source', 'file', 'The importer named a server file path; a job names its file');
        }
        foreach (array_keys($config) as $key) {
            $key = (string) $key;
            if (! in_array($key, self::SOURCE_KEYS, true)) {
                $this->note('source', 'unknown_setting', sprintf('The source setting "%s" was not converted', $key));
            } elseif ('api' !== $type && in_array($key, self::API_KEYS, true)) {
                $this->note('source', 'unknown_setting', sprintf('The source setting "%s" was not converted', $key));
            }
        }

        return [$source, $delimiter];
    }

    /**
     * An XPath of plain element names (`/a/b`, `a/b`, two or more) as `source.records`, or null.
     */
    private static function xmlRecords(string $xpath): ?string
    {
        $path = 1 === preg_match('/^\/[^\/]/', $xpath) ? substr($xpath, 1) : $xpath;
        $parts = explode('/', $path);
        if (count($parts) < 2) {
            return null;
        }
        foreach ($parts as $part) {
            if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9._-]*$/D', $part)) {
                return null;
            }
        }

        return $path;
    }

    /**
     * @param  array<string, mixed> $row
     * @param  array<string, mixed> $mapping
     * @param  array<string, mixed> $settings
     * @return array<string, string>
     */
    private function target(string $entity, array $row, array $mapping, array $settings): array
    {
        if ('user' === $entity) {
            return ['entity' => 'user'];
        }
        if ('term' === $entity) {
            $taxonomy = (string) ($settings['taxonomy'] ?? '');
            if ('' === $taxonomy) {
                $this->note(
                    'target.taxonomy',
                    'taxonomy_required',
                    'The importer named no taxonomy; set target.taxonomy',
                );
                return ['entity' => 'term'];
            }
            return ['entity' => 'term', 'taxonomy' => $taxonomy];
        }
        $postType = (string) ($mapping['post_type'] ?? $row['post_type'] ?? 'post');
        $postType = '' === $postType ? 'post' : $postType;

        return ['entity' => 'post', 'postType' => $postType];
    }

    /**
     * @param  array<string, mixed> $row
     * @return array<string, string>|null
     */
    private function key(array $row, string $format): ?array
    {
        $fields = self::keyFields($row);
        if ([] === $fields) {
            $this->note('key', 'key_required', 'The importer had no unique field; set key');
            return null;
        }
        if (1 === count($fields)) {
            return ['from' => self::from($fields[0], $format)];
        }
        $paths = array_map([FilterMigration::class, 'path'], $fields);
        if (in_array(null, $paths, true)) {
            $this->note('key', 'key_required', 'A unique field name has a backtick, which an expression can\'t '
                . 'name; set key');
            return null;
        }
        $this->note('key', 'composite_key', sprintf(
            'The key joins %s with "|"; the migration rewrote the keys of the entries this importer wrote to that form',
            implode(', ', $fields),
        ));

        return ['expr' => implode(' & \'|\' & ', $paths)];
    }

    /**
     * @param array<string, array<string, mixed>> $fields
     * @param array<string, array<string, mixed>> $taxonomies
     * @param array<string, string>|null          $slug
     */
    private function rule(
        string $src,
        mixed $rule,
        string $entity,
        string $format,
        array &$fields,
        array &$taxonomies,
        ?array &$slug
    ): void {
        $dest = is_array($rule) ? (string) ($rule['field'] ?? '') : (is_scalar($rule) ? (string) $rule : '');
        $transform = is_array($rule) ? (string) ($rule['transform'] ?? '') : '';
        $where = 'field_mapping.' . $src;
        if ('' === $dest) {
            $this->note($where, 'rule_not_converted', sprintf('The rule for "%s" has no destination', $src));
            return;
        }
        if ('tax_' === substr($dest, 0, 4) && 'post' === $entity) {
            $taxonomy = substr($dest, 4);
            if (1 !== preg_match(TemplateValidator::TAXONOMY_NAME_RE, $taxonomy)) {
                $this->note(
                    $where,
                    'rule_not_converted',
                    sprintf('"%s" is not a taxonomy name templates accept', $taxonomy),
                );
                return;
            }
            $taxonomies[$taxonomy] = ['from' => self::from($src, $format), 'match' => 'label', 'create' => true];
            $this->note('taxonomies.' . $taxonomy, 'terms_split', 'Values now split on "," into several terms');
            if ('' !== $transform) {
                $this->note('taxonomies.' . $taxonomy, 'transform_dropped', sprintf(
                    'The transform "%s" was dropped',
                    $transform,
                ));
            }
            return;
        }
        if ((self::SLUGS[$entity] ?? '') === $dest) {
            $slug = ['from' => self::from($src, $format)];
            $this->note('slug', 'slug_rule', 'Slugs follow the template rule (lowercase a-z, 0-9 and "-"), not '
                . 'sanitize_title');
            if ('' !== $transform) {
                $this->note('slug', 'transform_dropped', sprintf('The transform "%s" was dropped', $transform));
            }
            return;
        }
        $target = null;
        if ('meta_' === substr($dest, 0, 5)) {
            $target = 'meta:' . substr($dest, 5);
        } elseif ('term' === $entity) {
            $target = self::RENAMED[$dest] ?? null;
        } elseif (in_array($dest, FieldTarget::CORE[$entity], true) && str_starts_with($dest, $entity . '_')) {
            $target = $dest;
        }
        if (null === $target || ! FieldTarget::parse($target, $entity, []) instanceof FieldTarget) {
            $this->note($where, 'rule_not_converted', sprintf(
                '"%s" is not a field a %s template can write; map it again',
                $dest,
                $entity,
            ));
            return;
        }
        $fields[$target] = $this->transform($src, $transform, $format, 'fields.' . $target);
    }

    /**
     * A text mapping of `$src` with the rewrite's transform as an expression.
     *
     * @return array<string, string>
     */
    private function transform(string $src, string $transform, string $format, string $where): array
    {
        $plain = ['type' => 'text', 'from' => self::from($src, $format)];
        if ('' === $transform) {
            return $plain;
        }
        $kept = ['trim', 'lowercase', 'uppercase', 'absint', 'intval', 'to_bool'];
        if ('strip_tags' === $transform || ! in_array($transform, $kept, true)) {
            $this->note($where, 'transform_dropped', sprintf('The transform "%s" has no template equivalent and was '
                . 'dropped', $transform));
            return $plain;
        }
        if ('to_bool' === $transform) {
            $this->note($where, 'transform_changed', 'Booleans read the template\'s true and false words, not PHP\'s '
                . '(bool)');
            return ['type' => 'boolean', 'from' => self::from($src, $format)];
        }
        $p = FilterMigration::path($src);
        if (null === $p) {
            $this->note($where, 'transform_dropped', sprintf('"%s" can\'t be named in an expression, so the transform '
                . '"%s" was dropped', $src, $transform));
            return $plain;
        }
        $truncated = sprintf('($number(%1$s) < 0 ? $ceil($number(%1$s)) : $floor($number(%1$s)))', $p);
        [$type, $expr, $note] = match ($transform) {
            'trim' => ['text', '$trim(' . $p . ')', '$trim also joins runs of inner whitespace'],
            'lowercase' => ['text', '$lowercase(' . $p . ')', '$lowercase changes every letter, where strtolower '
                . 'changed A-Z only'],
            'uppercase' => ['text', '$uppercase(' . $p . ')', '$uppercase changes every letter, where strtoupper '
                . 'changed a-z only'],
            'absint' => ['number', '$abs' . $truncated, 'A value that is not a number now fails the record'],
            default => ['number', $truncated, 'A value that is not a number now fails the record'],
        };
        $this->note($where, 'transform_changed', $note);

        return ['type' => $type, 'expr' => $expr];
    }

    /**
     * `title_source` as the entity's title field, unless a rule maps it.
     *
     * @param array<string, mixed>                $mapping
     * @param array<string, array<string, mixed>> $fields
     */
    private function title(array $mapping, string $entity, string $format, array &$fields): void
    {
        $source = $mapping['title_source'] ?? null;
        if (! is_string($source) || '' === $source) {
            return;
        }
        $target = self::TITLE[$entity];
        if (isset($fields[$target])) {
            $this->note('field_mapping.title_source', 'rule_not_converted', sprintf(
                'A rule maps %s, which the rewrite preferred to title_source "%s"',
                $target,
                $source,
            ));
            return;
        }
        $fields[$target] = ['type' => 'text', 'from' => self::from($source, $format)];
    }

    /**
     * `content_template` as a text expression: the text around the placeholders as string literals and each
     * `{{path}}` as a path, joined with `&` (a missing value adds nothing).
     *
     * @param array<string, mixed>                $mapping
     * @param array<string, array<string, mixed>> $fields
     */
    private function content(array $mapping, string $entity, array &$fields): void
    {
        $template = $mapping['content_template'] ?? null;
        if (! is_string($template) || '' === $template) {
            return;
        }
        $target = self::CONTENT[$entity];
        $parts = [];
        $at = 0;
        preg_match_all('/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/', $template, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($matches as $m) {
            $text = substr($template, $at, $m[0][1] - $at);
            if ('' !== $text) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
                $parts[] = (string) json_encode($text, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            $path = FilterMigration::path($m[1][0]);
            if (null === $path) {
                $this->note('fields.' . $target, 'rule_not_converted', 'A placeholder could not be converted');
                return;
            }
            $parts[] = $path;
            $at = $m[0][1] + strlen($m[0][0]);
        }
        $rest = substr($template, $at);
        if ('' !== $rest) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
            $parts[] = (string) json_encode($rest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if (isset($fields[$target])) {
            $this->note('fields.' . $target, 'rule_not_converted', sprintf(
                'content_template replaces the rule that mapped %s, as it did in the rewrite',
                $target,
            ));
        }
        $expr = 1 === count($parts) ? $parts[0] . ' & ""' : implode(' & ', $parts);
        if (strlen($expr) > FilterMigration::MAX_EXPRESSION_BYTES) {
            $this->note('fields.' . $target, 'rule_not_converted', 'content_template converts to an expression over '
                . '4,096 bytes; map it again');
            unset($fields[$target]);
            return;
        }
        $fields[$target] = ['type' => 'text', 'expr' => $expr];
    }

    /**
     * The filter rules as `source.filter` (template-format.md §7); true when the user must rewrite them.
     *
     * @param array<string, mixed> $mapping
     * @param array<string, mixed> $row
     * @param array<string, mixed> $config
     * @param array<string, mixed> $template
     */
    private function filter(array $mapping, array $row, array $config, array &$template): bool
    {
        $rules = $mapping['filters'] ?? null;
        if (! is_array($rules) || [] === $rules) {
            return false;
        }
        $type = (string) ($row['source_type'] ?? '');
        $json = 'api' === $type || ('file' === $type && 'json' === strtolower((string) ($config['file_type'] ?? '')));
        $logic = (string) ($mapping['filter_logic'] ?? 'AND');
        $conversion = FilterMigration::convert(array_values($rules), $logic, $json);
        foreach ($conversion->warnings as $warning) {
            $this->note('source.filter', 'filter_difference', $warning['message']);
        }
        foreach ($conversion->notes as $note) {
            $code = $conversion->rewriteNeeded ? 'filter_rewrite_needed' : 'filter_rule_dropped';
            $this->note('source.filter', $code, $note);
        }
        if (null !== $conversion->filter) {
            $template['source']['filter'] = $conversion->filter;
        }

        return $conversion->rewriteNeeded;
    }

    /**
     * A `from` path: XML paths use `/` where the rewrite used dots.
     */
    private static function from(string $path, string $format): string
    {
        return 'xml' === $format ? str_replace('.', '/', $path) : $path;
    }

    private function note(string $path, string $code, string $message): void
    {
        $this->notes[] = ['path' => $path, 'code' => $code, 'message' => $message];
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : [];
    }
}

// phpcs:enable
