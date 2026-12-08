<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Cli;

use FluxImporter\Cli\FetchCommand;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Tests\Support\FakeFile;
use FluxImporter\Tests\Support\FakeResponse;
use FluxImporter\Tests\Support\SourcesHarness;
use FluxImporter\Tests\Support\WpCliExit;
use PHPUnit\Framework\TestCase;

/**
 * `wp flux-importer fetch` (spec U16): every step in one process, by id or name.
 */
final class FetchCommandTest extends TestCase
{
    public function test_runs_every_step_of_a_source_named_or_numbered(): void
    {
        $h = new SourcesHarness();
        try {
            $h->server->serveFile('https://feeds.example.com/a.csv', new FakeFile(str_repeat('z', 1000), 'v1', null, 20.0));
            $id = $h->source('https://feeds.example.com/a.csv', null, 'Big feed');
            $command = new FetchCommand($h->sources, $h->runner);
            $lines = [];

            $outcome = $command->run('Big feed', false, static function (string $line) use (&$lines): void {
                $lines[] = $line;
            });

            self::assertTrue($outcome->done);
            self::assertTrue($outcome->changed);
            self::assertSame(1000, $outcome->fetch?->bytes);
            self::assertNotEmpty($lines);
            self::assertStringStartsWith('Step 1: ', $lines[0]);
            self::assertFalse($command->run($id, false)->changed);
            self::assertTrue($command->run($id, true)->changed);
        } finally {
            $h->cleanup();
        }
    }

    public function test_an_unknown_source_is_not_found(): void
    {
        $h = new SourcesHarness();
        try {
            $this->expectException(ProviderError::class);
            (new FetchCommand($h->sources, $h->runner))->run('nope', false);
        } finally {
            $h->cleanup();
        }
    }

    public function test_the_command_says_what_it_fetched_and_reads_force_as_wp_cli_does(): void
    {
        $h = new SourcesHarness();
        try {
            $h->server->serveFile('https://feeds.example.com/a.csv', new FakeFile("a,b\n1,2\n", 'v1'));
            $h->source('https://feeds.example.com/a.csv', null, 'Feed');
            $command = new FetchCommand($h->sources, $h->runner);

            $said = static function (array $assoc) use ($command): array {
                $GLOBALS['wp_test_cli'] = [];
                $command(['Feed'], $assoc);
                return $GLOBALS['wp_test_cli'];
            };

            self::assertSame([['success', 'New content fetched.']], $said([]));
            self::assertSame([['success', 'No change since the last fetch.']], $said([]));
            self::assertSame([['success', 'New content fetched.']], $said(['force' => true]), '--force');
            self::assertSame([['success', 'No change since the last fetch.']], $said(['force' => false]), '--no-force');
            self::assertSame([['success', 'No change since the last fetch.']], $said(['force' => 'false']), '--force=false');
            self::assertSame([['success', 'New content fetched.']], $said(['force' => 'true']), '--force=true');
            // A forced fetch asks without If-None-Match; the others ask whether "v1" changed.
            self::assertSame(
                [null, '"v1"', null, '"v1"', '"v1"', null],
                array_map(static fn (array $r): ?string => $r['headers']['if-none-match'] ?? null, $h->server->requests),
            );
        } finally {
            $h->cleanup();
        }
    }

    public function test_template_fetches_every_page_its_source_block_pages_through(): void
    {
        $h = new SourcesHarness();
        try {
            $api = 'https://api.example.com/items';
            $h->server->on(
                $api . '?page=1',
                new FakeResponse(200, ['Content-Type' => 'application/json'], '{"items":[{"id":1}]}'),
            );
            $h->server->on(
                $api . '?page=2',
                new FakeResponse(200, ['Content-Type' => 'application/json'], '{"items":[{"id":2}]}'),
            );
            $h->server->on($api . '?page=3', new FakeResponse(200, ['Content-Type' => 'application/json'], '{"items":[]}'));
            $h->source($api, null, 'Api');
            $templates = new TemplateRepository($GLOBALS['wpdb']);
            $templates->create('Paged items', '', [
                'version' => 1,
                'source'  => ['format' => 'json', 'records' => 'items', 'paging' => ['kind' => 'page', 'param' => 'page']],
                'key'     => ['from' => 'id'],
                'fields'  => ['post_title' => ['type' => 'text', 'from' => 'id']],
            ]);
            $command = new FetchCommand($h->sources, $h->runner, $templates);

            $GLOBALS['wp_test_cli'] = [];
            $command(['Api'], ['template' => 'Paged items']);

            self::assertSame([['success', 'New content fetched: 3 pages.']], $GLOBALS['wp_test_cli']);
            $fetch = $h->row($h->sources->findByName('Api')['id'] ?? '')['lastFetch'];
            self::assertSame('{"items":[{"id":1},{"id":2}]}', $h->stagedContent((string) $fetch?->stagedId));

            $GLOBALS['wp_test_cli'] = [];
            try {
                $command(['Api'], ['template' => 'nope']);
                self::fail('The command did not exit');
            } catch (WpCliExit $e) {
                self::assertSame('No template has the id or name "nope" (NOT_FOUND)', $e->getMessage());
            }
        } finally {
            $h->cleanup();
        }
    }

    public function test_a_failed_fetch_or_an_unknown_source_exits_with_an_error(): void
    {
        $h = new SourcesHarness();
        try {
            $h->server->on('https://feeds.example.com/gone.csv', new FakeResponse(404));
            $h->source('https://feeds.example.com/gone.csv', null, 'Gone');
            $command = new FetchCommand($h->sources, $h->runner);

            foreach (
                [
                    'Gone' => 'The server answered HTTP 404 (HTTP_ERROR)',
                    'nope' => 'No source has the id or name "nope" (NOT_FOUND)',
                ] as $source => $message
            ) {
                $GLOBALS['wp_test_cli'] = [];
                try {
                    $command([$source], []);
                    self::fail('The command did not exit for ' . $source);
                } catch (WpCliExit $e) {
                    self::assertSame(1, $e->getCode());
                    self::assertSame($message, $e->getMessage());
                }
                self::assertSame([['error', $message]], $GLOBALS['wp_test_cli']);
            }
        } finally {
            $h->cleanup();
        }
    }
}
