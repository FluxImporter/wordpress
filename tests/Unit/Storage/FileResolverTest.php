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
}
