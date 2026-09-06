<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

final class UploadStubsTest extends TestCase
{
    protected function setUp(): void
    {
        unset($GLOBALS['wp_test_max_upload_size'], $GLOBALS['wp_test_upload_override']);
        $GLOBALS['wp_test_uploads_base'] = sys_get_temp_dir() . '/flux-uploads-' . uniqid();
        mkdir($GLOBALS['wp_test_uploads_base'], 0777, true);
    }

    protected function tearDown(): void
    {
        $dir = $GLOBALS['wp_test_uploads_base'] ?? null;
        if (is_string($dir) && is_dir($dir)) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function test_wp_upload_dir_returns_base_path(): void
    {
        $dir = wp_upload_dir();
        self::assertSame($GLOBALS['wp_test_uploads_base'], $dir['basedir']);
        self::assertSame('https://example.test/uploads', $dir['baseurl']);
    }

    public function test_wp_max_upload_size_defaults_to_2mb(): void
    {
        self::assertSame(2 * 1024 * 1024, wp_max_upload_size());
    }

    public function test_wp_check_filetype_rejects_json_until_upload_mimes_allows_it(): void
    {
        // Core ships no json entry, so the bare call has to fail the way a real site does.
        $before = wp_check_filetype('records.json');
        self::assertFalse($before['ext']);
        self::assertFalse($before['type']);

        add_filter('upload_mimes', static function (array $mimes): array {
            $mimes['json'] = 'application/json';
            return $mimes;
        });

        $after = wp_check_filetype('records.json');
        self::assertSame('json', $after['ext']);
        self::assertSame('application/json', $after['type']);
    }

    public function test_wp_check_filetype_detects_csv_out_of_the_box(): void
    {
        $info = wp_check_filetype('records.csv');
        self::assertSame('csv', $info['ext']);
        self::assertSame('text/csv', $info['type']);
    }

    public function test_wp_check_filetype_returns_false_for_unknown(): void
    {
        $info = wp_check_filetype('virus.exe');
        self::assertFalse($info['ext']);
        self::assertFalse($info['type']);
    }

    public function test_wp_handle_upload_moves_tmp_file_to_base_dir(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($tmp, '{"a":1}');
        $file = ['name' => 'records.json', 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize($tmp), 'type' => 'application/json'];
        $result = wp_handle_upload($file, ['test_form' => false]);
        self::assertIsArray($result);
        self::assertArrayHasKey('file', $result);
        self::assertFileExists($result['file']);
        self::assertStringStartsWith($GLOBALS['wp_test_uploads_base'], $result['file']);
        @unlink($result['file']);
    }

    public function test_wp_delete_file_removes_file(): void
    {
        $path = $GLOBALS['wp_test_uploads_base'] . '/x.json';
        file_put_contents($path, 'x');
        wp_delete_file($path);
        self::assertFileDoesNotExist($path);
    }

    public function test_sanitize_file_name_replaces_bad_chars(): void
    {
        self::assertSame('a-b_c.json', sanitize_file_name('a b_c.json'));
        self::assertSame('safe.json', sanitize_file_name('../../safe.json'));
    }
}
