<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiNotConfiguredException;
use FluxImporter\Settings\SettingsStore;

/**
 * Builds the client for the configured provider, or for draft values the Settings
 * page wants to try before saving them.
 */
final class AiClientFactory
{
    public function __construct(
        private readonly SettingsStore $settings,
        private readonly ProviderRegistry $registry
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->settings->aiConfigured();
    }

    /**
     * @param array<string, mixed> $override `provider`, `api_key`, `model`; an empty value means "use what is stored".
     * @throws AiNotConfiguredException When no provider or key is in effect, or the provider is not registered.
     */
    public function create(array $override = []): AiClientInterface
    {
        $stored   = $this->settings->ai();
        $provider = $this->pick($override, 'provider', $stored['provider']);
        $apiKey   = $this->pick($override, 'api_key', $stored['api_key']);
        $model    = $this->pick($override, 'model', $provider === $stored['provider'] ? $stored['model'] : '');

        if ('' === $provider || '' === $apiKey) {
            throw new AiNotConfiguredException('Connect an AI provider under Settings → AI first.');
        }
        if (! $this->registry->has($provider)) {
            throw new AiNotConfiguredException(sprintf('Unknown AI provider "%s".', $provider));
        }

        $definition = $this->registry->get($provider);
        if ('' === $model) {
            $model = $definition['default_model'];
        }

        return match ($provider) {
            'openai'    => new OpenAiClient($definition['base_url'], $apiKey, $model),
            'anthropic' => new AnthropicClient($definition['base_url'], $apiKey, $model),
            default     => throw new AiNotConfiguredException(sprintf('No client for AI provider "%s".', $provider)),
        };
    }

    /**
     * @param array<string, mixed> $override
     */
    private function pick(array $override, string $key, string $stored): string
    {
        $value = $override[$key] ?? '';
        return is_string($value) && '' !== $value ? $value : $stored;
    }
}
