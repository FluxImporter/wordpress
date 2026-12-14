<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Sources;

use FluxImporter\Api\Endpoints\FileUploadEndpoint;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Storage\PrivateFolder;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Staged and part files can't be downloaded from the site (spec U18). The test asks wp-env's web server, as a browser
 * would, from the CLI container.
 */
final class StagedFilesTest extends TestCase
{
    /** wp-env's web server, seen from its tests-cli container (the compose service's name). */
    private const WEB = 'http://tests-wordpress';

    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    public function test_staged_dir_not_web_readable(): void
    {
        $staged = StagedFiles::forSite();
        $part = $staged->partPath($staged->newPartName());
        file_put_contents($part, "sku,secret\nA-1,do-not-serve\n");
        $id = $staged->stage($part);
        $path = (string) $staged->path($id);
        $this->cleanup[] = $path;
        $base = wp_upload_dir()['basedir'] . '/flux-importer';

        self::assertSame($base . '/staged/' . $id, $path);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        foreach (['staged', 'parts'] as $dir) {
            self::assertFileExists($base . '/' . $dir . '/index.php');
            $htaccess = (string) file_get_contents($base . '/' . $dir . '/.htaccess');
            self::assertStringContainsString('Require all denied', $htaccess);
            self::assertStringContainsString('Deny from all', $htaccess);
        }

        // The web server serves the uploads directory, so a refusal below is the .htaccess's doing.
        $probe = wp_upload_dir()['basedir'] . '/flux-probe-' . wp_generate_password(12, false) . '.txt';
        file_put_contents($probe, 'served');
        $this->cleanup[] = $probe;
        $served = wp_remote_get(self::url($probe));
        self::assertSame(200, wp_remote_retrieve_response_code($served), print_r($served, true));
        self::assertSame('served', wp_remote_retrieve_body($served));

        $leftover = $staged->partPath($staged->newPartName());
        file_put_contents($leftover, 'partial');
        $this->cleanup[] = $leftover;
        foreach ([$path, dirname($path) . '/', $leftover, dirname($leftover) . '/'] as $file) {
            $answer = wp_remote_get(self::url($file));
            self::assertSame(403, wp_remote_retrieve_response_code($answer), $file);
            self::assertStringNotContainsString('do-not-serve', wp_remote_retrieve_body($answer));
            self::assertStringNotContainsString('partial', wp_remote_retrieve_body($answer));
        }
    }

    public function test_uploaded_sources_folder_not_web_readable(): void
    {
        $folder = PrivateFolder::forSite()->dir(FileUploadEndpoint::FOLDER);
        $file = $folder . '/' . PrivateFolder::randomName('csv');
        file_put_contents($file, "sku,secret\nA-1,do-not-serve\n");
        $this->cleanup[] = $file;
        $base = wp_upload_dir()['basedir'] . '/flux-importer';

        self::assertSame($base . '/uploads', $folder);
        foreach ([$base, $folder] as $dir) {
            self::assertFileExists($dir . '/index.php');
            self::assertStringContainsString('Require all denied', (string) file_get_contents($dir . '/.htaccess'));
            self::assertStringContainsString('<fileExtensions allowUnlisted="false" />', (string) file_get_contents($dir . '/web.config'));
        }
        foreach ([$file, $folder . '/', $folder . '/web.config'] as $url) {
            $answer = wp_remote_get(self::url($url));
            self::assertSame(403, wp_remote_retrieve_response_code($answer), $url);
            self::assertStringNotContainsString('do-not-serve', wp_remote_retrieve_body($answer));
        }
    }

    private static function url(string $file): string
    {
        $uploads = wp_upload_dir();
        $path = (string) wp_parse_url($uploads['baseurl'], PHP_URL_PATH);

        return self::WEB . $path . substr($file, strlen($uploads['basedir']));
    }
}
