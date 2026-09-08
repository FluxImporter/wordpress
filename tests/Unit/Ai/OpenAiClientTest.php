<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\Exceptions\AiRequestException;
use FluxImporter\Ai\OpenAiClient;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class OpenAiClientTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_http_calls'] = [];
        $GLOBALS['wp_test_http_queue'] = [];
    }

    private function client(): OpenAiClient
    {
        return new OpenAiClient('https://api.openai.com/v1', 'sk-test-secret', 'gpt-4o-mini');
    }

    public function test_complete_posts_a_chat_completion_and_returns_the_text(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['choices' => [['message' => ['content' => '{"ok":true}']]]]), 'status' => 200],
        ];

        $text = $this->client()->complete('You are a mapper.', 'Map these.');

        self::assertSame('{"ok":true}', $text);
        $call = $GLOBALS['wp_test_http_calls'][0];
        self::assertSame('https://api.openai.com/v1/chat/completions', $call['url']);
        self::assertSame('POST', $call['args']['method']);
        self::assertSame(60, $call['args']['timeout']);
        self::assertSame('Bearer sk-test-secret', $call['args']['headers']['Authorization']);
        self::assertSame('application/json', $call['args']['headers']['Content-Type']);
        $body = json_decode((string) $call['args']['body'], true);
        self::assertSame('gpt-4o-mini', $body['model']);
        self::assertSame(2048, $body['max_tokens']);
        self::assertSame(
            [['role' => 'system', 'content' => 'You are a mapper.'], ['role' => 'user', 'content' => 'Map these.']],
            $body['messages'],
        );
    }

    public function test_a_rejected_key_surfaces_the_provider_message_with_the_key_redacted(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['error' => ['message' => 'Incorrect API key provided: sk-test-secret']]), 'status' => 401],
        ];

        try {
            $this->client()->complete('s', 'u');
            self::fail('expected AiRequestException');
        } catch (AiRequestException $e) {
            self::assertStringContainsString('401', $e->getMessage());
            self::assertStringContainsString('Incorrect API key provided: ***', $e->getMessage());
            self::assertStringNotContainsString('sk-test-secret', $e->getMessage());
        }
    }

    public function test_a_url_encoded_echo_of_the_key_is_redacted(): void
    {
        $key = 'sk-te+st/secret';
        $encoded = rawurlencode($key);
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['error' => ['message' => 'Incorrect API key provided: ' . $encoded]]), 'status' => 401],
        ];
        $client = new OpenAiClient('https://api.openai.com/v1', $key, 'gpt-4o-mini');

        try {
            $client->complete('s', 'u');
            self::fail('expected AiRequestException');
        } catch (AiRequestException $e) {
            self::assertStringContainsString('Incorrect API key provided: ***', $e->getMessage());
            self::assertStringNotContainsString($key, $e->getMessage());
            self::assertStringNotContainsString($encoded, $e->getMessage());
        }
    }

    public function test_a_re_cased_echo_of_the_key_is_redacted(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['error' => ['message' => 'Incorrect API key provided: SK-TEST-SECRET']]), 'status' => 401],
        ];

        try {
            $this->client()->complete('s', 'u');
            self::fail('expected AiRequestException');
        } catch (AiRequestException $e) {
            self::assertStringContainsString('Incorrect API key provided: ***', $e->getMessage());
            self::assertStringNotContainsString('SK-TEST-SECRET', $e->getMessage());
        }
    }

    public function test_a_key_that_is_a_prefix_of_its_own_encoding_is_fully_redacted(): void
    {
        $key = 'abc%';
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['error' => ['message' => 'Incorrect API key provided: abc%25']]), 'status' => 401],
        ];
        $client = new OpenAiClient('https://api.openai.com/v1', $key, 'gpt-4o-mini');

        try {
            $client->complete('s', 'u');
            self::fail('expected AiRequestException');
        } catch (AiRequestException $e) {
            self::assertStringContainsString('***', $e->getMessage());
            self::assertStringNotContainsString('***25', $e->getMessage());
            self::assertStringNotContainsString('abc%', $e->getMessage());
        }
    }

    public function test_a_network_failure_is_a_request_exception(): void
    {
        $GLOBALS['wp_test_http_queue'] = [new WP_Error('http_request_failed', 'cURL error 28: timed out')];

        $this->expectException(AiRequestException::class);
        $this->expectExceptionMessage('Could not reach the AI provider: cURL error 28: timed out');
        $this->client()->complete('s', 'u');
    }

    public function test_a_non_json_body_is_a_request_exception(): void
    {
        $GLOBALS['wp_test_http_queue'] = [['body' => '<html>bad gateway</html>', 'status' => 200]];

        $this->expectException(AiRequestException::class);
        $this->client()->complete('s', 'u');
    }

    public function test_a_response_without_content_is_a_request_exception(): void
    {
        $GLOBALS['wp_test_http_queue'] = [['body' => json_encode(['choices' => []]), 'status' => 200]];

        $this->expectException(AiRequestException::class);
        $this->expectExceptionMessage('no message content');
        $this->client()->complete('s', 'u');
    }

    public function test_list_models_gets_the_ids(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['data' => [['id' => 'gpt-4o'], ['id' => 'gpt-4o-mini'], ['name' => 'x']]]), 'status' => 200],
        ];

        self::assertSame(['gpt-4o', 'gpt-4o-mini'], $this->client()->listModels());
        $call = $GLOBALS['wp_test_http_calls'][0];
        self::assertSame('https://api.openai.com/v1/models', $call['url']);
        self::assertSame('GET', $call['args']['method']);
        self::assertArrayNotHasKey('body', $call['args']);
    }

    public function test_model_is_exposed(): void
    {
        self::assertSame('gpt-4o-mini', $this->client()->model());
    }
}
