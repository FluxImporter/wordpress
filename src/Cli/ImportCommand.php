<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Cli;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Importer\JobException;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\TemplateSize;
use FluxImporter\Template\TemplateValidator;
use JsonException;
use stdClass;

/**
 * `wp flux-importer import --template=<id|file.json> --file=<path> [--delimiter=<c>] [--publish=<bool>] [--dry-run]`
 * (spec S16; parity slice 6, J11): runs a template over a file to the end, in one process. The real run is created
 * directly, without a dry run first; `--dry-run` plans every record and writes nothing.
 *
 * `--template` is a saved template's id, or a JSON file: a template file (`"format": "fluximporter.template"`) or a
 * bare template. A file never overwrites a saved template: a template under the file's name (the file name for a
 * bare template), or under "name (2)", "name (3)", …, with the same JSON is the one that runs; otherwise the file is
 * saved under the first free one of those names. Running the same file twice runs the same template.
 */
final class ImportCommand
{
    public function __construct(
        private readonly TemplateRepository $templates,
        private readonly JobRunner $jobs,
        private readonly TemplateValidator $validator,
        private readonly RecordRepository $records
    ) {
    }

    /**
     * Imports a file with a template.
     *
     * ## OPTIONS
     *
     * --template=<template>
     * : A saved template's id, or a template file. A file never overwrites a saved template: it runs the template of
     * its name with the same JSON, or is saved as "name (2)", "name (3)" and so on.
     *
     * --file=<path>
     * : The file to import.
     *
     * [--delimiter=<c>]
     * : The CSV delimiter. Default: ,
     *
     * [--publish=<bool>]
     * : Write new posts as drafts with false. Default: true
     *
     * [--dry-run]
     * : Plan every record and write nothing.
     *
     * The import runs as WP-CLI's `--user`. Importing users needs one who may do it in WordPress: `create_users` for a
     * new user, `edit_user` for an existing one, `promote_users` to give a role. Without `--user`, each user record
     * fails and says so.
     *
     * ## EXAMPLES
     *
     *     wp flux-importer import --template=members.json --file=members.csv --user=admin
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function __invoke(array $args, array $assoc): void
    {
        unset($args);
        try {
            $job = $this->run($assoc, static fn (string $line) => \WP_CLI::log($line));
        } catch (JobException $e) {
            foreach ((array) ($e->data['problems'] ?? []) as $problem) {
                \WP_CLI::warning(is_array($problem) ? (string) ($problem['message'] ?? '') : (string) $problem);
            }
            \WP_CLI::error(sprintf('%s (%s)', $e->getMessage(), $e->errorCode));
            return;
        }
        if ('completed' === $job['status']) {
            \WP_CLI::success($job['dryRun'] ? 'Dry run complete.' : 'Import complete.');
        } else {
            \WP_CLI::error(sprintf('The job ended %s.', (string) $job['status']));
        }
    }

    /**
     * Runs the import and returns the finished job.
     *
     * @param  array<string, mixed>          $assoc `template`, `file`, `delimiter`, `publish`.
     * @param  (callable(string): void)|null $log
     * @return array<string, mixed>
     * @throws JobException When the template or the file can't be used.
     */
    public function run(array $assoc, ?callable $log = null): array
    {
        $log ??= static function (string $line): void {
            unset($line);
        };
        $file = (string) ($assoc['file'] ?? '');
        if ('' === $file) {
            throw new JobException('file_required', '--file names the file to import');
        }
        $templateId = $this->templateId((string) ($assoc['template'] ?? ''), $log);

        $dryRun = isset($assoc['dry-run']) && self::bool($assoc['dry-run'] ?? true);
        $options = ['publish' => self::bool($assoc['publish'] ?? true), 'dryRun' => $dryRun, 'origin' => 'cli'];
        if (isset($assoc['delimiter']) && '' !== (string) $assoc['delimiter']) {
            $options['delimiter'] = (string) $assoc['delimiter'];
        }
        $id = $this->jobs->create($templateId, new JobSource(JobSource::FILE, $file), $options);
        $job = (array) $this->jobs->get($id);
        foreach ((array) $job['warnings'] as $warning) {
            $log('Warning: ' . (string) $warning);
        }
        $log($dryRun ? 'Dry run: nothing is written.' : 'Importing.');

        $job = $this->jobs->runToEnd($id, static function (array $step) use ($log): void {
            $log(sprintf('Read %d records.', (int) $step['read']));
        });
        $counters = (array) $job['counters'];
        $log(sprintf(
            '%s %d, %s %d, unchanged %d, filtered %d, failed %d.',
            $dryRun ? 'Would create' : 'Created',
            (int) ($counters['created'] ?? 0),
            $dryRun ? 'would update' : 'updated',
            (int) ($counters['updated'] ?? 0),
            (int) ($counters['unchanged'] ?? 0),
            (int) ($counters['filtered'] ?? 0),
            (int) ($counters['failed'] ?? 0),
        ));
        if (is_array($job['error'])) {
            $error = $job['error'];
            $log(sprintf('Error: %s (%s)', (string) ($error['message'] ?? ''), (string) ($error['code'] ?? '')));
        }
        foreach ($this->records->page($id, -1, 100, 'failed') as $row) {
            foreach ($row->errors as $error) {
                $log(sprintf(
                    'Record %d%s: %s: %s',
                    $row->seq + 1,
                    isset($error['field']) ? ', ' . $error['field'] : '',
                    (string) $error['code'],
                    (string) $error['message'],
                ));
            }
        }

        return $job;
    }

    /**
     * @param  callable(string): void $log
     * @throws JobException When the template can't be found or read.
     */
    private function templateId(string $template, callable $log): string
    {
        if ('' === $template) {
            throw new JobException('template_required', '--template names a template id or file');
        }
        if (! is_file($template)) {
            if (null === $this->templates->find($template)) {
                throw new JobException(
                    'template_not_found',
                    sprintf('No template "%s", and no such file', $template),
                    404,
                );
            }
            return $template;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, Generic.PHP.ForbiddenFunctions.Found
        $json = (string) file_get_contents($template);
        try {
            $decoded = JsonValue::decodeTemplate($json);
        } catch (JsonException) {
            $decoded = null;
        }
        // An object whose keys are all numbers stays a stdClass: not a template file, so the validator refuses it.
        if (! $decoded instanceof stdClass && (! is_array($decoded) || array_is_list($decoded))) {
            throw new JobException('invalid_file', 'The template file is not a JSON object');
        }
        $name = pathinfo($template, PATHINFO_FILENAME);
        $description = '';
        $body = $decoded;
        if (is_array($decoded) && 'fluximporter.template' === ($decoded['format'] ?? null)) {
            $body = $decoded['template'] ?? null;
            $name = is_string($decoded['name'] ?? null) && '' !== $decoded['name'] ? $decoded['name'] : $name;
            $description = is_string($decoded['description'] ?? null) ? $decoded['description'] : '';
        }
        $problems = $this->validator->validate($body);
        if ([] !== $problems) {
            throw new JobException('invalid_template', 'The template is invalid', 422, [
                'problems' => array_map('strval', $problems),
            ]);
        }

        $tooLarge = TemplateSize::problem($body);
        if (null !== $tooLarge) {
            throw new JobException(TemplateSize::CODE, $tooLarge, TemplateSize::STATUS);
        }

        // A file never overwrites a saved template. Under its name, or the first free "name (2)", "name (3)", …,
        // a template with the same JSON is the one to run; otherwise the file is saved under the first free name.
        $json = JsonValue::encode($body);
        $candidate = TemplateRepository::fitName($name);
        for ($n = 2;; ++$n) {
            $saved = $this->templates->findByName($candidate);
            if (null === $saved) {
                $saved = $this->templates->create($candidate, $description, $body);
                if (null === $saved) {
                    throw new JobException('template_not_saved', 'The template could not be saved', 500);
                }
                $log(sprintf('Saved the template "%s".', $candidate));
                break;
            }
            if (JsonValue::encode($saved['template']) === $json) {
                break;
            }
            $candidate = TemplateRepository::fitName($name, $n);
        }

        return (string) $saved['id'];
    }

    private static function bool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return ! in_array(strtolower(trim((string) $value)), ['0', 'false', 'no', 'off'], true);
    }
}
