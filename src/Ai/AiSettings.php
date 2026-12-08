<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Security\UrlGuard;
use FluxImporter\Settings\SettingsStore;
use Throwable;

/**
 * The AI settings a mapping suggestion reads (EmDash `plugin/ai/settings.ts`), in order, stopping at the first reason
 * the AI is unavailable. The provider and model stay WordPress's (`ai.provider`, `ai.model`), with the defaults the
 * provider registry gives; Anthropic's is EmDash's `DEFAULT_MODEL`.
 *
 * @phpstan-import-type Ready from MappingProviderInterface
 */
final class AiSettings
{
    /** EmDash's default model (`settings.ts:10`). */
    public const DEFAULT_MODEL = 'claude-opus-5-5';

    /** EmDash `MODEL_RE`. */
    public const MODEL_RE = '/^[A-Za-z0-9][A-Za-z0-9._:\/@-]{0,199}$/D';

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly ProviderRegistry $registry
    ) {
    }

    /**
     * The provider set up, or null when none is (the AI is off).
     */
    public function provider(): ?string
    {
        $provider = $this->settings->ai()['provider'];

        return '' !== $provider && $this->registry->has($provider) ? $provider : null;
    }

    /**
     * What a call needs, or why none can be made: `off`, `no_key`, `no_model`, `bad_model` or `bad_base_url`.
     *
     * @return array{available: true, ready: Ready}|array{available: false, reason: string, provider?: string}
     */
    public function read(): array
    {
        $provider = $this->provider();
        if (null === $provider) {
            return ['available' => false, 'reason' => 'off'];
        }
        $unavailable = static fn (string $reason): array => [
            'available' => false,
            'reason' => $reason,
            'provider' => $provider,
        ];
        $stored = $this->settings->ai();
        $key = trim($stored['api_key']);
        if ('' === $key) {
            return $unavailable('no_key');
        }
        $definition = $this->registry->get($provider);
        $model = trim($stored['model']);
        if ('' === $model) {
            $model = trim($definition['default_model']);
        }
        if ('' === $model) {
            return $unavailable('no_model');
        }
        if (1 !== preg_match(self::MODEL_RE, $model)) {
            return $unavailable('bad_model');
        }
        $baseUrl = self::baseUrl($definition['base_url']);
        if (null === $baseUrl) {
            return $unavailable('bad_base_url');
        }

        return [
            'available' => true,
            'ready' => ['provider' => $provider, 'model' => $model, 'key' => $key, 'baseUrl' => $baseUrl],
        ];
    }

    /**
     * EmDash `warningFor`: the warning for a reason; `off` is a normal configuration and warns nothing.
     */
    public static function warningFor(string $reason): ?string
    {
        return match ($reason) {
            'off' => null,
            'key_unavailable' => 'ai_key_unavailable',
            'bad_base_url' => 'ai_url_blocked',
            default => 'ai_not_configured',
        };
    }

    /**
     * A provider base URL (EmDash `providerBaseUrl`): `https`, no user info, query or fragment, without a trailing
     * `/`; null otherwise. Plain `http` is allowed only on a local or development site (`wp_get_environment_type()`),
     * as EmDash allows it only under `allowPrivateNetwork`, so a test site can reach a fake provider.
     */
    public static function baseUrl(string $text): ?string
    {
        try {
            $parsed = UrlGuard::parse(trim($text));
        } catch (Throwable) {
            return null;
        }
        $local = in_array(wp_get_environment_type(), ['local', 'development'], true);
        if ('https' !== $parsed['scheme'] && ! ($local && 'http' === $parsed['scheme'])) {
            return null;
        }
        if (str_contains($text, '?') || str_contains($text, '#')) {
            return null;
        }

        return rtrim($parsed['url'], '/');
    }
}
