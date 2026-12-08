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
        return new AnthropicClient('https://api.anthropic.com/v1', 'sk-ant-secret', 'claude-opus-5-5');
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
        self::assertSame('2026-10-21', $call['args']['headers']['anthropic-version']);
        self::assertArrayNotHasKey('Authorization', $call['args']['headers']);
        $body = json_decode((string) $call['args']['body'], true);
        self::assertSame('claude-opus-5-5', $body['model']);
        self::assertSame(16000, $body['max_tokens']);
        self::assertSame(90, $call['args']['timeout']);
        self::assertSame('sys', $body['system']);
        self::assertSame([['role' => 'user', 'content' => 'usr']], $body['messages']);
    }

    public function test_a_shorter_deadline_caps_the_wait_and_never_lengthens_it(): void
    {
        $text = (string) json_encode(['content' => [['type' => 'text', 'text' => 'answer']]]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $text, 'status' => 200], ['body' => $text, 'status' => 200]];

        $this->client()->complete('sys', 'usr', 40);
        $this->client()->complete('sys', 'usr', 500);

        self::assertSame([40, 90], array_column(array_column($GLOBALS['wp_test_http_calls'], 'args'), 'timeout'));
    }

    public function test_no_sampling_parameter_is_sent(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['content' => [['type' => 'text', 'text' => 'answer']]]), 'status' => 200],
        ];

        $this->client()->complete('sys', 'usr');

        $body = json_decode((string) $GLOBALS['wp_test_http_calls'][0]['args']['body'], true);
        self::assertSame(['model', 'max_tokens', 'system', 'messages'], array_keys($body));
        foreach (['temperature', 'top_p', 'top_k'] as $sampling) {
            self::assertArrayNotHasKey($sampling, $body);
        }
    }

    public function test_the_answer_is_the_first_text_block_after_thinking(): void
    {
        $GLOBALS['wp_test_http_queue'] = [[
            'body' => json_encode([
                'stop_reason' => 'end_turn',
                'content' => [
                    ['type' => 'thinking', 'thinking' => 'Weighing the columns.', 'signature' => 'sig'],
                    ['type' => 'text', 'text' => '{"entity_type":"post"}'],
                    ['type' => 'text', 'text' => 'ignored'],
                ],
            ]),
            'status' => 200,
        ]];

        self::assertSame('{"entity_type":"post"}', $this->client()->complete('sys', 'usr'));
    }

    public function test_a_reply_without_text_or_a_refusal_is_a_clear_failure(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['stop_reason' => 'max_tokens', 'content' => [
                ['type' => 'thinking', 'thinking' => '...', 'signature' => 'sig'],
            ]]), 'status' => 200],
            ['body' => json_encode(['stop_reason' => 'refusal', 'content' => [
                ['type' => 'text', 'text' => 'I can\'t help with that.'],
            ]]), 'status' => 200],
        ];
        $messages = [];
        foreach ([1, 2] as $attempt) {
            try {
                $this->client()->complete('sys', 'usr');
                self::fail("attempt {$attempt}: expected AiRequestException");
            } catch (AiRequestException $e) {
                $messages[] = $e->getMessage();
            }
        }

        self::assertSame(['The AI provider returned no text.', 'The AI provider declined to answer.'], $messages);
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
