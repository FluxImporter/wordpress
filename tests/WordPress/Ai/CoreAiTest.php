<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Ai;

use FluxImporter\Ai\CoreAi;
use FluxImporter\Ai\CoreAiClient;
use FluxImporter\Ai\Exceptions\AiRequestException;
use FluxImporter\Ai\MappingProvider;
use FluxImporter\Ai\SuggestReply;
use FluxImporter\Tests\Support\StubAiProvider;
use FluxImporter\Tests\WordPress\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The AI through WordPress's own AI Client (WordPress.org review, round 1), on a real WordPress: below 7.0 there is no
 * AI Client and the AI features are off with a short note; from 7.0 they use the provider connected under Settings →
 * Connectors, and with none connected they say so. The plugin makes no AI request of its own and keeps no key. The
 * suite runs on WordPress 7.2 and on 6.5, so each run checks its side.
 */
final class CoreAiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        remove_filter('wp_supports_ai', '__return_false');
        if (self::atLeast70()) {
            StubAiProvider::reset();
        }
        wp_set_current_user(0);
        parent::tearDown();
    }

    private static function atLeast70(): bool
    {
        return version_compare((string) get_bloginfo('version'), '7.0', '>=');
    }

    /**
     * @param array<string, mixed> $body
     */
    private function call(string $method, string $route, array $body = []): WP_REST_Response
    {
        $request = new WP_REST_Request($method, '/flux-importer/v1' . $route);
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_ensure_response(rest_do_request($request));
    }

    public function test_the_ai_client_is_there_from_wordpress_7_0_only(): void
    {
        self::assertSame(self::atLeast70(), CoreAi::present());
        $status = (new CoreAi())->status();
        self::assertFalse($status['available'], 'no provider is connected in the test site');
        self::assertSame(self::atLeast70() ? CoreAi::NO_PROVIDER : CoreAi::UNSUPPORTED, $status['reason']);
        self::assertSame(CoreAi::MESSAGES[$status['reason']], $status['message']);
    }

    public function test_a_site_that_turns_ai_off_has_none(): void
    {
        if (! self::atLeast70()) {
            self::markTestSkipped('WordPress 7.0 or later has the AI Client to turn off.');
        }
        add_filter('wp_supports_ai', '__return_false');

        self::assertSame(CoreAi::OFF, (new CoreAi())->unavailable());
    }

    public function test_the_status_route_says_why_the_ai_is_off(): void
    {
        $response = $this->call('GET', '/ai/status');

        self::assertSame(200, $response->get_status());
        $data = $response->get_data()['data'];
        self::assertFalse($data['available']);
        self::assertSame(self::atLeast70() ? 'no_provider' : 'unsupported', $data['reason']);
    }

    public function test_without_the_ai_the_routes_send_nothing_and_say_so(): void
    {
        $sent = [];
        $spy = static function ($pre, array $args, string $url) use (&$sent) {
            $sent[] = $url;
            return $pre;
        };
        add_filter('pre_http_request', $spy, 10, 3);
        try {
            $suggest = $this->call('POST', '/ai/suggest-mappings', [
                'target' => ['entity' => 'post', 'postType' => 'post'],
                'sample' => ['format' => 'csv', 'keys' => ['sku', 'name'], 'records' => [['sku' => 'a', 'name' => 'A']]],
            ]);
            $detect = $this->call('POST', '/ai/detect-setup', ['sample_records' => [['sku' => 'a']]]);
        } finally {
            remove_filter('pre_http_request', $spy, 10);
        }

        self::assertSame(200, $suggest->get_status());
        self::assertSame('fallback', $suggest->get_data()['data']['method']);
        self::assertSame(['available' => false], $suggest->get_data()['data']['ai']);
        self::assertSame(409, $detect->get_status());
        self::assertSame('ai_not_configured', $detect->get_data()['code']);
        self::assertSame([], $sent, 'no request leaves the site');
    }

    public function test_the_retired_provider_routes_are_gone(): void
    {
        $routes = rest_get_server()->get_routes();

        self::assertArrayNotHasKey('/flux-importer/v1/ai/providers', $routes);
        self::assertArrayNotHasKey('/flux-importer/v1/settings/ai/test', $routes);
    }

    public function test_the_prompt_reaches_the_ai_client_with_the_methods_it_has(): void
    {
        if (! self::atLeast70()) {
            self::markTestSkipped('WordPress 7.0 or later has the AI Client.');
        }
        $ai = new CoreAi();

        // With no provider connected, the real builder takes every option and stops at choosing a model: a name it
        // doesn't know would fail earlier, as a builder error.
        $outcome = (new MappingProvider($ai))->call(['provider' => 'wordpress', 'model' => ''], [
            'system' => SuggestReply::SYSTEM_PROMPT,
            'user' => "<import_data>\n{}\n</import_data>",
            'schema' => SuggestReply::schema(),
            'timeoutMs' => 20000,
        ]);
        self::assertSame(['ok' => false, 'code' => 'ai_not_configured'], $outcome);

        try {
            (new CoreAiClient($ai))->complete('Answer in JSON.', 'Hello', 10);
            self::fail('No provider is connected');
        } catch (AiRequestException $e) {
            self::assertSame(CoreAi::MESSAGES[CoreAi::NO_PROVIDER], $e->getMessage());
        }
    }

    /**
     * Connects the stub provider (tests/Support): it answers on this machine through core's real builder.
     */
    private function connect(): void
    {
        if (! self::atLeast70()) {
            self::markTestSkipped('WordPress 7.0 or later has the AI Client.');
        }
        StubAiProvider::register();
        StubAiProvider::$configured = true;
    }

    public function test_with_a_provider_connected_the_ai_is_available(): void
    {
        $this->connect();

        $status = (new CoreAi())->status();
        self::assertTrue($status['available']);
        self::assertNull($status['reason']);
        self::assertTrue($this->call('GET', '/ai/status')->get_data()['data']['available']);
    }

    public function test_a_suggestion_goes_through_the_connected_provider(): void
    {
        $this->connect();
        $item = static fn (string $field, ?string $from): array => [
            'field' => $field,
            'from' => $from,
            'confidence' => 'high',
            'rationale' => 'The column names this field.',
            'dateFormat' => null,
            'decimalComma' => null,
            'portableTextFormat' => null,
        ];
        StubAiProvider::$answer = static fn (): string => (string) wp_json_encode([
            'key' => 'sku',
            'slug' => null,
            'fields' => [$item('post_title', 'name'), $item('meta:invented', 'name')],
        ]);
        $sent = [];
        $spy = static function ($pre, array $args, string $url) use (&$sent) {
            $sent[] = $url;
            return $pre;
        };
        add_filter('pre_http_request', $spy, 10, 3);
        try {
            $response = $this->call('POST', '/ai/suggest-mappings', [
                'target' => ['entity' => 'post', 'postType' => 'post'],
                'sample' => ['format' => 'csv', 'keys' => ['sku', 'name'], 'records' => [['sku' => 'a', 'name' => 'A']]],
            ]);
        } finally {
            remove_filter('pre_http_request', $spy, 10);
        }

        self::assertSame(200, $response->get_status());
        $data = json_decode((string) wp_json_encode($response->get_data()['data']), true);
        self::assertSame('ai', $data['method'], (string) wp_json_encode($data));
        self::assertSame(['available' => true, 'provider' => 'wordpress', 'model' => StubAiProvider::MODEL], $data['ai']);
        self::assertSame('name', $data['template']['fields']['post_title']['from'] ?? null);
        self::assertSame([], $sent, 'the plugin makes no HTTP request of its own');

        self::assertCount(1, StubAiProvider::$requests);
        $request = StubAiProvider::$requests[0];
        self::assertSame(SuggestReply::SYSTEM_PROMPT, $request['system']);
        self::assertStringStartsWith("<import_data>\n", $request['user']);
        self::assertSame(SuggestReply::schema(), $request['schema']);
        self::assertSame('application/json', $request['mime']);
        self::assertSame(MappingProvider::MAX_TOKENS, $request['maxTokens']);
    }

    public function test_a_cut_off_answer_is_reported_as_truncated(): void
    {
        $this->connect();
        StubAiProvider::$answer = static fn (): array => ['{"key":', 'length'];

        $outcome = (new MappingProvider(new CoreAi()))->call(['provider' => 'wordpress', 'model' => ''], [
            'system' => SuggestReply::SYSTEM_PROMPT,
            'user' => "<import_data>\n{}\n</import_data>",
            'schema' => SuggestReply::schema(),
            'timeoutMs' => 20000,
        ]);

        self::assertFalse($outcome['ok']);
        self::assertSame('ai_truncated', $outcome['code']);
    }

    public function test_detect_setup_asks_the_connected_provider(): void
    {
        $this->connect();
        StubAiProvider::$answer = static fn (): string => 'not json at all';

        $response = $this->call('POST', '/ai/detect-setup', ['sample_records' => [['sku' => 'a']]]);

        self::assertNotEmpty(StubAiProvider::$requests);
        self::assertStringContainsString('sku', StubAiProvider::$requests[0]['user']);
        self::assertNotSame(409, $response->get_status(), (string) wp_json_encode($response->get_data()));
    }
}
