<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\TransformsEndpoint;
use FluxImporter\Importer\MappingTransforms;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WP_REST_Response;

final class TransformsEndpointTest extends TestCase
{
    private TransformsEndpoint $endpoint;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_filters'] = [];
        $this->endpoint = new TransformsEndpoint(new MappingTransforms());
    }

    public function test_register_registers_transforms_route(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/transforms', $routes);
    }

    public function test_handle_returns_seven_default_transforms(): void
    {
        $resp = $this->endpoint->handle(new WP_REST_Request('GET', ''));
        self::assertInstanceOf(WP_REST_Response::class, $resp);
        $data = $resp->get_data()['data'];
        self::assertIsArray($data);
        self::assertContains('trim', $data);
        self::assertContains('lowercase', $data);
        self::assertContains('uppercase', $data);
        self::assertContains('strip_tags', $data);
        self::assertContains('absint', $data);
        self::assertContains('intval', $data);
        self::assertContains('to_bool', $data);
        self::assertCount(7, $data);
    }

    public function test_handle_reflects_filter_added_transform(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/mapping_transforms'] = static function (array $defaults): array {
            $defaults['reverse'] = static fn (mixed $v): mixed => is_string($v) ? strrev((string) $v) : $v;

            return $defaults;
        };
        $endpoint = new TransformsEndpoint(new MappingTransforms());
        $data = $endpoint->handle(new WP_REST_Request('GET', ''))->get_data()['data'];
        self::assertContains('reverse', $data);
    }
}
