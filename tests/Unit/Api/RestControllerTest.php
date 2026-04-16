<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Api\RestController;
use FluxImporter\Core\Container;
use PHPUnit\Framework\TestCase;

final class RestControllerTest extends TestCase
{
    public function test_register_endpoints_resolves_each_from_container_and_calls_register(): void
    {
        $GLOBALS['wp_test_calls'] = [];

        $endpoint = new class extends BaseEndpoint {
            public int $registerCalls = 0;

            public function register(): void
            {
                $this->registerCalls++;
            }
        };

        $container = new Container();
        $container->set(get_class($endpoint), static fn () => $endpoint);

        $controller = new RestController($container, [get_class($endpoint)]);
        $controller->registerEndpoints();

        self::assertSame(1, $endpoint->registerCalls);
    }

    public function test_register_endpoints_with_empty_list_is_noop(): void
    {
        $GLOBALS['wp_test_calls'] = [];

        (new RestController(new Container(), []))->registerEndpoints();

        self::assertArrayNotHasKey('register_rest_route', $GLOBALS['wp_test_calls']);
    }
}
