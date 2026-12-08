<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\MappingProvider;
use FluxImporter\Ai\SuggestReply;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class MappingProviderTest extends TestCase
{
    private const KEY = 'sk-test-secret-key';

    protected function setUp(): void
    {
        $GLOBALS['wp_test_http_calls'] = [];
        $GLOBALS['wp_test_http_queue'] = [];
    }

    /**
     * @return array{system: string, user: string, schema: array<string, mixed>, timeoutMs: int}
     */
    private static function request(): array
    {
        return [
            'system' => SuggestReply::SYSTEM_PROMPT,
            'user' => "<import_data>\n{}\n</import_data>",
            'schema' => SuggestReply::schema(),
            'timeoutMs' => 24200,
        ];
    }

    /**
     * @return array{provider: string, model: string, key: string, baseUrl: string}
     */
    private static function anthropic(string $model = 'claude-opus-5-5'): array
    {
        return ['provider' => 'anthropic', 'model' => $model, 'key' => self::KEY, 'baseUrl' => 'https://api.anthropic.com/v1'];
    }

    private static function message(string $text, string $stop = 'end_turn'): string
    {
        return (string) json_encode([
            'type' => 'message', 'model' => 'claude-opus-5-5', 'stop_reason' => $stop,
            'content' => [['type' => 'text', 'text' => $text]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 4],
        ]);
    }

    public function test_anthropic_gets_emdash_s_body_with_the_shared_auth(): void
    {
        $GLOBALS['wp_test_http_queue'] = [['body' => self::message('{"key":null}'), 'status' => 200]];

        $outcome = (new MappingProvider())->call(self::anthropic(), self::request());

        $call = $GLOBALS['wp_test_http_calls'][0];
        self::assertSame('https://api.anthropic.com/v1/messages', $call['url']);
        self::assertSame('POST', $call['args']['method']);
        self::assertSame(self::KEY, $call['args']['headers']['x-api-key']);
        self::assertArrayNotHasKey('Authorization', $call['args']['headers']);
        self::assertSame('2026-10-21', $call['args']['headers']['anthropic-version']);
        self::assertSame('server-side-fallback-2026-07-01', $call['args']['headers']['anthropic-beta']);
        self::assertSame(24.2, $call['args']['timeout']);
        self::assertSame(0, $call['args']['redirection']);
        $body = json_decode((string) $call['args']['body'], true);
        self::assertSame(16000, $body['max_tokens']);
        self::assertSame('low', $body['output_config']['effort']);
        self::assertSame('default', $body['fallbacks']);
        self::assertStringNotContainsString(self::KEY, (string) $call['args']['body']);
        self::assertTrue($outcome['ok']);
        self::assertSame(['input' => 10, 'output' => 4], $outcome['usage'] ?? null);
    }

    public function test_another_anthropic_model_gets_no_effort_or_fallback(): void
    {
        $GLOBALS['wp_test_http_queue'] = [['body' => self::message('{}'), 'status' => 200]];

        (new MappingProvider())->call(self::anthropic('claude-other'), self::request());

        $call = $GLOBALS['wp_test_http_calls'][0];
        self::assertArrayNotHasKey('anthropic-beta', $call['args']['headers']);
        $body = json_decode((string) $call['args']['body'], true);
        self::assertArrayNotHasKey('effort', $body['output_config']);
        self::assertArrayNotHasKey('fallbacks', $body);
    }

    public function test_openai_gets_chat_completions_with_a_strict_schema(): void
    {
        $answer = json_encode(['choices' => [['message' => ['content' => '{"a":1}'], 'finish_reason' => 'stop']]]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $answer, 'status' => 200]];

        $outcome = (new MappingProvider())->call(
            ['provider' => 'openai', 'model' => 'gpt-4o-mini', 'key' => self::KEY, 'baseUrl' => 'https://api.openai.com/v1'],
            self::request(),
        );

        $call = $GLOBALS['wp_test_http_calls'][0];
        self::assertSame('https://api.openai.com/v1/chat/completions', $call['url']);
        self::assertSame('Bearer ' . self::KEY, $call['args']['headers']['Authorization']);
        $body = json_decode((string) $call['args']['body'], true);
        self::assertSame(['name' => 'fluximporter_mapping', 'strict' => true, 'schema' => SuggestReply::schema()], $body['response_format']['json_schema']);
        self::assertSame(16000, $body['max_completion_tokens']);
        self::assertSame('system', $body['messages'][0]['role']);
        self::assertTrue($outcome['ok']);
        self::assertSame('gpt-4o-mini', $outcome['model']);
    }

    public function test_a_refused_key_is_a_code_and_the_answer_s_words_are_dropped(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['error' => ['message' => 'invalid x-api-key ' . self::KEY]]), 'status' => 401],
        ];

        $outcome = (new MappingProvider())->call(self::anthropic(), self::request());

        self::assertSame(['ok' => false, 'code' => 'ai_auth_failed', 'status' => 401], $outcome);
    }

    public function test_a_timeout_and_a_lost_connection(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 24200 milliseconds'),
            new WP_Error('http_request_failed', 'cURL error 7: Failed to connect to ' . self::KEY),
        ];
        $provider = new MappingProvider();

        self::assertSame(['ok' => false, 'code' => 'ai_timeout'], $provider->call(self::anthropic(), self::request()));
        self::assertSame(['ok' => false, 'code' => 'ai_provider_error'], $provider->call(self::anthropic(), self::request()));
    }

    public function test_an_answer_over_256_kib_or_not_json_is_invalid_output(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => str_repeat(' ', MappingProvider::RESPONSE_MAX_BYTES) . self::message('{}'), 'status' => 200],
            ['body' => 'Service unavailable', 'status' => 200],
        ];
        $provider = new MappingProvider();

        self::assertSame('ai_invalid_output', $provider->call(self::anthropic(), self::request())['code'] ?? null);
        self::assertSame('ai_invalid_output', $provider->call(self::anthropic(), self::request())['code'] ?? null);
    }

    public function test_a_refusal_and_a_cut_answer(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => self::message('{}', 'refusal'), 'status' => 200],
            ['body' => self::message('{"key":', 'max_tokens'), 'status' => 200],
        ];
        $provider = new MappingProvider();

        self::assertSame('ai_refused', $provider->call(self::anthropic(), self::request())['code'] ?? null);
        self::assertSame('ai_truncated', $provider->call(self::anthropic(), self::request())['code'] ?? null);
    }
}
