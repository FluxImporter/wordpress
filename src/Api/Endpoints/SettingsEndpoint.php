<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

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
        private readonly SettingsValidator $validator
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
        return $this->success($this->envelope());
    }

    public function reset(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        $this->store->reset();
        return $this->success($this->envelope());
    }

    /**
     * Effective values with every secret removed, plus what is locked and which secrets are set.
     *
     * @return array{values: array<string, array<string, mixed>>, locked: list<string>, secrets: array<string, bool>}
     */
    private function envelope(): array
    {
        $values = $this->store->all();
        foreach ($this->schema->secretKeys() as $key) {
            [$section, $name] = SettingsSchema::parts($key);
            unset($values[$section][$name]);
        }
        return [
            'values'  => $values,
            'locked'  => $this->store->locked(),
            'secrets' => $this->store->secretsSet(),
        ];
    }
}
