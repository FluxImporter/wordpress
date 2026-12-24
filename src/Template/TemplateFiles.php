<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Template;

use Closure;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use stdClass;

// phpcs:disable Generic.Metrics.CyclomaticComplexity.MaxExceeded

/**
 * Saved templates as files, and the writes that compare a revision (parity slice 5): EmDash's `template-files.ts`
 * (export, import) and `templates.ts` (`templateForSave`, `updateTemplate`, `deleteTemplate`), with WordPress's remap
 * state. Every refusal is a `TemplateError` with EmDash's code in lower case.
 */
final class TemplateFiles
{
    public const FORMAT = 'fluximporter.template';

    public const FORMAT_VERSION = 1;

    /** `generator.plugin` of the files this plugin writes; any other value is another platform's file. */
    public const PLUGIN = 'flux-importer';

    public const DESCRIPTION_MAX = 2000;

    /** The longest slug in an export's filename (EmDash `templateFilename`). */
    private const FILENAME_SLUG_MAX = 80;

    /** EmDash's `schedulesUsing` default: the schedules a `template_in_use` refusal names. */
    private const IN_USE_SHOWN = 5;

    /** @var Closure(): float */
    private readonly Closure $clock;

    private readonly string $version;

    /**
     * @param Closure(): float|null $clock   Unix seconds; `microtime(true)` by default. A test pins it.
     * @param string|null           $version `generator.version`; the plugin's version by default.
     */
    public function __construct(
        private readonly TemplateRepository $templates,
        private readonly ScheduleRepository $schedules,
        private readonly TemplateValidator $validator,
        ?Closure $clock = null,
        ?string $version = null
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->version = $version ?? (defined('FLUX_IMPORTER_VERSION') ? (string) FLUX_IMPORTER_VERSION : '0');
    }

    /**
     * `fluximporter-template-<slug>.json`, the slug at most 80 characters, `template` when empty (EmDash
     * `templateFilename`).
     */
    public static function filename(string $name): string
    {
        $slug = rtrim(substr(ValueConverters::slugify($name), 0, self::FILENAME_SLUG_MAX), '-');

        return 'fluximporter-template-' . ('' === $slug ? 'template' : $slug) . '.json';
    }

    /**
     * The stored row as a file (spec T1), without its id, revision or times. The template is exported as stored.
     *
     * @return array{filename: string, file: array<string, mixed>}
     * @throws TemplateError `template_not_found` (404).
     */
    public function export(string $id): array
    {
        $row = $this->row($id);
        $file = [
            'format'        => self::FORMAT,
            'formatVersion' => self::FORMAT_VERSION,
            'exportedAt'    => self::iso(($this->clock)()),
            'generator'     => ['plugin' => self::PLUGIN, 'version' => $this->version],
            'name'          => $row['name'],
        ];
        if ('' !== $row['description']) {
            $file['description'] = $row['description'];
        }
        $file['template'] = $row['template'];

        return ['filename' => self::filename((string) $row['name']), 'file' => $file];
    }

    /**
     * Creates a template from a file (spec T2, T5): read by its known keys only; `$name` replaces the file's; `$remap`
     * answers the re-map step. A template that needs re-mapping and brings no answers is saved in the remap state.
     *
     * @throws TemplateError When the file, the name, the answers or the template are refused.
     */
    public function import(mixed $file, ?string $name, mixed $remap = null): ImportResult
    {
        $f = self::object($file);
        if (null === $f) {
            throw self::invalidFile('The file is not a Flux Importer template file');
        }
        if (self::FORMAT !== ($f['format'] ?? null)) {
            throw self::invalidFile(sprintf('The file\'s format is not "%s"', self::FORMAT));
        }
        $formatVersion = $f['formatVersion'] ?? null;
        if (self::isInteger($formatVersion) && self::FORMAT_VERSION !== (int) $formatVersion) {
            $generator = self::object($f['generator'] ?? null)['version'] ?? null;
            throw new TemplateError('unsupported_file_version', sprintf(
                'This file was written by a newer Flux Importer (file format %d, generator %s); this site reads file '
                . 'format %d',
                (int) $formatVersion,
                is_string($generator) ? $generator : 'unknown',
                self::FORMAT_VERSION,
            ), 400);
        }
        if (! self::isInteger($formatVersion)) {
            throw self::invalidFile(sprintf('formatVersion must be the integer %d', self::FORMAT_VERSION));
        }
        if (! array_key_exists('template', $f)) {
            throw self::invalidFile('The file has no template');
        }
        $description = array_key_exists('description', $f) ? $f['description'] : '';
        if (! is_string($description) || ValueConverters::utf16Length($description) > self::DESCRIPTION_MAX) {
            throw self::invalidFile('The file\'s description must be text of at most 2,000 characters');
        }
        if (null !== $name) {
            if (! TemplateRepository::validName($name)) {
                throw new TemplateError('invalid_name', TemplateRepository::NAME_RULE, 400);
            }
        } else {
            $named = $f['name'] ?? null;
            if (! is_string($named)) {
                throw self::invalidFile('The file has no name; give one with name');
            }
            if (! TemplateRepository::validName($named)) {
                throw self::invalidFile(sprintf(
                    'The file\'s name is not a valid template name (%s); give one with name',
                    TemplateRepository::NAME_RULE,
                ));
            }
            $name = $named;
        }

        $body = $f['template'];
        self::assertVersion($body);
        $plugin = self::object($f['generator'] ?? null)['plugin'] ?? null;
        $needs = Remap::needs($body, is_string($plugin) && self::PLUGIN !== $plugin, $this->validator);
        $object = self::object($body);
        $needsRemap = false;
        if (null !== $remap) {
            $template = $this->forSave(null === $object ? $body : Remap::apply($object, $remap, $needs));
        } elseif (null !== $needs) {
            $template = $this->forRemap($body, $needs);
            $needsRemap = true;
        } else {
            $template = $this->forSave($body);
        }
        [$problems, $warnings] = $needsRemap && null !== $needs
            ? [Remap::problems($needs), []]
            : $this->check($template);
        if (null !== $this->templates->findByName($name)) {
            throw self::nameTaken($name);
        }
        $row = $this->templates->create($name, $description, $template, null, null, $needsRemap);
        if (null === $row) {
            throw self::nameTaken($name);
        }

        return new ImportResult(
            (string) $row['id'],
            $needsRemap,
            $problems,
            $warnings,
            $needsRemap ? $needs : null,
            $row,
        );
    }

    /**
     * Saves changes at the revision the caller read (spec T7, EmDash `updateTemplate`): any of `name`,
     * `description`, `template` and `remap`. Returns the saved row and its check.
     *
     * @param  array<string, mixed> $changes
     * @return array{template: array<string, mixed>, check: array{problems: list<string>, warnings: list<string>}}
     * @throws TemplateError When the revision is stale, the row gone, or a change refused.
     */
    public function save(string $id, mixed $revision, array $changes): array
    {
        $revision = self::revision($revision);
        $hasTemplate = array_key_exists('template', $changes);
        $hasRemap = null !== ($changes['remap'] ?? null);
        if ($hasTemplate && $hasRemap) {
            throw new TemplateError('validation_error', 'Set at most one of template and remap', 400);
        }
        $given = $hasTemplate ? $this->forSave($changes['template']) : null;
        $row = $this->row($id);
        if ($row['revision'] !== $revision) {
            throw self::stale($id, (int) $row['revision'], $revision);
        }
        $patch = [];
        if (array_key_exists('name', $changes)) {
            $name = $changes['name'];
            if (! is_string($name) || ! TemplateRepository::validName($name)) {
                throw new TemplateError('invalid_name', TemplateRepository::NAME_RULE, 400);
            }
            $other = $name === $row['name'] ? null : $this->templates->findByName($name);
            if (null !== $other && $other['id'] !== $id) {
                throw self::nameTaken($name);
            }
            $patch['name'] = $name;
        }
        if (array_key_exists('description', $changes)) {
            $description = $changes['description'] ?? '';
            if (! is_string($description) || ValueConverters::utf16Length($description) > self::DESCRIPTION_MAX) {
                throw new TemplateError('invalid_description', sprintf(
                    'A description is text of at most %d characters',
                    self::DESCRIPTION_MAX,
                ), 400);
            }
            $patch['description'] = $description;
        }
        $needsRemap = false;
        if ($hasTemplate) {
            $template = $given;
            // A row in the remap state leaves it only once the whole template has WordPress targets: a target is
            // optional to the checks, so validating is not enough.
            $needsRemap = true === $row['needs_remap'] && null !== Remap::needs($template, true, $this->validator);
        } elseif ($hasRemap) {
            $object = self::object($row['template']);
            $needs = $this->needsOf($row) ?? Remap::needs($row['template'], false, $this->validator);
            $template = $this->forSave(
                null === $object ? $row['template'] : Remap::apply($object, $changes['remap'], $needs),
            );
        } elseif (true === $row['needs_remap']) {
            // Kept as it is, still waiting for its answers, and still held to the size cap.
            $template = $row['template'];
            self::assertSize($template);
            $needsRemap = true;
        } else {
            // EmDash: without a new template, the stored one must still pass `templateForSave`.
            $template = $this->forSave($row['template']);
        }
        if ($hasTemplate || $hasRemap) {
            $patch['template'] = $template;
            $notes = $row['migration_notes'];
            $filterChanged = self::filterOf($template) !== self::filterOf($row['template']);
            if (is_array($notes) && true === ($notes['filterRewriteNeeded'] ?? false) && $filterChanged) {
                // P9: the importer's filter rules wait until the user changes the filter, removing it included.
                $notes['filterRewriteNeeded'] = false;
                $patch['migration_notes'] = $notes;
            }
        }
        $patch['needs_remap'] = $needsRemap;

        $saved = $this->templates->update($id, $revision, $patch);
        if (null === $saved) {
            throw self::lost($id, $this->templates->find($id));
        }
        $needs = $this->needsOf($saved);
        [$problems, $warnings] = null !== $needs ? [Remap::problems($needs), []] : $this->check($template);
        foreach ($this->schedules->usingTemplate($id) as $schedule) {
            if ((int) $schedule['templateRevision'] !== (int) $saved['revision']) {
                $warnings[] = sprintf(
                    'Schedule %s (%s) runs revision %d; update it to run this revision',
                    $schedule['name'],
                    $schedule['id'],
                    $schedule['templateRevision'],
                );
            }
        }

        return [
            'template' => $saved,
            'check'    => ['problems' => array_map('strval', $problems), 'warnings' => $warnings],
        ];
    }

    /**
     * Deletes a template at the revision the caller read (spec T8): never one a schedule uses.
     *
     * @throws TemplateError `template_in_use`, `template_not_found`, `invalid_options` or `template_changed`.
     */
    public function delete(string $id, mixed $revision): void
    {
        $using = $this->schedules->usingTemplate($id);
        if ([] !== $using) {
            $shown = array_slice($using, 0, self::IN_USE_SHOWN);
            throw new TemplateError('template_in_use', sprintf(
                'Template %s is used by schedule(s) %s; delete or change them first',
                $this->templates->find($id)['name'] ?? $id,
                implode(', ', array_column($shown, 'name')),
            ), 409, ['scheduleIds' => array_values(array_column($shown, 'id'))]);
        }
        $row = $this->row($id);
        $revision = self::revision($revision);
        if ($row['revision'] !== $revision) {
            throw self::stale($id, (int) $row['revision'], $revision);
        }
        if (! $this->templates->delete($id, $revision)) {
            throw self::lost($id, $this->templates->find($id));
        }
    }

    /**
     * EmDash's `templateForSave`, without its defaults (slice 1, S2): the version, every problem, then the size.
     *
     * @throws TemplateError `unsupported_template_version` (400), `invalid_template` (400) with `problems`, or
     *     `template_too_large` (413).
     */
    public function forSave(mixed $template): mixed
    {
        self::assertVersion($template);
        $problems = $this->validator->validate($template);
        if ([] !== $problems) {
            throw new TemplateError('invalid_template', 'The template is invalid', 400, [
                'problems' => array_map('strval', $problems),
            ]);
        }
        self::assertSize($template);

        return $template;
    }

    /**
     * What the re-map step asks of a row in the remap state; null for any other row.
     *
     * @param  array<string, mixed> $row
     * @return array{target: bool, fields: list<array{key: string, type: string, reason: string}>,
     *               taxonomies: list<string>, updateFields: list<string>|null}|null
     */
    public function needsOf(array $row): ?array
    {
        if (true !== ($row['needs_remap'] ?? false)) {
            return null;
        }

        return Remap::needs($row['template'] ?? null, true, $this->validator)
            ?? ['target' => false, 'fields' => [], 'taxonomies' => [], 'updateFields' => null];
    }

    /**
     * A template kept in the remap state (spec T5): every problem but those at a path the re-map answers, and the
     * size cap. Without a usable target its fields are checked as a template without one is.
     *
     * @param array{target: bool, fields: list<array{key: string, type: string, reason: string}>,
     *              taxonomies: list<string>, updateFields: list<string>|null} $needs
     * @throws TemplateError `invalid_template` or `template_too_large`.
     */
    private function forRemap(mixed $body, array $needs): mixed
    {
        $probe = self::object($body);
        if (null !== $probe && ($needs['target'] || [] !== $needs['fields'])) {
            unset($probe['target']);
        }
        $asked = array_merge(
            array_map(static fn (array $f): string => 'fields.' . $f['key'], $needs['fields']),
            array_map(static fn (string $n): string => 'taxonomies.' . $n, $needs['taxonomies']),
        );
        $problems = array_values(array_filter(
            $this->validator->validate($probe ?? $body),
            static fn (Problem $p): bool => ! in_array($p->path, $asked, true),
        ));
        if ([] !== $problems) {
            throw new TemplateError('invalid_template', 'The template is invalid', 400, [
                'problems' => array_map('strval', $problems),
            ]);
        }
        self::assertSize($body);

        return $body;
    }

    /**
     * The site's problems and the job warnings of a template that passed `validate()`.
     *
     * @return array{0: list<Problem>, 1: list<string>}
     */
    private function check(mixed $template): array
    {
        $plain = json_decode(JsonValue::encode($template), true);
        $t = Template::fromValidated(is_array($plain) ? $plain : []);

        return [$this->validator->checkSite($t), $this->validator->jobWarnings($t)];
    }

    /**
     * The saved row when `$revision` is its revision, without writing it (a dismissal of the WordPress publish
     * warning, saved beside the template, connectors.md §2.18.5).
     *
     * @return array<string, mixed>
     * @throws TemplateError When the template is gone, or at another revision.
     */
    public function current(string $id, mixed $revision): array
    {
        $revision = self::revision($revision);
        $row = $this->row($id);
        if ($row['revision'] !== $revision) {
            throw self::stale($id, (int) $row['revision'], $revision);
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     * @throws TemplateError `template_not_found` (404).
     */
    private function row(string $id): array
    {
        return $this->templates->find($id) ?? throw new TemplateError(
            'template_not_found',
            sprintf('Template %s not found', $id),
            404,
        );
    }

    private static function revision(mixed $revision): int
    {
        if (! is_int($revision)) {
            throw new TemplateError('invalid_options', 'revision is the template\'s revision, a whole number', 400);
        }

        return $revision;
    }

    /** EmDash `staleTemplate`: the caller read another revision. */
    private static function stale(string $id, int $current, int $given): TemplateError
    {
        return new TemplateError('template_changed', sprintf(
            'Template %s is at revision %d, not %d; read it again',
            $id,
            $current,
            $given,
        ), 409, ['revision' => $current]);
    }

    /**
     * EmDash `changedWhileSaving`: a write landed between the read and the compare-and-set, or the row went.
     *
     * @param array<string, mixed>|null $current
     */
    private static function lost(string $id, ?array $current): TemplateError
    {
        if (null === $current) {
            return new TemplateError('template_not_found', sprintf('Template %s not found', $id), 404);
        }

        return new TemplateError('template_changed', sprintf(
            'Template %s changed while it was being saved; read it again',
            $id,
        ), 409, ['revision' => $current['revision']]);
    }

    private static function nameTaken(string $name): TemplateError
    {
        return new TemplateError('name_taken', sprintf('A template named "%s" already exists', $name), 409);
    }

    private static function invalidFile(string $message): TemplateError
    {
        return new TemplateError('invalid_file', $message, 400);
    }

    /**
     * EmDash `assertTemplateVersion`: an integer `version` other than 1 is refused before anything else.
     */
    private static function assertVersion(mixed $template): void
    {
        $version = self::object($template)['version'] ?? null;
        if (self::isInteger($version) && 1 !== (int) $version) {
            throw new TemplateError('unsupported_template_version', sprintf(
                'This template has format version %d; this version of Flux Importer reads version 1',
                (int) $version,
            ), 400);
        }
    }

    private static function assertSize(mixed $template): void
    {
        $tooLarge = TemplateSize::problem($template);
        if (null !== $tooLarge) {
            throw new TemplateError(TemplateSize::CODE, $tooLarge, TemplateSize::STATUS);
        }
    }

    /** The template's `source.filter`, or null when it has none. */
    private static function filterOf(mixed $template): ?string
    {
        $filter = self::object(self::object($template)['source'] ?? null)['filter'] ?? null;

        return is_string($filter) && '' !== $filter ? $filter : null;
    }

    /** JavaScript's `Number.isInteger`: `1.0` is the integer 1. */
    private static function isInteger(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value);
    }

    /** EmDash's `toISOString()`: UTC with milliseconds. */
    private static function iso(float $seconds): string
    {
        $whole = (int) floor($seconds);

        return gmdate('Y-m-d\TH:i:s', $whole) . sprintf('.%03dZ', (int) floor(($seconds - $whole) * 1000));
    }

    /**
     * A JSON object as a PHP array (`stdClass` included); null for anything else.
     *
     * @return array<int|string, mixed>|null
     */
    private static function object(mixed $value): ?array
    {
        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }

        return is_array($value) && ! array_is_list($value) ? $value : null;
    }
}
