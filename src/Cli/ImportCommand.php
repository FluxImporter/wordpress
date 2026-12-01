<?php

declare(strict_types=1);

namespace FluxImporter\Cli;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Importer\JobException;
use FluxImporter\Importer\JobRunner;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\TemplateValidator;
use JsonException;

/**
 * `wp flux-importer import --template=<id|file.json> --file=<path> [--delimiter=<c>] [--publish=<bool>]` (spec S16):
 * runs a template over a file to the end, in one process.
 *
 * `--template` is a saved template's id, or a JSON file: a template file (`"format": "fluximporter.template"`) or a
 * bare template. A file's template is saved under its name (the file name for a bare template), and saved again
 * when it changed, so running the same file twice runs the same template.
 */
final class ImportCommand
{
    public function __construct(
        private readonly TemplateRepository $templates,
        private readonly JobRunner $jobs,
        private readonly TemplateValidator $validator
    ) {
    }

    /**
     * Imports a file with a template.
     *
     * ## OPTIONS
     *
     * --template=<template>
     * : A saved template's id, or a template file.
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
            \WP_CLI::success('Import complete.');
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

        $options = ['publish' => self::bool($assoc['publish'] ?? true)];
        if (isset($assoc['delimiter']) && '' !== (string) $assoc['delimiter']) {
            $options['delimiter'] = (string) $assoc['delimiter'];
        }
        $job = $this->jobs->create($templateId, $file, $options);
        foreach ((array) ($job['stats']['warnings'] ?? []) as $warning) {
            $log('Warning: ' . (string) $warning);
        }
        $log(sprintf('Importing %d records.', (int) $job['total']));

        $job = $this->jobs->runToEnd((int) $job['id'], static function (array $step) use ($log): void {
            $log(sprintf('Processed %d of %d.', (int) ($step['stats']['processed'] ?? 0), (int) $step['total']));
        });
        $stats = (array) $job['stats'];
        $log(sprintf(
            'Created %d, updated %d, skipped %d, filtered %d, failed %d.',
            (int) ($stats['created'] ?? 0),
            (int) ($stats['updated'] ?? 0),
            (int) ($stats['skipped'] ?? 0),
            (int) ($stats['filtered'] ?? 0),
            (int) ($stats['failed'] ?? 0),
        ));
        foreach ((array) ($stats['errors'] ?? []) as $error) {
            $log('Error: ' . (string) $error);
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
            $decoded = JsonValue::decode($json);
        } catch (JsonException) {
            $decoded = null;
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new JobException('invalid_file', 'The template file is not a JSON object');
        }
        $name = pathinfo($template, PATHINFO_FILENAME);
        $description = '';
        $body = $decoded;
        if ('fluximporter.template' === ($decoded['format'] ?? null)) {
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

        $saved = $this->templates->findByName($name);
        if (null === $saved) {
            $saved = $this->templates->create($name, $description, $body);
            if (null === $saved) {
                throw new JobException('template_not_saved', 'The template could not be saved', 500);
            }
            $log(sprintf('Saved the template "%s".', $name));
        } elseif (JsonValue::encode($saved['template']) !== JsonValue::encode($body)) {
            $saved = $this->templates->update((string) $saved['id'], (int) $saved['revision'], [
                'template'    => $body,
                'description' => $description,
            ]);
            if (null === $saved) {
                throw new JobException('template_not_saved', 'The template changed while it was being saved', 409);
            }
            $log(sprintf('Updated the template "%s".', $name));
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
