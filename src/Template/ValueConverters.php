<?php

declare(strict_types=1);

namespace FluxImporter\Template;

use Closure;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Vendor\Jsonata\JsNumber;
use JsonException;
use stdClass;

/**
 * EmDash's mapping conversions (engine/values.ts, engine/dates.ts, engine/links.ts and `textConverter` in
 * engine/template.ts), value-to-text included: a number becomes its JavaScript text and a boolean "true" or "false".
 * Each converter takes a source value in `JsonValue::decode` form (`null` for a missing path) and gives
 * `['ok' => true, 'value' => …]`, with `null` for an empty value, or `['ok' => false, 'code' => …, 'message' => …]`.
 */
final class ValueConverters
{
    public const NOT_SCALAR_MESSAGE = 'Expected a single value, found an object or array';

    public const TRUE_TOKENS = ['true', 'yes', 'y', '1', 'on'];

    public const FALSE_TOKENS = ['false', 'no', 'n', '0', 'off'];

    public const MAX_ITEMS = 1000;

    public const MAX_JSON_BYTES = 1048576;

    public const MAX_SLUG_LENGTH = 200;

    public const MAX_TERMS = 100;

    public const MAX_TERM_SEGMENTS = 10;

    public const MAX_ITEM_LENGTH = 200;

    /** References per field (EmDash's `MAX_REFERENCES`, engine/links.ts). */
    public const MAX_REFERENCES = 50;

    /** A `match: "key"` reference item may be as long as a record key (EmDash's `MAX_KEY_ITEM_LENGTH`). */
    public const MAX_KEY_ITEM_LENGTH = 256;

    private const NUMBER_RE = '/^[+-]?([0-9]+\.?[0-9]*|\.[0-9]+)([eE][+-]?[0-9]+)?$/D';

    private const NUMERIC_TEXT = '/^\s*[+-]?([0-9]+\.?[0-9]*|\.[0-9]+)([eE][+-]?[0-9]+)?\s*$/D';

    /** JavaScript's whitespace, which `String.prototype.trim` removes. */
    private const JS_SPACE = '[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}'
        . '\x{205F}\x{3000}\x{FEFF}]';

    /** Options named in an `invalid_option` message. */
    private const LISTED_OPTIONS = 20;

    /**
     * The conversion of one field mapping. `$target` is EmDash's target field (`type`, `options`), which the shared
     * value cases give; WordPress passes `['type' => 'text']` for a date with `output` and null otherwise
     * (spec S5).
     *
     * @param  array<string, mixed>      $mapping
     * @param  array<string, mixed>|null $target
     * @return Closure(mixed): array{ok: bool, value?: mixed, code?: string, message?: string}
     */
    public static function forMapping(array $mapping, ?array $target, string $siteTimezone): Closure
    {
        $options = null;
        if (isset($target['options']) && is_array($target['options'])) {
            $options = array_values(array_map('strval', $target['options']));
        }

        return match ((string) ($mapping['type'] ?? '')) {
            'text' => self::text(false),
            'slug' => self::text(true),
            'number' => self::number($mapping),
            'boolean' => self::boolean($mapping),
            'select' => self::select($mapping, $options),
            'multiSelect' => self::multiSelect($mapping, $options),
            'json' => self::json($mapping),
            'date' => self::date(
                isset($mapping['format']) ? (string) $mapping['format'] : null,
                self::zoneName((string) ($mapping['tz'] ?? 'UTC'), $siteTimezone),
                isset($mapping['output']) ? (string) $mapping['output'] : null,
                isset($target['type']) ? (string) $target['type'] : null,
            ),
            'portableText' => self::portableTextSource(),
            default => self::text(false),
        };
    }

    /** `tz` as a zone name: `site` reads the site's timezone. */
    public static function zoneName(string $tz, string $siteTimezone): string
    {
        return 'site' === $tz ? $siteTimezone : $tz;
    }

    /**
     * A value as text, as JavaScript's `String()` writes it; `""` for null, null for an object or array.
     */
    public static function scalarText(mixed $raw): ?string
    {
        if (null === $raw) {
            return '';
        }
        if (is_string($raw)) {
            return $raw;
        }
        if (is_bool($raw)) {
            return $raw ? 'true' : 'false';
        }
        if (is_int($raw) || is_float($raw)) {
            return JsNumber::toString($raw);
        }

        return null;
    }

    /** `String.prototype.trim`: JavaScript's whitespace, Unicode spaces included, from both ends. */
    public static function jsTrim(string $text): string
    {
        return (string) preg_replace('/^' . self::JS_SPACE . '+|' . self::JS_SPACE . '+$/uD', '', $text);
    }

    /**
     * EmDash's `slugify`: NFKD (through SlugFolding), U+0300-U+036F removed, lower case, every run of characters
     * other than a-z and 0-9 as one "-", none at either end, at most 200 characters. The marks are removed after the
     * folding too, as EmDash removes them after NFKD: text already decomposed (NFD) carries them itself.
     */
    public static function slugify(string $text): string
    {
        $folded = (string) preg_replace('/[\x{0300}-\x{036F}]/u', '', strtr($text, SlugFolding::MAP));
        $folded = strtolower($folded);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $folded), '-');

        return rtrim(substr($slug, 0, self::MAX_SLUG_LENGTH), '-');
    }

    /**
     * @return array{ok: true, value: mixed}
     */
    public static function ok(mixed $value): array
    {
        return ['ok' => true, 'value' => $value];
    }

    /**
     * @return array{ok: false, code: string, message: string}
     */
    public static function fail(string $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message];
    }

    /**
     * Text as given (not trimmed), or for `slug` through slugify(), `empty_slug` when nothing is left.
     *
     * @return Closure(mixed): array{ok: bool, value?: mixed, code?: string, message?: string}
     */
    public static function text(bool $slug): Closure
    {
        return static function (mixed $raw) use ($slug): array {
            $text = self::scalarText($raw);
            if (null === $text) {
                return self::fail('not_scalar', self::NOT_SCALAR_MESSAGE);
            }
            if ('' === self::jsTrim($text)) {
                return self::ok(null);
            }
            if (! $slug) {
                return self::ok($text);
            }
            $value = self::slugify($text);

            return '' === $value ? self::fail('empty_slug', 'The slug would be empty') : self::ok($value);
        };
    }

    /**
     * @param  array<string, mixed> $o
     * @return Closure(mixed): array{ok: bool, value?: mixed, code?: string, message?: string}
     */
    public static function number(array $o): Closure
    {
        $decimal = (string) ($o['decimal'] ?? '.');
        $thousands = isset($o['thousands']) ? (string) $o['thousands'] : null;
        $sep = null === $thousands ? null : (' ' === $thousands ? '[ \x{00A0}\x{202F}]' : preg_quote($thousands, '/'));
        $grouped = null === $sep ? null
            : '/^([+-]?)([0-9]{1,3}(?:' . $sep . '[0-9]{3})+)(?=$|' . preg_quote($decimal, '/') . '|[eE])/u';
        $seps = null === $sep ? null : '/' . $sep . '/u';

        return static function (mixed $raw) use ($decimal, $grouped, $seps): array {
            if (is_int($raw) || is_float($raw)) {
                return is_finite((float) $raw) ? self::ok($raw)
                    : self::fail('invalid_number', JsNumber::toString($raw) . ' is not a number');
            }
            if (is_bool($raw)) {
                return self::fail('invalid_number', ($raw ? 'true' : 'false') . ' is not a number');
            }
            $text = self::scalarText($raw);
            if (null === $text) {
                return self::fail('not_scalar', self::NOT_SCALAR_MESSAGE);
            }
            $trimmed = self::jsTrim($text);
            if ('' === $trimmed) {
                return self::ok(null);
            }
            $bad = self::fail('invalid_number', '"' . $trimmed . '" is not a number');
            $s = $trimmed;
            if (null !== $grouped && null !== $seps) {
                if (1 === preg_match($grouped, $s, $m)) {
                    $s = $m[1] . (string) preg_replace($seps, '', $m[2]) . substr($s, strlen($m[0]));
                }
                if ((string) preg_replace($seps, '', $s) !== $s) {
                    return $bad;
                }
            }
            if (',' === $decimal) {
                if (str_contains($s, '.')) {
                    return $bad;
                }
                $s = (string) preg_replace('/,/', '.', $s, 1);
            }
            if (1 !== preg_match(self::NUMBER_RE, $s)) {
                return $bad;
            }
            $n = (float) $s;
            if (! is_finite($n)) {
                return $bad;
            }

            return self::ok(self::numberValue($n));
        };
    }

    /**
     * @param  array<string, mixed> $o
     * @return Closure(mixed): array{ok: bool, value?: mixed, code?: string, message?: string}
     */
    public static function boolean(array $o): Closure
    {
        $trues = isset($o['true']) && is_array($o['true']) ? array_map('strval', $o['true']) : self::TRUE_TOKENS;
        $falses = isset($o['false']) && is_array($o['false']) ? array_map('strval', $o['false']) : self::FALSE_TOKENS;
        $lookup = [];
        foreach ($trues as $t) {
            $lookup[self::token($t)] = true;
        }
        foreach ($falses as $t) {
            $lookup[self::token($t)] = false;
        }
        $accepted = 'expected one of ' . implode(', ', array_merge($trues, $falses));

        return static function (mixed $raw) use ($lookup, $accepted): array {
            if (is_bool($raw)) {
                return self::ok($raw);
            }
            if ((is_int($raw) || is_float($raw)) && (1.0 === (float) $raw || 0.0 === (float) $raw)) {
                return self::ok(1.0 === (float) $raw);
            }
            $text = self::scalarText($raw);
            if (null === $text) {
                return self::fail('not_scalar', self::NOT_SCALAR_MESSAGE);
            }
            $key = self::token($text);
            if ('' === $key) {
                return self::ok(null);
            }
            if (! array_key_exists($key, $lookup)) {
                return self::fail('invalid_boolean', '"' . self::jsTrim($text) . '" is not a boolean; ' . $accepted);
            }

            return self::ok($lookup[$key]);
        };
    }

    /**
     * @param  array<string, mixed> $o
     * @param  list<string>|null    $options
     * @return Closure(mixed): array{ok: bool, value?: mixed, code?: string, message?: string}
     */
    public static function select(array $o, ?array $options): Closure
    {
        $match = self::optionMatcher($o, $options);

        return static function (mixed $raw) use ($match, $options): array {
            $text = self::scalarText($raw);
            if (null === $text) {
                return self::fail('not_scalar', self::NOT_SCALAR_MESSAGE);
            }
            $trimmed = self::jsTrim($text);
            if ('' === $trimmed) {
                return self::ok(null);
            }
            $value = $match($trimmed);

            return null === $value
                ? self::fail('invalid_option', self::optionsMessage([$trimmed], $options ?? []))
                : self::ok($value);
        };
    }

    /**
     * @param  array<string, mixed> $o
     * @param  list<string>|null    $options
     * @return Closure(mixed): array{ok: bool, value?: mixed, code?: string, message?: string}
     */
    public static function multiSelect(array $o, ?array $options): Closure
    {
        $match = self::optionMatcher($o, $options);
        $separator = self::separator($o['separator'] ?? null, ',');

        return static function (mixed $raw) use ($match, $options, $separator): array {
            if (is_array($raw) && array_is_list($raw)) {
                $items = $raw;
            } else {
                $text = self::scalarText($raw);
                if (null === $text) {
                    return self::fail('not_scalar', self::NOT_SCALAR_MESSAGE);
                }
                $items = explode($separator, $text);
            }
            $texts = [];
            foreach ($items as $item) {
                $text = self::scalarText($item);
                if (null === $text) {
                    return self::fail(
                        'not_scalar',
                        'Expected a list of single values, found an object or array in it',
                    );
                }
                $trimmed = self::jsTrim($text);
                if ('' !== $trimmed) {
                    $texts[] = $trimmed;
                }
            }
            if (count($texts) > self::MAX_ITEMS) {
                return self::fail(
                    'too_many_items',
                    count($texts) . ' items; at most ' . self::MAX_ITEMS . ' are allowed',
                );
            }
            $values = [];
            $bad = [];
            foreach ($texts as $text) {
                $value = $match($text);
                if (null === $value) {
                    if (! in_array($text, $bad, true)) {
                        $bad[] = $text;
                    }
                } elseif (! in_array($value, $values, true)) {
                    $values[] = $value;
                }
            }
            if ([] !== $bad) {
                return self::fail('invalid_option', self::optionsMessage($bad, $options ?? []));
            }

            return self::ok([] === $values ? null : $values);
        };
    }

    /**
     * JSON: objects, arrays, numbers and booleans as they are; text parsed (`parse`, the default) or kept as a
     * string; a string that starts with `{` or `[`, or looks like a number, refused; at most 1 MiB.
     *
     * @param  array<string, mixed> $o
     * @return Closure(mixed): array{ok: bool, value?: mixed, code?: string, message?: string}
     */
    public static function json(array $o): Closure
    {
        $parse = (bool) ($o['parse'] ?? true);

        return static function (mixed $raw) use ($parse): array {
            $value = $raw;
            if (null === $raw) {
                return self::ok(null);
            }
            if (is_string($raw)) {
                if ('' === self::jsTrim($raw)) {
                    return self::ok(null);
                }
                if ($parse) {
                    try {
                        $value = JsonValue::decode($raw);
                    } catch (JsonException) {
                        return self::fail('invalid_json', 'The text is not valid JSON');
                    }
                    if (! self::allFinite($value)) {
                        return self::fail('invalid_json', 'The text is not valid JSON');
                    }
                }
                if (is_string($value) && (str_starts_with($value, '{') || str_starts_with($value, '['))) {
                    return self::fail(
                        'invalid_json',
                        'A JSON string that starts with { or [ would be read back as JSON; store it parsed',
                    );
                }
                if (is_string($value) && 1 === preg_match(self::NUMERIC_TEXT, $value)) {
                    return self::fail(
                        'invalid_json',
                        'A JSON string that looks like a number would be stored as a number; store a number',
                    );
                }
            } elseif (is_float($raw) && ! is_finite($raw)) {
                return self::fail('invalid_json', JsNumber::toString($raw) . ' is not a JSON number');
            }
            if (strlen(JsonValue::encode($value)) > self::MAX_JSON_BYTES) {
                $message = 'The JSON value is larger than ' . self::MAX_JSON_BYTES . ' bytes';
                return self::fail('value_too_large', $message);
            }

            return self::ok($value);
        };
    }

    /**
     * EmDash's `dateConverter`: ISO 8601 (or `$format`, or RFC 2822 text for `"rfc2822"`, template-format.md §12.1)
     * read in `$tz` when the text names no offset, or Unix seconds or milliseconds. Into a `datetime` target, or none,
     * the value is UTC ISO with milliseconds; into `string` or `text` it is formatted in `$tz` with `$output`
     * (`yyyy-MM-dd` by default).
     *
     * @return Closure(mixed): array{ok: bool, value?: mixed, code?: string, message?: string}
     */
    public static function date(
        ?string $format,
        string $tz,
        ?string $output,
        ?string $targetType,
        ?int $nowMs = null
    ): Closure {
        $zone = Zone::named($tz);
        $asText = 'string' === $targetType || 'text' === $targetType;
        $output ??= 'yyyy-MM-dd';
        $expected = $format ?? 'ISO 8601';
        $isUnix = 'unix' === $format || 'unixMs' === $format;

        $settings = [$format, $tz, $zone, $asText, $output, $expected, $isUnix, $nowMs];

        return static function (mixed $raw) use ($settings): array {
            [$format, $tz, $zone, $asText, $output, $expected, $isUnix, $nowMs] = $settings;
            if (null === $raw) {
                return self::ok(null);
            }
            if (is_array($raw) || $raw instanceof stdClass) {
                return self::fail('not_scalar', self::NOT_SCALAR_MESSAGE);
            }
            $text = self::jsTrim((string) self::scalarText($raw));
            if ('' === $text) {
                return self::ok(null);
            }
            if (null === $zone) {
                return self::fail('invalid_date', '"' . $tz . '" is not a valid time zone');
            }
            $invalid = self::fail('invalid_date', '"' . $text . '" is not a ' . $expected . ' date');
            if (! $isUnix && (is_int($raw) || is_float($raw))) {
                return $invalid;
            }
            if (null === $format && 1 !== preg_match('/^([+-][0-9]{6}|[0-9]{4})/', $text)) {
                return $invalid;
            }
            $finish = static function (int $instant) use ($text, $asText, $output, $zone): array {
                $year = LuxonFormat::civil($instant)['year'];
                if ($year < 0 || $year > 9999) {
                    return self::fail('invalid_date', '"' . $text . '" is outside the years 0000 to 9999');
                }

                return self::ok($asText ? LuxonFormat::format($instant, $output, $zone) : LuxonFormat::iso($instant));
            };
            if ($isUnix) {
                if (is_bool($raw) || 1 !== preg_match('/^[+-]?([0-9]+\.?[0-9]*|\.[0-9]+)$/D', $text)) {
                    return $invalid;
                }
                $n = (float) $text;
                $ms = floor(('unix' === $format ? $n * 1000 : $n) + 0.5);
                if (! is_finite($ms) || abs($ms) > 8.64e15) {
                    return $invalid;
                }

                return $finish((int) $ms);
            }
            if (Rfc2822::FORMAT === $format) {
                // §12.1 trims only space, tab, CR and LF, not the other whitespace JavaScript's trim removes.
                $read = Rfc2822::parse((string) self::scalarText($raw));
                if (null === $read) {
                    return $invalid;
                }
                $wall = Rfc2822::wall($read['fields']);
                if (null !== $read['offsetMinutes']) {
                    return $finish($wall - $read['offsetMinutes'] * 60_000);
                }
                $instant = self::localInstant($wall, $zone);
                if (null === $instant) {
                    $gap = '"' . $text . '" does not exist in ' . $tz . ' (the clocks skip it)';
                    return self::fail('invalid_date', $gap);
                }

                return $finish($instant);
            }
            $now = $nowMs ?? (int) floor(microtime(true) * 1000);
            $parsed = null === $format
                ? LuxonFormat::parseIso($text, $zone, $now)
                : LuxonFormat::parse($text, $format, $zone, $now);
            if (null === $parsed) {
                return $invalid;
            }
            // The text carried its own offset: it names one instant.
            if (null !== $parsed['offset']) {
                return $finish($parsed['wall'] - $parsed['offset'] * 60_000);
            }
            $in = $parsed['zone'] ?? $zone;
            if ($in->isUniversal()) {
                return $finish($parsed['wall'] - $in->offset($parsed['wall']) * 60_000);
            }
            $wall = $parsed['wall'];
            if (null !== $parsed['zone']) {
                // A zone the text names follows Luxon's own handling of gaps and overlaps.
                $named = self::luxonInstant($wall, $in);
                // Luxon's zones are equal when their names are, as written: `europe/paris` in the text is another
                // zone than `tz` "Europe/Paris" there, though both name Paris.
                if ($parsed['zoneName'] !== $tz) {
                    return $finish($named);
                }
                // It is `tz` itself: EmDash takes the wall time Luxon settled on and finds it in `tz` again, so a
                // gap moves forward and an overlap takes its earlier instant (`engine/dates.ts`).
                $wall = $named + $in->offset($named) * 60_000;
            }
            $instant = self::localInstant($wall, $in);
            if (null === $instant && $parsed['dateOnly']) {
                // Midnight does not exist that day: the day's first instant.
                $instant = self::luxonInstant($wall, $in);
            }
            if (null === $instant) {
                return self::fail('invalid_date', '"' . $text . '" does not exist in ' . $tz . ' (the clocks skip it)');
            }

            return $finish($instant);
        };
    }

    /**
     * EmDash's `localInstant`: the earliest instant whose wall-clock time in `$zone` is `$wall`, or null in a DST
     * gap.
     */
    public static function localInstant(int $wall, Zone $zone): ?int
    {
        $offsets = array_unique([
            $zone->offset($wall - 86_400_000),
            $zone->offset($wall),
            $zone->offset($wall + 86_400_000),
        ]);
        $best = null;
        foreach ($offsets as $offset) {
            $instant = $wall - $offset * 60_000;
            if ($zone->offset($instant) === $offset && (null === $best || $instant < $best)) {
                $best = $instant;
            }
        }

        return $best;
    }

    /**
     * The `portableText` source value: text, or empty; anything else fails `not_scalar` (engine/template.ts).
     *
     * @return Closure(mixed): array{ok: bool, value?: mixed, code?: string, message?: string}
     */
    public static function portableTextSource(): Closure
    {
        return static function (mixed $raw): array {
            if (null === $raw) {
                return self::ok(null);
            }
            if (! is_string($raw)) {
                $kind = match (true) {
                    is_array($raw) && array_is_list($raw) => 'an array',
                    is_array($raw) || $raw instanceof stdClass => 'an object',
                    is_bool($raw) => 'a boolean',
                    default => 'a number',
                };

                return self::fail('not_scalar', 'Expected HTML, Markdown or text, found ' . $kind);
            }

            return self::ok('' === self::jsTrim($raw) ? null : $raw);
        };
    }

    /**
     * EmDash's `taxonomyConverter`: at most 100 trimmed, distinct items, each split on `hierarchy` into at most 10
     * levels of 1-200 characters in a hierarchical taxonomy.
     *
     * @param  array<string, mixed> $o
     * @return Closure(mixed): array{ok: bool, value?: mixed, code?: string, message?: string}
     */
    public static function taxonomy(array $o, bool $hierarchical): Closure
    {
        $separator = self::separator($o['separator'] ?? null, ',');
        $hierarchy = self::separator($o['hierarchy'] ?? null, '/');

        return static function (mixed $raw) use ($separator, $hierarchy, $hierarchical): array {
            if (is_array($raw) && array_is_list($raw)) {
                $parts = $raw;
            } else {
                $text = self::scalarText($raw);
                if (null === $text) {
                    return self::fail('not_scalar', self::NOT_SCALAR_MESSAGE);
                }
                $parts = explode($separator, $text);
            }
            $items = [];
            foreach ($parts as $part) {
                $text = self::scalarText($part);
                if (null === $text) {
                    return self::fail('not_scalar', 'Expected a list of single values, found an object or array in it');
                }
                $trimmed = self::jsTrim($text);
                if ('' !== $trimmed && ! in_array($trimmed, $items, true)) {
                    $items[] = $trimmed;
                }
            }
            if (count($items) > self::MAX_TERMS) {
                $message = count($items) . ' items; at most ' . self::MAX_TERMS . ' are allowed';
                return self::fail('too_many_items', $message);
            }
            $terms = [];
            foreach ($items as $item) {
                $path = $hierarchical
                    ? array_map([self::class, 'jsTrim'], explode($hierarchy, $item))
                    : [$item];
                $problem = null;
                if (count($path) > self::MAX_TERM_SEGMENTS) {
                    $problem = 'has ' . count($path) . ' levels; at most ' . self::MAX_TERM_SEGMENTS . ' are allowed';
                } elseif (in_array('', $path, true)) {
                    $problem = 'has an empty level';
                } else {
                    foreach ($path as $segment) {
                        if (self::utf16Length($segment) > self::MAX_ITEM_LENGTH) {
                            $problem = ($hierarchical ? 'has a level' : 'is') . ' longer than '
                                . self::MAX_ITEM_LENGTH . ' characters';
                        }
                    }
                }
                if (null !== $problem) {
                    return self::fail('invalid_term_path', '"' . mb_substr($item, 0, 80) . '" ' . $problem);
                }
                $terms[] = $path;
            }

            return self::ok([] === $terms ? null : $terms);
        };
    }

    /**
     * EmDash's `referenceConverter` (engine/links.ts; parity slice 11, spec D1): an array item by item, anything else
     * as text split on `separator`; items trimmed, empty and repeated ones dropped; at most 50 items, or 1 for a single
     * field (`post_parent`); each at most 200 characters, 256 with `match: "key"`. The items as text, or null for none.
     *
     * @param  array<string, mixed> $o
     * @return Closure(mixed): array{ok: bool, value?: mixed, code?: string, message?: string}
     */
    public static function reference(array $o, bool $single): Closure
    {
        $separator = self::separator($o['separator'] ?? null, ',');
        $max = $single ? 1 : self::MAX_REFERENCES;
        $longest = 'key' === ($o['match'] ?? null) ? self::MAX_KEY_ITEM_LENGTH : self::MAX_ITEM_LENGTH;

        return static function (mixed $raw) use ($separator, $max, $longest): array {
            $problem = null;
            $items = self::linkItems($raw, $separator, $problem);
            if (null === $items) {
                return self::fail('not_scalar', (string) $problem);
            }
            if (count($items) > $max) {
                return self::fail(
                    'too_many_items',
                    sprintf('%d items; at most %d %s allowed', count($items), $max, 1 === $max ? 'is' : 'are'),
                );
            }
            foreach ($items as $item) {
                if (self::utf16Length($item) > $longest) {
                    return self::fail(
                        'too_long',
                        sprintf('"%s…" is longer than %d characters', mb_substr($item, 0, 40), $longest),
                    );
                }
            }

            return self::ok([] === $items ? null : $items);
        };
    }

    /**
     * EmDash's `linkItems`: the items of a link value, trimmed, without empty or repeated ones (the first is kept);
     * null for an object, or an array holding one, with the `not_scalar` message in `$problem`.
     *
     * @param  non-empty-string $separator
     * @return list<string>|null
     */
    private static function linkItems(mixed $raw, string $separator, ?string &$problem): ?array
    {
        if (is_array($raw) && array_is_list($raw)) {
            $parts = $raw;
        } else {
            $text = self::scalarText($raw);
            if (null === $text) {
                $problem = self::NOT_SCALAR_MESSAGE;
                return null;
            }
            $parts = explode($separator, $text);
        }
        $items = [];
        foreach ($parts as $part) {
            $text = self::scalarText($part);
            if (null === $text) {
                $problem = 'Expected a list of single values, found an object or array in it';
                return null;
            }
            $trimmed = self::jsTrim($text);
            if ('' !== $trimmed && ! in_array($trimmed, $items, true)) {
                $items[] = $trimmed;
            }
        }

        return $items;
    }

    /**
     * A separator option, or the default when absent or empty (the validator refuses an empty one).
     *
     * @return non-empty-string
     */
    private static function separator(mixed $value, string $default): string
    {
        $value = is_string($value) ? $value : '';

        return '' === $value ? ($default ?: ',') : $value;
    }

    /** The length JavaScript gives a string: UTF-16 code units. */
    public static function utf16Length(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /**
     * Luxon's `objToTS` with `fixOffset`: a wall time in a zone, moved forward across a gap.
     */
    private static function luxonInstant(int $wall, Zone $zone): int
    {
        $o = $zone->offset($wall);
        $guess = $wall - $o * 60_000;
        $o2 = $zone->offset($guess);
        if ($o === $o2) {
            return $guess;
        }
        $guess -= ($o2 - $o) * 60_000;
        $o3 = $zone->offset($guess);
        if ($o2 === $o3) {
            return $guess;
        }

        return $wall - min($o2, $o3) * 60_000;
    }

    private static function numberValue(float $n): int|float
    {
        if (floor($n) === $n && abs($n) <= 9007199254740991.0 && ! (0.0 === $n && fdiv(1, $n) < 0)) {
            return (int) $n;
        }

        return $n;
    }

    private static function token(string $s): string
    {
        return mb_strtolower(self::jsTrim($s));
    }

    private static function allFinite(mixed $value): bool
    {
        if (is_float($value)) {
            return is_finite($value);
        }
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (! self::allFinite($item)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * `optionMatcher`: `map` (exact key, then the first key equal ignoring case), then the options (exact, then the
     * one option equal ignoring case). Without options any text is accepted.
     *
     * @param  array<string, mixed> $o
     * @param  list<string>|null    $options
     * @return Closure(string): ?string
     */
    private static function optionMatcher(array $o, ?array $options): Closure
    {
        $ignoreCase = (bool) ($o['ignoreCase'] ?? true);
        $map = [];
        $source = $o['map'] ?? [];
        if ($source instanceof stdClass) {
            $source = get_object_vars($source);
        }
        foreach (is_array($source) ? $source : [] as $k => $v) {
            $map[(string) $k] = (string) $v;
        }
        $mapLower = [];
        foreach ($map as $k => $v) {
            $lower = mb_strtolower((string) $k);
            if (! array_key_exists($lower, $mapLower)) {
                $mapLower[$lower] = $v;
            }
        }
        $exact = $options ?? [];
        $byLower = [];
        foreach ($exact as $option) {
            $key = mb_strtolower($option);
            $byLower[$key] = array_key_exists($key, $byLower) && $byLower[$key] !== $option ? null : $option;
        }
        $free = [] === $exact;

        return static function (string $text) use ($map, $mapLower, $ignoreCase, $exact, $byLower, $free): ?string {
            $mapped = $map[$text] ?? ($ignoreCase ? ($mapLower[mb_strtolower($text)] ?? null) : null) ?? $text;
            if ($free || in_array($mapped, $exact, true)) {
                return $mapped;
            }

            return $ignoreCase ? ($byLower[mb_strtolower($mapped)] ?? null) : null;
        };
    }

    /**
     * @param list<string> $bad
     * @param list<string> $options
     */
    private static function optionsMessage(array $bad, array $options): string
    {
        $listed = implode(', ', array_slice($options, 0, self::LISTED_OPTIONS));
        $more = count($options) > self::LISTED_OPTIONS ? ', … (' . count($options) . ' in all)' : '';
        $names = implode(', ', array_map(static fn (string $b): string => '"' . $b . '"', $bad));

        return $names . ' ' . (1 === count($bad) ? 'is not an option' : 'are not options')
            . '; the options are ' . $listed . $more;
    }
}
