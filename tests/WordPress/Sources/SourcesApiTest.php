<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Sources;

use FluxImporter\Sources\StagedFiles;
use FluxImporter\Storage\Repositories\SourceRepository;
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
        $job = $this->call('POST', '/jobs', ['templateId' => $template['id'], 'sourceId' => $id, 'dryRun' => true]);
        self::assertSame(201, $job->get_status(), (string) wp_json_encode($job->get_data()));
        $ran = $this->call('POST', '/jobs/' . $job->get_data()['id'] . '/run')->get_data();
        self::assertSame(['completed', 2], [$ran['status'], $ran['read']]);

        $never = $this->call('POST', '/jobs', [
            'templateId' => $template['id'],
            'sourceId'   => $this->call('POST', '/sources', ['name' => 'Never', 'url' => $url])->get_data()['id'],
            'dryRun'     => true,
        ]);
        self::assertSame([409, 'not_fetched'], [$never->get_status(), $never->get_data()['code']]);
    }

    public function test_every_new_route_refuses_anonymous_users_and_subscribers(): void
    {
        $routes = [
            ['GET', '/sources'],
            ['POST', '/sources'],
            ['GET', '/sources/x'],
            ['POST', '/sources/x'],
            ['PUT', '/sources/x'],
            ['PATCH', '/sources/x'],
            ['DELETE', '/sources/x'],
            ['POST', '/sources/x/fetch'],
            ['GET', '/credentials'],
            ['PUT', '/credentials/x'],
            ['POST', '/credentials/x'],
            ['DELETE', '/credentials/x'],
        ];
        $subscriber = wp_insert_user([
            'user_login' => 'flux-subscriber-' . wp_generate_password(6, false),
            'user_pass'  => wp_generate_password(),
            'role'       => 'subscriber',
        ]);
        self::assertIsInt($subscriber);

        foreach ([0 => 401, $subscriber => 403] as $user => $status) {
            wp_set_current_user($user);
            foreach ($routes as [$method, $route]) {
                $answer = $this->call($method, $route, ['name' => 'X', 'url' => 'https://example.com/', 'value' => 'v']);
                self::assertSame($status, $answer->get_status(), sprintf('%s %s as user %d', $method, $route, $user));
                self::assertSame('rest_forbidden', $answer->get_data()['code'] ?? null, $method . ' ' . $route);
            }
        }
        wp_set_current_user(1);
        self::assertSame(0, $this->call('GET', '/sources')->get_data()['total'], 'nothing was saved');
        self::assertSame(0, $this->call('GET', '/credentials')->get_data()['total'], 'nothing was saved');
    }

    public function test_the_route_names_the_credential_not_the_body(): void
    {
        $set = $this->call('PUT', '/credentials/feed-key', ['name' => 'prod-key', 'header' => 'X-Api-Key', 'value' => 'v1']);
        self::assertSame(200, $set->get_status());
        self::assertSame('feed-key', $set->get_data()['name']);
        $this->call('PUT', '/credentials/prod-key', ['header' => 'X-Prod-Key', 'value' => 'v2']);
        self::assertSame(['feed-key', 'prod-key'], array_column($this->call('GET', '/credentials')->get_data()['items'], 'name'));
        self::assertSame(200, $this->call('DELETE', '/credentials/feed-key', ['name' => 'prod-key'])->get_status());
        $items = $this->call('GET', '/credentials')->get_data()['items'];
        self::assertSame([['name' => 'prod-key', 'kind' => 'header', 'header' => 'X-Prod-Key', 'sources' => 0]], $items);
    }

    public function test_the_route_names_the_source_not_the_body(): void
    {
        $a = $this->call('POST', '/sources', ['name' => 'Alpha', 'url' => 'http://127.0.0.1:9/a.csv'])->get_data();
        $b = $this->call('POST', '/sources', ['name' => 'Beta', 'url' => 'http://127.0.0.1:9/b.csv'])->get_data();
        self::assertSame('Alpha', $this->call('GET', '/sources/' . $a['id'], ['id' => $b['id']])->get_data()['name']);
        $patched = $this->call('PATCH', '/sources/' . $a['id'], ['id' => $b['id'], 'delimiter' => ';']);
        self::assertSame($a['id'], $patched->get_data()['id']);
        self::assertSame(';', $this->call('GET', '/sources/' . $a['id'])->get_data()['delimiter'] ?? null);
        self::assertArrayNotHasKey('delimiter', $this->call('GET', '/sources/' . $b['id'])->get_data());

        // Alpha's fetch is under way, so a step of Alpha's is refused; Beta's would have run (and failed).
        $this->lease($a['id']);
        $busy = $this->call('POST', '/sources/' . $a['id'] . '/fetch', ['id' => $b['id']]);
        self::assertSame(409, $busy->get_status());
        self::assertSame('FETCH_IN_PROGRESS', $busy->get_data()['code']);
        self::assertArrayNotHasKey('lastError', $this->call('GET', '/sources/' . $b['id'])->get_data());

        self::assertSame(200, $this->call('DELETE', '/sources/' . $b['id'], ['id' => $a['id']])->get_status());
        self::assertSame(200, $this->call('GET', '/sources/' . $a['id'])->get_status());
        self::assertSame(404, $this->call('GET', '/sources/' . $b['id'])->get_status());
    }

    public function test_changing_the_url_or_the_credential_clears_the_fetch_and_deletes_its_files(): void
    {
        $this->feed = LocalHttpServer::start(self::CSV, ['Content-Type' => 'text/csv']);
        $url = sprintf('http://127.0.0.1:%d/', $this->feed->port);
        $this->call('PUT', '/credentials/key-one', ['header' => 'X-Api-Key', 'value' => 'one']);
        $this->call('PUT', '/credentials/key-two', ['header' => 'X-Api-Key', 'value' => 'two']);
        $id = $this->call('POST', '/sources', ['name' => 'Feed', 'url' => $url . 'a.csv', 'credential' => 'key-one'])
            ->get_data()['id'];
        $staged = StagedFiles::forSite();

        foreach ([['url' => $url . 'b.csv'], ['credential' => 'key-two'], ['credential' => null]] as $change) {
            [$stagedId, $part] = $this->fetchedWithAnErrorAndAStep($id);

            $renamed = $this->call('PATCH', '/sources/' . $id, ['name' => 'Feed ' . $stagedId])->get_data();
            self::assertSame($stagedId, $renamed['lastFetch']['stagedId'] ?? null, 'a rename keeps the fetch');
            self::assertArrayHasKey('lastError', $renamed);
            self::assertArrayHasKey('fetching', $renamed);
            self::assertNotNull($staged->path($stagedId));
            self::assertFileExists($staged->partPath($part));

            $changed = $this->call('PATCH', '/sources/' . $id, $change);
            self::assertSame(200, $changed->get_status(), (string) wp_json_encode($changed->get_data()));
            $row = $changed->get_data();
            $what = (string) wp_json_encode($change);
            self::assertArrayNotHasKey('lastFetch', $row, $what);
            self::assertArrayNotHasKey('lastError', $row, $what);
            self::assertArrayNotHasKey('fetching', $row, $what);
            self::assertNull($staged->path($stagedId), $what . ' deletes the staged file');
            self::assertFileDoesNotExist($staged->partPath($part), $what . ' deletes the part file');
        }
    }

    public function test_a_credential_body_over_the_limit_is_credential_too_large(): void
    {
        $answer = $this->call('PUT', '/credentials/big', ['kind' => 'secret', 'value' => str_repeat('a', 262_144)]);

        self::assertSame(413, $answer->get_status());
        self::assertSame('credential_too_large', $answer->get_data()['code']);
        self::assertSame(0, $this->call('GET', '/credentials')->get_data()['total']);
    }

    public function test_a_url_source_cannot_send_a_secret_credential(): void
    {
        $this->call('PUT', '/credentials/sftp-key', ['kind' => 'secret', 'value' => "-----BEGIN KEY-----\nabc\n"]);
        $create = $this->call('POST', '/sources', ['name' => 'Feed', 'url' => 'https://example.com/a.csv', 'credential' => 'sftp-key']);
        self::assertSame(400, $create->get_status());
        self::assertSame('invalid_source', $create->get_data()['code']);
        self::assertStringContainsString('is a secret', $create->get_data()['message']);

        $id = $this->call('POST', '/sources', ['name' => 'Feed', 'url' => 'https://example.com/a.csv'])->get_data()['id'];
        $update = $this->call('PATCH', '/sources/' . $id, ['credential' => 'sftp-key']);
        self::assertSame(400, $update->get_status());
        self::assertSame('invalid_source', $update->get_data()['code']);
        self::assertArrayNotHasKey('credential', $this->call('GET', '/sources/' . $id)->get_data());
    }

    public function test_a_malformed_kind_is_invalid_and_an_unregistered_one_is_provider_missing(): void
    {
        foreach (['A B', "ftp\n", '', 5, ['ftp']] as $kind) {
            $answer = $this->call('POST', '/sources', ['name' => 'Files', 'kind' => $kind, 'config' => ['host' => 'h']]);
            self::assertSame(400, $answer->get_status(), (string) wp_json_encode($kind));
            self::assertSame('invalid_source', $answer->get_data()['code'], (string) wp_json_encode($kind));
        }
        $missing = $this->call('POST', '/sources', ['name' => 'Files', 'kind' => 'ftp', 'config' => ['host' => 'h']]);
        self::assertSame(409, $missing->get_status());
        self::assertSame('PROVIDER_MISSING', $missing->get_data()['code']);
    }

    public function test_a_job_takes_a_file_or_a_source_and_a_source_id_is_a_string(): void
    {
        $id = $this->call('POST', '/sources', ['name' => 'Feed', 'url' => 'https://example.com/a.csv'])->get_data()['id'];

        $both = $this->call('POST', '/jobs', ['templateId' => 'x', 'sourceId' => $id, 'fileId' => 1]);
        self::assertSame(400, $both->get_status());
        self::assertSame('invalid_options', $both->get_data()['code']);

        foreach ([[$id], ['id' => $id], 5] as $sourceId) {
            $answer = $this->call('POST', '/jobs', ['templateId' => 'x', 'sourceId' => $sourceId]);
            self::assertSame(400, $answer->get_status(), (string) wp_json_encode($sourceId));
            self::assertSame('invalid_options', $answer->get_data()['code']);
        }
    }

    /**
     * Fetches the source, then gives it a `lastError` and a fetch between steps with a part file, as a source has
     * after a good fetch, a failed one and a step of a third.
     *
     * @return array{string, string} The staged file's id and the part file's name.
     */
    private function fetchedWithAnErrorAndAStep(string $id): array
    {
        $fetched = $this->call('POST', '/sources/' . $id . '/fetch', ['force' => true]);
        self::assertSame(200, $fetched->get_status(), (string) wp_json_encode($fetched->get_data()));
        $stagedId = (string) $fetched->get_data()['stagedId'];
        $staged = StagedFiles::forSite();
        $part = $staged->newPartName();
        file_put_contents($staged->partPath($part), 'sku,na');
        $repository = new SourceRepository($GLOBALS['wpdb']);
        $row = $repository->find($id);
        self::assertIsArray($row);
        $repository->update($id, (int) $row['revision'], [
            'lastError'  => ['at' => '2026-12-01T10:00:00Z', 'code' => 'FETCH_FAILED', 'message' => 'Timed out'],
            'fetchState' => [
                'step'        => 1,
                'startedAt'   => microtime(true),
                'force'       => false,
                'usedSeconds' => 3.0,
                'cursor'      => ['offset' => 6, 'total' => 26, 'etag' => '"v1"'],
                'part'        => $part,
            ],
        ]);

        return [$stagedId, $part];
    }

    /**
     * Marks a step of the source's fetch as running, as a request in the middle of one does.
     */
    private function lease(string $id): void
    {
        $repository = new SourceRepository($GLOBALS['wpdb']);
        $row = $repository->find($id);
        self::assertIsArray($row);
        $now = microtime(true);
        $repository->update($id, (int) $row['revision'], ['fetchState' => [
            'step'          => 1,
            'startedAt'     => $now,
            'force'         => false,
            'usedSeconds'   => 0.0,
            'cursor'        => null,
            'part'          => StagedFiles::forSite()->newPartName(),
            'stepStartedAt' => $now,
            'stepSeconds'   => 20.0,
            'lockUntil'     => $now + 50.0,
        ]]);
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
