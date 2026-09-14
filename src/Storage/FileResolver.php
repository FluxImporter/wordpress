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

    /**
     * Resolves a source config that arrived in a request body, where every value is
     * whatever the caller typed.
     *
     * `resolve()` returns a config carrying a `path` untouched, so a request can name
     * any file the web server can read. That is tolerable on `preview-records`, which
     * hands the bytes back to the same administrator who asked for them, but not on a
     * route that ships a sample of the file to a third-party AI provider — there the
     * same request is an exfiltration primitive, and the bytes leave the site for good.
     *
     * So the only way to name a file here is a `file_id` this site stored itself: the
     * incoming `path` is dropped before anything reads it, whatever the source type,
     * and a config that tried to supply one is refused outright rather than quietly
     * falling back to "no file at all". The refusal never repeats the path back, so it
     * cannot be used to probe the filesystem either.
     *
     * @param  array<string, mixed> $config
     * @return array<string, mixed>
     * @throws FileResolverException When a path was supplied instead of a file_id, or the file_id is unknown.
     */
    public function resolveFromRequest(array $config): array
    {
        $namedAFile = isset($config['path']);
        unset($config['path']);

        if (! isset($config['file_id'])) {
            if ($namedAFile) {
                throw new FileResolverException(
                    'A server file path is not accepted here. Upload the file and send its file_id instead.',
                );
            }
            return $config;
        }

        return $this->resolve($config);
    }
}
