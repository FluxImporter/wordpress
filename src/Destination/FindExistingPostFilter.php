<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

// Prose-only docblock on an all-scalar signature; see PostDestination.php for why this
// pragma exists (Squiz and Slevomat disagree about documenting a scalar @param).
// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

/**
 * Applies `flux_importer/find_existing_post` and casts a listener's answer defensively.
 *
 * Extracted from three near-identical private methods on PostDestination, UserDestination and
 * TermDestination because this one method mediates the name, argument order, argument content
 * and cast semantics of a hook §19.7 freezes as public API. Three independent copies is exactly
 * the drift a frozen contract cannot afford -- a bug in the cast logic would otherwise need
 * fixing three times, in step, rather than once.
 */
final class FindExistingPostFilter
{
    /**
     * What the hook's frozen `mixed $value, string $field` pair carries.
     *
     * §19.4 describes this hook as a "custom dedup lookup (e.g. WooCommerce SKU)" and its
     * worked example is `wc_get_product_id_by_sku( $value )`. So for the ordinary case -- an
     * identity resolving to exactly one field -- $value is that field's raw value and $field
     * is its name: 'A1' and 'sku', which is what such a lookup can actually be called with.
     *
     * A multi-field identity has no single value to hand over, so it falls back to the
     * composite string ImportEngine composed ("sku=A1\x1fregion=eu") with the field names
     * comma-joined. A listener that cannot use that shape leaves the core answer alone.
     *
     * That join is for reading, not for parsing: nothing stops a field name containing a
     * comma, so `['a,b', 'c']` and `['a', 'b,c']` both render as "a,b,c" and a listener
     * splitting on it cannot tell them apart. A separator no field name could contain would
     * trade a readable argument for an unsplittable one, and a listener needing the fields
     * individually is better served by the single-field case or by reading the mapping. The
     * choice is recorded here because §19.7 freezes the argument, so it is not revisitable
     * after release, and an author has to be able to learn it.
     *
     * The alternative -- passing the composite always, with the literal `_flux_unique_value`
     * as $field -- made $field a compile-time constant carrying no information at all, and
     * froze an undocumented internal encoding into public API.
     *
     * Both paths cast the name, because array_keys() can hand back an int: PHP coerces a
     * numeric-string array key, so an identity field named '1' -- which CsvSource offers for
     * every column when a file has no header row -- is stored and returned as int 1. §19.4
     * freezes this argument as `string $field`, and an untyped listener given an int silently
     * misses on `'1' === $field`, `in_array($field, $mine, true)` and a match with string
     * arms. implode() coerces for free on the multi-field path; the single-field path cannot.
     *
     * @return array{0: mixed, 1: string}
     */
    private static function lookupArguments(DestinationPayload $payload): array
    {
        $fields = array_keys($payload->identityValues);
        if (1 === count($fields)) {
            return [$payload->identityValues[$fields[0]], (string) $fields[0]];
        }

        return [$payload->compositeIdentity, implode(',', $fields)];
    }

    /**
     * A listener can return anything. Only int, float or string is a safe id and narrows via
     * (int); a bool is deliberately excluded even though PHP can cast one, because (int) true
     * is 1 -- an ordinary "did I find one?" listener (`return (bool) $product_id;`, a
     * forgotten `->ID`) would otherwise silently redirect the run onto whatever real entity
     * happens to own id 1, typically a site's first post or its administrator account. An
     * array or object is never a safe id either way.
     *
     * A malformed answer falls back to $existingId rather than to null. null itself is a
     * legal ?int answer and means "create", so it still overrides a core match; but a bool,
     * array or object is not an answer at all, and throwing away an id the core query
     * genuinely found turned the most plausible extension mistake there is -- `return
     * $this->lookup($value) ?: null;`, or a "did I find one?" bool -- into a duplicate of
     * every record, on every run, silently and for ever. Two files away, mapFrom() already
     * degrades a malformed return to the unfiltered record for the same reason. The earlier
     * guarantee is untouched: the fallback is $existingId, never a cast, so (int) true can
     * still never name entity one.
     *
     * The cast result is then floored at zero: 0, a negative number, and a non-numeric string
     * that casts to zero (e.g. "not-a-number") all mean "no id", not "found id zero-or-below",
     * so they collapse to null and force a create instead of reaching
     * wp_update_post()/wp_update_user()/wp_update_term()'s id argument with a value nothing
     * could ever have inserted -- which previously failed the whole record rather than falling
     * back to a create, "safely" only by the accident of those functions rejecting a bad id.
     */
    public static function apply(?int $existingId, DestinationPayload $payload, string $postType): ?int
    {
        [$value, $field] = self::lookupArguments($payload);

        return self::filter($existingId, $value, $field, $postType);
    }

    /**
     * The hook for a template's key (spec S15): `$value` is the record's key and `$field` the key's `from` path, or
     * `key` for a key read with an expression. The answer is cast as apply() describes.
     */
    public static function filter(?int $existingId, mixed $value, string $field, string $postType): ?int
    {
        /** @var mixed $filtered */
        $filtered = apply_filters(
            'flux_importer/find_existing_post',
            $existingId,
            $value,
            $field,
            $postType,
        );

        if (null === $filtered) {
            return null;
        }
        if (! is_int($filtered) && ! is_float($filtered) && ! is_string($filtered)) {
            return $existingId;
        }

        $id = (int) $filtered;

        return $id > 0 ? $id : null;
    }
}

// phpcs:enable
