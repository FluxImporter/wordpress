<?php

declare(strict_types=1);

namespace FluxImporter\Cli;

use Closure;
use FluxImporter\Agent\AgentError;
use FluxImporter\Agent\AgentTools;
use FluxImporter\Agent\ToolCatalog;

/**
 * `wp flux-importer agent <tool> [--input=<json>]` (parity slice 14, spec D4): an agent tool from WP-CLI, with the
 * tool's EmDash name and input, its result printed as JSON.
 */
final class AgentCommand
{
    /**
     * @param Closure(): AgentTools    $tools Built on first use.
     * @param (Closure(): string)|null $stdin Reads standard input (`--input=-`); `php://stdin` by default.
     */
    public function __construct(private readonly Closure $tools, private readonly ?Closure $stdin = null)
    {
    }

    /**
     * Runs an agent tool: list_templates, get_template, list_sources, list_schedules, dry_run, start_import,
     * next_batch or import_status. The flow is dry_run, next_batch until `next` is `done`, import_status, then, once
     * the person agrees, start_import and next_batch until `done`.
     *
     * ## OPTIONS
     *
     * <tool>
     * : The tool's name, as in the EmDash plugin's agent tools (`dry_run`; `dry-run` works too).
     *
     * [--input=<json>]
     * : The tool's input as a JSON object, or - to read it from standard input. Default: {}
     *
     * ## EXAMPLES
     *
     *     wp flux-importer agent list_templates --user=admin
     *     wp flux-importer agent dry_run --input='{"templateId":"…","text":"title\nHello"}' --user=admin
     *     wp flux-importer agent next_batch --input='{"id":12}' --user=admin
     *
     * Every tool needs a user who can manage options: pass --user.
     *
     * @param list<string>               $args
     * @param array<string, string|bool> $assoc
     */
    public function __invoke(array $args, array $assoc): void
    {
        $tool = ToolCatalog::fromName((string) ($args[0] ?? ''));
        if (null === $tool) {
            \WP_CLI::error(sprintf(
                'Name a tool: %s.',
                implode(', ', array_keys(ToolCatalog::tools())),
            ));
            return;
        }
        $json = $assoc['input'] ?? '{}';
        if (! is_string($json)) {
            // `--input` with no value reaches the command as true (review M4).
            \WP_CLI::error('[invalid_input] --input takes a JSON object, or - to read one from standard input');
            return;
        }
        if ('-' === $json) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, Generic.PHP.ForbiddenFunctions.Found
            $json = null === $this->stdin ? (string) file_get_contents('php://stdin') : ($this->stdin)();
        }
        if (strlen($json) > AgentTools::REQUEST_MAX_BYTES) {
            \WP_CLI::error(sprintf('[too_large] The input is over %d bytes', AgentTools::REQUEST_MAX_BYTES));
            return;
        }
        $input = json_decode($json, true);
        if (JSON_ERROR_NONE !== json_last_error()) {
            \WP_CLI::error('[invalid_input] --input is not JSON');
            return;
        }
        try {
            $result = ($this->tools)()->call($tool, $input);
        } catch (AgentError $e) {
            if ([] !== $e->details) {
                \WP_CLI::warning((string) wp_json_encode(['details' => $e->details], JSON_UNESCAPED_SLASHES));
            }
            \WP_CLI::error($e->line());
            return;
        }
        \WP_CLI::line((string) wp_json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
