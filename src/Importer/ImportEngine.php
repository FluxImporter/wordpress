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
        $composed = $this->composeIdentity($identityFields, $buckets['meta'], $record);
        if (null === $composed) {
            return ImportResult::failed('identity_unresolved', $buckets['warnings']);
        }
        $identity = $composed['identity'];

        // ProcessImportEndpoint resolves a user run's hint to '' because users have no post
        // type, and a term importer with no taxonomy configured lands on '' too. §19.4 freezes
        // that value as before_import's third argument, and a listener has nothing else to
        // recover what it is importing from, so only the action's own argument falls back to
        // the entity type. $entityHint itself stays raw below: the payload built further down
        // must carry the real value, not a placeholder that looks configured, because
        // TermDestination's empty-taxonomy guard and each destination's own write both depend
        // on knowing the difference between "no taxonomy configured" and "one was".
        $announcedHint = '' === $entityHint ? $entityType : $entityHint;
        do_action('flux_importer/before_import', $record, $mapping, $announcedHint);

        $destination = $this->destinations->create($entityType);

        // DestinationPayload is final with readonly properties, so the record is reshaped
        // here, before construction, rather than mutated afterwards.
        /** @var mixed $filtered */
        $filtered = apply_filters(
            'flux_importer/mapped_data',
            [
                'core'    => $buckets['core'],
                'meta'    => $buckets['meta'],
                'tax'     => $buckets['tax'],
                'title'   => $title,
                'content' => $content,
            ],
            $record,
            $mapping,
        );
        $data = is_array($filtered) ? $filtered : [];

        $result = $destination->upsert(new DestinationPayload(
            compositeIdentity: $identity,
            importerId: $importerId,
            title: self::stringFrom($data, 'title', $title),
            content: self::stringFrom($data, 'content', $content),
            coreFields: self::mapFrom($data, 'core', $buckets['core']),
            meta: self::mapFrom($data, 'meta', $buckets['meta']),
            taxAssignments: self::taxFrom($data, $buckets['tax']),
            entityHint: $entityHint,
            // Deliberately taken from $composed, not from $data: mapped_data shapes what is
            // written, while this is the identity the run was keyed on and the lookup hook
            // must describe. A listener that rewrote it would be renaming the record's
            // identity behind the deduplication that already committed to it.
            identityValues: $composed['values'],
        ));

        // A custom field was claimed during mapping, when no entity existed. Only now is
        // there a real id to hand a listener, so the pair completes on this side of the write.
        $deferred = [];
        if (null !== $result->postId && 'failed' !== $result->status) {
            $deferred = self::persistCustomFields($buckets['custom'], $result->postId, $mapping);
            do_action('flux_importer/after_import', $result->postId, $result->status, $record, $mapping);
        }

        if ([] === $buckets['warnings'] && [] === $deferred) {
            return $result;
        }
        $merged = array_merge($buckets['warnings'], $deferred, $result->warnings);

        return new ImportResult($result->status, $result->postId, $result->error, $merged);
    }

    /**
     * Offers every claimed custom field to a listener now that a real id exists. A field no
     * listener persisted raises the `unknown_destination` warning the claim deferred, so a
     * claimed-but-unhandled field is never dropped in silence.
     *
     * @param  array<string, mixed> $custom
     * @param  int                  $postId
     * @param  array<string, mixed> $mapping
     * @return list<string>
     */
    private static function persistCustomFields(array $custom, int $postId, array $mapping): array
    {
        $warnings = [];
        /** @var mixed $value */
        foreach ($custom as $target => $value) {
            // Truthiness, matching the (bool) cast the paired is_custom_handler_field claim
            // uses and the rest of the codebase's treatment of a filtered bool.
            $handled = (bool) apply_filters(
                'flux_importer/handle_custom_field',
                false,
                (string) $target,
                $value,
                $postId,
                $mapping,
            );
            if ($handled) {
                continue;
            }
            $warnings[] = 'unknown_destination:' . (string) $target;
        }

        return $warnings;
    }

    /**
     * A listener may return anything at all, so every key falls back to what the mapper
     * produced rather than to a default: a malformed return degrades to the unfiltered
     * record instead of silently dropping fields.
     *
     * @param  array<mixed>         $data
     * @param  string               $key
     * @param  array<string, mixed> $fallback
     * @return array<string, mixed>
     */
    private static function mapFrom(array $data, string $key, array $fallback): array
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        if (! is_array($value)) {
            return $fallback;
        }

        $out = [];
        /** @var mixed $item */
        foreach ($value as $name => $item) {
            $out[(string) $name] = $item;
        }

        return $out;
    }

    /**
     * Stricter than mapFrom(): a taxonomy key reaches wp_set_object_terms()'s `string
     * $taxonomy` parameter, and PHP turns a numeric array key back into an int however it
     * is cast, so a non-string key would be a TypeError rather than a bad write. A tax map
     * carrying one is malformed as a whole and degrades to what the mapper produced.
     *
     * @param  array<mixed>               $data
     * @param  array<string, list<mixed>> $fallback
     * @return array<string, list<mixed>>
     */
    private static function taxFrom(array $data, array $fallback): array
    {
        /** @var mixed $value */
        $value = $data['tax'] ?? null;
        if (! is_array($value)) {
            return $fallback;
        }

        $out = [];
        /** @var mixed $terms */
        foreach ($value as $taxonomy => $terms) {
            if (! is_string($taxonomy)) {
                return $fallback;
            }
            $out[$taxonomy] = is_array($terms) ? array_values($terms) : [$terms];
        }

        return $out;
    }

    /**
     * @param array<mixed> $data
     * @param string       $key
     * @param string       $fallback
     */
    private static function stringFrom(array $data, string $key, string $fallback): string
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }

        // A number is a plausible title or body; anything else is malformed and keeps
        // what the mapper produced.
        return is_int($value) || is_float($value) ? (string) $value : $fallback;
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
     *   custom: array<string, mixed>,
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
     * Composes the identity both ways at once: the encoded string the identity meta stores
     * and deduplicates on, and the parts it was built from.
     *
     * The parts exist for `flux_importer/find_existing_post`, whose frozen `mixed $value,
     * string $field` pair has to be usable by a third party -- see FindExistingPostFilter.
     * Carrying them alongside the string, rather than decoding them back out of it further
     * down, means the encoding never acquires a parser: a value containing '=' or "\x1f"
     * cannot be split into the wrong parts, and the raw value keeps its own type instead of
     * arriving as a string. (The encoding does have a second producer --
     * ReconciliationService::buildCurrentSet() builds the same string from the raw record --
     * so it is the absence of a reader, not of a writer, that this buys.)
     *
     * @param  list<string>         $fields
     * @param  array<string, mixed> $meta
     * @param  array<string, mixed> $record
     * @return array{identity: string, values: array<string, mixed>}|null
     */
    private function composeIdentity(array $fields, array $meta, array $record): ?array
    {
        $parts = [];
        $values = [];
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
            $values[$field] = $value;
        }

        return ['identity' => implode("\x1f", $parts), 'values' => $values];
    }
}

// phpcs:enable
