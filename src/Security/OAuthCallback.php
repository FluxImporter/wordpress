<?php

declare(strict_types=1);

namespace FluxImporter\Security;

use Throwable;

/**
 * The OAuth callback, `admin-post.php?action=flux_importer_oauth` (connectors.md §10.3 step 3, WordPress). Hooked on
 * `admin_post_` only, so it runs for a signed-in user. It never exchanges the code: it checks the callback, stores
 * the code on the state record, and sends the browser to the Sources tab, whose own tab completes the sign-in
 * (`OAuthComplete`) only for a state it started.
 *
 * The callback is single-use: every outcome but storing the first code deletes the record. In order:
 *
 * - no record, or an expired one: `expired`;
 * - another user than the one who started, or one without `manage_options`: `other_user`;
 * - a record that already holds a code (a second callback): `expired`;
 * - no protocol registered: `pro_required`, for every profile;
 * - `iss` against the profile's issuer (RFC 9207 §2.4): `mixup`;
 * - a provider `error`: `denied`;
 * - `shopify`: `shop` against the record's (`shop_mismatch`), then the `hmac` over the raw query (`bad_signature`);
 * - no `code`: `error`;
 * - storing the code loses to another callback: `expired`.
 *
 * The redirect carries only a completion result (§10.8), or `complete` and the state: never provider text.
 */
final class OAuthCallback
{
    /** The Sources tab of the Imports screen. */
    public const SOURCES_TAB = 'admin.php?page=flux-importer&tab=sources';

    public function __construct(
        private readonly OAuthStates $states,
        private readonly CredentialStore $credentials
    ) {
    }

    /**
     * `admin_post_flux_importer_oauth`: answers `303` to the Sources tab.
     */
    public function handle(): void
    {
        // The raw query, byte for byte: Shopify's hmac is over it, and a parsed map loses repeated keys and re-encodes
        // values (connectors.md §10.9). `wp_unslash()` takes off the slashes `wp_magic_quotes()` added, giving back
        // the bytes received. Nothing in it is echoed: only the fixed results reach the Location.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $query = isset($_SERVER['QUERY_STRING']) ? wp_unslash($_SERVER['QUERY_STRING']) : '';
        $raw = is_string($query) ? $query : '';
        wp_safe_redirect($this->respond($raw), 303);
        exit;
    }

    /**
     * The callback's redirect for its raw query string, as the signed-in user.
     */
    public function respond(string $rawQuery): string
    {
        $query = self::parse($rawQuery);
        $state = $query['state'][0] ?? '';
        $read = $this->states->read($state);
        if (null === $read) {
            return self::location('expired');
        }
        $record = $read['record'];
        $result = $this->check($record, $query, $rawQuery);
        if (null !== $result) {
            $this->states->delete($state);
            return self::location($result);
        }
        if (! $this->states->storeCode($state, $read['raw'], (string) $query['code'][0])) {
            $this->states->delete($state);
            return self::location('expired');
        }

        return self::location('complete', $state);
    }

    /**
     * The result a failed check gives, or null when the code may be stored.
     *
     * @param array<string, mixed>        $record
     * @param array<string, list<string>> $query
     */
    private function check(array $record, array $query, string $rawQuery): ?string
    {
        if ($this->states->expired($record)) {
            return 'expired';
        }
        if ((int) ($record['userId'] ?? 0) !== get_current_user_id() || ! current_user_can('manage_options')) {
            return 'other_user';
        }
        if (isset($record['code'])) {
            return 'expired';
        }
        $protocol = OAuthProtocols::get();
        if (null === $protocol) {
            return 'pro_required';
        }
        $profile = (string) ($record['profile'] ?? 'generic');
        try {
            $issuer = $protocol->issuerOf($profile);
        } catch (Throwable) {
            return 'error';
        }
        $iss = $query['iss'][0] ?? null;
        if (null !== $issuer) {
            if (null === $iss ? $issuer['required'] : ! hash_equals($issuer['issuer'], $iss)) {
                return 'mixup';
            }
        }
        if (isset($query['error'])) {
            return 'denied';
        }
        if ('shopify' === $profile) {
            $shop = strtolower($query['shop'][0] ?? '');
            if (! is_string($record['shop'] ?? null) || ! hash_equals($record['shop'], $shop)) {
                return 'shop_mismatch';
            }
            try {
                $credential = $this->credentials->oauth((string) ($record['credential'] ?? ''));
            } catch (CredentialError) {
                // The site's keys can't open it (connectors.md §10.3: every failure deletes the record).
                return 'error';
            }
            $secret = $credential['clientSecret'] ?? null;
            if (null === $secret) {
                return 'expired';
            }
            try {
                $verified = $protocol->verifyCallback($profile, $rawQuery, $secret);
            } catch (Throwable) {
                $verified = false;
            }
            if (! $verified) {
                return 'bad_signature';
            }
        }
        $code = $query['code'][0] ?? '';

        return '' === $code ? 'error' : null;
    }

    /**
     * The Sources tab with `oauth=<result>` (and `state` for `complete`).
     */
    public static function location(string $result, ?string $state = null): string
    {
        $url = self::SOURCES_TAB . '&oauth=' . rawurlencode($result);
        if (null !== $state) {
            $url .= '&state=' . rawurlencode($state);
        }

        return admin_url($url);
    }

    /**
     * A query string's values by name, decoded as a form (`+` is a space), each name's in the order received.
     *
     * @return array<string, list<string>>
     */
    private static function parse(string $raw): array
    {
        $out = [];
        foreach (explode('&', $raw) as $piece) {
            if ('' === $piece) {
                continue;
            }
            $pair = explode('=', $piece, 2);
            $out[urldecode($pair[0])][] = urldecode($pair[1] ?? '');
        }

        return $out;
    }
}
