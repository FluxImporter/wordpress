<?php

declare(strict_types=1);

namespace FluxImporter\Settings;

/**
 * Checks a PATCH document against the schema and coerces it to typed values.
 *
 * The validate() method reports every problem at once as a dotted-key => code map
 * so the UI can put each message under its field. The coerce() method assumes
 * validate() returned no errors and produces exactly what SettingsStore::update()
 * stores.
 */
final class SettingsValidator
{
    public const ERROR_UNKNOWN = 'unknown';
    public const ERROR_LOCKED  = 'locked';
    public const ERROR_INVALID = 'invalid';
    public const ERROR_RANGE   = 'range';

    public function __construct(
        private readonly SettingsSchema $schema,
        private readonly SettingsStore $store
    ) {
    }

    /**
     * @param array<string, mixed> $patch Nested document as sent by the client.
     * @return array<string, string> Dotted key => error code; empty when valid.
     */
    public function validate(array $patch): array
    {
        $errors = [];
        $locked = $this->store->locked();
        foreach ($patch as $section => $fields) {
            $section = (string) $section;
            if (! is_array($fields)) {
                $errors[$section] = self::ERROR_INVALID;
                continue;
            }
            foreach ($fields as $name => $value) {
                $key = $section . '.' . (string) $name;
                if (! $this->schema->has($key)) {
                    $errors[$key] = self::ERROR_UNKNOWN;
                    continue;
                }
                if (in_array($key, $locked, true)) {
                    $errors[$key] = self::ERROR_LOCKED;
                    continue;
                }
                $error = $this->check($this->schema->field($key), $value);
                if (null !== $error) {
                    $errors[$key] = $error;
                }
            }
        }
        return $errors;
    }

    /**
     * @param array<string, mixed> $patch A document validate() accepted.
     * @return array<string, array<string, mixed>> Typed values nested by section, known keys only.
     */
    public function coerce(array $patch): array
    {
        $out = [];
        foreach ($patch as $section => $fields) {
            if (! is_array($fields)) {
                continue;
            }
            $section = (string) $section;
            foreach ($fields as $name => $value) {
                $name = (string) $name;
                $key  = $section . '.' . $name;
                if (! $this->schema->has($key)) {
                    continue;
                }
                $out[$section][$name] = $this->cast($this->schema->field($key), $value);
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function check(array $field, mixed $value): ?string
    {
        return match ($field['type'] ?? 'string') {
            'int'   => $this->checkInt($field, $value),
            'bool'  => is_bool($value) ? null : self::ERROR_INVALID,
            'enum'  => $this->checkEnum($field, $value),
            'list'  => $this->checkList($field, $value),
            default => $this->checkString($field, $value),
        };
    }

    /**
     * @param array<string, mixed> $field
     */
    private function checkEnum(array $field, mixed $value): ?string
    {
        $values = $field['values'] ?? [];
        if (! is_string($value) || ! is_array($values) || ! in_array($value, $values, true)) {
            return self::ERROR_INVALID;
        }
        return null;
    }

    /**
     * A list of strings, each matching the field's pattern, of at most `max_items`.
     *
     * @param array<string, mixed> $field
     */
    private function checkList(array $field, mixed $value): ?string
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return self::ERROR_INVALID;
        }
        $pattern = (string) ($field['pattern'] ?? '/^/');
        foreach ($value as $item) {
            if (! is_string($item) || 1 !== preg_match($pattern, $item)) {
                return self::ERROR_INVALID;
            }
        }
        if (count($value) > (int) ($field['max_items'] ?? PHP_INT_MAX)) {
            return self::ERROR_RANGE;
        }
        return null;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function checkInt(array $field, mixed $value): ?string
    {
        // Form inputs arrive as strings; a string of digits is the same number.
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        if (! is_int($value)) {
            return self::ERROR_INVALID;
        }
        $min = (int) ($field['min'] ?? PHP_INT_MIN);
        $max = (int) ($field['max'] ?? PHP_INT_MAX);
        if ($value < $min || $value > $max) {
            return self::ERROR_RANGE;
        }
        return null;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function checkString(array $field, mixed $value): ?string
    {
        if (! is_string($value)) {
            return self::ERROR_INVALID;
        }
        $max = $field['max_length'] ?? null;
        if (is_int($max) && mb_strlen($value) > $max) {
            return self::ERROR_RANGE;
        }
        return null;
    }

    /**
     * Secrets are stored verbatim: sanitize_text_field() strips and trims, which would
     * silently change a password, and the value is never rendered as HTML. Multi-line
     * text keeps its newlines through sanitize_textarea_field().
     *
     * @param array<string, mixed> $field
     */
    private function cast(array $field, mixed $value): mixed
    {
        return match ($field['type'] ?? 'string') {
            'int'   => (int) $value,
            'bool'  => (bool) $value,
            'list'  => array_values(array_unique(array_map('strval', (array) $value))),
            'text'  => sanitize_textarea_field((string) $value),
            default => true === ($field['secret'] ?? false)
                ? (string) $value
                : sanitize_text_field((string) $value),
        };
    }
}
