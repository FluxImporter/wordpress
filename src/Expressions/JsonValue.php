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
 * Known limit: an object whose keys are exactly 0, 1, 2, ... decodes to a PHP list, so it reads
 * and writes as an array.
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

    public static function encode(mixed $value): string
    {
        return JsNumber::stringify($value);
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

    private static function fromDecoded(mixed $value): mixed
    {
        if (is_int($value)) {
            return JsNumber::normalize($value);
        }

        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            if ([] === $properties) {
                return self::emptyObject();
            }
            $value = $properties;
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::fromDecoded($item);
            }
        }

        return $value;
    }
}
