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
 * - A `choice` field (connectors.md §2.8) takes `choices` with exactly one of `route`, the REST route
 *   (`namespace/vN/path`) the dialog POSTs the picker request to, and `options`, a fixed list of 1 to 50
 *   `{value, label}` items (Wave 3: GraphQL's paging, S3's addressing); `after`, the other fields that need a value
 *   first, each a name or a non-empty list of names any one of which will do (a stored secret counts); `valueType`,
 *   `text` (the default) or `number`, the type its value, its options' values and `default` have; and `allowOther`
 *   (Wave 3, default false), which lets the admin type a value the list lacks ("Other…").
 * - The form's `format` is the format the provider's output always has, which the wizard proposes first; `suggest`
 *   holds the suggester's hints: `key`, the import key, `referenceMatch`, how a suggested reference matches, and
 *   `html` (Wave 3), the keys whose values are HTML, which the suggester maps to content as HTML with its images
 *   imported.
 * - A `credential` field (connectors.md §10.2, design appendix §10.2, Wave 5) takes `kinds`, the credential kinds it
 *   accepts (`header`, `secret`, `oauth2-client`, `oauth2-code`), and an optional `profile`. The dialog lists the saved
 *   credentials of those kinds and that profile; the config names the chosen one in `credentials`, as a secret's.
 *   Saving a source whose credential has another kind or profile is `BAD_CONFIG` (`checkCredentials()`).
 * - A `file` field (connectors.md §2.8, Wave 5 train 5B) takes `accept`, the 1 to 10 extensions an upload may end in
 *   (`[".xml"]` for WXR). The dialog uploads the file (`sources/files`), and the config holds
 *   `{uploadId, name, bytes, sha256}` under the field's name. Like a secret, it takes no `default` and isn't
 *   `readOnly`: its value is always an upload made on this site.
 */
final class ProviderForm
{
    public const TYPES = [
        'text', 'number', 'boolean', 'textarea', 'secret', 'secret-textarea', 'choice', 'credential', 'file',
    ];

    /** One extension a `file` field accepts (connectors.md §2.8): a dot and 1 to 10 of a-z and 0-9. */
    public const ACCEPT = '/^\.[a-z0-9]{1,10}$/D';

    /** The most extensions a `file` field lists. */
    public const ACCEPT_MAX = 10;

    /** The kinds a `credential` field may accept. */
    public const CREDENTIAL_KINDS = ['header', 'secret', 'oauth2-client', 'oauth2-code'];

    /** The profiles a `credential` field may ask for. */
    public const CREDENTIAL_PROFILES = ['generic', 'google', 'shopify'];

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

    /** The most items a static choice lists (connectors.md §2.8, Wave 3). */
    public const OPTIONS_MAX = 50;

    /**
     * The form as `sources/kinds` lists it.
     *
     * @return array{label: string, notice?: string, fields: list<array<string, mixed>>, format?: string,
     *     suggest?: array{key?: string, referenceMatch?: string, html?: list<string>}}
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
     * The hints WordPress uses. Any other is left out, `translationOf` included: WordPress has no translations to link
     * (`template-format.md` §5).
     *
     * @return array{key?: string, referenceMatch?: string, html?: list<string>}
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
        if (array_key_exists('html', $suggest)) {
            $html = $suggest['html'];
            $refused = sprintf(
                'the form\'s suggest.html must be a list of keys, each text of 1 to %d characters',
                self::TEXT_MAX,
            );
            if (! is_array($html) || ! array_is_list($html)) {
                throw new InvalidArgumentException($refused);
            }
            $keys = [];
            foreach ($html as $key) {
                if (
                    ! is_string($key) || '' === $key || ! mb_check_encoding($key, 'UTF-8')
                    || mb_strlen($key) > self::TEXT_MAX
                ) {
                    throw new InvalidArgumentException($refused);
                }
                if (! in_array($key, $keys, true)) {
                    $keys[] = $key;
                }
            }
            if ([] !== $keys) {
                $out['html'] = $keys;
            }
        }

        return $out;
    }

    /**
     * @return array{route?: string, options?: list<array{value: string|int, label: string}>,
     *     after?: list<string|list<string>>, valueType?: string, allowOther?: bool}
     * @throws InvalidArgumentException Saying what is wrong with the choices.
     */
    private static function choices(mixed $choices, string $where): array
    {
        if (! is_array($choices) || array_is_list($choices)) {
            throw new InvalidArgumentException($where . '\'s choices must be an object with a route or options');
        }
        if (array_key_exists('valueType', $choices) && ! in_array($choices['valueType'], ['text', 'number'], true)) {
            throw new InvalidArgumentException($where . '\'s choices.valueType must be text or number');
        }
        $number = 'number' === ($choices['valueType'] ?? 'text');
        if (array_key_exists('options', $choices)) {
            if (array_key_exists('route', $choices)) {
                throw new InvalidArgumentException($where . '\'s choices must have exactly one of route and options');
            }
            $out = ['options' => self::options($choices['options'], $number, $where)];
        } else {
            $out = ['route' => self::route($choices['route'] ?? null, $where)];
        }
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
            $out['valueType'] = (string) $choices['valueType'];
        }
        if (array_key_exists('allowOther', $choices)) {
            if (! is_bool($choices['allowOther'])) {
                throw new InvalidArgumentException($where . '\'s choices.allowOther must be true or false');
            }
            $out['allowOther'] = $choices['allowOther'];
        }

        return $out;
    }

    /**
     * @throws InvalidArgumentException When it isn't the provider's own REST route.
     */
    private static function route(mixed $route, string $where): string
    {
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

        return $route;
    }

    /**
     * A static choice's items: 1 to 50 `{value, label}`, each value of the choice's type and given once; other keys
     * are left out.
     *
     * @return list<array{value: string|int, label: string}>
     * @throws InvalidArgumentException Saying what is wrong with them.
     */
    private static function options(mixed $options, bool $number, string $where): array
    {
        if (
            ! is_array($options) || ! array_is_list($options) || [] === $options
            || count($options) > self::OPTIONS_MAX
        ) {
            throw new InvalidArgumentException(sprintf(
                '%s\'s choices.options must be a list of 1 to %d items, each {value, label}',
                $where,
                self::OPTIONS_MAX,
            ));
        }
        $out = [];
        $seen = [];
        foreach ($options as $i => $option) {
            $at = sprintf('%s\'s option %d', $where, $i + 1);
            if (! is_array($option) || array_is_list($option)) {
                throw new InvalidArgumentException($at . ' must be an object with value and label');
            }
            $value = $option['value'] ?? null;
            $fits = $number
                ? is_int($value)
                // No NUL: the select's "Other…" is a value starting with one.
                : is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= self::TEXT_MAX
                    && ! str_contains($value, "\0");
            if (! $fits) {
                throw new InvalidArgumentException($at . '\'s value must be ' . ($number ? 'a whole number' : 'text'));
            }
            $label = self::text($option, 'label', self::TEXT_MAX, $at);
            if (isset($seen[(string) $value])) {
                throw new InvalidArgumentException(sprintf('%s: the value "%s" is given twice', $where, $value));
            }
            $seen[(string) $value] = true;
            $out[] = ['value' => $value, 'label' => $label];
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
        // A credential field names a credential, never shows one: like a secret, it has no default and isn't readOnly.
        $secret = in_array($type, self::SECRET_TYPES, true) || 'credential' === $type;
        $file = 'file' === $type;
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
            if ('readOnly' === $flag && $file && $field[$flag]) {
                throw new InvalidArgumentException($where . ' is an upload, so it can\'t be readOnly');
            }
            $out[$flag] = $field[$flag];
        }
        if (array_key_exists('default', $field)) {
            if ($secret) {
                throw new InvalidArgumentException($where . ' is a secret, which takes no default');
            }
            if ($file) {
                throw new InvalidArgumentException($where . ' is an upload, which takes no default');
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
        if ('credential' === $type) {
            $out += self::credentialRule($field, $where);
        }
        if ($file) {
            $out['accept'] = self::accept($field['accept'] ?? null, $where);
        }

        return $out;
    }

    /**
     * A `file` field's `accept`: 1 to 10 extensions, each once, in the order given.
     *
     * @return list<string>
     * @throws InvalidArgumentException When it is anything else.
     */
    private static function accept(mixed $accept, string $where): array
    {
        $refused = sprintf(
            '%s\'s accept must list 1 to %d extensions, each a dot and 1 to 10 of a-z and 0-9, as in [".xml"]',
            $where,
            self::ACCEPT_MAX,
        );
        if (! is_array($accept) || [] === $accept || ! array_is_list($accept) || count($accept) > self::ACCEPT_MAX) {
            throw new InvalidArgumentException($refused);
        }
        $out = [];
        foreach ($accept as $ext) {
            if (! is_string($ext) || 1 !== preg_match(self::ACCEPT, $ext)) {
                throw new InvalidArgumentException($refused);
            }
            if (! in_array($ext, $out, true)) {
                $out[] = $ext;
            }
        }

        return $out;
    }

    /**
     * A `credential` field's `kinds` and `profile`.
     *
     * @param  array<array-key, mixed> $field
     * @return array{kinds: list<string>, profile?: string}
     * @throws InvalidArgumentException Saying what is wrong with them.
     */
    private static function credentialRule(array $field, string $where): array
    {
        $kinds = $field['kinds'] ?? null;
        $refused = sprintf('%s\'s kinds must be a list of %s', $where, implode(', ', self::CREDENTIAL_KINDS));
        if (! is_array($kinds) || [] === $kinds || ! array_is_list($kinds)) {
            throw new InvalidArgumentException($refused);
        }
        $out = [];
        foreach ($kinds as $kind) {
            if (! is_string($kind) || ! in_array($kind, self::CREDENTIAL_KINDS, true)) {
                throw new InvalidArgumentException($refused);
            }
            if (! in_array($kind, $out, true)) {
                $out[] = $kind;
            }
        }
        $rule = ['kinds' => $out];
        if (array_key_exists('profile', $field)) {
            $profile = $field['profile'];
            if (! is_string($profile) || ! in_array($profile, self::CREDENTIAL_PROFILES, true)) {
                throw new InvalidArgumentException(sprintf(
                    '%s\'s profile must be one of %s',
                    $where,
                    implode(', ', self::CREDENTIAL_PROFILES),
                ));
            }
            $rule['profile'] = $profile;
        }

        return $rule;
    }

    /**
     * Refuses a config whose `credentials` name, for a `credential` field, a credential of a kind the field doesn't
     * accept or of another profile, or names none for a required one (connectors.md §10.2).
     *
     * @param  array<string, mixed>                          $form   A form as `of()` gives it.
     * @param  array<string, mixed>                          $map    The config's `credentials`.
     * @param  \Closure(string): (array<string, mixed>|null) $infoOf A credential's kind and fields
     *                                                               (`CredentialStore::info()`).
     * @throws ProviderError BAD_CONFIG.
     */
    public static function checkCredentials(array $form, array $map, \Closure $infoOf): void
    {
        foreach (is_array($form['fields'] ?? null) ? $form['fields'] : [] as $field) {
            if ('credential' !== ($field['type'] ?? null)) {
                continue;
            }
            $name = $map[$field['name']] ?? null;
            if (! is_string($name)) {
                if (true === ($field['required'] ?? false)) {
                    throw ProviderError::badConfig(sprintf('Choose a credential for "%s"', $field['name']));
                }
                continue;
            }
            $info = $infoOf($name);
            $kind = is_array($info) ? ($info['kind'] ?? null) : null;
            if (! in_array($kind, (array) $field['kinds'], true)) {
                throw ProviderError::badConfig(sprintf(
                    'Credential "%s" can\'t be used for "%s": it must be %s',
                    $name,
                    $field['name'],
                    implode(' or ', (array) $field['kinds']),
                ));
            }
            $profile = is_array($info['fields'] ?? null) ? ($info['fields']['profile'] ?? null) : null;
            if (isset($field['profile']) && $profile !== $field['profile']) {
                throw ProviderError::badConfig(sprintf(
                    'Credential "%s" can\'t be used for "%s": it must have the %s profile',
                    $name,
                    $field['name'],
                    $field['profile'],
                ));
            }
        }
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
