<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\AnthropicAuth;
use FluxImporter\Ai\AnthropicClient;
use FluxImporter\Ai\MappingProvider;
use FluxImporter\Ai\SuggestReply;
use PHPUnit\Framework\TestCase;

/**
 * Ruling 63: Test connection, Detect with AI and mapping suggestions authenticate to Anthropic alike.
 */
final class AnthropicAuthTest extends TestCase
{
    private const KEY = 'sk-ant-shared-key';

    protected function setUp(): void
    {
        $GLOBALS['wp_test_http_calls'] = [];
        $GLOBALS['wp_test_http_queue'] = [];
    }

    public function test_the_scheme_is_x_api_key_and_one_version(): void
    {
        self::assertSame(['x-api-key' => self::KEY, 'anthropic-version' => '2026-10-21'], AnthropicAuth::headers(self::KEY));
    }

    public function test_all_three_calls_send_identical_auth_and_version_headers(): void
    {
        $text = (string) json_encode(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => '{}']]]);
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => (string) json_encode(['data' => []]), 'status' => 200],
            ['body' => $text, 'status' => 200],
            ['body' => $text, 'status' => 200],
        ];
        $client = new AnthropicClient('https://api.anthropic.com/v1', self::KEY, 'claude-opus-5-5');

        $client->listModels();
        $client->complete('sys', 'usr');
        (new MappingProvider())->call(
            ['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'key' => self::KEY,
                'baseUrl' => 'https://api.anthropic.com/v1'],
            ['system' => SuggestReply::SYSTEM_PROMPT, 'user' => '', 'schema' => SuggestReply::schema(),
                'timeoutMs' => 20000],
        );

        $calls = $GLOBALS['wp_test_http_calls'];
        self::assertCount(3, $calls);
        foreach ($calls as $i => $call) {
            $headers = array_change_key_case($call['args']['headers']);
            self::assertSame(self::KEY, $headers['x-api-key'] ?? null, "call {$i}");
            self::assertSame('2026-10-21', $headers['anthropic-version'] ?? null, "call {$i}");
            self::assertArrayNotHasKey('authorization', $headers, "call {$i}");
            self::assertStringNotContainsString(self::KEY, (string) ($call['args']['body'] ?? ''), "call {$i}");
            self::assertStringNotContainsString(self::KEY, $call['url'], "call {$i}");
        }
    }
}
