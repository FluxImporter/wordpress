<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Expressions\JsonValue;
use stdClass;

/**
 * What a mapping suggestion sends the AI provider (EmDash `plugin/ai/payload.ts`): the fields and keys it is given,
 * and up to five records of cut values, escaped and held under 48 KiB. Nothing else reaches this class, so nothing
 * else can be sent: no site content, IDs, URLs, credentials or user names.
 *
 * A field is `array{slug: string, label: string, type: string, required: bool, options?: list<string>}` (EmDash's
 * `SuggestField`); a sample is `array{format: string, keys: list<string>, rows: list<array<string, mixed>>}`, where a
 * key a record lacks is absent from its row (EmDash's `Sample`).
 *
 * @phpstan-type Field array{slug: string, label: string, type: string, required: bool, options?: list<string>}
 * @phpstan-type Sample array{format: string, keys: list<string>, rows: list<array<string, mixed>>}
 * @phpstan-type Warning array{code: string, count?: int, fields?: list<string>}
 * @phpstan-type Sent array{records: int, keys: int, fields: int, bytes: int}
 */
final class SuggestPayload
{
    public const SAMPLE_RECORDS_SENT = 5;
    public const VALUE_PREVIEW_SENT = 200;
    public const MAX_KEYS_SENT = 200;
    public const KEY_MAX_LENGTH = 200;
    public const MAX_FIELDS_SENT = 100;
    public const LABEL_MAX = 100;
    public const LABEL_MAX_REDUCED = 40;
    public const OPTIONS_SENT_MAX = 50;
    public const OPTION_SENT_MAX_LENGTH = 100;
    public const OPTIONS_REDUCED_MAX = 20;
    public const OPTION_REDUCED_MAX_LENGTH = 40;
    public const PAYLOAD_MAX_BYTES = 49152;

    /** Field slugs a warning lists (EmDash `WARNING_FIELDS_MAX`). */
    public const WARNING_FIELDS_MAX = 20;

    /** `<`, `>`, `&`, U+2028 and U+2029 as JSON escapes, which keep the text's meaning (`payload.ts:58-73`). */
    private const ESCAPES = [
        '<' => '\\u003c',
        '>' => '\\u003e',
        '&' => '\\u0026',
        "\u{2028}" => '\\u2028',
        "\u{2029}" => '\\u2029',
    ];

    /**
     * JSON text with `<`, `>`, `&`, U+2028 and U+2029 written as JSON escapes; they can only occur inside strings.
     */
    public static function escapeJson(string $json): string
    {
        return strtr($json, self::ESCAPES);
    }

    /** The user message: the escaped payload between `<import_data>` and `</import_data>`. */
    public static function userMessage(string $data): string
    {
        return "<import_data>\n" . $data . "\n</import_data>";
    }

    /** EmDash's `cut`: at most `$max` code points, then `…` when anything was cut. */
    public static function cut(string $text, int $max): string
    {
        return mb_strlen($text, 'UTF-8') <= $max ? $text : mb_substr($text, 0, $max, 'UTF-8') . '…';
    }

    /**
     * The payload for one request, reduced under `PAYLOAD_MAX_BYTES` (measured after escaping), or `ok: false` when
     * even reduction 7 leaves it over: then no call is made (`payload.ts:127-217`).
     *
     * @param  array{slug: string, label: string} $collection
     * @param  list<Field>                        $fields
     * @param  Sample                             $sample
     * @param  list<string>                       $keys
     * @return array{ok: true, data: string, sent: Sent, fieldsSent: list<Field>, keysSent: list<string>,
     *     steps: list<int>, warnings: list<Warning>}|array{ok: false, steps: list<int>, warnings: list<Warning>}
     */
    public static function build(array $collection, array $fields, array $sample, array $keys): array
    {
        $warnings = [];
        $short = array_values(array_filter(
            $keys,
            static fn (string $k): bool => mb_strlen($k, 'UTF-8') <= self::KEY_MAX_LENGTH,
        ));
        $keysSent = array_slice($short, 0, self::MAX_KEYS_SENT);
        $keysLeft = count($keys) - count($keysSent);
        if ($keysLeft > 0) {
            $warnings[] = ['code' => 'keys_not_sent', 'count' => $keysLeft];
        }
        $fieldsSent = array_slice($fields, 0, self::MAX_FIELDS_SENT);
        $rest = array_slice($fields, self::MAX_FIELDS_SENT);
        if ([] !== $rest) {
            $slugs = array_map(static fn (array $f): string => $f['slug'], $rest);
            $warnings[] = [
                'code' => 'fields_not_sent',
                'count' => count($rest),
                'fields' => array_slice($slugs, 0, self::WARNING_FIELDS_MAX),
            ];
        }

        $limits = [
            'valueMax' => self::VALUE_PREVIEW_SENT,
            'records' => min(self::SAMPLE_RECORDS_SENT, count($sample['rows'])),
            'optionsMax' => self::OPTIONS_SENT_MAX,
            'optionMax' => self::OPTION_SENT_MAX_LENGTH,
            'labelMax' => self::LABEL_MAX,
        ];
        $measure = static function () use (&$limits, $collection, $fieldsSent, $keysSent, $sample): array {
            $payload = new stdClass();
            $payload->collection = (object) [
                'slug' => $collection['slug'],
                'label' => self::cut($collection['label'], $limits['labelMax']),
            ];
            $payload->fields = array_map(static fn (array $f): stdClass => self::fieldOf($f, $limits), $fieldsSent);
            $payload->source = (object) ['format' => $sample['format'], 'keys' => $keysSent];
            $payload->records = array_map(
                static fn (array $row): stdClass => self::recordOf($row, $keysSent, $limits['valueMax']),
                array_slice($sample['rows'], 0, $limits['records']),
            );
            $data = self::escapeJson(JsonValue::encode($payload));

            return ['data' => $data, 'bytes' => strlen($data)];
        };
        $measured = $measure();
        $over = $measured['bytes'] > self::PAYLOAD_MAX_BYTES;

        $steps = [];
        // EmDash's reductions in order (spec Ruling 50); each re-measures.
        $tighten = static function (array $change) use (&$limits, &$measured, $measure): bool {
            $limits = array_merge($limits, $change);
            $measured = $measure();

            return $measured['bytes'] > self::PAYLOAD_MAX_BYTES;
        };
        $reductions = [
            1 => static fn (): bool => $tighten(['valueMax' => 80]),
            2 => static function () use (&$limits, &$measured, $measure): bool {
                $still = true;
                while ($still && $limits['records'] > 1) {
                    --$limits['records'];
                    $measured = $measure();
                    $still = $measured['bytes'] > self::PAYLOAD_MAX_BYTES;
                }

                return $still;
            },
            3 => static fn (): bool => $tighten(['valueMax' => 20]),
            4 => static fn (): bool => $tighten(['records' => 0]),
            5 => static fn (): bool => $tighten([
                'optionsMax' => self::OPTIONS_REDUCED_MAX,
                'optionMax' => self::OPTION_REDUCED_MAX_LENGTH,
            ]),
            6 => static fn (): bool => $tighten(['optionsMax' => -1]),
            7 => static fn (): bool => $tighten(['labelMax' => self::LABEL_MAX_REDUCED]),
        ];
        foreach ($reductions as $step => $reduce) {
            if (! $over) {
                break;
            }
            // Reduction 2 counts only when a record is dropped; the others whenever they apply.
            if (2 !== $step || $limits['records'] > 1) {
                $steps[] = $step;
            }
            $over = $reduce();
        }
        if ($over) {
            return ['ok' => false, 'steps' => $steps, 'warnings' => $warnings];
        }
        if ([] !== $steps) {
            $warnings[] = ['code' => 'sample_trimmed'];
        }

        return [
            'ok' => true,
            'data' => $measured['data'],
            'sent' => [
                'records' => $limits['records'],
                'keys' => count($keysSent),
                'fields' => count($fieldsSent),
                'bytes' => $measured['bytes'],
            ],
            'fieldsSent' => $fieldsSent,
            'keysSent' => $keysSent,
            'steps' => $steps,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param Field                                                                              $field
     * @param array{valueMax: int, records: int, optionsMax: int, optionMax: int, labelMax: int} $limits
     */
    private static function fieldOf(array $field, array $limits): stdClass
    {
        $out = new stdClass();
        $out->slug = $field['slug'];
        $out->label = self::cut($field['label'], $limits['labelMax']);
        $out->type = $field['type'];
        $out->required = $field['required'];
        $options = $field['options'] ?? null;
        if (null === $options || count($options) > $limits['optionsMax']) {
            return $out;
        }
        foreach ($options as $option) {
            if (mb_strlen($option, 'UTF-8') > $limits['optionMax']) {
                return $out;
            }
        }
        $out->options = $options;

        return $out;
    }

    /**
     * A record: each sent key it has, its value as text (a string as it is, any other value as JavaScript's
     * `JSON.stringify` writes it), cut.
     *
     * @param array<string, mixed> $row
     * @param list<string>         $keys
     */
    private static function recordOf(array $row, array $keys, int $valueMax): stdClass
    {
        $out = new stdClass();
        foreach ($keys as $key) {
            if (! array_key_exists($key, $row)) {
                continue;
            }
            $value = $row[$key];
            $out->{$key} = self::cut(is_string($value) ? $value : JsonValue::encode($value), $valueMax);
        }

        return $out;
    }
}
