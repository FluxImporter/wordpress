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

    private ?SecretBox $opened = null;

    /**
     * @param Closure(): SecretBox $box Builds the box when a value is first sealed or opened, so a site without a
     *                                  usable key fails only where a credential is used.
     */
    public function __construct(private readonly Closure $box)
    {
    }

    public static function forSite(): self
    {
        return new self(static fn (): SecretBox => SecretBox::fromWordPress());
    }

    /**
     * Adds or replaces a credential.
     *
     * @throws CredentialError For a bad name, kind, header or value (invalid_credential), or without a usable key.
     */
    public function set(string $name, string $value, string $kind, ?string $header = null): void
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
        $all = $this->stored();
        $all[$name] = $entry;
        ksort($all);
        update_option(self::OPTION, $all, false);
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
        if (null === $entry) {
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
     * The stored credential's kind and header, without its value; null when there is none.
     *
     * @return array{kind: string, header?: string}|null
     */
    public function info(string $name): ?array
    {
        $entry = $this->stored()[$name] ?? null;
        if (null === $entry) {
            return null;
        }

        return self::HEADER === $entry['kind']
            ? ['kind' => self::HEADER, 'header' => (string) ($entry['header'] ?? '')]
            : ['kind' => self::SECRET];
    }

    public function delete(string $name): bool
    {
        $all = $this->stored();
        if (! isset($all[$name])) {
            return false;
        }
        unset($all[$name]);
        update_option(self::OPTION, $all, false);

        return true;
    }

    /**
     * Every credential by name: its kind, its header, and `needsValue` when its value can't be decrypted. Never a
     * value.
     *
     * @return list<array{name: string, kind: string, header?: string, needsValue?: true}>
     */
    public function list(): array
    {
        $out = [];
        foreach ($this->stored() as $name => $entry) {
            $info = ['name' => $name, 'kind' => $entry['kind']];
            if (self::HEADER === $entry['kind']) {
                $info['header'] = (string) ($entry['header'] ?? '');
            }
            if (null === $this->readable($entry)) {
                $info['needsValue'] = true;
            }
            $out[] = $info;
        }

        return $out;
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
     * @return array<string, array{kind: string, header?: string, value: string}>
     */
    private function stored(): array
    {
        $raw = get_option(self::OPTION, []);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $name => $entry) {
            if (
                ! is_string($name) || 1 !== preg_match(self::NAME, $name) || ! is_array($entry)
                || ! is_string($entry['value'] ?? null)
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
