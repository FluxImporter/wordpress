<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Ai;

/**
 * The AI providers the plugin can talk to, and the models it suggests for each.
 *
 * Third parties adjust labels, base URLs, defaults and suggestions through the
 * `flux_importer_ai_providers` filter. Provider ids stay the two built-ins: a new
 * id would also need a client implementation.
 *
 * A provider id lives in three places: the registry defaults above, the `ai.provider`
 * enum in `SettingsSchema`, and a client arm in `AiClientFactory`.
 */
final class ProviderRegistry
{
    public const FILTER = 'flux_importer_ai_providers';

    /**
     * @return array<string, array{label: string, base_url: string, default_model: string, models: list<string>}>
     */
    public function all(): array
    {
        $defaults = [
            'openai'    => [
                'label'         => 'OpenAI',
                'base_url'      => 'https://api.openai.com/v1',
                'default_model' => 'gpt-4o-mini',
                'models'        => ['gpt-4o-mini', 'gpt-4o'],
            ],
            'anthropic' => [
                'label'         => 'Anthropic',
                'base_url'      => 'https://api.anthropic.com/v1',
                'default_model' => AiSettings::DEFAULT_MODEL,
                'models'        => [
                    AiSettings::DEFAULT_MODEL, 'claude-haiku-4-5-20251001', 'claude-sonnet-5', 'claude-opus-5',
                ],
            ],
        ];

        /** @var array<string, array{label: string, base_url: string, default_model: string, models: list<string>}> $filtered */
        $filtered = apply_filters(self::FILTER, $defaults);
        return $filtered;
    }

    public function has(string $id): bool
    {
        return isset($this->all()[$id]);
    }

    /**
     * @return array{label: string, base_url: string, default_model: string, models: list<string>}
     *
     * @throws \InvalidArgumentException When the provider id is not registered.
     */
    public function get(string $id): array
    {
        $all = $this->all();
        if (! isset($all[$id])) {
            throw new \InvalidArgumentException(sprintf('Unknown AI provider "%s".', $id));
        }
        return $all[$id];
    }

    /**
     * What the UI needs; base URLs stay on the server.
     *
     * @return list<array{id: string, label: string, default_model: string, models: list<string>}>
     */
    public function describe(): array
    {
        $rows = [];
        foreach ($this->all() as $id => $provider) {
            $rows[] = [
                'id'            => $id,
                'label'         => $provider['label'],
                'default_model' => $provider['default_model'],
                'models'        => $provider['models'],
            ];
        }
        return $rows;
    }
}
