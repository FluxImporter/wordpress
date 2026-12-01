<?php

declare(strict_types=1);

namespace FluxImporter\Cli;

use Closure;
use FluxImporter\Sources\Provider\FetchOutcome;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Storage\Repositories\SourceRepository;

/**
 * `wp flux-importer fetch <source> [--force]` (spec U16): fetches a saved source to the end in one process. WP-CLI
 * has no time limit, so a fetch that a web request can't finish in its steps (a server that can't resume) finishes
 * here.
 */
final class FetchCommand
{
    public function __construct(
        private readonly SourceRepository $sources,
        private readonly FetchRunner $runner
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
            );
        } catch (ProviderError $e) {
            \WP_CLI::error(sprintf('%s (%s)', $e->getMessage(), $e->errorCode));
            return;
        }
        \WP_CLI::success(true === $outcome->changed ? 'New content fetched.' : 'No change since the last fetch.');
    }

    /**
     * A flag as WP-CLI parses it: `--force` is true and `--no-force` false, but `--force=false` is the string "false".
     */
    private static function flag(mixed $value): bool
    {
        return true === $value || (is_string($value) && true === filter_var($value, FILTER_VALIDATE_BOOLEAN));
    }

    /**
     * Fetches the source named or numbered `$source` to the end.
     *
     * @param  (Closure(string): void)|null $log
     * @throws ProviderError When the source is missing or the fetch fails.
     */
    public function run(string $source, bool $force, ?Closure $log = null): FetchOutcome
    {
        $row = $this->sources->find($source) ?? $this->sources->findByName($source);
        if (null === $row) {
            throw new ProviderError('NOT_FOUND', sprintf('No source has the id or name "%s"', $source), 404);
        }

        return $this->runner->run((string) $row['id'], $force, static function (FetchOutcome $o) use ($log): void {
            if (null !== $log) {
                $log(sprintf('Step %d: %d bytes so far', $o->step, $o->bytes));
            }
        });
    }
}
