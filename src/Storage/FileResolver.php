<?php

declare(strict_types=1);

namespace FluxImporter\Storage;

use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Storage\Repositories\FileRepository;

final class FileResolver
{
    public function __construct(private readonly FileRepository $files)
    {
    }

    /**
     * @param  array<string, mixed> $config
     * @return array<string, mixed>
     * @throws FileResolverException When the file_id does not match any stored file.
     */
    public function resolve(array $config): array
    {
        if (isset($config['path'])) {
            return $config;
        }
        if (! isset($config['file_id'])) {
            return $config;
        }
        $row = $this->files->find((int) $config['file_id']);
        if (null === $row) {
            throw new FileResolverException(sprintf('Unknown file_id: %s', (string) $config['file_id']));
        }
        $config['path'] = (string) $row['path'];
        unset($config['file_id']);
        return $config;
    }
}
