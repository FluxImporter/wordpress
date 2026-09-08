<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\AiClientFactory;
use FluxImporter\Ai\AnthropicClient;
use FluxImporter\Ai\Exceptions\AiNotConfiguredException;
use FluxImporter\Ai\OpenAiClient;
use FluxImporter\Ai\ProviderRegistry;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use PHPUnit\Framework\TestCase;

final class AiClientFactoryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
    }

    /**
     * @param array<string, mixed>|null $constants
     */
    private function factory(?array $constants = null): AiClientFactory
    {
        return new AiClientFactory(new SettingsStore(new SettingsSchema(), $constants), new ProviderRegistry());
    }

    public function test_not_configured_when_provider_or_key_is_missing(): void
    {
        self::assertFalse($this->factory()->isConfigured());
        try {
            $this->factory()->create();
            self::fail('expected AiNotConfiguredException');
        } catch (AiNotConfiguredException $e) {
            self::assertStringContainsString('Settings', $e->getMessage());
        }

        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['ai' => ['provider' => 'openai']];
        $this->expectException(AiNotConfiguredException::class);
        $this->factory()->create();
    }

    public function test_builds_the_client_for_the_stored_provider_with_the_default_model(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['ai' => ['provider' => 'anthropic', 'api_key' => 'sk-ant']];

        $client = $this->factory()->create();

        self::assertInstanceOf(AnthropicClient::class, $client);
        self::assertSame('claude-haiku-4-5-20251001', $client->model());
        self::assertTrue($this->factory()->isConfigured());
    }

    public function test_a_stored_model_wins_over_the_default(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'ai' => ['provider' => 'openai', 'api_key' => 'sk', 'model' => 'gpt-4o'],
        ];

        $client = $this->factory()->create();

        self::assertInstanceOf(OpenAiClient::class, $client);
        self::assertSame('gpt-4o', $client->model());
    }

    public function test_overrides_replace_stored_values_but_empty_overrides_do_not(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'ai' => ['provider' => 'openai', 'api_key' => 'sk-stored', 'model' => 'gpt-4o'],
        ];

        $client = $this->factory()->create(['provider' => 'anthropic', 'api_key' => '', 'model' => '']);

        self::assertInstanceOf(AnthropicClient::class, $client);
        self::assertSame('claude-haiku-4-5-20251001', $client->model(), 'an empty model override falls back to the provider default');
    }

    public function test_an_override_key_alone_configures_a_bare_site(): void
    {
        $client = $this->factory()->create(['provider' => 'openai', 'api_key' => 'sk-draft']);

        self::assertInstanceOf(OpenAiClient::class, $client);
    }

    public function test_a_locked_key_configures_without_a_stored_one(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['ai' => ['provider' => 'openai']];

        self::assertTrue($this->factory(['FLUXIMPORTER_AI_API_KEY' => 'sk-config'])->isConfigured());
    }

    public function test_an_unknown_provider_is_not_configured(): void
    {
        $this->expectException(AiNotConfiguredException::class);
        $this->factory()->create(['provider' => 'gemini', 'api_key' => 'k']);
    }

    public function test_a_registered_provider_without_a_client_arm_is_not_configured(): void
    {
        add_filter(ProviderRegistry::FILTER, static function (array $providers): array {
            $providers['third'] = [
                'label'         => 'Third',
                'base_url'      => 'https://third.example/v1',
                'default_model' => 'third-model',
                'models'        => ['third-model'],
            ];
            return $providers;
        });

        $this->expectException(AiNotConfiguredException::class);
        $this->factory()->create(['provider' => 'third', 'api_key' => 'k']);
    }
}
