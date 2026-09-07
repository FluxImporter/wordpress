<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use FluxImporter\Destination\DestinationFactory;
use FluxImporter\Destination\DestinationPayload;

// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class ImportEngine
{
    private readonly MappingPreviewer $previewer;

    public function __construct(
        MappingTransforms $transforms,
        private readonly DestinationFactory $destinations
    ) {
        $this->previewer = new MappingPreviewer($transforms);
    }

    /**
     * @param  array<string, mixed> $record
     * @param  array<string, mixed> $mapping
     * @param  list<string>|null    $uniqueFields
     */
    public function import(
        array $record,
        array $mapping,
        string $importerId,
        string $entityType = 'post',
        string $entityHint = 'post',
        ?array $uniqueFields = null,
        ?string $legacyUniqueField = null
    ): ImportResult {
        $title = $this->resolveTitle($record, $mapping);
        if (null === $title) {
            return ImportResult::failed('title_required');
        }

        $content = $this->resolveContent($record, $mapping);

        $buckets = $this->walkRules($record, $mapping, $entityType);

        $identityFields = $this->resolveIdentityFields($mapping, $uniqueFields, $legacyUniqueField);
        if ([] === $identityFields) {
            return ImportResult::failed('identity_unresolved', $buckets['warnings']);
        }
        $identity = $this->composeIdentity($identityFields, $buckets['meta'], $record);
        if (null === $identity) {
            return ImportResult::failed('identity_unresolved', $buckets['warnings']);
        }

        $destination = $this->destinations->create($entityType);
        $result = $destination->upsert(new DestinationPayload(
            compositeIdentity: $identity,
            importerId: $importerId,
            title: $title,
            content: $content,
            coreFields: $buckets['core'],
            meta: $buckets['meta'],
            taxAssignments: $buckets['tax'],
            entityHint: $entityHint,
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
        return $this->previewer->resolveTitle($record, $mapping);
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $mapping
     */
    private function resolveContent(array $record, array $mapping): string
    {
        return $this->previewer->resolveContent($record, $mapping);
    }

    /**
     * @param  array<string, mixed> $record
     * @param  array<string, mixed> $mapping
     * @return array{
     *   core: array<string, mixed>,
     *   meta: array<string, mixed>,
     *   tax: array<string, list<mixed>>,
     *   warnings: list<string>
     * }
     */
    private function walkRules(array $record, array $mapping, string $entityType): array
    {
        return $this->previewer->walkRules($record, $mapping, $entityType);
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
     * @param  list<string>         $fields
     * @param  array<string, mixed> $meta
     * @param  array<string, mixed> $record
     */
    private function composeIdentity(array $fields, array $meta, array $record): ?string
    {
        $parts = [];
        foreach ($fields as $field) {
            // The picker offers source fields, but the meta bucket is keyed by destination
            // meta key, so the two only coincide when a rule maps sku to meta_sku. Meta stays
            // first: a rule may transform the value, and importers keyed on the transformed
            // value must keep resolving to the same identity.
            $value = $meta[$field] ?? $this->previewer->valueAt($record, $field);
            // A list or object cannot be an identity: cast, it is the literal "Array",
            // so every record would share one key and silently update the first.
            if (null === $value || '' === $value || ! is_scalar($value)) {
                return null;
            }
            $parts[] = $field . '=' . (string) $value;
        }

        return implode("\x1f", $parts);
    }
}

// phpcs:enable
