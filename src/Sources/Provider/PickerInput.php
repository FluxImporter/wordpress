<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Provider;

use FluxImporter\Api\Endpoints\SourcesEndpoint;
use FluxImporter\Security\CredentialError;
use FluxImporter\Security\CredentialStore;
use JsonException;
use stdClass;
use Throwable;
use WP_Error;
use WP_REST_Request;

/**
 * A choice field's picker request, read for an add-on's picker route (connectors.md §2.8; EmDash `readPickerInput`):
 * `{config, credentials, secrets}`, each an object and each optional. `config` holds the form's non-secret fields so
 * far; `credentials` maps a secret's name to a stored credential's name; `secrets` maps a secret's name to the value
 * typed in the dialog, which wins over the stored credential when it isn't empty.
 *
 * Only the secrets the route names in `$secretNames` are read; any other is dropped and its credential never opened.
 * The route never returns a secret. A typed secret must be a value the credential store would accept.
 *
 * The route's `permission_callback` must require `manage_options`, as the sources routes do: the request opens the
 * site's stored credentials. It answers its failures with `error()`: only 400 or 503, so never 401 or 403 (which
 * WordPress's admin reads as a lapsed login) nor 502 or 504 (which a proxy replaces with its own page).
 */
final class PickerInput
{
    private const KEYS = ['config', 'credentials', 'secrets'];

    /** Codes the admin can fix in the source dialog: a picker answers them with 400, any other with 503. */
    private const FIXABLE = ['BAD_CONFIG', 'AUTH_FAILED', 'NOT_FOUND', 'BAD_REQUEST', 'CREDENTIAL_MISSING'];

    /**
     * The request's config and the secrets it resolves to.
     *
     * @param  WP_REST_Request<array<string, mixed>> $request     The picker request.
     * @param  list<string>                          $secretNames The secrets the route reads, such as `token`.
     * @param  CredentialStore|null                  $credentials The site's credentials, by default
     *                                                            `CredentialStore::forSite()`.
     * @return array{config: array<string, mixed>, secrets: array<string, string>}
     * @throws ProviderError BAD_REQUEST (400) for a malformed body; CREDENTIAL_MISSING (400) for a credential that is
     *                       gone or can't be decrypted; CREDENTIALS_UNAVAILABLE (503) without a usable key.
     */
    public static function read(
        WP_REST_Request $request,
        array $secretNames,
        ?CredentialStore $credentials = null
    ): array {
        $raw = (string) $request->get_body();
        if (strlen($raw) > SourcesEndpoint::BODY_MAX_BYTES) {
            throw self::bad(sprintf('The request is over %d bytes', SourcesEndpoint::BODY_MAX_BYTES));
        }
        try {
            // Objects as stdClass, so `{}` and `[]` stay apart.
            $body = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::bad('The request body must be a JSON object');
        }
        if (! $body instanceof stdClass) {
            throw self::bad('The request body must be a JSON object');
        }
        $body = get_object_vars($body);
        foreach (array_keys($body) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                throw self::bad(sprintf(
                    'The request has an unknown key "%s"; it takes config, credentials and secrets',
                    self::quoted((string) $key),
                ));
            }
        }
        $config = self::object($body, 'config');
        $names = self::object($body, 'credentials');
        $typed = self::object($body, 'secrets');
        foreach ($names as $secret => $name) {
            if (! is_string($name) || 1 !== preg_match(CredentialStore::NAME, $name)) {
                throw self::bad(sprintf(
                    'credentials.%s must name a credential: 1-64 characters from a-z, 0-9 and -',
                    self::quoted((string) $secret),
                ));
            }
        }
        foreach ($typed as $secret => $value) {
            if (! is_string($value)) {
                throw self::bad(sprintf('secrets.%s must be text', self::quoted((string) $secret)));
            }
            // What the credential store would save (EmDash `SECRET_VALUE`); empty is "not typed".
            if ('' !== $value && null !== CredentialStore::valueProblem($value, CredentialStore::SECRET)) {
                throw self::bad(sprintf(
                    'secrets.%s must be a value the credential store would accept',
                    self::quoted((string) $secret),
                ));
            }
        }

        $secrets = [];
        foreach ($secretNames as $secret) {
            $value = $typed[$secret] ?? '';
            if (is_string($value) && '' !== $value) {
                $secrets[$secret] = $value;
            } elseif (isset($names[$secret])) {
                $secrets[$secret] = self::stored($credentials ?? CredentialStore::forSite(), (string) $names[$secret]);
            }
        }

        return ['config' => self::plain($config), 'secrets' => $secrets];
    }

    /**
     * One of the body's objects, `[]` when it is absent.
     *
     * @param  array<string, mixed> $body
     * @return array<string, mixed>
     * @throws ProviderError BAD_REQUEST when it isn't an object.
     */
    private static function object(array $body, string $key): array
    {
        if (! array_key_exists($key, $body)) {
            return [];
        }
        if (! $body[$key] instanceof stdClass) {
            throw self::bad(sprintf('%s must be an object', $key));
        }

        return get_object_vars($body[$key]);
    }

    /**
     * The config's values as the rest of the plugin reads JSON: objects as arrays.
     *
     * @param  array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function plain(array $config): array
    {
        $out = json_decode((string) wp_json_encode($config), true);

        return is_array($out) ? $out : [];
    }

    /**
     * @throws ProviderError CREDENTIAL_MISSING, CREDENTIALS_UNAVAILABLE.
     */
    private static function stored(CredentialStore $credentials, string $name): string
    {
        try {
            $credential = $credentials->credential($name);
        } catch (CredentialError $e) {
            throw new ProviderError($e->errorCode, $e->getMessage(), $e->status >= 500 ? 503 : $e->status);
        }
        if (null === $credential) {
            throw new ProviderError('CREDENTIAL_MISSING', $credentials->has($name)
                ? sprintf('Credential "%s" can\'t be read, as the site\'s keys changed; set its value again', $name)
                : sprintf('Credential "%s" does not exist', $name), 400);
        }

        return $credential['value'];
    }

    /**
     * A picker route's answer for a failure (connectors.md §2.8, EmDash `providerRouteError`): only 400 or 503. A
     * `ProviderError` keeps its code and message, and its status comes from its code alone: 400 for what the admin
     * can fix in the form (`BAD_CONFIG`, `AUTH_FAILED`, `NOT_FOUND`, `BAD_REQUEST`, `CREDENTIAL_MISSING`), 503 for the
     * rest. A `WP_Error` the route made keeps its code and message, a 4xx but 429 as 400 and anything else as 503.
     * Anything else is `503 PROVIDER_FAILED` without its message, which could quote a secret.
     */
    public static function error(Throwable|WP_Error $e): WP_Error
    {
        if ($e instanceof WP_Error) {
            $data = $e->get_error_data();
            $status = is_array($data) && is_int($data['status'] ?? null) ? $data['status'] : 503;
            $status = $status >= 400 && $status < 500 && 429 !== $status ? 400 : 503;

            return new WP_Error($e->get_error_code(), $e->get_error_message(), ['status' => $status]);
        }
        if (! $e instanceof ProviderError) {
            return new WP_Error('PROVIDER_FAILED', 'The connector failed', ['status' => 503]);
        }

        return new WP_Error(
            $e->errorCode,
            $e->getMessage(),
            ['status' => in_array($e->errorCode, self::FIXABLE, true) ? 400 : 503],
        );
    }

    /** A name the request sent, as a refusal quotes it: at most 64 characters, then "…". */
    private static function quoted(string $name): string
    {
        return mb_strlen($name) > 64 ? mb_substr($name, 0, 64) . '…' : $name;
    }

    private static function bad(string $message): ProviderError
    {
        return new ProviderError('BAD_REQUEST', $message, 400);
    }
}
