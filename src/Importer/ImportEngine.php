<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use FluxImporter\Destination\DestinationPayload;
use FluxImporter\Destination\PostDestination;

// Full @param list for import(); Squiz order vs Slevomat useless scalar @param.
// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class ImportEngine
{
    private const RESERVED_KEYS = [
        'post_type',
        'unique_fields',
        'unique_field',
        'content_template',
        'title_source',
        'filters',
        'filter_logic',
        'importer_id',
    ];

    public function __construct(
        private readonly MappingTransforms $transforms,
        private readonly PostDestination $destination
    ) {
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $mapping
     * @param string                 $importerId
     * @param string                 $postType
     * @param list<string>|null      $uniqueFields
     * @param string|null            $legacyUniqueField
     */
    public function import(
        array $record,
        array $mapping,
        string $importerId,
        string $postType = 'post',
        ?array $uniqueFields = null,
        ?string $legacyUniqueField = null
    ): ImportResult {
        $title = $this->resolveTitle($record, $mapping);
        if (null === $title) {
            return ImportResult::failed('title_required');
        }

        $content = $this->resolveContent($record, $mapping);

        $buckets = $this->walkRules($record, $mapping);

        $identityFields = $this->resolveIdentityFields($mapping, $uniqueFields, $legacyUniqueField);
        if ([] === $identityFields) {
            return ImportResult::failed('identity_unresolved', $buckets['warnings']);
        }
        $identity = $this->composeIdentity($identityFields, $buckets['meta']);
        if (null === $identity) {
            return ImportResult::failed('identity_unresolved', $buckets['warnings']);
        }

        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: $identity,
            importerId: $importerId,
            title: $title,
            content: $content,
            coreFields: $buckets['core'],
            meta: $buckets['meta'],
            taxAssignments: $buckets['tax'],
            entityHint: $postType,
        ));

        if ([] === $buckets['warnings']) {
            return $result;
        }
        $merged = array_merge($buckets['warnings'], $result->warnings);

        return new ImportResult($result->status, $result->postId, $result->error, $merged);
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $mapping
     */
    private function resolveTitle(array $record, array $mapping): ?string
    {
        foreach ($mapping as $sourceField => $rule) {
            if (in_array($sourceField, self::RESERVED_KEYS, true)) {
                continue;
            }
            $dest = is_array($rule) ? (string) ($rule['field'] ?? '') : (string) $rule;
            if ('post_title' === $dest) {
                $value = $this->getValue($record, (string) $sourceField);

                return null === $value ? null : (string) $value;
            }
        }
        $titleSource = $mapping['title_source'] ?? null;
        if (is_string($titleSource) && '' !== $titleSource) {
            $value = $this->getValue($record, $titleSource);

            return null === $value ? null : (string) $value;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $mapping
     */
    private function resolveContent(array $record, array $mapping): string
    {
        $template = $mapping['content_template'] ?? null;
        if (is_string($template) && '' !== $template) {
            return (string) preg_replace_callback(
                '/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/',
                function (array $m) use ($record): string {
                    $value = $this->getValue($record, $m[1]);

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
                $value = $this->getValue($record, (string) $sourceField);

                return null === $value ? '' : (string) $value;
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $mapping
     * @return array{
     *   core: array<string, mixed>,
     *   meta: array<string, mixed>,
     *   tax: array<string, list<mixed>>,
     *   warnings: list<string>
     * }
     */
    private function walkRules(array $record, array $mapping): array
    {
        $core = [];
        $meta = [];
        $tax = [];
        $warnings = [];

        foreach ($mapping as $sourceField => $rule) {
            if (in_array($sourceField, self::RESERVED_KEYS, true)) {
                continue;
            }
            $dest = is_array($rule) ? (string) ($rule['field'] ?? '') : (string) $rule;
            $transformName = is_array($rule) ? (string) ($rule['transform'] ?? '') : '';

            if ('' === $dest || 'post_title' === $dest || 'post_content' === $dest) {
                continue;
            }

            $value = $this->getValue($record, (string) $sourceField);
            if ('' !== $transformName) {
                if (! $this->transforms->has($transformName)) {
                    $warnings[] = 'unknown_transform:' . $transformName;
                } else {
                    $value = $this->transforms->apply($transformName, $value);
                }
            }

            if (str_starts_with($dest, 'post_')) {
                $core[$dest] = $value;
                continue;
            }
            if (str_starts_with($dest, 'meta_')) {
                $meta[substr($dest, 5)] = $value;
                continue;
            }
            if (str_starts_with($dest, 'tax_')) {
                $taxonomy = substr($dest, 4);
                $tax[$taxonomy] = is_array($value) ? array_values($value) : [$value];
                continue;
            }

            $warnings[] = 'unknown_destination:' . $dest;
        }

        return ['core' => $core, 'meta' => $meta, 'tax' => $tax, 'warnings' => $warnings];
    }

    /**
     * @param  array<string, mixed> $mapping
     * @param  list<string>|null    $uniqueFields
     * @return list<string>
     */
    private function resolveIdentityFields(array $mapping, ?array $uniqueFields, ?string $legacyUniqueField): array
    {
        if (is_array($uniqueFields) && [] !== $uniqueFields) {
            return array_values(array_map('strval', $uniqueFields));
        }
        $fromMapping = $mapping['unique_fields'] ?? null;
        if (is_array($fromMapping) && [] !== $fromMapping) {
            return array_values(array_map('strval', $fromMapping));
        }
        $legacy = $legacyUniqueField ?? ($mapping['unique_field'] ?? null);

        return is_string($legacy) && '' !== $legacy ? [$legacy] : [];
    }

    /**
     * @param list<string>         $fields
     * @param array<string, mixed> $meta
     */
    private function composeIdentity(array $fields, array $meta): ?string
    {
        $parts = [];
        foreach ($fields as $field) {
            $value = $meta[$field] ?? null;
            if (null === $value || '' === $value) {
                return null;
            }
            $parts[] = $field . '=' . (string) $value;
        }

        return implode("\x1f", $parts);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function getValue(array $record, string $path): mixed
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

