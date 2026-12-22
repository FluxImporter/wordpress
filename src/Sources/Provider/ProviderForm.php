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
 * - A `choice` field (connectors.md §2.8) takes `choices`: `route`, the REST route (`namespace/vN/path`) the dialog
 *   POSTs the picker request to; `after`, the other fields that need a value first, each a name or a non-empty list of
 *   names any one of which will do (a stored secret counts); `valueType`, `text` (the default)
 *   or `number`, the type its value and `default` have.
 * - The form's `format` is the format the provider's output always has, which the wizard proposes first; `suggest`
 *   holds the suggester's hints: `key`, the import key, and `referenceMatch`, how a suggested reference matches.
 */
final class ProviderForm
{
    public const TYPES = ['text', 'number', 'boolean', 'textarea', 'secret', 'secret-textarea', 'choice'];

    public const SECRET_TYPES = ['secret', 'secret-textarea'];

    public const NAME = '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D';

    public const LABEL_MAX = 100;

    public const TEXT_MAX = 1000;

    public const FIELDS_MAX = 64;

    /** A choice field's REST route, without the leading slash (connectors.md §2.8). */
    public const ROUTE = '/^[a-z0-9-]+\/v[0-9]+(\/[a-z0-9-]+)+$/D';

    public const ROUTE_MAX = 200;

    /** The namespaces a choice route can't be in: WordPress's own and the importer's, which never pick. */
    public const ROUTE_RESERVED = ['wp', 'flux-importer'];

    /** The formats a provider's output can name: the template's `source.format` values. */
    public const FORMATS = ['csv', 'json', 'jsonl', 'xml', 'xlsx'];

    public const REFERENCE_MATCHES = ['id', 'slug', 'key'];

    /**
     * The form as `sources/kinds` lists it.
     *
     * @return array{label: string, notice?: string, fields: list<array<string, mixed>>, format?: string,
     *     suggest?: array{key?: string, referenceMatch?: string}}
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
        foreach ($out['fields'] as $field) {
            foreach ($field['choices']['after'] ?? [] as $entry) {
                foreach ((array) $entry as $other) {
                    if ($other !== $field['name'] && isset($names[$other])) {
                        continue;
                    }
                    throw new InvalidArgumentException(sprintf(
                        'field "%s"\'s choices.after names no other field of the form: "%s"',
                        $field['name'],
                        $other,
                    ));
                }
            }
        }
        if (array_key_exists('format', $form)) {
            if (! is_string($form['format']) || ! in_array($form['format'], self::FORMATS, true)) {
                throw new InvalidArgumentException('the form\'s format must be one of ' . implode(', ', self::FORMATS));
            }
            $out['format'] = $form['format'];
        }
        if (array_key_exists('suggest', $form)) {
            $suggest = self::suggest($form['suggest']);
            if ([] !== $suggest) {
                $out['suggest'] = $suggest;
            }
        }

        return $out;
    }

    /**
     * An `after` entry as the form keeps it: a name, or a non-empty list of names each once; null when it is neither.
     *
     * @return string|list<string>|null
     */
    private static function names(mixed $entry): string|array|null
    {
        if (is_string($entry)) {
            return $entry;
        }
        if (! is_array($entry) || [] === $entry || ! array_is_list($entry)) {
            return null;
        }
        $names = [];
        foreach ($entry as $name) {
            if (! is_string($name)) {
                return null;
            }
            if (! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @return array{key?: string, referenceMatch?: string}
     * @throws InvalidArgumentException Saying what is wrong with the hints.
     */
    private static function suggest(mixed $suggest): array
    {
        if (! is_array($suggest) || (array_is_list($suggest) && [] !== $suggest)) {
            throw new InvalidArgumentException('the form\'s suggest must be an object');
        }
        $out = [];
        if (array_key_exists('key', $suggest)) {
            $out['key'] = self::text($suggest, 'key', self::TEXT_MAX, 'the form\'s suggest');
        }
        if (array_key_exists('referenceMatch', $suggest)) {
            $match = $suggest['referenceMatch'];
            if (! is_string($match) || ! in_array($match, self::REFERENCE_MATCHES, true)) {
                throw new InvalidArgumentException('the form\'s suggest.referenceMatch must be id, slug or key');
            }
            $out['referenceMatch'] = $match;
        }

        return $out;
    }

    /**
     * @return array{route: string, after?: list<string|list<string>>, valueType?: string}
     * @throws InvalidArgumentException Saying what is wrong with the choices.
     */
    private static function choices(mixed $choices, string $where): array
    {
        if (! is_array($choices) || array_is_list($choices)) {
            throw new InvalidArgumentException($where . '\'s choices must be an object with a route');
        }
        $route = $choices['route'] ?? null;
        if (! is_string($route) || strlen($route) > self::ROUTE_MAX || 1 !== preg_match(self::ROUTE, $route)) {
            throw new InvalidArgumentException(sprintf(
                '%s\'s choices.route must be a REST route of at most %d characters, as in '
                    . '"flux-importer-pro/v1/airtable/bases"',
                $where,
                self::ROUTE_MAX,
            ));
        }
        if (in_array(strstr($route, '/', true), self::ROUTE_RESERVED, true)) {
            throw new InvalidArgumentException(
                $where . '\'s choices.route must be the provider\'s own, not in the "wp" or "flux-importer" namespace',
            );
        }
        $out = ['route' => $route];
        if (array_key_exists('after', $choices)) {
            $after = $choices['after'];
            $refused = $where . '\'s choices.after must be a list of field names and non-empty lists of field names';
            if (! is_array($after) || ! array_is_list($after)) {
                throw new InvalidArgumentException($refused);
            }
            $entries = [];
            foreach ($after as $entry) {
                $names = self::names($entry);
                if (null === $names) {
                    throw new InvalidArgumentException($refused);
                }
                // Each entry once: a name as given, a list by its names in order (names hold no NUL).
                $entries[(is_array($names) ? "\0" : '') . implode("\0", (array) $names)] = $names;
            }
            $out['after'] = array_values($entries);
        }
        if (array_key_exists('valueType', $choices)) {
            if (! in_array($choices['valueType'], ['text', 'number'], true)) {
                throw new InvalidArgumentException($where . '\'s choices.valueType must be text or number');
            }
            $out['valueType'] = $choices['valueType'];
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
        $choices = 'choice' === $type ? self::choices($field['choices'] ?? null, $where) : null;
        // A choice's value is a number when its valueType says so, else text.
        $valueType = 'choice' === $type && 'number' === ($choices['valueType'] ?? 'text') ? 'number' : $type;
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
            $fits = match ($valueType) {
                'number'  => is_int($default),
                'boolean' => is_bool($default),
                default   => is_string($default),
            };
            if (! $fits) {
                throw new InvalidArgumentException(sprintf('%s\'s default must be %s', $where, match ($valueType) {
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
        if (null !== $choices) {
            $out['choices'] = $choices;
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
