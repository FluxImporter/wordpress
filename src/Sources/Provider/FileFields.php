<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Provider;

use Closure;
use FluxImporter\Storage\PrivateFolder;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Utils\FilesystemReader;
use RuntimeException;

/**
 * The uploads of providers' `file` fields (connectors.md §2.8 and §4.2, Wave 5 train 5B): the dialog's upload
 * (`sources/files`) is staged in `<uploads>/flux-importer/fields/`, a `PrivateFolder` like the fetched files beside
 * it, under a random 32-hex staged ID, with a record `<id>.json` of its name, size, SHA-256 and the time it was staged.
 * A source's config holds `{uploadId, name, bytes, sha256}` under the field's name.
 *
 * - **Reading.** `path()` gives the upload a config value names, read-only, only when the value's `uploadId`,
 *   `bytes` and `sha256` match the record and the file on disk still has that size. Anything else (no value, another
 *   source's fetch output, a file that is gone or no longer its recorded size, an upload of another site of a
 *   network, whose folder is another) is `BAD_CONFIG` "Upload the file again". `FetchStepInput::file()` and
 *   `pickerPath()` read through it.
 * - **Retention.** An upload is kept while a source names it. `release()` deletes the ones a source stopped naming
 *   (its config replaced, or the source deleted) that no other source names; `sweep()` deletes the ones no source names
 *   24 hours after they were staged (a dialog that was never saved).
 *
 * Pro's picker routes call `FileFields::pickerPath($value)` with the value from the picker request's `config`.
 */
final class FileFields
{
    /** The folder the uploads are staged in (`PrivateFolder::dir()`). */
    public const FOLDER = 'fields';

    /** How long an upload no source names is kept. */
    public const UNSAVED_SECONDS = 86400;

    public const ID = '/^[0-9a-f]{32}$/D';

    private const SHA256 = '/^[0-9a-f]{64}$/D';

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param Closure(): float|null $now The clock, in seconds.
     */
    public function __construct(
        private readonly string $baseDir,
        private readonly SourceRepository $sources,
        ?Closure $now = null
    ) {
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    public static function forSite(): self
    {
        global $wpdb;

        return new self(PrivateFolder::forSite()->baseDir(), new SourceRepository($wpdb));
    }

    /**
     * The path of the upload `$value` names, for a picker route (connectors.md §2.8 "The picker reader"): the same
     * read-only file `FetchStepInput::file()` gives, an unsaved upload within its 24 hours included.
     *
     * @throws ProviderError BAD_CONFIG ("Upload the file again"), which a picker route answers with 400.
     */
    public static function pickerPath(mixed $value): string
    {
        return self::forSite()->resolve($value);
    }

    /**
     * Moves an upload into the folder with `$move` (`move_uploaded_file` for a request's upload) and records it.
     *
     * @param  Closure(string, string): bool $move From and to; false when it couldn't move.
     * @return array{uploadId: string, name: string, bytes: int, sha256: string} The config value.
     * @throws RuntimeException When the folder can't be made or the file can't be moved.
     */
    public function stage(string $from, string $name, Closure $move): array
    {
        $id = bin2hex(random_bytes(16));
        $target = $this->dir() . '/' . $id;
        if (! $move($from, $target)) {
            throw new RuntimeException('The uploaded file could not be stored');
        }
        clearstatcache(true, $target);
        $bytes = (int) filesize($target);
        $sha256 = (string) hash_file('sha256', $target);
        $value = ['uploadId' => $id, 'name' => $name, 'bytes' => $bytes, 'sha256' => $sha256];
        $record = (string) wp_json_encode($value + ['stagedAt' => $this->clock()]);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_put_contents -- in uploads, no WP_Filesystem
        if (false === file_put_contents($target . '.json', $record)) {
            wp_delete_file($target);
            throw new RuntimeException('The uploaded file could not be stored');
        }

        return $value;
    }

    /**
     * The path of the upload `$value` names, or null when it names none that matches its record.
     */
    public function path(mixed $value): ?string
    {
        if (! self::isValue($value)) {
            return null;
        }
        $record = $this->record($value['uploadId']);
        $path = $this->baseDir . '/' . self::FOLDER . '/' . $value['uploadId'];
        if (
            null === $record || $record['bytes'] !== $value['bytes'] || $record['sha256'] !== $value['sha256']
            || ! is_file($path)
        ) {
            return null;
        }
        clearstatcache(true, $path);

        return (int) filesize($path) === $value['bytes'] ? $path : null;
    }

    /**
     * @throws ProviderError BAD_CONFIG ("Upload the file again").
     */
    public function resolve(mixed $value): string
    {
        return $this->path($value) ?? throw ProviderError::badConfig('Upload the file again');
    }

    /**
     * Deletes the uploads `$before` names that `$after` doesn't (null: the source was deleted) and no source names
     * any more. Call it once the source's write is saved.
     *
     * @param array<string, mixed>|null $before The config before.
     * @param array<string, mixed>|null $after  The config saved, or null.
     */
    public function release(?array $before, ?array $after): void
    {
        $dropped = array_diff(self::idsIn($before), self::idsIn($after));
        if ([] === $dropped) {
            return;
        }
        $named = $this->named();
        foreach ($dropped as $id) {
            if (! isset($named[$id])) {
                $this->delete($id);
            }
        }
    }

    /**
     * Deletes the uploads no source names, 24 hours after they were staged; a record or file left without the other
     * goes too, once as old. Returns how many uploads it deleted.
     */
    public function sweep(): int
    {
        $dir = $this->baseDir . '/' . self::FOLDER;
        $names = is_dir($dir) ? scandir($dir) : false;
        if (false === $names) {
            return 0;
        }
        $before = $this->clock() - self::UNSAVED_SECONDS;
        $ids = [];
        foreach ($names as $name) {
            if (1 === preg_match('/^([0-9a-f]{32})(\.json)?$/D', $name, $m)) {
                $ids[$m[1]] = true;
            }
        }
        $named = null;
        $deleted = 0;
        foreach (array_keys($ids) as $id) {
            $path = $dir . '/' . $id;
            $record = $this->record($id);
            if (null === $record) {
                // A file or record left without the other: as old as it was last written.
                $written = is_file($path) ? filemtime($path) : filemtime($path . '.json');
                $stagedAt = false === $written ? 0.0 : (float) $written;
            } else {
                $stagedAt = $record['stagedAt'];
            }
            if ($stagedAt >= $before) {
                continue;
            }
            $named ??= $this->named();
            if (! isset($named[$id])) {
                $this->delete($id);
                ++$deleted;
            }
        }

        return $deleted;
    }

    /**
     * The staged IDs a config's file values name: its top-level values shaped as one. The shape, not the form, decides,
     * so a source keeps its upload while its provider is inactive.
     *
     * @param  array<string, mixed>|null $config
     * @return list<string>
     */
    public static function idsIn(?array $config): array
    {
        $ids = [];
        foreach ($config ?? [] as $key => $value) {
            if ('credentials' !== $key && self::isValue($value)) {
                $ids[] = $value['uploadId'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Whether `$value` is a file value: `{uploadId, name, bytes, sha256}` with a staged ID, a name, a size and a
     * lowercase SHA-256.
     *
     * @phpstan-assert-if-true array{uploadId: string, name: string, bytes: int, sha256: string} $value
     */
    public static function isValue(mixed $value): bool
    {
        return is_array($value)
            && is_string($value['uploadId'] ?? null) && 1 === preg_match(self::ID, $value['uploadId'])
            && is_string($value['name'] ?? null)
            && is_int($value['bytes'] ?? null) && $value['bytes'] >= 0
            && is_string($value['sha256'] ?? null) && 1 === preg_match(self::SHA256, $value['sha256']);
    }

    private function delete(string $id): void
    {
        $path = $this->baseDir . '/' . self::FOLDER . '/' . $id;
        foreach ([$path, $path . '.json'] as $file) {
            if (is_file($file)) {
                wp_delete_file($file);
            }
        }
    }

    /**
     * Every staged ID a source names, as keys.
     *
     * @return array<string, true>
     */
    private function named(): array
    {
        $named = [];
        foreach ($this->sources->all() as $source) {
            foreach (self::idsIn(is_array($source['config'] ?? null) ? $source['config'] : null) as $id) {
                $named[$id] = true;
            }
        }

        return $named;
    }

    /**
     * @return array{bytes: int, sha256: string, stagedAt: float}|null
     */
    private function record(string $id): ?array
    {
        $file = $this->baseDir . '/' . self::FOLDER . '/' . $id . '.json';
        if (! is_file($file)) {
            return null;
        }
        try {
            $record = json_decode((new FilesystemReader())->read($file), true);
        } catch (RuntimeException) {
            return null;
        }
        if (
            ! is_array($record) || ! is_int($record['bytes'] ?? null) || ! is_string($record['sha256'] ?? null)
            || ! is_numeric($record['stagedAt'] ?? null)
        ) {
            return null;
        }

        return ['bytes' => $record['bytes'], 'sha256' => $record['sha256'], 'stagedAt' => (float) $record['stagedAt']];
    }

    /**
     * @throws RuntimeException When the folder can't be made.
     */
    private function dir(): string
    {
        return (new PrivateFolder($this->baseDir))->dir(self::FOLDER);
    }

    private function clock(): float
    {
        return (float) ($this->now)();
    }
}
