<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources;

use FluxImporter\Sources\StagedFiles;
use FluxImporter\Tests\Support\SourcesHarness;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The staged-file store (spec U17-U18). The WordPress suite checks that the web server refuses its files.
 */
final class StagedFilesTest extends TestCase
{
    public function test_parts_move_into_the_store_under_random_names_behind_guards(): void
    {
        $h = new SourcesHarness();
        try {
            $staged = $h->staged;
            $name = $staged->newPartName();
            $part = $staged->partPath($name);
            file_put_contents($part, 'body');

            $id = $staged->stage($part);

            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
            self::assertFileDoesNotExist($part);
            self::assertSame($h->dir . '/flux-importer/staged/' . $id, $staged->path($id));
            self::assertTrue($staged->exists($id));
            foreach (['staged', 'parts'] as $dir) {
                self::assertFileExists($h->dir . '/flux-importer/' . $dir . '/index.php');
                $htaccess = (string) file_get_contents($h->dir . '/flux-importer/' . $dir . '/.htaccess');
                self::assertStringContainsString('Require all denied', $htaccess);
                self::assertStringContainsString('Deny from all', $htaccess);
            }

            $staged->delete($id);
            self::assertNull($staged->path($id));
            self::assertNull($staged->path('../../wp-config.php'));
        } finally {
            $h->cleanup();
        }
    }

    public function test_refuses_part_names_it_did_not_make(): void
    {
        $staged = new StagedFiles(sys_get_temp_dir() . '/flux-never-made');

        $this->expectException(RuntimeException::class);
        $staged->partPath('../escape.part');
    }
}
