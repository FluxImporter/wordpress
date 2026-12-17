<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Agent\AgentTools;
use FluxImporter\Api\Endpoints\AgentEndpoint;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;

/**
 * `POST flux-importer/v1/agent/<tool>` (parity slice 14, spec D3).
 */
final class AgentEndpointTest extends TestCase
{
    public function test_with_agent_access_off_every_tool_is_refused(): void
    {
        $answer = self::endpoint(false)->handle(self::request('list_templates', ''));

        self::assertInstanceOf(WP_Error::class, $answer);
        self::assertSame('agent_access_off', $answer->get_error_code());
        self::assertSame(403, $answer->get_error_data()['status']);
        self::assertSame(AgentEndpoint::OFF_MESSAGE, $answer->get_error_message());
    }

    public function test_an_unknown_tool_is_not_found(): void
    {
        $answer = self::endpoint()->handle(self::request('drop_tables', '{}'));

        self::assertInstanceOf(WP_Error::class, $answer);
        self::assertSame('unknown_tool', $answer->get_error_code());
    }

    public function test_a_body_over_two_mebibytes_is_too_large(): void
    {
        $answer = self::endpoint()->handle(self::request('dry_run', str_repeat(' ', AgentTools::REQUEST_MAX_BYTES + 1)));

        self::assertInstanceOf(WP_Error::class, $answer);
        self::assertSame('too_large', $answer->get_error_code());
        self::assertSame(413, $answer->get_error_data()['status']);
    }

    public function test_a_body_that_is_not_json_is_refused(): void
    {
        $answer = self::endpoint()->handle(self::request('list_templates', '{nope'));

        self::assertInstanceOf(WP_Error::class, $answer);
        self::assertSame('invalid_input', $answer->get_error_code());
    }

    public function test_a_refusal_keeps_its_status(): void
    {
        $GLOBALS['wp_test_current_user_can'] = false;
        $answer = self::endpoint()->handle(self::request('list_templates', ''));

        self::assertInstanceOf(WP_Error::class, $answer);
        self::assertSame('forbidden', $answer->get_error_code());
        self::assertSame(403, $answer->get_error_data()['status']);
    }

    private static function endpoint(bool $on = true): AgentEndpoint
    {
        // Tools that refuse before they read anything, so they need no repositories.
        return new AgentEndpoint(
            static fn (): AgentTools => (new \ReflectionClass(AgentTools::class))->newInstanceWithoutConstructor(),
            static fn (): bool => $on,
        );
    }

    /**
     * @return WP_REST_Request<array<string, mixed>>
     */
    private static function request(string $tool, string $body): WP_REST_Request
    {
        $request = new WP_REST_Request('POST', '/flux-importer/v1/agent/' . $tool);
        $request->set_url_params(['tool' => $tool]);
        $request->set_body($body);

        return $request;
    }
}
