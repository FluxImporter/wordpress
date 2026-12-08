<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\ProviderRegistry;
use PHPUnit\Framework\TestCase;

final class ProviderRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_built_in_providers(): void
    {
        $all = (new ProviderRegistry())->all();

        self::assertSame(['openai', 'anthropic'], array_keys($all));
        self::assertSame('https://api.openai.com/v1', $all['openai']['base_url']);
        self::assertSame('gpt-4o-mini', $all['openai']['default_model']);
        self::assertSame(['gpt-4o-mini', 'gpt-4o'], $all['openai']['models']);
        self::assertSame('https://api.anthropic.com/v1', $all['anthropic']['base_url']);
        // EmDash's default model (plugin/ai/settings.ts DEFAULT_MODEL), parity slice 13.
        self::assertSame('claude-opus-5-5', $all['anthropic']['default_model']);
        self::assertSame(
            ['claude-opus-5-5', 'claude-haiku-4-5-20251001', 'claude-sonnet-5', 'claude-opus-5'],
            $all['anthropic']['models'],
        );
    }

    public function test_has_and_get(): void
    {
        $registry = new ProviderRegistry();

        self::assertTrue($registry->has('anthropic'));
        self::assertFalse($registry->has('gemini'));
        self::assertSame('Anthropic', $registry->get('anthropic')['label']);

        $this->expectException(\InvalidArgumentException::class);
        $registry->get('gemini');
    }

    public function test_describe_omits_base_urls(): void
    {
        $rows = (new ProviderRegistry())->describe();

        self::assertCount(2, $rows);
        self::assertSame(['id', 'label', 'default_model', 'models'], array_keys($rows[0]));
        self::assertSame('openai', $rows[0]['id']);
    }

    public function test_filter_can_change_a_provider(): void
    {
        add_filter(ProviderRegistry::FILTER, static function (array $providers): array {
            $providers['openai']['base_url'] = 'https://proxy.example/v1';
            $providers['openai']['models'][] = 'gpt-5-mini';
            return $providers;
        });

        $openai = (new ProviderRegistry())->get('openai');

        self::assertSame('https://proxy.example/v1', $openai['base_url']);
        self::assertContains('gpt-5-mini', $openai['models']);
    }
}
