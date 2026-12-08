<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Agent\AgentAccess;
use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Settings\SettingsValidator;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class SettingsEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly SettingsSchema $schema,
        private readonly SettingsStore $store,
        private readonly SettingsValidator $validator,
        private readonly ?AgentAccess $agent = null
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('settings', ['methods' => 'GET', 'callback' => [$this, 'get']]);
        $this->registerRoute('settings', ['methods' => 'PATCH', 'callback' => [$this, 'update']]);
        $this->registerRoute('settings/reset', ['methods' => 'POST', 'callback' => [$this, 'reset']]);
    }

    public function get(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        return $this->success($this->envelope());
    }

    public function update(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        // The JSON body only: get_params() would also carry query arguments such as the
        // _locale=user that api-fetch appends to every request, and those are not settings.
        $patch = $request->get_json_params();
        if (! is_array($patch)) {
            $patch = [];
        }

        $errors = $this->validator->validate($patch);
        if ([] !== $errors) {
            return $this->error('validation_failed', 'Settings are not valid', 422, ['errors' => $errors]);
        }

        $this->store->update($this->validator->coerce($patch));
        // Ruling 64: turning agent access on opts in to the tools as they are now; turning it off forgets that.
        $agent = is_array($patch['agent'] ?? null) ? ($patch['agent']['enabled'] ?? null) : null;
        if (true === $agent) {
            $this->agent?->consent();
        } elseif (false === $agent) {
            $this->agent?->revoke();
        }
        return $this->success($this->envelope());
    }

    public function reset(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        $this->store->reset();
        $this->agent?->revoke();
        return $this->success($this->envelope());
    }

    /**
     * Effective values with every secret removed, plus what is locked and which secrets are set. Agent access
     * (Ruling 64) reads on only while its opt-in names the current tools, and `agent` says why it is off and lists
     * the tools.
     *
     * @return array{values: array<string, array<string, mixed>>, locked: list<string>, secrets: array<string, bool>,
     *     agent?: array<string, mixed>}
     */
    private function envelope(): array
    {
        $values = $this->store->all();
        foreach ($this->schema->secretKeys() as $key) {
            [$section, $name] = SettingsSchema::parts($key);
            unset($values[$section][$name]);
        }
        $envelope = [
            'values'  => $values,
            'locked'  => $this->store->locked(),
            'secrets' => $this->store->secretsSet(),
        ];
        if (null !== $this->agent) {
            $agent = $this->agent->view();
            $envelope['values']['agent']['enabled'] = AgentAccess::ON === $agent['state'];
            $envelope['agent'] = $agent;
        }
        return $envelope;
    }
}
