<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

// Prose-only docblocks on several of these methods: their parameter shapes trace straight to
// §19.4's frozen signatures, and Squiz/Slevomat disagree about documenting a scalar @param the
// same way the production hook sites already disable this for.
// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

/**
 * A single third-party extension that registers against the whole §19.4 surface at once, the
 * way §19.1's anatomy describes a real plugin's Hooks/ classes doing it in their own
 * `::register()`. Tasks 1-6 each proved one hook fires in isolation; this double exists so
 * ExtensionSurfaceTest can prove the six behavioural hooks below take effect *together*, on one
 * entity, in one run:
 *
 * - claims every `demo_`-prefixed destination field via `is_custom_handler_field`;
 * - reshapes the one field mapped to RESHAPE_TARGET via `map_field_value`;
 * - adds ADDED_META_KEY to the mapped data via `mapped_data`;
 * - persists CUSTOM_FIELD_TARGET itself via `handle_custom_field`, returning true;
 * - resolves an entity its own lookup knows about via `find_existing_post`, independently of
 *   Flux Importer's own importer-id/unique-value pair -- the WooCommerce-SKU case §3.4 names;
 * - answers TRANSFORM_NAME, a name the transform registry has never heard of, via the
 *   per-name `mapping/transform/{name}` filter.
 *
 * It also records every lifecycle and per-record action it sees, in registration order, so a
 * test can assert the exact sequence a run produced.
 */
final class FakeExtension
{
    /** Claimed by is_custom_handler_field: any destination field with this prefix. */
    public const DESTINATION_PREFIX = 'demo_';

    /** The one custom field this extension actually persists, via handle_custom_field. */
    public const CUSTOM_FIELD_TARGET = 'demo_custom';

    /** A transform name the built-in registry does not define. */
    public const TRANSFORM_NAME = 'demo_double';

    /** The one mapped destination this extension reshapes, via map_field_value. */
    public const RESHAPE_TARGET = 'meta_note';

    /** The meta key mapped_data adds that no mapping rule named. */
    public const ADDED_META_KEY = 'demo_added_meta';

    public const ADDED_META_VALUE = 'demo-added-value';

    /**
     * The seven §19.4 names this double watches: the four per-run lifecycle actions and the
     * three per-record ones. before_import/after_import are deliberately not among them --
     * they are not part of the sequence this slice's composition test pins.
     */
    private const WATCHED_ACTIONS = [
        'flux_importer/import/started',
        'flux_importer/import/chunk_completed',
        'flux_importer/import/completed',
        'flux_importer/import/failed',
        'flux_importer/import/record_created',
        'flux_importer/import/record_updated',
        'flux_importer/import/record_skipped',
    ];

    /** @var list<string> */
    private array $actions = [];

    /**
     * @param array<string, int> $knownEntities The identity value as a listener receives it
     *   -- for a single-field identity the raw value itself, e.g. "sku-1" -- mapped to the
     *   entity id this extension's own lookup already knows about. That is exactly how a
     *   real extension's index is keyed (a WooCommerce SKU meta query, an external system's
     *   id column), which is the point of the hook handing over the bare value.
     */
    public function __construct(private readonly array $knownEntities = [])
    {
    }

    public function register(): void
    {
        add_filter('flux_importer/is_custom_handler_field', [$this, 'claimField'], 10, 2);
        add_filter('flux_importer/map_field_value', [$this, 'reshapeValue'], 10, 5);
        add_filter('flux_importer/mapped_data', [$this, 'addMeta'], 10, 3);
        add_filter('flux_importer/handle_custom_field', [$this, 'persistField'], 10, 5);
        add_filter('flux_importer/find_existing_post', [$this, 'resolveExisting'], 10, 4);
        add_filter('flux_importer/mapping/transform/' . self::TRANSFORM_NAME, [$this, 'doubleValue'], 10, 3);

        foreach (self::WATCHED_ACTIONS as $hook) {
            // Zero accepted args: this double only needs to know which hook fired and in what
            // order, never the arguments -- those are what Tasks 1-6 already pinned per hook.
            add_action($hook, function () use ($hook): void {
                $this->actions[] = $hook;
            }, 10, 0);
        }
    }

    /**
     * @return list<string>
     */
    public function actions(): array
    {
        return $this->actions;
    }

    /**
     * `flux_importer/is_custom_handler_field` -- `(bool $isCustom, string $fieldName): bool`.
     */
    public function claimField(bool $isCustom, string $fieldName): bool
    {
        return str_starts_with($fieldName, self::DESTINATION_PREFIX) ? true : $isCustom;
    }

    /**
     * `flux_importer/map_field_value` --
     * `(mixed $value, string $target, string $source, array $record, array $config): mixed`.
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed> $config
     */
    public function reshapeValue(mixed $value, string $target, string $source, array $record, array $config): mixed
    {
        if (self::RESHAPE_TARGET !== $target || ! is_string($value)) {
            return $value;
        }

        return strtoupper($value) . '!';
    }

    /**
     * `flux_importer/mapped_data` -- `(array $data, array $record, array $config): array`.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $record
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function addMeta(array $data, array $record, array $config): array
    {
        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $meta[self::ADDED_META_KEY] = self::ADDED_META_VALUE;
        $data['meta'] = $meta;

        return $data;
    }

    /**
     * `flux_importer/handle_custom_field` --
     * `(bool $handled, string $target, mixed $value, int $postId, array $config): bool`.
     *
     * @param array<string, mixed> $config
     */
    public function persistField(bool $handled, string $target, mixed $value, int $postId, array $config): bool
    {
        if (self::CUSTOM_FIELD_TARGET !== $target) {
            return $handled;
        }
        update_post_meta($postId, self::CUSTOM_FIELD_TARGET, $value);

        return true;
    }

    /**
     * `flux_importer/find_existing_post` -- `(?int $postId, mixed $value, string $field,
     * string $postType): ?int`. For the single-field identity this double's importer uses,
     * $value is the raw identity value and $field its name; this extension answers from its
     * own index keyed on that value, exactly as `wc_get_product_id_by_sku( $value )` would,
     * and otherwise leaves the core answer alone.
     */
    public function resolveExisting(?int $postId, mixed $value, string $field, string $postType): ?int
    {
        $key = is_scalar($value) ? (string) $value : '';

        return $this->knownEntities[$key] ?? $postId;
    }

    /**
     * `flux_importer/mapping/transform/{name}` -- `(mixed $value, mixed $raw, array $record):
     * mixed`. Registered only under TRANSFORM_NAME, a name MappingTransforms's own registry
     * does not define, so this is the only thing that can ever answer for it.
     *
     * @param array<string, mixed> $record
     */
    public function doubleValue(mixed $value, mixed $raw, array $record): mixed
    {
        return is_numeric($raw) ? (string) ((float) $raw * 2) : $value;
    }
}

// phpcs:enable
