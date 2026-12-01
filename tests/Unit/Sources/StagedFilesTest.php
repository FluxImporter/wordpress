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

    public function test_names_with_a_trailing_newline_are_refused(): void
    {
        $h = new SourcesHarness();
        try {
            $staged = $h->staged;
            $first = $staged->partPath($staged->newPartName());
            file_put_contents($first, 'body');
            $id = $staged->stage($first);
            $name = $staged->newPartName();
            file_put_contents($staged->partPath($name), 'part');

            self::assertNull($staged->path($id . "\n"));
            self::assertFalse($staged->exists($id . "\n"));
            $staged->delete($id . "\n");
            self::assertTrue($staged->exists($id));
            $staged->deletePart($name . "\n");
            self::assertFileExists($staged->partPath($name));
            $refused = false;
            try {
                $staged->partPath($name . "\n");
            } catch (RuntimeException) {
                $refused = true;
            }
            self::assertTrue($refused, 'A part name with a newline was taken');
        } finally {
            $h->cleanup();
        }
    }

    public function test_sweeps_old_part_files_except_those_named(): void
    {
        $h = new SourcesHarness();
        try {
            $staged = $h->staged;
            $now = 1_800_000_000;
            $files = [];
            foreach (['old', 'young', 'kept'] as $what) {
                $files[$what] = $staged->newPartName();
                file_put_contents($staged->partPath($files[$what]), $what);
            }
            touch($staged->partPath($files['old']), $now - 601);
            touch($staged->partPath($files['kept']), $now - 86400);
            touch($staged->partPath($files['young']), $now - 599);
            $stray = dirname($staged->partPath($files['old'])) . '/notes.txt';
            file_put_contents($stray, 'not a part file');
            touch($stray, $now - 86400);

            self::assertSame(1, $staged->sweepParts(600, [$files['kept']], (float) $now));

            self::assertFileDoesNotExist($staged->partPath($files['old']));
            self::assertFileExists($staged->partPath($files['young']));
            self::assertFileExists($staged->partPath($files['kept']));
            self::assertFileExists($stray, 'only part files are swept');
            self::assertSame(0, (new StagedFiles($h->dir . '/nowhere'))->sweepParts(600, [], (float) $now));
        } finally {
            $h->cleanup();
        }
    }
}
