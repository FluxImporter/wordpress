<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Cli;

use FluxImporter\Cli\FetchCommand;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Tests\Support\FakeFile;
use FluxImporter\Tests\Support\SourcesHarness;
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
}
