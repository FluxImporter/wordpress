<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

// Prose-only docblock on an all-scalar signature (Squiz and Slevomat disagree about documenting a scalar @param).
// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

/**
 * Applies `flux_importer/find_existing_post` and casts a listener's answer defensively.
 */
final class FindExistingPostFilter
{
    /**
     * The hook for a template's key (spec S15): `$value` is the record's key and `$field` the key's `from` path, or
     * `key` for a key read with an expression.
     *
     * A listener can return anything. Only int, float or string is a safe id and narrows via (int); a bool is
     * excluded, because (int) true is 1 and would point the record at whatever owns id 1, typically the site's first
     * post or its administrator. A malformed answer falls back to `$existingId`; null means "create"; zero, a negative
     * number and a string that casts to zero mean "no id" and also create.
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
