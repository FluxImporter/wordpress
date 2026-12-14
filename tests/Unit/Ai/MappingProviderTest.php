<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\CoreAi;
use FluxImporter\Ai\MappingProvider;
use FluxImporter\Ai\SuggestReply;
use FluxImporter\Tests\Support\FakeAiResult;
use FluxImporter\Tests\Support\FakePromptBuilder;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_Error;

/**
 * The mapping-suggestion call through WordPress's AI Client (WordPress.org review, round 1): what the prompt asks, and
 * how each answer and failure reads. The plugin calls no provider of its own and keeps no key.
 */
final class MappingProviderTest extends TestCase
{
    private FakePromptBuilder $builder;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_http_calls'] = [];
        $this->builder = FakePromptBuilder::install(new FakePromptBuilder());
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_test_ai_prompt']);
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
     * @return array<string, mixed>
     */
    private function call(mixed $result): array
    {
        $this->builder->result = $result;

        return (new MappingProvider(new CoreAi()))->call(['provider' => 'wordpress', 'model' => ''], self::request());
    }

    public function test_the_prompt_goes_through_the_ai_client_with_the_schema(): void
    {
        $outcome = $this->call(FakeAiResult::json(['key' => null], 'model-x'));

        self::assertSame(["<import_data>\n{}\n</import_data>"], $this->builder->prompts);
        self::assertSame([SuggestReply::SYSTEM_PROMPT], $this->builder->args('using_system_instruction'));
        self::assertSame([MappingProvider::MAX_TOKENS], $this->builder->args('using_max_tokens'));
        self::assertSame([SuggestReply::schema()], $this->builder->args('as_json_response'));
        self::assertSame('generate_text_result', $this->builder->names()[3]);
        self::assertSame(24.2, $this->builder->timeout, 'the call waits as long as EmDash allows it');
        self::assertSame([], $GLOBALS['wp_test_filters']['wp_ai_client_default_request_timeout'] ?? [], 'and only it');
        self::assertSame([], $GLOBALS['wp_test_http_calls'], 'the plugin makes no request of its own');
        self::assertTrue($outcome['ok']);
        self::assertSame('model-x', $outcome['model']);
        self::assertSame(['input' => 10, 'output' => 5], $outcome['usage']);
        self::assertNull($outcome['value']->key);
    }

    public function test_a_refusal_and_a_cut_answer(): void
    {
        self::assertSame('ai_refused', $this->call(new FakeAiResult('{}', 'content_filter'))['code']);
        self::assertSame('ai_truncated', $this->call(new FakeAiResult('{"key":', 'length'))['code']);
    }

    public function test_an_answer_that_is_no_json_object_or_too_long_is_invalid_output(): void
    {
        self::assertSame('ai_invalid_output', $this->call(new FakeAiResult('Sure! Here it is.'))['code']);
        self::assertSame('ai_invalid_output', $this->call(new FakeAiResult('[1, 2]'))['code']);
        self::assertSame('ai_invalid_output', $this->call(new FakeAiResult(null))['code'], 'no text at all');
        $long = '{"x":"' . str_repeat('a', MappingProvider::RESPONSE_MAX_BYTES) . '"}';
        self::assertSame('ai_invalid_output', $this->call(new FakeAiResult($long))['code']);
    }

    public function test_an_error_is_a_code_and_its_words_are_dropped(): void
    {
        $cases = [
            'ai_auth_failed' => new WP_Error('prompt_client_error', 'Bad key sk-secret', ['status' => 401]),
            'ai_billing' => new WP_Error('prompt_client_error', 'Pay', ['status' => 402]),
            'ai_provider_rate_limited' => new WP_Error('prompt_client_error', 'Slow down', ['status' => 429]),
            'ai_provider_rejected' => new WP_Error('prompt_client_error', 'No', ['status' => 400]),
            'ai_provider_error' => new WP_Error('prompt_upstream_server_error', 'Down', ['status' => 503]),
            'ai_timeout' => new WP_Error('prompt_network_error', 'cURL error 28: Operation timed out', ['status' => 503]),
            'ai_not_configured' => new WP_Error('prompt_prevented', 'Prevented by a filter.', ['status' => 503]),
            'ai_truncated' => new WP_Error('prompt_token_limit_reached', 'Too long', ['status' => 400]),
        ];
        foreach ($cases as $code => $error) {
            $outcome = $this->call($error);

            self::assertSame(['ok' => false, 'code' => $code], $outcome, $error->get_error_message());
        }
        $noModel = new WP_Error('prompt_invalid_argument', 'No models found that support text_generation.', ['status' => 400]);
        self::assertSame('ai_not_configured', $this->call($noModel)['code'], 'no connected provider can answer it');
    }

    public function test_a_builder_that_throws_is_a_provider_error(): void
    {
        self::assertSame(['ok' => false, 'code' => 'ai_provider_error'], $this->call(new RuntimeException('boom')));
    }
}
