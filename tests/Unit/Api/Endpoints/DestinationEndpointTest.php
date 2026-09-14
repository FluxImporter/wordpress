<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\DestinationEndpoint;
use FluxImporter\Destination\DestinationFields;
use FluxImporter\Destination\DestinationRegistry;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

final class DestinationEndpointTest extends TestCase
{
    private DestinationEndpoint $endpoint;

    protected function setUp(): void
    {
        DestinationRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_post_types'] = [];
        $GLOBALS['wp_test_taxonomies'] = [];
        $this->endpoint = new DestinationEndpoint(DestinationRegistry::getInstance(), new DestinationFields());
    }

    public function test_list_route_returns_three_built_ins_sorted_by_priority_then_id(): void
    {
        $request = new WP_REST_Request('GET', '');
        $response = $this->endpoint->list($request);
        $rows = $response->get_data()['data'];

        self::assertCount(3, $rows);
        self::assertSame('post', $rows[0]['id']);
        self::assertSame('term', $rows[1]['id']);
        self::assertSame('user', $rows[2]['id']);
        // All built-ins at priority 100, so sort falls back to id ASC.
    }

    public function test_post_types_route_returns_seeded_data(): void
    {
        $GLOBALS['wp_test_post_types'] = [
            ['name' => 'post', 'label' => 'Posts', 'hierarchical' => false, 'public' => true],
            ['name' => 'page', 'label' => 'Pages', 'hierarchical' => true,  'public' => true],
            ['name' => 'private_secret', 'label' => 'Secret', 'hierarchical' => false, 'public' => false],
        ];

        $request = new WP_REST_Request('GET', '');
        $response = $this->endpoint->postTypes($request);
        $rows = $response->get_data()['data'];

        self::assertCount(2, $rows); // private one filtered out
        self::assertSame('post', $rows[0]['slug']);
        self::assertSame('Posts', $rows[0]['label']);
        self::assertFalse($rows[0]['hierarchical']);
    }

    public function test_taxonomies_route_returns_seeded_data(): void
    {
        $GLOBALS['wp_test_taxonomies'] = [
            ['name' => 'category', 'label' => 'Categories', 'hierarchical' => true,  'public' => true,  'object_type' => ['post']],
            ['name' => 'post_tag', 'label' => 'Tags',       'hierarchical' => false, 'public' => true,  'object_type' => ['post']],
        ];

        $request = new WP_REST_Request('GET', '');
        $response = $this->endpoint->taxonomies($request);
        $rows = $response->get_data()['data'];

        self::assertCount(2, $rows);
        self::assertSame('category', $rows[0]['slug']);
        self::assertTrue($rows[0]['hierarchical']);
        self::assertSame(['post'], $rows[0]['post_types']);
    }

    public function test_empty_post_types_returns_empty_array(): void
    {
        $GLOBALS['wp_test_post_types'] = [];
        $request = new WP_REST_Request('GET', '');
        $response = $this->endpoint->postTypes($request);
        self::assertSame([], $response->get_data()['data']);
    }

    public function test_empty_taxonomies_returns_empty_array(): void
    {
        $GLOBALS['wp_test_taxonomies'] = [];
        $request = new WP_REST_Request('GET', '');
        $response = $this->endpoint->taxonomies($request);
        self::assertSame([], $response->get_data()['data']);
    }

    public function test_register_wires_three_routes(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/destinations', $routes);
        self::assertContains('/destinations/post-types', $routes);
        self::assertContains('/destinations/taxonomies', $routes);
    }
}
