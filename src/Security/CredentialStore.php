<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Security;

use Closure;

/**
 * Named credentials (plan P14, spec U4-U7; EmDash `plugin/credentials.ts`). A `header` credential is a request
 * header a URL source sends; a `secret` is a multi-line value a provider reads, such as a PEM key.
 *
 * They live in one option that is not autoloaded: each name with its kind and header in clear, and its value sealed
 * by `SecretBox`. Only `get()` and `credential()` return a value, for the fetch paths; nothing lists one. A value that
 * no longer opens (rotated salts, a changed key) reads as missing, and `list()` marks it `needsValue`.
 *
 * **OAuth** (connectors.md §10.2, §10.4). `oauth2-client` and `oauth2-code` keep their fields in clear and their
 * client secret sealed (`setOAuth()`). Their tokens live apart, in `OAuthTokenStore`, because this option is written
 * whole without a lock and a concurrent edit could write back stale tokens. Changing a credential's identity (a
 * SHA-256 of its kind, profile, shop, token and authorisation URLs, client ID and scope) or deleting it deletes its
 * tokens under the credential's lock; a save while a refresh holds the lock waits up to 30 s, then answers
 * "A sign-in is being refreshed; try again in a moment". Changing only the client secret keeps them.
 */
final class CredentialStore
{
    public const OPTION = 'flux_importer_credentials';

    public const NAME = '/^[a-z0-9-]{1,64}$/D';

    /** An HTTP token (RFC 9110 section 5.6.2). */
    public const HEADER_NAME = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]{1,100}$/D';

    /** Printable ASCII, space and tab: no CR, LF or other control characters. */
    public const HEADER_VALUE = '/^[\t\x20-\x7e]{1,4096}$/D';

    /** A secret's longest, in characters (P14; EmDash allows 16,384). */
    public const SECRET_MAX = 65536;

    /** Headers a credential may not set: framing, hop-by-hop, and the ones the fetcher owns (`credentials.ts:21-36`). */
    public const FORBIDDEN_HEADERS = [
        'host',
        'cookie',
        'content-length',
        'transfer-encoding',
        'connection',
        'keep-alive',
        'proxy-connection',
        'proxy-authenticate',
        'proxy-authorization',
        'te',
        'trailer',
        'upgrade',
        'if-none-match',
        'if-modified-since',
    ];

    public const HEADER = 'header';

    public const SECRET = 'secret';

    public const OAUTH_CLIENT = 'oauth2-client';

    public const OAUTH_CODE = 'oauth2-code';

    public const OAUTH_KINDS = [self::OAUTH_CLIENT, self::OAUTH_CODE];

    /** The profiles each OAuth kind has (connectors.md §10.2). */
    public const PROFILES = [
        self::OAUTH_CLIENT => ['generic', 'shopify'],
        self::OAUTH_CODE   => ['generic', 'google', 'shopify'],
    ];

    /** A Shopify store's host. */
    public const SHOP = '/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/D';

    /** The fields an OAuth credential keeps in clear, in the order they are stored. */
    private const OAUTH_FIELDS = [
        'profile',
        'tokenUrl',
        'authorizeUrl',
        'shop',
        'clientId',
        'scope',
        'audience',
        'clientAuth',
    ];

    private ?SecretBox $opened = null;

    /**
     * @param Closure(): SecretBox $box    Builds the box when a value is first sealed or opened, so a site without a
     *                                     usable key fails only where a credential is used.
     * @param OAuthTokenStore|null $tokens The OAuth tokens, which edits and deletes keep in step.
     */
    public function __construct(private readonly Closure $box, private readonly ?OAuthTokenStore $tokens = null)
    {
    }

    public static function forSite(): self
    {
        return new self(static fn (): SecretBox => SecretBox::fromWordPress(), OAuthTokenStore::forSite());
    }

    /**
     * Adds or replaces a credential. Replacing a connected sign-in revokes its grant first (`save()`).
     *
     * @return string|null How the replaced sign-in's grant was revoked (an `OAuthRevoke` result), or null.
     * @throws CredentialError For a bad name, kind, header or value (invalid_credential), or without a usable key.
     */
    public function set(string $name, string $value, string $kind, ?string $header = null): ?string
    {
        if (1 !== preg_match(self::NAME, $name)) {
            throw CredentialError::invalid('Credential names are 1-64 characters from a-z, 0-9 and -');
        }
        $problem = self::valueProblem($value, $kind, $header);
        if (null !== $problem) {
            throw CredentialError::invalid($problem);
        }
        $entry = ['kind' => $kind, 'value' => $this->box()->seal($value)];
        if (self::HEADER === $kind) {
            $entry = ['kind' => $kind, 'header' => (string) $header, 'value' => $entry['value']];
        }

        return $this->save($name, $entry);
    }

    /**
     * Adds or replaces an OAuth credential (connectors.md §10.2): its fields in clear, its client secret sealed. A
     * null `$clientSecret` keeps the stored one, as the admin's form leaves a write-only field blank. A change to a
     * connected sign-in's identity revokes its grant first (`save()`).
     *
     * @param  array<string, mixed> $fields
     * @return string|null How the old sign-in's grant was revoked (an `OAuthRevoke` result), or null.
     * @throws CredentialError For a bad name or field (invalid_credential), without a usable key, or while a refresh
     *                         holds the credential's lock for more than 30 s (`OAUTH_BUSY`).
     */
    public function setOAuth(string $name, string $kind, array $fields, ?string $clientSecret): ?string
    {
        if (1 !== preg_match(self::NAME, $name)) {
            throw CredentialError::invalid('Credential names are 1-64 characters from a-z, 0-9 and -');
        }
        if (! in_array($kind, self::OAUTH_KINDS, true)) {
            throw CredentialError::invalid('An OAuth credential is oauth2-client or oauth2-code');
        }
        $old = $this->stored()[$name] ?? null;
        $sealed = null;
        if (null !== $clientSecret) {
            $length = mb_strlen($clientSecret, 'UTF-8');
            if (1 !== preg_match('//u', $clientSecret) || $length < 1 || $length > 4096) {
                throw CredentialError::invalid('The client secret is 1-4,096 characters');
            }
            $sealed = $this->box()->seal($clientSecret);
        } elseif (null !== $old && in_array($old['kind'], self::OAUTH_KINDS, true)) {
            $sealed = $old['value'] ?? null;
        }
        $entry = ['kind' => $kind, 'fields' => self::oauthFields($kind, $fields, null !== $sealed)];
        if (null !== $sealed) {
            $entry['value'] = $sealed;
        }

        return $this->save($name, $entry);
    }

    /**
     * An OAuth credential's fields, checked and in their stored order, with each profile's defaults.
     *
     * @param  array<string, mixed> $fields
     * @return array<string, string>
     * @throws CredentialError INVALID_CREDENTIAL (`invalid_credential`), never quoting a secret.
     */
    public static function oauthFields(string $kind, array $fields, bool $hasSecret): array
    {
        $extra = array_diff(array_keys($fields), self::OAUTH_FIELDS);
        if ([] !== $extra) {
            throw CredentialError::invalid(sprintf('Unknown OAuth credential field "%s"', (string) reset($extra)));
        }
        foreach ($fields as $key => $value) {
            if (null !== $value && ! is_string($value)) {
                throw CredentialError::invalid(sprintf('The OAuth credential field "%s" must be text', $key));
            }
        }
        $get = static fn (string $key): ?string => isset($fields[$key]) && '' !== trim((string) $fields[$key])
            ? trim((string) $fields[$key])
            : null;
        $profile = $get('profile') ?? 'generic';
        if (! in_array($profile, self::PROFILES[$kind] ?? [], true)) {
            throw CredentialError::invalid(sprintf(
                'An %s credential\'s profile is %s',
                $kind,
                implode(' or ', self::PROFILES[$kind] ?? []),
            ));
        }
        $generic = 'generic' === $profile;
        $code = self::OAUTH_CODE === $kind;
        $allowed = ['profile', 'clientId', 'clientAuth'];
        if ($generic) {
            $allowed = [...$allowed, 'tokenUrl', 'scope'];
            $allowed[] = $code ? 'authorizeUrl' : 'audience';
        } elseif ('shopify' === $profile) {
            $allowed[] = 'shop';
        }
        foreach (self::OAUTH_FIELDS as $key) {
            if (null !== $get($key) && ! in_array($key, $allowed, true)) {
                throw CredentialError::invalid(sprintf('A %s %s credential takes no "%s"', $profile, $kind, $key));
            }
        }
        $out = ['profile' => $profile];
        if ($generic) {
            $urls = $code ? ['tokenUrl', 'authorizeUrl'] : ['tokenUrl'];
            foreach ($urls as $key) {
                $url = $get($key);
                if (null === $url || 1 !== preg_match('#^https?://\S{1,2040}$#iD', $url)) {
                    throw CredentialError::invalid(sprintf('The "%s" must be an https URL', $key));
                }
                $out[$key] = $url;
            }
        }
        if ('shopify' === $profile) {
            $shop = strtolower((string) $get('shop'));
            if (1 !== preg_match(self::SHOP, $shop) || strlen($shop) > 255) {
                throw CredentialError::invalid('The "shop" must be a store\'s address, such as my-store.myshopify.com');
            }
            $out['shop'] = $shop;
        }
        $clientId = $get('clientId');
        if (null === $clientId || 1 !== preg_match('/^[\x20-\x7e]{1,512}$/D', $clientId)) {
            throw CredentialError::invalid('The "clientId" is 1-512 printable characters');
        }
        $out['clientId'] = $clientId;
        foreach (['scope' => 2048, 'audience' => 512] as $key => $max) {
            $value = $get($key);
            if (null === $value) {
                continue;
            }
            if (1 !== preg_match('/^[\x20-\x7e]{1,' . $max . '}$/D', $value)) {
                $message = sprintf('The "%s" is up to %s printable characters', $key, number_format($max));
                throw CredentialError::invalid($message);
            }
            $out[$key] = $value;
        }
        $needsSecret = ! $code || ! $generic;
        if ($needsSecret && ! $hasSecret) {
            throw CredentialError::invalid('This credential needs its client secret');
        }
        $auths = $generic ? ($code ? ['basic', 'post', 'none'] : ['basic', 'post']) : ['post'];
        $auth = $get('clientAuth') ?? ($generic ? ($hasSecret ? 'basic' : 'none') : 'post');
        if (! in_array($auth, $auths, true) || ('none' === $auth) === $hasSecret) {
            throw CredentialError::invalid(sprintf(
                'The "clientAuth" must be %s',
                $hasSecret ? implode(' or ', array_diff($auths, ['none'])) : 'none without a client secret',
            ));
        }
        $out['clientAuth'] = $auth;

        return $out;
    }

    /**
     * An OAuth credential's identity (connectors.md §10.2): a hex SHA-256 of its kind, profile, shop, token and
     * authorisation URLs, client ID and scope, the profile's fixed scope standing in for the scope it doesn't keep.
     *
     * @param array<string, string> $fields
     */
    public static function identity(string $kind, array $fields): string
    {
        $profile = $fields['profile'] ?? 'generic';
        $scope = $fields['scope'] ?? OAuthProtocols::get()?->fixedScope($profile);

        return hash('sha256', (string) wp_json_encode([
            $kind,
            $profile,
            $fields['shop'] ?? null,
            $fields['tokenUrl'] ?? null,
            $fields['authorizeUrl'] ?? null,
            $fields['clientId'] ?? null,
            $scope,
        ]));
    }

    /**
     * An entry's identity: an OAuth credential's, or null for a header or secret.
     *
     * @param array<string, mixed>|null $entry
     */
    public static function entryIdentity(?array $entry): ?string
    {
        if (null === $entry || ! in_array($entry['kind'] ?? null, self::OAUTH_KINDS, true)) {
            return null;
        }
        $fields = is_array($entry['fields'] ?? null) ? $entry['fields'] : [];

        return self::identity((string) $entry['kind'], array_map('strval', $fields));
    }

    /**
     * The OAuth credential with its client secret, for the token source and the OAuth routes; null when it is missing,
     * isn't an OAuth credential or its secret can't be decrypted.
     *
     * @return array{kind: string, fields: array<string, string>, clientSecret: ?string}|null
     * @throws CredentialError CREDENTIALS_UNAVAILABLE without a usable key.
     */
    public function oauth(string $name): ?array
    {
        $entry = $this->stored()[$name] ?? null;
        if (null === $entry || ! in_array($entry['kind'], self::OAUTH_KINDS, true)) {
            return null;
        }
        $secret = null;
        if (isset($entry['value'])) {
            $secret = $this->box()->open($entry['value']);
            if (null === $secret) {
                return null;
            }
        }

        return ['kind' => $entry['kind'], 'fields' => $entry['fields'] ?? [], 'clientSecret' => $secret];
    }

    /**
     * Writes one entry, deleting the credential's tokens under its lock when the entry's identity changes from or to
     * an OAuth credential's. A connected sign-in whose grant can be revoked is revoked first, best-effort: the
     * answer never stops the write (connectors.md §10.4).
     *
     * @param  array<string, mixed>|null $entry Null deletes it.
     * @return string|null The revoke's `OAuthRevoke` result, or null when there was nothing to revoke.
     * @throws CredentialError OAUTH_BUSY.
     */
    private function save(string $name, ?array $entry): ?string
    {
        $write = function () use ($name, $entry): void {
            $all = $this->stored();
            if (null === $entry) {
                unset($all[$name]);
            } else {
                $all[$name] = $entry;
            }
            ksort($all);
            update_option(self::OPTION, $all, false);
        };
        $old = $this->stored()[$name] ?? null;
        $before = self::entryIdentity($old);
        $after = self::entryIdentity($entry);
        if (null === $this->tokens || (null === $before && null === $after) || (null !== $old && $before === $after)) {
            $write();
            return null;
        }
        $tokens = $this->tokens;

        return $tokens->withLock($name, function () use ($name, $old, $write, $tokens): ?string {
            $revoked = null === $old ? null : $this->revokeStored($name, $old);
            $write();
            $tokens->delete($name);

            return $revoked;
        });
    }

    /**
     * Revokes a connected sign-in's grant, when its profile can be revoked: an `OAuthRevoke` result, UNSUPPORTED for a
     * connected sign-in whose profile can't be, or null when there is no grant. Never throws, so it never blocks the
     * write (connectors.md §10.4).
     *
     * @param array<string, mixed> $old The stored entry.
     */
    private function revokeStored(string $name, array $old): ?string
    {
        $fields = is_array($old['fields'] ?? null) ? $old['fields'] : [];
        $kind = (string) $old['kind'];
        if (self::OAUTH_CODE !== $kind || null === $this->tokens || ! $this->tokens->has($name)) {
            return null;
        }
        if (! OAuthRevoke::revocable($kind, $fields)) {
            return OAuthRevoke::UNSUPPORTED;
        }
        try {
            $stored = $this->tokens->read($name);
        } catch (CredentialError) {
            // No usable key (CREDENTIALS_UNAVAILABLE): the tokens can't be opened, so nothing can revoke them.
            return OAuthRevoke::UNAVAILABLE;
        }
        if (null === $stored) {
            return OAuthRevoke::UNAVAILABLE;
        }
        $secret = null;
        try {
            $secret = is_string($old['value'] ?? null) ? $this->box()->open($old['value']) : null;
        } catch (CredentialError) {
            // Google revokes by the token alone.
            $secret = null;
        }

        return OAuthRevoke::attempt(OAuthProtocols::get(), $kind, $fields, $secret, $stored);
    }

    /**
     * Why `$value` can't be a credential of `$kind` (with `$header`), or null. Never quotes the value.
     */
    public static function valueProblem(string $value, string $kind, ?string $header = null): ?string
    {
        if (self::HEADER === $kind) {
            if (null === $header || 1 !== preg_match(self::HEADER_NAME, $header)) {
                return 'The header must be a valid HTTP header name';
            }
            if (in_array(strtolower($header), self::FORBIDDEN_HEADERS, true)) {
                return 'This header cannot hold a credential';
            }
            if (1 !== preg_match(self::HEADER_VALUE, $value)) {
                return 'Header values are 1-4,096 printable ASCII characters, without CR or LF';
            }
            return null;
        }
        if (self::SECRET !== $kind) {
            return 'A credential is a header or a secret';
        }
        $length = mb_strlen($value, 'UTF-8');
        $valid = 1 === preg_match('//u', $value)
            && 1 !== preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f\x{80}-\x{9f}]/u', $value);
        if (! $valid || $length < 1 || $length > self::SECRET_MAX) {
            return 'Secrets are 1-65,536 characters of UTF-8, '
                . 'without control characters other than tab and line breaks';
        }

        return null;
    }

    /**
     * The value, or null when there is none or it can't be decrypted.
     */
    public function get(string $name): ?string
    {
        return $this->credential($name)['value'] ?? null;
    }

    /**
     * The credential with its value, for the fetch paths only; null when it is missing or can't be decrypted.
     *
     * @return array{kind: string, header?: string, value: string}|null
     * @throws CredentialError CREDENTIALS_UNAVAILABLE without a usable key.
     */
    public function credential(string $name): ?array
    {
        $entry = $this->stored()[$name] ?? null;
        if (null === $entry || ! isset($entry['value']) || in_array($entry['kind'], self::OAUTH_KINDS, true)) {
            return null;
        }
        $value = $this->box()->open($entry['value']);
        if (null === $value || null !== self::valueProblem($value, $entry['kind'], $entry['header'] ?? null)) {
            return null;
        }

        return self::HEADER === $entry['kind']
            ? ['kind' => self::HEADER, 'header' => (string) ($entry['header'] ?? ''), 'value' => $value]
            : ['kind' => self::SECRET, 'value' => $value];
    }

    /**
     * Whether a credential of that name is stored, readable or not.
     */
    public function has(string $name): bool
    {
        return isset($this->stored()[$name]);
    }

    /**
     * The stored credential's kind and header, or an OAuth credential's kind and fields, without its value or
     * client secret; null when there is none.
     *
     * @return array{kind: string, header?: string, fields?: array<string, string>}|null
     */
    public function info(string $name): ?array
    {
        $entry = $this->stored()[$name] ?? null;
        if (null === $entry) {
            return null;
        }
        if (in_array($entry['kind'], self::OAUTH_KINDS, true)) {
            return ['kind' => $entry['kind'], 'fields' => $entry['fields'] ?? []];
        }

        return self::HEADER === $entry['kind']
            ? ['kind' => self::HEADER, 'header' => (string) ($entry['header'] ?? '')]
            : ['kind' => self::SECRET];
    }

    /**
     * Deletes a credential. A connected sign-in's grant is revoked first, best-effort; `$revoked` is set to how
     * (an `OAuthRevoke` result), or null when there was nothing to revoke.
     *
     * @throws CredentialError OAUTH_BUSY while a refresh holds an OAuth credential's lock for more than 30 s.
     */
    public function delete(string $name, ?string &$revoked = null): bool
    {
        $revoked = null;
        if (! isset($this->stored()[$name])) {
            return false;
        }
        $revoked = $this->save($name, null);

        return true;
    }

    /**
     * Every credential by name: its kind, its header, and `needsValue` when its value can't be decrypted. Never a
     * value. An OAuth credential adds its fields (never its client secret) and `hasSecret`; a sign-in
     * (`oauth2-code`) whether it is `connected`, with `connectedAt`, `expiresAt`, the granted `scope` and
     * `needsReconnect` (connectors.md §10.2), its times in ISO 8601.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $out = [];
        foreach ($this->stored() as $name => $entry) {
            $info = ['name' => $name, 'kind' => $entry['kind']];
            if (self::HEADER === $entry['kind']) {
                $info['header'] = (string) ($entry['header'] ?? '');
            }
            if (in_array($entry['kind'], self::OAUTH_KINDS, true)) {
                $info += $this->oauthInfo($name, $entry);
                $out[] = $info;
                continue;
            }
            if (null === $this->readable(['value' => (string) ($entry['value'] ?? '')] + $entry)) {
                $info['needsValue'] = true;
            }
            $out[] = $info;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function oauthInfo(string $name, array $entry): array
    {
        $info = ['fields' => $entry['fields'] ?? []];
        if (isset($entry['value'])) {
            $info['hasSecret'] = true;
            try {
                $open = $this->box()->open((string) $entry['value']);
            } catch (CredentialError) {
                $open = null;
            }
            if (null === $open) {
                $info['needsValue'] = true;
            }
        }
        if (self::OAUTH_CODE !== $entry['kind']) {
            return $info;
        }
        try {
            $tokens = $this->tokens?->read($name);
        } catch (CredentialError) {
            $tokens = null;
        }
        $info['connected'] = null !== $tokens && true !== ($tokens['needsReconnect'] ?? false);
        if (null === $tokens) {
            return $info;
        }
        foreach (['connectedAt', 'expiresAt'] as $key) {
            if (is_int($tokens[$key] ?? null)) {
                $info[$key] = gmdate('Y-m-d\TH:i:s\Z', $tokens[$key]);
            }
        }
        if (is_string($tokens['scope'] ?? null)) {
            $info['scope'] = $tokens['scope'];
        }
        if (true === ($tokens['needsReconnect'] ?? false)) {
            $info['needsReconnect'] = true;
        }

        return $info;
    }

    /**
     * @param array{kind: string, header?: string, value: string} $entry
     */
    private function readable(array $entry): ?string
    {
        try {
            $value = $this->box()->open($entry['value']);
        } catch (CredentialError) {
            return null;
        }

        return null !== $value && null === self::valueProblem($value, $entry['kind'], $entry['header'] ?? null)
            ? $value
            : null;
    }

    /**
     * The stored entries that are well formed, by name. Anything else in the option is dropped on the next write.
     *
     * @return array<string, array{kind: string, header?: string, value?: string, fields?: array<string, string>}>
     */
    private function stored(): array
    {
        return self::entries(get_option(self::OPTION, []));
    }

    /**
     * The well-formed entries of the option's value, by name (`OAuthTokenStore` reads the option past the cache).
     *
     * @return array<string, array{kind: string, header?: string, value?: string, fields?: array<string, string>}>
     */
    public static function entries(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $name => $entry) {
            if (! is_string($name) || 1 !== preg_match(self::NAME, $name) || ! is_array($entry)) {
                continue;
            }
            if (in_array($entry['kind'] ?? null, self::OAUTH_KINDS, true)) {
                $fields = $entry['fields'] ?? null;
                if (
                    ! is_array($fields) || ! is_string($fields['clientId'] ?? null)
                    || (array_key_exists('value', $entry) && ! is_string($entry['value']))
                ) {
                    continue;
                }
                $out[$name] = ['kind' => (string) $entry['kind'], 'fields' => array_map('strval', $fields)]
                    + (isset($entry['value']) ? ['value' => (string) $entry['value']] : []);
                continue;
            }
            if (
                ! is_string($entry['value'] ?? null)
                || ! in_array($entry['kind'] ?? null, [self::HEADER, self::SECRET], true)
            ) {
                continue;
            }
            if (self::HEADER === $entry['kind'] && ! is_string($entry['header'] ?? null)) {
                continue;
            }
            $out[$name] = self::HEADER === $entry['kind']
                ? ['kind' => self::HEADER, 'header' => $entry['header'], 'value' => $entry['value']]
                : ['kind' => self::SECRET, 'value' => $entry['value']];
        }

        return $out;
    }

    private function box(): SecretBox
    {
        return $this->opened ??= ($this->box)();
    }
}
