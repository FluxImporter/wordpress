<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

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
     * Whether a source config names a filesystem path.
     *
     * `path` is a filesystem path, and the only thing entitled to produce one is this
     * class, translating a stored `file_id` into the upload's location at read time.
     * Nothing in the wizard ever sends one, and resolve() never persists what it
     * produces, so no legitimate stored row holds one either. `data_path` and
     * `element_path` are record selectors inside the payload, not paths on disk, and are
     * deliberately not matched.
     *
     * This lives here, next to the resolve() short-circuit that makes a path dangerous
     * in the first place, because every caller that must refuse one already depends on
     * FileResolver: ImportersEndpoint refusing a write, and PrepareImportEndpoint
     * refusing a run of a row written before that rule existed. A private copy in each
     * is how the two would drift apart.
     *
     * Both shapes a config can arrive in are checked. ImporterRepository stores a string
     * source_config verbatim, so a path smuggled in as a JSON string would otherwise
     * reach a run exactly as an array one would. `isset()` rather than
     * array_key_exists() mirrors resolve() exactly: a null `path` is not what
     * short-circuits it, so it is not what this refuses.
     */
    public function namesAFilePath(mixed $config): bool
    {
        if (is_string($config)) {
            /** @var mixed $config */
            $config = json_decode($config, true);
        }
        return is_array($config) && isset($config['path']);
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
