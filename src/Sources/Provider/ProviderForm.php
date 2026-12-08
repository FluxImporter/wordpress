<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Provider;

use InvalidArgumentException;

/**
 * Checks a provider's form (`DescribesForm::form()`, EmDash `ProviderForm`, `sources/provider.ts:102-119`) and gives
 * it in the shape `GET sources/kinds` answers. EmDash types the form in TypeScript; here a provider is PHP from
 * another plugin, so the registry checks it once and lists a malformed one as `null` instead of failing.
 *
 * - Keys the shape doesn't name are left out, so a form written for a later version still works.
 * - A secret field takes no `default` and isn't `readOnly`: its value is never shown.
 * - A `default` has its field's type: text for `text` and `textarea`, a whole number for `number`, true or false for
 *   `boolean`.
 * - Names are unique, 1-64 characters (a letter, then letters, digits, `_` or `-`, as a secret's name in
 *   `config.credentials`), and never `credentials`, which the dialog writes itself.
 */
final class ProviderForm
{
    public const TYPES = ['text', 'number', 'boolean', 'textarea', 'secret', 'secret-textarea'];

    public const SECRET_TYPES = ['secret', 'secret-textarea'];

    public const NAME = '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D';

    public const LABEL_MAX = 100;

    public const TEXT_MAX = 1000;

    public const FIELDS_MAX = 64;

    /**
     * The form as `sources/kinds` lists it.
     *
     * @return array{label: string, notice?: string, fields: list<array<string, mixed>>}
     * @throws InvalidArgumentException Saying what is wrong with it.
     */
    public static function of(mixed $form): array
    {
        if (! is_array($form) || array_is_list($form)) {
            throw new InvalidArgumentException('the form must be an object with label and fields');
        }
        $out = ['label' => self::text($form, 'label', self::LABEL_MAX, 'the form')];
        if (array_key_exists('notice', $form)) {
            $out['notice'] = self::text($form, 'notice', self::TEXT_MAX, 'the form');
        }
        $fields = $form['fields'] ?? null;
        if (! is_array($fields) || ! array_is_list($fields)) {
            throw new InvalidArgumentException('the form\'s fields must be a list');
        }
        if (count($fields) > self::FIELDS_MAX) {
            throw new InvalidArgumentException(sprintf('the form has more than %d fields', self::FIELDS_MAX));
        }
        $out['fields'] = [];
        $names = [];
        foreach ($fields as $i => $field) {
            $checked = self::field($field, $i);
            if (isset($names[$checked['name']])) {
                throw new InvalidArgumentException(sprintf('the field name "%s" is given twice', $checked['name']));
            }
            $names[$checked['name']] = true;
            $out['fields'][] = $checked;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     * @throws InvalidArgumentException Saying what is wrong with the field.
     */
    private static function field(mixed $field, int $i): array
    {
        $where = sprintf('field %d', $i + 1);
        if (! is_array($field) || array_is_list($field)) {
            throw new InvalidArgumentException($where . ' must be an object');
        }
        $name = $field['name'] ?? null;
        if (! is_string($name) || 1 !== preg_match(self::NAME, $name) || 'credentials' === $name) {
            throw new InvalidArgumentException(
                $where . '\'s name must be 1-64 characters: a letter, then letters, digits, _ or -, not "credentials"',
            );
        }
        $where = sprintf('field "%s"', $name);
        $type = $field['type'] ?? null;
        if (! is_string($type) || ! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException($where . '\'s type must be one of ' . implode(', ', self::TYPES));
        }
        $out = ['name' => $name, 'label' => self::text($field, 'label', self::LABEL_MAX, $where), 'type' => $type];
        $secret = in_array($type, self::SECRET_TYPES, true);
        foreach (['required', 'readOnly'] as $flag) {
            if (! array_key_exists($flag, $field)) {
                continue;
            }
            if (! is_bool($field[$flag])) {
                throw new InvalidArgumentException(sprintf('%s\'s %s must be true or false', $where, $flag));
            }
            if ('readOnly' === $flag && $secret && $field[$flag]) {
                throw new InvalidArgumentException($where . ' is a secret, never shown, so it can\'t be readOnly');
            }
            $out[$flag] = $field[$flag];
        }
        if (array_key_exists('default', $field)) {
            if ($secret) {
                throw new InvalidArgumentException($where . ' is a secret, which takes no default');
            }
            $default = $field['default'];
            $fits = match ($type) {
                'number'  => is_int($default),
                'boolean' => is_bool($default),
                default   => is_string($default),
            };
            if (! $fits) {
                throw new InvalidArgumentException(sprintf('%s\'s default must be %s', $where, match ($type) {
                    'number'  => 'a whole number',
                    'boolean' => 'true or false',
                    default   => 'text',
                }));
            }
            $out['default'] = $default;
        }
        if (array_key_exists('help', $field)) {
            $out['help'] = self::text($field, 'help', self::TEXT_MAX, $where);
        }

        return $out;
    }

    /**
     * @param array<array-key, mixed> $from
     * @throws InvalidArgumentException When the value isn't text of 1 to `$max` characters.
     */
    private static function text(array $from, string $key, int $max, string $where): string
    {
        $value = $from[$key] ?? null;
        // Valid UTF-8, so the kinds answer always encodes as JSON.
        if (
            ! is_string($value) || '' === trim($value) || ! mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value) > $max
        ) {
            throw new InvalidArgumentException(
                sprintf('%s\'s %s must be text of 1 to %d characters', $where, $key, $max),
            );
        }

        return $value;
    }
}
