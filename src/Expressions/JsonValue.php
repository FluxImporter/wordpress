<?php

declare(strict_types=1);

namespace FluxImporter\Expressions;

use FluxImporter\Vendor\Jsonata\JsNumber;
use stdClass;

/**
 * JSON as the expression engine reads it, and as JavaScript writes it. Objects decode to PHP
 * arrays, except an empty one, which decodes to the `emptyObject()` marker so that `{}` and `[]`
 * stay apart; integers above 2^53 decode as doubles, as JavaScript reads them. `encode` writes
 * numbers as JavaScript does (`1e+21`, non-finite as `null`). Records reach the engine in this form.
 *
 * Known limit of `decode`: an object whose keys are exactly 0, 1, 2, ... decodes to a PHP list, so it
 * reads and writes as an array. The expression engine reads only arrays and the empty marker, so
 * records keep that form. `decodeTemplate` keeps such an object a `stdClass`, which `encode` writes as
 * an object whatever its keys; PHP turns a numeric key such as "1" into the integer 1 in either form,
 * so code that reads keys casts them back to strings.
 */
final class JsonValue
{
    /** Deepest nesting `decode` reads: the source readers allow 1,000. */
    private const MAX_DEPTH = 1100;

    /**
     * @throws \JsonException When the text is not JSON.
     */
    public static function decode(string $json): mixed
    {
        return self::fromDecoded(json_decode($json, false, self::MAX_DEPTH, JSON_THROW_ON_ERROR));
    }

    /**
     * As `decode`, but an object PHP would read as a list (`{"0": "a", "1": "b"}`) stays a `stdClass`, so it can't
     * pass for an array: for templates and request bodies, which are checked as JSON, not read by the engine.
     *
     * @throws \JsonException When the text is not JSON.
     */
    public static function decodeTemplate(string $json): mixed
    {
        return self::fromDecoded(json_decode($json, false, self::MAX_DEPTH, JSON_THROW_ON_ERROR), true);
    }

    /**
     * JSON as JavaScript writes it; a `stdClass` is an object whatever its keys.
     */
    public static function encode(mixed $value): string
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
            if (array_is_list($value)) {
                return self::object($value);
            }
        }
        if (! is_array($value)) {
            return JsNumber::stringify($value);
        }
        if (! array_is_list($value)) {
            return self::object($value);
        }
        $parts = [];
        foreach ($value as $item) {
            $parts[] = self::encode($item);
        }

        return '[' . implode(',', $parts) . ']';
    }

    /**
     * A new empty object: an empty `stdClass`, which the engine keeps distinct from `[]`.
     */
    public static function emptyObject(): stdClass
    {
        return new stdClass();
    }

    public static function isEmptyObject(mixed $value): bool
    {
        return $value instanceof stdClass && [] === get_object_vars($value);
    }

    /**
     * @param array<int|string, mixed> $properties
     */
    private static function object(array $properties): string
    {
        $parts = [];
        foreach ($properties as $key => $item) {
            $parts[] = JsNumber::stringify((string) $key) . ':' . self::encode($item);
        }

        return '{' . implode(',', $parts) . '}';
    }

    private static function fromDecoded(mixed $value, bool $keepObjects = false): mixed
    {
        if (is_int($value)) {
            return JsNumber::normalize($value);
        }

        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            if ([] === $properties) {
                return self::emptyObject();
            }
            if ($keepObjects && array_is_list($properties)) {
                foreach ($properties as $key => $item) {
                    $value->{$key} = self::fromDecoded($item, true);
                }

                return $value;
            }
            $value = $properties;
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::fromDecoded($item, $keepObjects);
            }
        }

        return $value;
    }
}
