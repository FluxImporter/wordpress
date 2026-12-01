<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Security\CredentialError;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Storage\Repositories\SourceRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/credentials` (spec U4-U6; EmDash `credentials/*`, `plugin/routes.ts:822-847`): list, set and
 * delete named credentials. Write-only: no answer carries a value. The list adds how many sources use each, and
 * `needsValue` when a stored value can no longer be decrypted.
 */
final class CredentialsEndpoint extends BaseEndpoint
{
    public const BODY_MAX_BYTES = 262144;

    public function __construct(
        private readonly CredentialStore $credentials,
        private readonly SourceRepository $sources
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('credentials', ['methods' => 'GET', 'callback' => [$this, 'list']]);
        $name = 'credentials/(?P<name>[^/]+)';
        $this->registerRoute($name, ['methods' => 'PUT, POST', 'callback' => [$this, 'set']]);
        $this->registerRoute($name, ['methods' => 'DELETE', 'callback' => [$this, 'delete']]);
    }

    public function list(): WP_REST_Response
    {
        $uses = [];
        foreach ($this->sources->all() as $row) {
            $names = is_string($row['credential']) ? [$row['credential']] : [];
            $map = $row['config']['credentials'] ?? null;
            foreach (is_array($map) ? $map : [] as $name) {
                $names[] = (string) $name;
            }
            foreach (array_unique($names) as $name) {
                $uses[$name] = ($uses[$name] ?? 0) + 1;
            }
        }
        $items = array_map(
            static fn (array $info): array => $info + ['sources' => $uses[$info['name']] ?? 0],
            $this->credentials->list(),
        );

        return new WP_REST_Response(['items' => $items, 'hasMore' => false, 'total' => count($items)]);
    }

    /**
     * Adds or replaces a credential: `{header, value}` (a header credential) or `{kind: "secret", value}`.
     */
    public function set(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $raw = (string) $request->get_body();
        if (strlen($raw) > self::BODY_MAX_BYTES) {
            return $this->error('credential_too_large', sprintf(
                'The request is %d bytes; at most %d are allowed',
                strlen($raw),
                self::BODY_MAX_BYTES,
            ), 413);
        }
        $body = $request->get_json_params();
        $body = is_array($body) ? $body : [];
        $name = (string) $request->get_param('name');
        $kind = $body['kind'] ?? CredentialStore::HEADER;
        $value = $body['value'] ?? null;
        $header = $body['header'] ?? null;
        if (! is_string($kind) || ! is_string($value) || (null !== $header && ! is_string($header))) {
            return $this->error(
                'invalid_credential',
                'A credential is {header, value} or {kind: "secret", value}',
                400,
            );
        }
        try {
            $this->credentials->set($name, $value, $kind, CredentialStore::HEADER === $kind ? $header : null);
        } catch (CredentialError $e) {
            return $this->error($e->errorCode, $e->getMessage(), $e->status);
        }

        return new WP_REST_Response(['name' => $name] + (array) $this->credentials->info($name));
    }

    public function delete(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $name = (string) $request->get_param('name');
        if (! $this->credentials->delete($name)) {
            return $this->error('credential_not_found', sprintf('Credential "%s" not found', $name), 404);
        }

        return new WP_REST_Response(['deleted' => true]);
    }
}
