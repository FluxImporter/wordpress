<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Security;

use Closure;
use FluxImporter\Sources\Provider\ProviderError;
use Throwable;

/**
 * The SSRF guard for URL sources (spec U8-U11), a port of EmDash's `sources/net.ts`.
 *
 * `check()` parses a URL as a browser would, refuses hosts and addresses that aren't public (unless the site allows
 * private networks), resolves the name once, checks every address it resolves to, and returns the address to connect
 * to. The caller pins that address (`CURLOPT_RESOLVE`), so a later DNS answer is never used. Redirects are checked
 * again by the caller, hop by hop.
 */
final class UrlGuard
{
    public const URL_MAX_LENGTH = 2048;

    public const MAX_REDIRECTS = 5;

    /** `net.ts:84-91`. */
    private const BLOCKED_NAMES = [
        'localhost',
        'metadata',
        'metadata.google',
        'metadata.google.internal',
        'instance-data',
    ];

    private const BLOCKED_SUFFIXES = ['.localhost', '.local', '.internal', '.home.arpa'];

    /** [first address, prefix length], `net.ts:144-155`. */
    private const BLOCKED_V4 = [
        ['0.0.0.0', 8],
        ['10.0.0.0', 8],
        ['100.64.0.0', 10],
        ['127.0.0.0', 8],
        ['169.254.0.0', 16],
        ['172.16.0.0', 12],
        ['192.0.0.0', 24],
        ['192.168.0.0', 16],
        ['198.18.0.0', 15],
        // 224/4 and everything above it.
        ['224.0.0.0', 3],
    ];

    /** @var Closure(string): list<string> */
    private readonly Closure $resolver;

    /**
     * @param Closure(string): list<string>|null $resolver A name's IPv4 and IPv6 addresses; the system's by default.
     */
    public function __construct(private readonly bool $allowPrivateNetwork, ?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? self::systemResolver();
    }

    /**
     * The site's guard: private networks are allowed on a `local` or `development` site only (spec U9).
     *
     * @param Closure(string): list<string>|null $resolver
     */
    public static function forSite(?Closure $resolver = null): self
    {
        return new self(in_array(wp_get_environment_type(), ['local', 'development'], true), $resolver);
    }

    public function allowsPrivateNetwork(): bool
    {
        return $this->allowPrivateNetwork;
    }

    /**
     * Checks `$url` and resolves its host once.
     *
     * @throws ProviderError URL_BLOCKED for a URL or address that isn't allowed; FETCH_FAILED when the name doesn't
     *                       resolve.
     */
    public function check(string $url): ResolvedUrl
    {
        $parsed = self::parse($url);
        $this->checkHost($parsed['host'], $parsed['literal']);
        $host = $parsed['host'];
        if ($parsed['literal']) {
            $addresses = [$host];
        } else {
            try {
                $answers = ($this->resolver)($host);
            } catch (Throwable $e) {
                throw ProviderError::fetchFailed(sprintf('Could not resolve %s: %s', $host, $e->getMessage()));
            }
            $addresses = array_values(array_filter(
                $answers,
                static fn (string $a): bool => false !== filter_var($a, FILTER_VALIDATE_IP),
            ));
            if ([] === $addresses) {
                throw ProviderError::fetchFailed(sprintf('Could not resolve %s', $host));
            }
            if (! $this->allowPrivateNetwork) {
                foreach ($addresses as $address) {
                    if (true !== self::isPublicAddress($address)) {
                        throw ProviderError::blocked(sprintf('%s resolves to an address that is not public', $host));
                    }
                }
            }
        }
        $v4 = array_values(array_filter($addresses, static fn (string $a): bool => ! str_contains($a, ':')));

        return new ResolvedUrl($parsed['url'], $host, $v4[0] ?? $addresses[0], $parsed['port'], $parsed['scheme']);
    }

    /**
     * The URL as it is stored and fetched, checked without DNS (a URL source's save, `plugin/sources.ts:290-299`).
     *
     * @throws ProviderError URL_BLOCKED.
     */
    public function checkWithoutDns(string $url): string
    {
        $parsed = self::parse($url);
        $this->checkHost($parsed['host'], $parsed['literal']);

        return $parsed['url'];
    }

    /**
     * Parses a source URL as WHATWG URL does for `http` and `https` (`parseSourceUrl`, `net.ts:61-82`): no user name
     * or password, at most 2,048 characters. The host is lower-cased, its trailing dots dropped, an internationalised
     * name turned into punycode, and IPv4 in any of the forms a browser reads (`2130706433`, `0x7f.1`, `0177.0.0.1`)
     * written as dotted decimal. The fragment is dropped; the path and query are percent-encoded where a browser would.
     *
     * @return array{url: string, scheme: string, host: string, port: int, literal: bool}
     * @throws ProviderError URL_BLOCKED.
     */
    public static function parse(string $url): array
    {
        if (strlen($url) > self::URL_MAX_LENGTH) {
            throw ProviderError::blocked(sprintf('URLs are limited to %d characters', self::URL_MAX_LENGTH));
        }
        $text = (string) preg_replace('/[\t\n\r]/', '', trim($url, "\x00..\x20"));
        if (1 !== preg_match('/^([A-Za-z][A-Za-z0-9+.\-]*):(.*)$/s', $text, $m)) {
            throw ProviderError::blocked('The URL is not valid');
        }
        $scheme = strtolower($m[1]);
        if ('http' !== $scheme && 'https' !== $scheme) {
            throw ProviderError::blocked(sprintf('The URL scheme "%s:" is not allowed; use http or https', $scheme));
        }
        $rest = ltrim($m[2], '/\\');
        $end = strcspn($rest, '/\\?#');
        $authority = substr($rest, 0, $end);
        $tail = substr($rest, $end);
        if (str_contains($authority, '@')) {
            throw ProviderError::blocked('URLs cannot contain a user name or password; use a credential');
        }
        [$host, $literal, $portText] = self::splitAuthority($authority);
        $default = 'https' === $scheme ? 443 : 80;
        $port = $default;
        if ('' !== $portText) {
            if (1 !== preg_match('/^\d{1,5}$/', $portText) || (int) $portText > 65535) {
                throw ProviderError::blocked('The URL is not valid');
            }
            $port = (int) $portText;
        }

        $hash = strpos($tail, '#');
        if (false !== $hash) {
            $tail = substr($tail, 0, $hash);
        }
        $question = strpos($tail, '?');
        $path = false === $question ? $tail : substr($tail, 0, $question);
        $query = false === $question ? null : substr($tail, $question + 1);
        $path = str_replace('\\', '/', $path);
        $path = '' === $path ? '/' : $path;

        $href = $scheme . '://' . (str_contains($host, ':') ? '[' . $host . ']' : $host)
            . ($port === $default ? '' : ':' . $port)
            . self::encode($path, '"<>`{} ')
            . (null === $query ? '' : '?' . self::encode($query, '"<>` '));
        if (strlen($href) > self::URL_MAX_LENGTH) {
            throw ProviderError::blocked(sprintf('URLs are limited to %d characters', self::URL_MAX_LENGTH));
        }

        return ['url' => $href, 'scheme' => $scheme, 'host' => $host, 'port' => $port, 'literal' => $literal];
    }

    /**
     * Whether an IP address is public: null when `$text` isn't an address (`isPublicAddress`, `net.ts:184-190`).
     */
    public static function isPublicAddress(string $text): ?bool
    {
        if (false !== filter_var($text, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return self::isPublicV4((int) ip2long($text));
        }
        if (false === filter_var($text, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return null;
        }
        $packed = (string) inet_pton($text);
        /** @var array<int, int> $g */
        $g = array_values((array) unpack('n8', $packed));
        // Mapped, compatible and NAT64 IPv6 addresses carry an IPv4 address (net.ts:164-170). The unspecified and
        // loopback addresses carry 0.0.0.0 and 0.0.0.1, both in 0.0.0.0/8.
        $zeroHead = 0 === ($g[0] | $g[1] | $g[2] | $g[3] | $g[4]);
        $mapped = $zeroHead && (0xffff === $g[5] || 0 === $g[5]);
        $nat64 = 0x64 === $g[0] && 0xff9b === $g[1] && 0 === ($g[2] | $g[3] | $g[4] | $g[5]);
        if ($mapped || $nat64) {
            return self::isPublicV4(($g[6] << 16) | $g[7]);
        }
        // Only global unicast addresses are public, without the Teredo, documentation and 6to4 ranges
        // (net.ts:172-182).
        if (0x2000 !== ($g[0] & 0xe000)) {
            return false;
        }
        if (0x2001 === $g[0] && (0 === $g[1] || 0x0db8 === $g[1])) {
            return false;
        }

        return 0x2002 !== $g[0];
    }

    /**
     * The system's answers for a name: its IPv4 addresses (hosts file included) and its IPv6 addresses.
     *
     * @return Closure(string): list<string>
     */
    public static function systemResolver(): Closure
    {
        return static function (string $host): array {
            $v4 = gethostbynamel($host);
            $v6 = [];
            if (function_exists('dns_get_record')) {
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a name without AAAA records warns.
                $records = @dns_get_record($host, DNS_AAAA);
                foreach (is_array($records) ? $records : [] as $record) {
                    if (is_string($record['ipv6'] ?? null)) {
                        $v6[] = $record['ipv6'];
                    }
                }
            }

            return array_values(array_unique(array_merge(false === $v4 ? [] : $v4, $v6)));
        };
    }

    /**
     * The checks that need no DNS (`checkHost`, `net.ts:196-201`).
     *
     * @throws ProviderError URL_BLOCKED.
     */
    private function checkHost(string $host, bool $literal): void
    {
        if ($this->allowPrivateNetwork) {
            return;
        }
        $blocked = in_array($host, self::BLOCKED_NAMES, true);
        foreach (self::BLOCKED_SUFFIXES as $suffix) {
            $blocked = $blocked || str_ends_with($host, $suffix);
        }
        if ($blocked) {
            throw ProviderError::blocked(sprintf('The host %s is not allowed', $host));
        }
        if ($literal && true !== self::isPublicAddress($host)) {
            throw ProviderError::blocked(sprintf('The address %s is not public', $host));
        }
    }

    /**
     * The host (normalised), whether it is an IP address, and the port's text.
     *
     * @return array{string, bool, string}
     * @throws ProviderError URL_BLOCKED.
     */
    private static function splitAuthority(string $authority): array
    {
        $invalid = static fn (): ProviderError => ProviderError::blocked('The URL is not valid');
        if (str_starts_with($authority, '[')) {
            $close = strpos($authority, ']');
            if (false === $close) {
                throw $invalid();
            }
            $inner = substr($authority, 1, $close - 1);
            $after = substr($authority, $close + 1);
            if (
                ('' !== $after && ! str_starts_with($after, ':'))
                || false === filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
            ) {
                throw $invalid();
            }
            return [strtolower((string) inet_ntop((string) inet_pton($inner))), true, ltrim($after, ':')];
        }
        $colon = strrpos($authority, ':');
        $name = false === $colon ? $authority : substr($authority, 0, $colon);
        $portText = false === $colon ? '' : substr($authority, $colon + 1);
        $name = rtrim(strtolower($name), '.');
        if ('' === $name || str_contains($name, '%')) {
            throw $invalid();
        }
        if (1 === preg_match('/[^\x00-\x7f]/', $name)) {
            $name = self::punycode($name);
        }
        $v4 = self::whatwgIpv4($name);
        if (null !== $v4) {
            return [$v4, true, $portText];
        }
        if (strlen($name) > 253 || 1 !== preg_match('/^[a-z0-9_\-]+(\.[a-z0-9_\-]+)*$/', $name)) {
            throw $invalid();
        }

        return [$name, false, $portText];
    }

    /**
     * WHATWG's IPv4 parser: null when the host doesn't end in a number (it is a name), the dotted address when it
     * does, and a refusal when it ends in a number but isn't an address.
     *
     * @throws ProviderError URL_BLOCKED.
     */
    private static function whatwgIpv4(string $host): ?string
    {
        $parts = explode('.', $host);
        $last = (string) end($parts);
        if (1 !== preg_match('/^(\d+|0x[0-9a-f]*)$/', $last)) {
            return null;
        }
        $invalid = ProviderError::blocked('The URL is not valid');
        if (count($parts) > 4) {
            throw $invalid;
        }
        $numbers = [];
        foreach ($parts as $part) {
            if (1 === preg_match('/^0x([0-9a-f]*)$/', $part, $m)) {
                $n = '' === $m[1] ? 0 : hexdec($m[1]);
            } elseif (1 === preg_match('/^0[0-7]+$/', $part)) {
                $n = octdec($part);
            } elseif (1 === preg_match('/^\d+$/', $part) && 1 !== preg_match('/^0\d/', $part)) {
                $n = (float) $part;
            } else {
                throw $invalid;
            }
            $numbers[] = (float) $n;
        }
        $lastNumber = (float) array_pop($numbers);
        foreach ($numbers as $n) {
            if ($n > 255) {
                throw $invalid;
            }
        }
        if ($lastNumber >= 256 ** (4 - count($numbers))) {
            throw $invalid;
        }
        $value = $lastNumber;
        foreach ($numbers as $i => $n) {
            $value += $n * 256 ** (3 - $i);
        }

        return (string) long2ip((int) $value);
    }

    /**
     * @throws ProviderError URL_BLOCKED when the name can't be converted.
     */
    private static function punycode(string $name): string
    {
        $ascii = false;
        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($name, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        } elseif (class_exists(\WpOrg\Requests\IdnaEncoder::class)) {
            try {
                $ascii = \WpOrg\Requests\IdnaEncoder::encode($name);
            } catch (Throwable) {
                $ascii = false;
            }
        }
        if (! is_string($ascii) || '' === $ascii) {
            throw ProviderError::blocked('The host name could not be converted to ASCII');
        }

        return strtolower($ascii);
    }

    /**
     * Percent-encodes control characters, non-ASCII bytes and `$also` (a browser's path and query encode sets).
     */
    private static function encode(string $text, string $also): string
    {
        return (string) preg_replace_callback(
            '/[\x00-\x20\x7f-\xff' . preg_quote($also, '/') . ']/',
            static fn (array $m): string => '%' . strtoupper(bin2hex($m[0])),
            $text,
        );
    }

    private static function isPublicV4(int $address): bool
    {
        foreach (self::BLOCKED_V4 as [$base, $bits]) {
            $mask = (-1 << (32 - $bits)) & 0xffffffff;
            if (($address & $mask) === ((int) ip2long($base) & $mask)) {
                return false;
            }
        }

        return true;
    }
}
