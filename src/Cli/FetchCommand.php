<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Cli;

use Closure;
use FluxImporter\Sources\Provider\FetchOutcome;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Url\Paging;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;

/**
 * `wp flux-importer fetch <source> [--force] [--template=<template>]` (spec U16): fetches a saved source to the end in
 * one process. WP-CLI has no time limit, so a fetch that a web request can't finish in its steps (a server that can't
 * resume, a paged feed with a slow page) finishes here. `--template` fetches every page the template's `source.paging`
 * pages through (WordPress Task 28).
 */
final class FetchCommand
{
    public function __construct(
        private readonly SourceRepository $sources,
        private readonly FetchRunner $runner,
        private readonly ?TemplateRepository $templates = null
    ) {
    }

    /**
     * Fetches a saved source.
     *
     * ## OPTIONS
     *
     * <source>
     * : The source's id or name.
     *
     * [--force]
     * : Fetch it whole, without asking the server whether it changed.
     *
     * [--template=<template>]
     * : A template's id or name: fetch every page its source block pages through, as its imports and schedules do.
     *
     * @param list<string>               $args
     * @param array<string, string|bool> $assoc
     */
    public function __invoke(array $args, array $assoc): void
    {
        try {
            $outcome = $this->run(
                (string) ($args[0] ?? ''),
                self::flag(\WP_CLI\Utils\get_flag_value($assoc, 'force', false)),
                static fn (string $line) => \WP_CLI::log($line),
                is_string($assoc['template'] ?? null) ? $assoc['template'] : null,
            );
        } catch (ProviderError $e) {
            \WP_CLI::error(sprintf('%s (%s)', $e->getMessage(), $e->errorCode));
            return;
        }
        $pages = $outcome->fetch?->pages;
        \WP_CLI::success(match (true) {
            true !== $outcome->changed => 'No change since the last fetch.',
            null !== $outcome->fetch?->paged && null !== $pages => sprintf('New content fetched: %d pages.', $pages),
            default => 'New content fetched.',
        });
    }

    /**
     * A flag as WP-CLI parses it: `--force` is true and `--no-force` false, but `--force=false` is the string "false".
     */
    private static function flag(mixed $value): bool
    {
        return true === $value || (is_string($value) && true === filter_var($value, FILTER_VALIDATE_BOOLEAN));
    }

    /**
     * Fetches the source named or numbered `$source` to the end, every page the template `$template` (an id or a
     * name) pages through when given.
     *
     * @param  (Closure(string): void)|null $log
     * @throws ProviderError When the source or the template is missing, or the fetch fails.
     */
    public function run(string $source, bool $force, ?Closure $log = null, ?string $template = null): FetchOutcome
    {
        $row = $this->sources->find($source) ?? $this->sources->findByName($source);
        if (null === $row) {
            throw new ProviderError('NOT_FOUND', sprintf('No source has the id or name "%s"', $source), 404);
        }
        $paged = null;
        if (null !== $template) {
            $found = $this->templates?->find($template) ?? $this->templates?->findByName($template);
            if (null === $found) {
                throw new ProviderError('NOT_FOUND', sprintf('No template has the id or name "%s"', $template), 404);
            }
            $paged = is_array($found['template'] ?? null) ? Paging::of($found['template']['source'] ?? null) : null;
        }

        return $this->runner->run(
            (string) $row['id'],
            $force,
            static function (FetchOutcome $o) use ($log): void {
                if (null !== $log) {
                    $log(sprintf('Step %d: %d bytes so far', $o->step, $o->bytes));
                }
            },
            $paged,
        );
    }
}
