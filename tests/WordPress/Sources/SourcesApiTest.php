<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Sources;

use FluxImporter\Tests\Support\LocalHttpServer;
use FluxImporter\Tests\WordPress\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/sources` and `credentials` on a real WordPress (spec U1, U3, U6, U23, U24): saving, listing,
 * fetching in steps, and importing what was fetched. wp-env is a `local` environment, so the local feed is allowed.
 */
final class SourcesApiTest extends TestCase
{
    private const CSV = "sku,name\nA-1,Lamp\nA-2,Clock\n";

    private ?LocalHttpServer $feed = null;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        $this->feed?->stop();
        parent::tearDown();
    }

    public function test_credentials_are_write_only(): void
    {
        $bad = $this->call('PUT', '/credentials/feed-key', ['header' => 'Cookie', 'value' => 'v']);
        self::assertSame(400, $bad->get_status());
        self::assertSame('invalid_credential', $bad->get_data()['code']);

        $set = $this->call('PUT', '/credentials/feed-key', ['header' => 'X-Api-Key', 'value' => 'k3y-value-123']);
        self::assertSame(200, $set->get_status());
        self::assertSame(['name' => 'feed-key', 'kind' => 'header', 'header' => 'X-Api-Key'], $set->get_data());

        $list = $this->call('GET', '/credentials');
        self::assertSame(200, $list->get_status());
        self::assertSame([
            'items'   => [['name' => 'feed-key', 'kind' => 'header', 'header' => 'X-Api-Key', 'sources' => 0]],
            'hasMore' => false,
            'total'   => 1,
        ], $list->get_data());
        self::assertStringNotContainsString('k3y-value-123', (string) wp_json_encode($list->get_data()));
        self::assertStringNotContainsString('k3y-value-123', (string) wp_json_encode(get_option('flux_importer_credentials')));

        self::assertSame(200, $this->call('DELETE', '/credentials/feed-key')->get_status());
        self::assertSame(404, $this->call('DELETE', '/credentials/feed-key')->get_status());
    }

    public function test_sources_routes_save_list_update_and_delete(): void
    {
        self::assertSame(400, $this->call('POST', '/sources', ['name' => 'X', 'url' => 'ftp://example.com/a'])->get_status());
        self::assertSame(400, $this->call('POST', '/sources', ['name' => '', 'url' => 'https://example.com/a'])->get_status());
        self::assertSame(404, $this->call('POST', '/sources', [
            'name'       => 'X',
            'url'        => 'https://example.com/a',
            'credential' => 'nope',
        ])->get_status());
        $huge = $this->call('POST', '/sources', ['name' => 'X', 'url' => 'https://example.com/', 'pad' => str_repeat('a', 262_144)]);
        self::assertSame(413, $huge->get_status());
        self::assertSame('source_too_large', $huge->get_data()['code']);

        $created = $this->call('POST', '/sources', ['name' => 'Products', 'url' => 'https://Example.com/products.csv']);
        self::assertSame(201, $created->get_status());
        $row = $created->get_data();
        self::assertSame('Products', $row['name']);
        self::assertSame('https://example.com/products.csv', $row['url']);
        self::assertArrayNotHasKey('kind', $row);
        self::assertSame(409, $this->call('POST', '/sources', ['name' => 'Products', 'url' => 'https://example.com/'])->get_status());

        $list = $this->call('GET', '/sources')->get_data();
        self::assertSame(1, $list['total']);
        self::assertFalse($list['hasMore']);
        self::assertSame($row['id'], $list['items'][0]['id']);
        self::assertSame($row, $this->call('GET', '/sources/' . $row['id'])->get_data());

        $renamed = $this->call('PATCH', '/sources/' . $row['id'], ['name' => 'Products feed', 'delimiter' => ';']);
        self::assertSame(200, $renamed->get_status());
        self::assertSame('Products feed', $renamed->get_data()['name']);
        self::assertSame(';', $renamed->get_data()['delimiter']);

        self::assertSame(200, $this->call('DELETE', '/sources/' . $row['id'])->get_status());
        self::assertSame(404, $this->call('GET', '/sources/' . $row['id'])->get_status());
    }

    public function test_fetches_a_url_source_and_imports_it(): void
    {
        $this->feed = LocalHttpServer::start(self::CSV, ['Content-Type' => 'text/csv'], 0, 0, ['X-Api-Key', 'k3y']);
        $url = sprintf('http://127.0.0.1:%d/products.csv', $this->feed->port);
        $id = $this->call('POST', '/sources', ['name' => 'Local feed', 'url' => $url])->get_data()['id'];

        // Without its key the feed answers Relay's error, which the source shows.
        $failed = $this->call('POST', '/sources/' . $id . '/fetch');
        self::assertSame(503, $failed->get_status());
        self::assertSame('HTTP_ERROR', $failed->get_data()['code']);
        $error = $this->call('GET', '/sources/' . $id)->get_data()['lastError'];
        self::assertSame(401, $error['status']);
        self::assertSame(['code' => 'UNAUTHORIZED', 'message' => 'Missing or wrong token'], $error['remote']);

        $this->call('PUT', '/credentials/local-key', ['header' => 'X-Api-Key', 'value' => 'k3y']);
        self::assertSame(200, $this->call('PATCH', '/sources/' . $id, ['credential' => 'local-key'])->get_status());
        $fetched = $this->call('POST', '/sources/' . $id . '/fetch');
        self::assertSame(200, $fetched->get_status(), (string) wp_json_encode($fetched->get_data()));
        $outcome = $fetched->get_data();
        self::assertTrue($outcome['done']);
        self::assertTrue($outcome['changed']);
        self::assertSame(strlen(self::CSV), $outcome['bytes']);
        self::assertSame(hash('sha256', self::CSV), $outcome['sha256']);
        $source = $this->call('GET', '/sources/' . $id)->get_data();
        self::assertArrayNotHasKey('lastError', $source);
        self::assertSame(200, $source['lastFetch']['status']);
        self::assertSame(1, $this->call('GET', '/credentials')->get_data()['items'][0]['sources']);

        $again = $this->call('POST', '/sources/' . $id . '/fetch')->get_data();
        self::assertFalse($again['changed']);

        $template = $this->call('POST', '/templates', ['name' => 'Feed posts', 'template' => [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
        ]])->get_data()['template'];
        $job = $this->call('POST', '/jobs', ['templateId' => $template['id'], 'sourceId' => $id]);
        self::assertSame(201, $job->get_status(), (string) wp_json_encode($job->get_data()));
        self::assertSame(2, $job->get_data()['total']);

        self::assertSame(409, $this->call('POST', '/jobs', [
            'templateId' => $template['id'],
            'sourceId'   => $this->call('POST', '/sources', ['name' => 'Never', 'url' => $url])->get_data()['id'],
        ])->get_status());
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
}
