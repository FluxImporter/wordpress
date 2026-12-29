<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Media;

use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Template\ValueConverters;

/**
 * Media URLs (EmDash's `normalizeMediaUrl`, `engine/media.ts`; spec I4): the form the URL map is keyed by, and a
 * relative address resolved against a base (`new URL(ref, base)`, for `baseUrl` and redirects).
 */
final class MediaUrl
{
    /** `%xx` of an unreserved character (RFC 3986: ALPHA, DIGIT, `-`, `.`, `_`, `~`) becomes the character. */
    private const UNRESERVED = '/^[A-Za-z0-9\-._~]$/';

    private const SCHEME = '/^[A-Za-z][A-Za-z0-9+.\-]*:/';

    /** The media map key's prefix for a URL (`Attachment::KEY_PREFIX` is an attachment's). */
    public const KEY_PREFIX = 'u';

    /**
     * The media map key of a normalized URL (EmDash's `mediaMapKey`; template-format.md §12.2): `u` and the SHA-256 of
     * the URL in hex. WordPress's URL map keeps the same hash in the meta key `MediaImporter::key()` gives.
     */
    public static function key(string $normalized): string
    {
        return self::KEY_PREFIX . hash('sha256', $normalized);
    }

    /**
     * The URL map's form of a URL: the fragment dropped first (so it never counts toward the length), then the URL
     * guard's parse (http or https, no user name or password, at most 2,048 characters, the host lower-cased and a
     * default port dropped), then every `%xx` upper-cased and one of an unreserved character decoded, so `%7e`, `%7E`
     * and `~` give one URL.
     *
     * @throws MediaError For a URL that can't be used (`invalid_media_url`).
     */
    public static function normalize(string $text): string
    {
        $hash = strpos($text, '#');
        try {
            $parsed = UrlGuard::parse(false === $hash ? $text : substr($text, 0, $hash));
        } catch (ProviderError $e) {
            throw new MediaError('invalid_media_url', $e->getMessage());
        }

        return (string) preg_replace_callback(
            '/%([0-9a-fA-F]{2})/',
            static function (array $m): string {
                $char = chr((int) hexdec($m[1]));
                return 1 === preg_match(self::UNRESERVED, $char) ? $char : '%' . strtoupper($m[1]);
            },
            $parsed['url'],
        );
    }

    /**
     * The media request an `image` or `file` mapping's value gives (EmDash's `mediaUrlConverter`; template-format.md
     * §12.2): text is a URL; an attachment, or a list whose first item is one, is its URL keyed by its id, with its
     * file name and, for a link that expires, its `expiresAt` and `refresh` (Wave 3), and its `auth` when it is
     * `"source"` (Wave 7); empty text, null or an empty list is none (null). Any other value fails `not_scalar`
     * (`$found` says what it is), and a URL that can't be used `invalid_media_url`.
     *
     * @param  callable(mixed): string $found
     * @return array{url: string, key: string, filename: ?string, expiresAt: ?string, refresh: ?string,
     *     auth: ?string}|null
     * @throws MediaError For a value that can't be used.
     */
    public static function request(mixed $raw, callable $found): ?array
    {
        if (null === $raw || [] === $raw) {
            return null;
        }
        $attachment = Attachment::of(is_array($raw) && array_is_list($raw) ? $raw[0] : $raw);
        if (null === $attachment && ! is_string($raw)) {
            throw new MediaError('not_scalar', 'Expected a URL as text or an attachment, found ' . $found($raw));
        }
        $text = ValueConverters::jsTrim(null === $attachment ? (string) $raw : $attachment->url);
        if (null === $attachment && '' === $text) {
            return null;
        }
        $url = self::normalize($text);

        return null === $attachment
            ? [
                'url' => $url,
                'key' => self::key($url),
                'filename' => null,
                'expiresAt' => null,
                'refresh' => null,
                'auth' => null,
            ]
            : [
                'url' => $url,
                'key' => $attachment->key(),
                'filename' => $attachment->filename,
                'expiresAt' => $attachment->expiresAt,
                'refresh' => $attachment->refresh,
                'auth' => $attachment->auth,
            ];
    }

    /**
     * Whether the text starts with a scheme (`mailto:`, `https:`).
     */
    public static function hasScheme(string $text): bool
    {
        return 1 === preg_match(self::SCHEME, $text);
    }

    /**
     * `$ref` resolved against the absolute `$base` (RFC 3986 section 5.2, dot segments removed, as a browser does). A
     * protocol-relative `$ref` takes the base's scheme, or `https:` without a base.
     */
    public static function resolve(string $ref, ?string $base): ?string
    {
        if (self::hasScheme($ref)) {
            return $ref;
        }
        if (null === $base) {
            return str_starts_with($ref, '//') ? 'https:' . $ref : null;
        }
        $b = self::parts($base);
        $r = self::parts($ref);
        if (null !== $r['authority']) {
            $path = self::dots($r['path']);
            return $b['scheme'] . ':' . self::build($r['authority'], $path, $r['query'], $r['fragment']);
        }
        if ('' === $r['path']) {
            $path = $b['path'];
            $query = $r['query'] ?? $b['query'];
        } else {
            if (str_starts_with($r['path'], '/')) {
                $path = self::dots($r['path']);
            } elseif (null !== $b['authority'] && '' === $b['path']) {
                $path = self::dots('/' . $r['path']);
            } else {
                $slash = strrpos($b['path'], '/');
                $path = self::dots((false === $slash ? '' : substr($b['path'], 0, $slash + 1)) . $r['path']);
            }
            $query = $r['query'];
        }

        return $b['scheme'] . ':' . self::build((string) $b['authority'], $path, $query, $r['fragment']);
    }

    /**
     * @return array{scheme: string, authority: ?string, path: string, query: ?string, fragment: ?string}
     */
    private static function parts(string $url): array
    {
        preg_match(
            '#^(?:([^:/?\#]+):)?(?://([^/?\#]*))?([^?\#]*)(?:\?([^\#]*))?(?:\#(.*))?$#s',
            $url,
            $m,
            PREG_UNMATCHED_AS_NULL,
        );

        return [
            'scheme' => strtolower((string) ($m[1] ?? '')),
            'authority' => $m[2] ?? null,
            'path' => (string) ($m[3] ?? ''),
            'query' => $m[4] ?? null,
            'fragment' => $m[5] ?? null,
        ];
    }

    private static function build(string $authority, string $path, ?string $query, ?string $fragment): string
    {
        return '//' . $authority . $path . (null === $query ? '' : '?' . $query)
            . (null === $fragment ? '' : '#' . $fragment);
    }

    /**
     * RFC 3986 section 5.2.4: `.` and `..` segments removed.
     */
    private static function dots(string $path): string
    {
        $out = [];
        $segments = explode('/', $path);
        $last = count($segments) - 1;
        foreach ($segments as $i => $segment) {
            if ('.' === $segment || '..' === $segment) {
                if ('..' === $segment && count($out) > 1) {
                    array_pop($out);
                }
                if ($i === $last) {
                    $out[] = '';
                }
                continue;
            }
            $out[] = $segment;
        }
        $result = implode('/', $out);

        return str_starts_with($path, '/') && ! str_starts_with($result, '/') ? '/' . $result : $result;
    }
}
