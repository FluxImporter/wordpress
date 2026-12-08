<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\AiSettings;
use FluxImporter\Ai\ProviderRegistry;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use PHPUnit\Framework\TestCase;

final class AiSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
        unset($GLOBALS['wp_test_environment_type']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_test_environment_type']);
    }

    /**
     * @param array<string, string> $ai
     * @return array<string, mixed>
     */
    private static function read(array $ai): array
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['ai' => $ai];

        return (new AiSettings(new SettingsStore(new SettingsSchema()), new ProviderRegistry()))->read();
    }

    public function test_no_provider_is_off(): void
    {
        self::assertSame(['available' => false, 'reason' => 'off'], self::read(['provider' => '', 'api_key' => 'k']));
        self::assertNull(AiSettings::warningFor('off'));
    }

    public function test_anthropic_defaults_to_emdash_s_model(): void
    {
        $read = self::read(['provider' => 'anthropic', 'api_key' => ' sk-ant ']);

        self::assertSame(
            ['available' => true, 'ready' => ['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'key' => 'sk-ant',
                'baseUrl' => 'https://api.anthropic.com/v1']],
            $read,
        );
    }

    public function test_openai_keeps_its_wordpress_default_and_a_stored_model_wins(): void
    {
        self::assertSame('gpt-4o-mini', self::read(['provider' => 'openai', 'api_key' => 'sk'])['ready']['model'] ?? null);
        self::assertSame(
            'gpt-4o',
            self::read(['provider' => 'openai', 'api_key' => 'sk', 'model' => 'gpt-4o'])['ready']['model'] ?? null,
        );
    }

    public function test_a_missing_key_or_bad_model_is_not_configured(): void
    {
        $noKey = self::read(['provider' => 'anthropic', 'api_key' => '  ']);
        $badModel = self::read(['provider' => 'anthropic', 'api_key' => 'k', 'model' => 'not a model']);

        self::assertSame(['available' => false, 'reason' => 'no_key', 'provider' => 'anthropic'], $noKey);
        self::assertSame('bad_model', $badModel['reason'] ?? null);
        self::assertSame('ai_not_configured', AiSettings::warningFor('no_key'));
        self::assertSame('ai_not_configured', AiSettings::warningFor('bad_model'));
    }

    public function test_a_plain_http_base_url_is_blocked_except_on_a_local_site(): void
    {
        $GLOBALS['wp_test_filters'][ProviderRegistry::FILTER] = static function (array $all): array {
            $all['anthropic']['base_url'] = 'http://localhost:9999/v1/';

            return $all;
        };

        $blocked = self::read(['provider' => 'anthropic', 'api_key' => 'k']);
        $GLOBALS['wp_test_environment_type'] = 'local';
        $local = self::read(['provider' => 'anthropic', 'api_key' => 'k']);

        self::assertSame('bad_base_url', $blocked['reason'] ?? null);
        self::assertSame('ai_url_blocked', AiSettings::warningFor('bad_base_url'));
        self::assertSame('http://localhost:9999/v1', $local['ready']['baseUrl'] ?? null);
    }

    public function test_a_base_url_with_a_query_or_user_is_refused(): void
    {
        self::assertNull(AiSettings::baseUrl('https://api.example.com/v1?x=1'));
        self::assertNull(AiSettings::baseUrl('https://user:pass@api.example.com/v1'));
        self::assertNull(AiSettings::baseUrl('ftp://api.example.com/v1'));
        self::assertSame('https://api.example.com/v1', AiSettings::baseUrl('https://api.example.com/v1/'));
    }
}
