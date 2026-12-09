<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api;

use FluxImporter\Api\BaseEndpoint;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Response;

final class BaseEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_current_user_can'] = true;
    }

    private function makeSubject(): BaseEndpoint
    {
        return new class extends BaseEndpoint {
            public function register(): void
            {
                $this->registerRoute('things', ['callback' => fn () => null]);
            }

            public function callSuccess(mixed $data, int $status = 200): WP_REST_Response
            {
                return $this->success($data, $status);
            }

            public function callError(string $code, string $message, int $status = 400): WP_Error
            {
                return $this->error($code, $message, $status);
            }

            public function callCheck(): bool
            {
                return $this->checkPermission();
            }
        };
    }

    public function test_success_wraps_data_in_envelope(): void
    {
        $res = $this->makeSubject()->callSuccess(['a' => 1]);

        self::assertSame(200, $res->get_status());
        self::assertSame(['success' => true, 'data' => ['a' => 1]], $res->get_data());
    }

    public function test_error_returns_wp_error_with_status(): void
    {
        $err = $this->makeSubject()->callError('bad', 'Oops', 422);

        self::assertSame('bad', $err->get_error_code());
        self::assertSame('Oops', $err->get_error_message());
        self::assertSame(['status' => 422], $err->get_error_data('bad'));
    }

    public function test_register_route_prefixes_namespace(): void
    {
        $this->makeSubject()->register();

        $calls = $GLOBALS['wp_test_calls']['register_rest_route'];
        self::assertCount(1, $calls);
        self::assertSame('flux-importer/v1', $calls[0]['namespace']);
        self::assertSame('/things', $calls[0]['route']);
        self::assertArrayHasKey('permission_callback', $calls[0]['args']);
    }

    public function test_check_permission_is_manage_options_alone(): void
    {
        $GLOBALS['wp_test_current_user_can'] = true;
        self::assertTrue($this->makeSubject()->callCheck());

        // Task 24d: the removed filter neither widens nor narrows it.
        $GLOBALS['wp_test_filters']['flux-importer/user/can-manage-options'] = static fn (bool $can): bool => false;
        self::assertTrue($this->makeSubject()->callCheck());

        $GLOBALS['wp_test_current_user_can'] = false;
        $GLOBALS['wp_test_filters']['flux-importer/user/can-manage-options'] = static fn (bool $can): bool => true;
        self::assertFalse($this->makeSubject()->callCheck());
    }
}
