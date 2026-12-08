<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Template\ValueConverters;
use FluxImporter\Vendor\Jsonata\JsNumber;

/**
 * The mapping a field takes from a source key, with the options its sample values read with (EmDash
 * `engine/suggest.ts`, `mappingTypeOf` and `createMapper`): numbers try EmDash's separators in order, dates EmDash's
 * formats, Portable Text is `html` when a value holds a tag. Pure: one sample always gives one mapping.
 *
 * WordPress has no option fields, so `select` and `multiSelect` field types have no mapping here and are never sent.
 *
 * @phpstan-import-type Field from SuggestPayload
 * @phpstan-import-type Sample from SuggestPayload
 */
final class SuggestMapper
{
    /** EmDash `DATE_FORMAT_MAX`: a model's date format longer than this is dropped. */
    public const DATE_FORMAT_MAX = 50;

    /** EmDash's field type to mapping type table (`suggest.ts:55-70`), less `select` and `multiSelect`. */
    private const MAPPING_TYPES = [
        'string' => 'text',
        'text' => 'text',
        'url' => 'text',
        'slug' => 'slug',
        'number' => 'number',
        'integer' => 'number',
        'boolean' => 'boolean',
        'datetime' => 'date',
        'json' => 'json',
        'portableText' => 'portableText',
        'image' => 'image',
        'file' => 'file',
    ];

    /** @var list<array<string, string>> EmDash `NUMBER_CANDIDATES`, in order. */
    private const NUMBER_CANDIDATES = [
        [],
        ['thousands' => ','],
        ['decimal' => ','],
        ['decimal' => ',', 'thousands' => '.'],
        ['decimal' => ',', 'thousands' => ' '],
    ];

    /** @var list<string|null> EmDash `DATE_CANDIDATES`, in order; null is ISO 8601. */
    private const DATE_CANDIDATES = [
        null,
        'unix',
        'unixMs',
        'yyyy-MM-dd HH:mm:ss',
        'dd/MM/yyyy',
        'MM/dd/yyyy',
        'dd.MM.yyyy',
        'dd-MM-yyyy',
        'd MMM yyyy',
        'MMM d, yyyy',
    ];

    private const UNIX_DIGITS = ['unix' => '/^\d{9,10}$/D', 'unixMs' => '/^\d{12,13}$/D'];

    /** EmDash `HTML_RE`: `<`, a tag name, then whitespace, `>` or `/`. */
    private const HTML_RE = '/<[a-z][a-z0-9]*[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}'
        . '\x{3000}\x{FEFF}>\/]/iu';

    /** The mapping type of an EmDash field type, or null for a type the suggester doesn't map. */
    public static function mappingTypeOf(string $fieldType): ?string
    {
        return self::MAPPING_TYPES[$fieldType] ?? null;
    }

    /**
     * A field's mapping from `$key`: its type, the key, and the options every value it can read reads with.
     *
     * @param  Field  $field  The field.
     * @param  string $key    The source key.
     * @param  Sample $sample The sample.
     * @return array<string, mixed>|null
     */
    public static function mapping(array $field, string $key, array $sample): ?array
    {
        $type = self::mappingTypeOf($field['type']);
        if (null === $type) {
            return null;
        }
        $values = self::nonEmptyValues($sample, $key);
        $mapping = ['type' => $type, 'from' => $key];

        return match ($type) {
            'number' => $mapping + self::bestNumber($values),
            'date' => $mapping + self::bestDate($values),
            'portableText' => $mapping + ['format' => self::hasHtml($values) ? 'html' : 'text'],
            default => $mapping,
        };
    }

    /**
     * EmDash `textOf`: a scalar as trimmed text, numbers and booleans as JavaScript writes them; else null.
     */
    public static function textOf(mixed $value): ?string
    {
        if (is_string($value)) {
            return ValueConverters::jsTrim($value);
        }
        if (is_int($value) || is_float($value)) {
            return JsNumber::toString($value);
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return null;
    }

    /**
     * The non-empty values read for `$key`, in record order: absent, null and blank values are left out.
     *
     * @param  Sample $sample
     * @return list<mixed>
     */
    public static function nonEmptyValues(array $sample, string $key): array
    {
        $out = [];
        foreach ($sample['rows'] as $row) {
            if (! array_key_exists($key, $row)) {
                continue;
            }
            $value = $row[$key];
            if (null === $value || (is_string($value) && '' === ValueConverters::jsTrim($value))) {
                continue;
            }
            $out[] = $value;
        }

        return $out;
    }

    /**
     * How many of `$values` a number mapping with `$options` refuses.
     *
     * @param list<mixed>           $values
     * @param array<string, string> $options
     */
    public static function numberFailures(array $values, array $options): int
    {
        $convert = ValueConverters::number($options);
        $n = 0;
        foreach ($values as $value) {
            if (! $convert($value)['ok']) {
                ++$n;
            }
        }

        return $n;
    }

    /**
     * How many of `$values` a date mapping with `$format` refuses, read in UTC into a date-time.
     *
     * @param list<mixed> $values
     */
    public static function dateFailures(array $values, ?string $format): int
    {
        $convert = ValueConverters::date($format, 'UTC', null, 'datetime');
        $digits = null === $format ? null : (self::UNIX_DIGITS[$format] ?? null);
        $n = 0;
        foreach ($values as $value) {
            $bad = null !== $digits && 1 !== preg_match($digits, self::textOf($value) ?? '');
            if ($bad || ! $convert($value)['ok']) {
                ++$n;
            }
        }

        return $n;
    }

    /**
     * EmDash `bestNumber`: the first candidate that reads every value, else the one that reads the most.
     *
     * @param  list<mixed> $values
     * @return array<string, string>
     */
    private static function bestNumber(array $values): array
    {
        $best = [];
        $fewest = PHP_INT_MAX;
        foreach (self::NUMBER_CANDIDATES as $candidate) {
            $n = self::numberFailures($values, $candidate);
            if ($n < $fewest) {
                $best = $candidate;
                $fewest = $n;
            }
            if (0 === $n) {
                break;
            }
        }

        return $best;
    }

    /**
     * EmDash `bestDate`: as `bestNumber`; when day-first and month-first both read every value, no format.
     *
     * @param  list<mixed> $values
     * @return array{format?: string}
     */
    private static function bestDate(array $values): array
    {
        $index = 0;
        $fewest = PHP_INT_MAX;
        foreach (self::DATE_CANDIDATES as $i => $candidate) {
            $n = self::dateFailures($values, $candidate);
            if ($n < $fewest) {
                $index = $i;
                $fewest = $n;
            }
            if (0 === $n) {
                break;
            }
        }
        $format = self::DATE_CANDIDATES[$index];
        if ('dd/MM/yyyy' === $format && 0 === $fewest && 0 === self::dateFailures($values, 'MM/dd/yyyy')) {
            return [];
        }

        return null === $format ? [] : ['format' => $format];
    }

    /**
     * @param list<mixed> $values
     */
    private static function hasHtml(array $values): bool
    {
        foreach ($values as $value) {
            if (is_string($value) && 1 === preg_match(self::HTML_RE, $value)) {
                return true;
            }
        }

        return false;
    }
}
