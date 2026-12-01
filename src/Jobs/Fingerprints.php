<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use FluxImporter\Vendor\Jsonata\JsNumber;
use stdClass;

/**
 * EmDash's fingerprints (engine/fingerprints.ts, spec J9): one per mapping name, the SHA-256 of the value's JSON with
 * object keys sorted at every level, cut to 12 bytes and written as base64url, 16 characters. An entity keeps those of
 * the values its template last mapped in the meta `META_KEY`, so a value WordPress changed on the way in (kses, a
 * unique slug) still reads as unchanged.
 */
final class Fingerprints
{
    public const LENGTH = 16;

    /** Where an entity keeps its fingerprints, by mapping name. */
    public const META_KEY = '_flux_importer_fp';

    /**
     * @param  array<int|string, mixed> $mappedFields Mapping name => the value the template mapped.
     * @return array<string, string>
     */
    public static function of(array $mappedFields): array
    {
        $out = [];
        foreach ($mappedFields as $name => $value) {
            $out[(string) $name] = self::fingerprint($value);
        }

        return $out;
    }

    public static function fingerprint(mixed $value): string
    {
        $digest = substr(hash('sha256', self::stableJson($value), true), 0, 12);

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a digest, written as EmDash writes it.
        return rtrim(strtr(base64_encode($digest), '+/', '-_'), '=');
    }

    /**
     * JSON as JavaScript writes it, with object keys sorted (EmDash's `stableJson`). A PHP list is an array; an
     * associative array or a `stdClass` is an object.
     */
    public static function stableJson(mixed $value): string
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
            if ([] === $value) {
                return '{}';
            }
            return self::object($value);
        }
        if (is_array($value)) {
            if (! array_is_list($value)) {
                return self::object($value);
            }
            return '[' . implode(',', array_map([self::class, 'stableJson'], $value)) . ']';
        }

        return JsNumber::stringify($value);
    }

    /**
     * @param array<int|string, mixed> $properties
     */
    private static function object(array $properties): string
    {
        $entries = [];
        foreach ($properties as $key => $item) {
            $entries[(string) $key] = $item;
        }
        uksort($entries, static fn (string $a, string $b): int => strcmp($a, $b));
        $parts = [];
        foreach ($entries as $key => $item) {
            $parts[] = JsNumber::stringify((string) $key) . ':' . self::stableJson($item);
        }

        return '{' . implode(',', $parts) . '}';
    }
}
