<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class MappingPreviewer
{
    public const RESERVED_KEYS = [
        'post_type',
        'unique_fields',
        'unique_field',
        'content_template',
        'title_source',
        'filters',
        'filter_logic',
        'importer_id',
    ];

    /** @var array<string, array<string, string>> */
    public const PREFIXES = [
        'post' => ['core' => 'post_', 'meta' => 'meta_', 'tax' => 'tax_'],
        'user' => ['core' => 'user_', 'meta' => 'meta_'],
        'term' => ['core' => 'term_', 'meta' => 'meta_'],
    ];

    public function __construct(private readonly MappingTransforms $transforms)
    {
    }

    /**
     * @param  array<string, mixed> $record
     * @param  array<string, mixed> $mapping
     * @return array{
     *   core: array<string, mixed>,
     *   meta: array<string, mixed>,
     *   tax:  array<string, list<mixed>>,
     *   title: ?string,
     *   content: string,
     *   warnings: list<string>
     * }
     */
    public function preview(array $record, array $mapping, string $entityType): array
    {
        $buckets = $this->walkRules($record, $mapping, $entityType);

        return [
            'core'     => $buckets['core'],
            'meta'     => $buckets['meta'],
            'tax'      => $buckets['tax'],
            'title'    => $this->resolveTitle($record, $mapping),
            'content'  => $this->resolveContent($record, $mapping),
            'warnings' => $buckets['warnings'],
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $mapping
     */
    public function resolveTitle(array $record, array $mapping): ?string
    {
        foreach ($mapping as $sourceField => $rule) {
            if (in_array($sourceField, self::RESERVED_KEYS, true)) {
                continue;
            }
            $dest = is_array($rule) ? (string) ($rule['field'] ?? '') : (string) $rule;
            if ('post_title' === $dest) {
                $value = $this->valueAt($record, (string) $sourceField);

                return null === $value ? null : (string) $value;
            }
        }
        $titleSource = $mapping['title_source'] ?? null;
        if (is_string($titleSource) && '' !== $titleSource) {
            $value = $this->valueAt($record, $titleSource);

            return null === $value ? null : (string) $value;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $mapping
     */
    public function resolveContent(array $record, array $mapping): string
    {
        $template = $mapping['content_template'] ?? null;
        if (is_string($template) && '' !== $template) {
            return (string) preg_replace_callback(
                '/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/',
                function (array $m) use ($record): string {
                    $value = $this->valueAt($record, $m[1]);

                    return null === $value ? '' : (string) $value;
                },
                $template,
            );
        }
        foreach ($mapping as $sourceField => $rule) {
            if (in_array($sourceField, self::RESERVED_KEYS, true)) {
                continue;
            }
            $dest = is_array($rule) ? (string) ($rule['field'] ?? '') : (string) $rule;
            if ('post_content' === $dest) {
                $value = $this->valueAt($record, (string) $sourceField);

                return null === $value ? '' : (string) $value;
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed> $record
     * @param  array<string, mixed> $mapping
     * @return array{
     *   core: array<string, mixed>,
     *   meta: array<string, mixed>,
     *   tax: array<string, list<mixed>>,
     *   custom: array<string, mixed>,
     *   warnings: list<string>
     * }
     */
    public function walkRules(array $record, array $mapping, string $entityType): array
    {
        $prefixes = self::PREFIXES[$entityType] ?? self::PREFIXES['post'];
        $corePrefix = $prefixes['core'];
        $metaPrefix = $prefixes['meta'];
        $taxPrefix  = $prefixes['tax'] ?? null;

        $core = [];
        $meta = [];
        $tax  = [];
        $custom = [];
        $warnings = [];

        foreach ($mapping as $sourceField => $rule) {
            if (in_array($sourceField, self::RESERVED_KEYS, true)) {
                continue;
            }
            $dest = is_array($rule) ? (string) ($rule['field'] ?? '') : (string) $rule;
            $transformName = is_array($rule) ? (string) ($rule['transform'] ?? '') : '';

            if ('' === $dest) {
                continue;
            }

            $value = $this->valueAt($record, (string) $sourceField);
            if ('' !== $transformName) {
                $value = $this->transforms->apply($transformName, $value, $record);
                // Warn only when neither the registry nor a listener on the per-name
                // filter handles this transform name.
                if (
                    ! $this->transforms->has($transformName)
                    && ! has_filter('flux_importer/mapping/transform/' . $transformName)
                ) {
                    $warnings[] = 'unknown_transform:' . $transformName;
                }
            }

            // Fires after the named transform, not before: a listener must see the value
            // the transform produced, not the raw one it would otherwise have to redo.
            /** @var mixed $value */
            $value = apply_filters(
                'flux_importer/map_field_value',
                $value,
                $dest,
                (string) $sourceField,
                $record,
                $mapping,
            );

            if (str_starts_with($dest, $corePrefix)) {
                $core[$dest] = $value;
                continue;
            }
            if (str_starts_with($dest, $metaPrefix)) {
                $meta[substr($dest, strlen($metaPrefix))] = $value;
                continue;
            }
            if (null !== $taxPrefix && str_starts_with($dest, $taxPrefix)) {
                $taxonomy = substr($dest, strlen($taxPrefix));
                $tax[$taxonomy] = is_array($value) ? array_values($value) : [$value];
                continue;
            }

            // Gated only here, in the no-prefix-matched branch: a destination that already
            // routes to core/meta/tax must stay there, so this only ever claims a field
            // walkRules() would otherwise warn about, never overrides a known routing.
            if ((bool) apply_filters('flux_importer/is_custom_handler_field', false, $dest)) {
                $custom[$dest] = $value;
                continue;
            }

            $warnings[] = 'unknown_destination:' . $dest;
        }

        return ['core' => $core, 'meta' => $meta, 'tax' => $tax, 'custom' => $custom, 'warnings' => $warnings];
    }

    /**
     * Resolves a dotted path against a source record. Returns null when any segment is
     * missing. Public so ImportEngine can compose identity from the record the same way
     * mapping rules read it.
     *
     * @param array<string, mixed> $record
     */
    public function valueAt(array $record, string $path): mixed
    {
        if ('' === $path) {
            return null;
        }
        $node = $record;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return $node;
    }
}

// phpcs:enable
