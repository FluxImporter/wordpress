<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Readers;

use stdClass;

/**
 * How a template path names a value in a record (EmDash's sources/paths.ts, the Source formats page): a column name
 * for CSV and XLSX, dot-separated keys for JSON and JSON Lines, `/`-separated element names, optionally ending in
 * `@attribute` or `#text`, for XML.
 */
final class SourcePaths
{
    /** An XML name: a letter, `_` or `:`, then letters, marks, digits, `.`, `-`, `_`, `:` or `·`. */
    public const XML_NAME = '/^[\p{L}_:][\p{L}\p{M}\p{N}._:\x{00B7}-]*$/uD';

    public static function isFlat(string $format): bool
    {
        return 'csv' === $format || 'xlsx' === $format;
    }

    /** Why `$path` is not a valid field path for `$format`, or null (`pathProblem`). */
    public static function pathProblem(string $path, string $format): ?string
    {
        if (self::isFlat($format)) {
            return '' === $path ? 'The column name is empty' : null;
        }
        $parts = self::segments($path, $format);
        if ('xml' !== $format) {
            return in_array('', $parts, true) ? '"' . $path . '" has an empty key' : null;
        }
        $last = count($parts) - 1;
        foreach ($parts as $i => $part) {
            if ($i === $last && '#text' === $part) {
                continue;
            }
            $name = $i === $last && str_starts_with($part, '@') ? substr($part, 1) : $part;
            if (1 !== preg_match(self::XML_NAME, $name)) {
                return '"' . $path . '" has an invalid element or attribute name "' . $part . '"';
            }
        }

        return null;
    }

    /** Why `$records` is not a valid records path for `json` or `xml`, or null (`recordsPathProblem`). */
    public static function recordsPathProblem(string $records, string $format): ?string
    {
        $parts = self::segments($records, $format);
        if ('json' === $format) {
            return in_array('', $parts, true) ? '"' . $records . '" has an empty key' : null;
        }
        if (count($parts) < 2) {
            return '"' . $records . '" must name the root element and the record element, as in "feed/item"';
        }
        foreach ($parts as $part) {
            if (1 !== preg_match(self::XML_NAME, $part)) {
                return '"' . $records . '" has an invalid element name "' . $part . '"';
            }
        }

        return null;
    }

    /**
     * Reads a value from a record (`resolvePath`). CSV and XLSX: the column's cell. JSON: own keys. XML: child
     * elements and `@attributes`; an element with only text and attributes reads as its text. Walking stops at an
     * array, which is the result. Returns `$missing` when the path does not exist; JSON `null` stays `null`.
     */
    public static function resolve(mixed $value, string $path, string $format, mixed $missing = null): mixed
    {
        if (self::isFlat($format)) {
            $object = self::object($value);

            return null !== $object && array_key_exists($path, $object) ? $object[$path] : $missing;
        }
        $current = $value;
        $parts = self::segments($path, $format);
        $last = count($parts) - 1;
        foreach ($parts as $i => $part) {
            if (is_array($current) && array_is_list($current)) {
                return $current;
            }
            if ('xml' === $format && is_string($current) && '#text' === $part) {
                return $i === $last ? $current : $missing;
            }
            $object = self::object($current);
            if (null === $object || ! array_key_exists($part, $object)) {
                return $missing;
            }
            $current = $object[$part];
        }
        if ('xml' === $format) {
            $object = self::object($current);
            if (null !== $object && self::isTextElement($object)) {
                return $object['#text'] ?? '';
            }
        }

        return $current;
    }

    /**
     * @return list<string>
     */
    private static function segments(string $path, string $format): array
    {
        return explode('xml' === $format ? '/' : '.', $path);
    }

    /**
     * A JSON object as a PHP array, or null for anything else. In `JsonValue::decode` form `{}` is an empty
     * `stdClass` and `[]` an empty list.
     *
     * @return array<string, mixed>|null
     */
    private static function object(mixed $value): ?array
    {
        if ($value instanceof stdClass) {
            return [];
        }
        if (! is_array($value) || array_is_list($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $object
     */
    private static function isTextElement(array $object): bool
    {
        foreach (array_keys($object) as $key) {
            if ('#text' !== $key && ! str_starts_with($key, '@')) {
                return false;
            }
        }

        return true;
    }
}
