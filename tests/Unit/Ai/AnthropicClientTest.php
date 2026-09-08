<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\AnthropicClient;
use FluxImporter\Ai\Exceptions\AiRequestException;
use PHPUnit\Framework\TestCase;

final class AnthropicClientTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_http_calls'] = [];
        $GLOBALS['wp_test_http_queue'] = [];
    }

    private function client(): AnthropicClient
    {
        return new AnthropicClient('https://api.anthropic.com/v1', 'sk-ant-secret', 'claude-haiku-4-5-20251001');
    }

    public function test_complete_posts_a_message_and_returns_the_text(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['content' => [['type' => 'text', 'text' => 'answer']]]), 'status' => 200],
        ];

        self::assertSame('answer', $this->client()->complete('sys', 'usr'));

        $call = $GLOBALS['wp_test_http_calls'][0];
        self::assertSame('https://api.anthropic.com/v1/messages', $call['url']);
        self::assertSame('POST', $call['args']['method']);
        self::assertSame('sk-ant-secret', $call['args']['headers']['x-api-key']);
        self::assertSame('2023-06-01', $call['args']['headers']['anthropic-version']);
        self::assertArrayNotHasKey('Authorization', $call['args']['headers']);
        $body = json_decode((string) $call['args']['body'], true);
        self::assertSame('claude-haiku-4-5-20251001', $body['model']);
        self::assertSame(2048, $body['max_tokens']);
        self::assertSame('sys', $body['system']);
        self::assertSame([['role' => 'user', 'content' => 'usr']], $body['messages']);
    }

    public function test_a_rejected_key_is_redacted(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key sk-ant-secret']]), 'status' => 401],
        ];

        try {
            $this->client()->complete('s', 'u');
            self::fail('expected AiRequestException');
        } catch (AiRequestException $e) {
            self::assertStringContainsString('401', $e->getMessage());
            self::assertStringContainsString('invalid x-api-key ***', $e->getMessage());
        }
    }

    public function test_list_models(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['data' => [['id' => 'claude-opus-5'], ['id' => 'claude-sonnet-5']]]), 'status' => 200],
        ];

        self::assertSame(['claude-opus-5', 'claude-sonnet-5'], $this->client()->listModels());
        self::assertSame('https://api.anthropic.com/v1/models', $GLOBALS['wp_test_http_calls'][0]['url']);
    }
}
