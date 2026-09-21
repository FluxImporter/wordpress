<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

// Array params carry PHPStan-style generics; Squiz/Slevomat conflict on promoted @param list.
// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class DestinationPayload
{
    /**
     * $identityValues carries the identity as its parts rather than as the encoded string
     * $compositeIdentity holds: each identity field name mapped to the raw, untransformed
     * value the record supplied, in the order ImportEngine composed them. It exists because
     * `flux_importer/find_existing_post` is frozen public API whose second and third
     * arguments must be something a third party can actually use -- the SKU itself and the
     * word "sku", not "sku=A1" and the internal `_flux_unique_value` meta key. See
     * FindExistingPostFilter, which is the only thing that reads it.
     *
     * @param array<string, mixed>       $coreFields
     * @param array<string, mixed>       $meta
     * @param array<string, list<mixed>> $taxAssignments
     * @param array<string, mixed>       $identityValues
     */
    public function __construct(
        public readonly string $compositeIdentity,
        public readonly string $importerId,
        public readonly string $title,
        public readonly string $content,
        public readonly array $coreFields,
        public readonly array $meta,
        public readonly array $taxAssignments,
        public readonly string $entityHint,
        public readonly array $identityValues
    ) {
    }

    /**
     * The core fields a destination should build its CREATE arguments from.
     *
     * `$coreFields` is third-party-shaped: `flux_importer/mapped_data` can put anything in
     * it. `ID` is the one key that is not a field but a target -- real `wp_insert_post()` and
     * `wp_insert_user()` both treat a non-empty `ID` as an UPDATE of that entity, so passing
     * one through on a create does not create anything. It overwrites whichever entity owns
     * that id, returns it as created, and then has the running importer's identity meta
     * stamped onto it, binding an unrelated entity to the importer for every later run.
     *
     * Which entity a write targets is the destination's own lookup's decision and nothing
     * else's, so every destination builds its insert arguments from here rather than from
     * `$coreFields` directly. **That includes a third-party destination**:
     * `flux_importer/destinations` already accepts one today, and its author has nothing else
     * that would tell them this -- which is why the rule lives on the payload they are handed
     * rather than being repeated inside each destination that happens to know it.
     *
     * Only the exact key `ID` goes: WordPress tests `$postarr['ID']` and `$userdata['ID']`
     * case-sensitively, so a lowercase `id` is an ordinary field and dropping it would be
     * discarding someone's data.
     *
     * @return array<string, mixed>
     */
    public function coreFieldsForCreate(): array
    {
        $fields = $this->coreFields;
        unset($fields['ID']);

        return $fields;
    }
}

// phpcs:enable
