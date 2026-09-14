<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage;

use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use PHPUnit\Framework\TestCase;

final class FileResolverTest extends TestCase
{
    private FileRepository $repo;
    private FileResolver $resolver;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->repo = new FileRepository($wpdb);
        $this->resolver = new FileResolver($this->repo);
    }

    public function test_resolve_replaces_file_id_with_path(): void
    {
        $id = $this->repo->create(['name' => 'a', 'filename' => 'a', 'path' => '/uploads/a.json', 'type' => 'application/json', 'size' => 1]);
        $out = $this->resolver->resolve(['file_id' => $id, 'file_type' => 'json']);
        self::assertSame(['file_type' => 'json', 'path' => '/uploads/a.json'], $out);
        self::assertArrayNotHasKey('file_id', $out);
    }

    public function test_resolve_passes_through_when_path_already_set(): void
    {
        $config = ['path' => '/existing/path.json', 'file_type' => 'json'];
        self::assertSame($config, $this->resolver->resolve($config));
    }

    public function test_resolve_passes_through_when_neither_present(): void
    {
        $config = ['url' => 'https://api.example'];
        self::assertSame($config, $this->resolver->resolve($config));
    }

    public function test_resolve_throws_when_file_id_unknown(): void
    {
        $this->expectException(FileResolverException::class);
        $this->resolver->resolve(['file_id' => 9999]);
    }

    public function test_resolve_from_request_refuses_a_client_supplied_path(): void
    {
        $this->expectException(FileResolverException::class);
        $this->resolver->resolveFromRequest(['path' => '/var/www/html/wp-config.php', 'file_type' => 'csv']);
    }

    public function test_resolve_from_request_never_names_the_path_it_refused(): void
    {
        try {
            $this->resolver->resolveFromRequest(['path' => '/var/www/html/wp-config.php']);
            self::fail('a client-supplied path must be refused');
        } catch (FileResolverException $e) {
            self::assertStringNotContainsString('/var/www/html/wp-config.php', $e->getMessage());
        }
    }

    public function test_resolve_from_request_resolves_a_stored_file_id(): void
    {
        $id = $this->repo->create(['name' => 'a', 'filename' => 'a', 'path' => '/uploads/a.json', 'type' => 'application/json', 'size' => 1]);

        $out = $this->resolver->resolveFromRequest(['file_id' => $id, 'file_type' => 'json']);

        self::assertSame(['file_type' => 'json', 'path' => '/uploads/a.json'], $out);
    }

    public function test_resolve_from_request_ignores_a_path_supplied_alongside_a_file_id(): void
    {
        $id = $this->repo->create(['name' => 'a', 'filename' => 'a', 'path' => '/uploads/a.json', 'type' => 'application/json', 'size' => 1]);

        $out = $this->resolver->resolveFromRequest([
            'path'      => '/var/www/html/wp-config.php',
            'file_id'   => $id,
            'file_type' => 'json',
        ]);

        self::assertSame('/uploads/a.json', $out['path'], 'the stored row wins, never the request');
        self::assertStringNotContainsString('wp-config', (string) json_encode($out));
    }

    public function test_resolve_from_request_throws_when_file_id_unknown(): void
    {
        $this->expectException(FileResolverException::class);
        $this->resolver->resolveFromRequest(['file_id' => 9999]);
    }

    public function test_resolve_from_request_passes_a_non_file_config_through(): void
    {
        $config = ['url' => 'https://api.example', 'headers' => ['Authorization' => 'Bearer x']];

        self::assertSame($config, $this->resolver->resolveFromRequest($config));
    }

    /**
     * @return list<array{0: mixed, 1: bool, 2: string}>
     */
    public static function configShapes(): array
    {
        return [
            [['path' => '/etc/passwd'], true, 'the array shape'],
            [['path' => '/etc/passwd', 'file_type' => 'csv'], true, 'a path beside other keys'],
            [['path' => ['/etc/passwd']], true, 'a non-string path still names one'],
            ['{"path":"/etc/passwd","file_type":"csv"}', true, 'the JSON string shape'],
            [['file_id' => 7, 'file_type' => 'csv'], false, 'a file_id config'],
            [['data_path' => 'products'], false, 'a record selector is not a filesystem path'],
            [['element_path' => '/root/item'], false, 'nor is an element path'],
            ['{"file_id":7}', false, 'a file_id config as a JSON string'],
            [['path' => null], false, 'isset() semantics, matching resolve()'],
            ['not json at all', false, 'an undecodable string names nothing'],
            [null, false, 'a missing config'],
            [42, false, 'a scalar config'],
        ];
    }

    /**
     * @dataProvider configShapes
     */
    public function test_names_a_file_path_across_every_shape_a_config_can_arrive_in(
        mixed $config,
        bool $expected,
        string $because
    ): void {
        self::assertSame($expected, $this->resolver->namesAFilePath($config), $because);
    }
}
