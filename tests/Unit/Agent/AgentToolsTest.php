<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Agent;

use FluxImporter\Agent\AgentError;
use FluxImporter\Agent\AgentTools;
use FluxImporter\Agent\ToolCatalog;
use FluxImporter\Api\Endpoints\AgentEndpoint;
use FluxImporter\Importer\RecordWriter;
use FluxImporter\Importer\TermResolver;
use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\Journal;
use FluxImporter\Jobs\RecordPlanner;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Jobs\Revert;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\TemplateEngine;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\Support\MemoryLock;
use FluxImporter\Tests\Support\SourcesHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Parity slice 14 (spec D2-D6): every EmDash agent tool has a WordPress counterpart with the same inputs, and every
 * one needs `manage_options`.
 */
final class AgentToolsTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/shared/agent-tools.json';

    /** WordPress's job ids are integers (spec D6): these properties differ from EmDash's string ids. */
    private const JOB_IDS = ['next_batch' => 'id', 'import_status' => 'id', 'start_import' => 'dryRunId'];

    /** The JSON Schema keywords compared with EmDash's. */
    private const KEYWORDS = ['type', 'minimum', 'maximum', 'minLength', 'maxLength', 'pattern', 'enum'];

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function emdashTools(): array
    {
        $fixture = json_decode((string) file_get_contents(self::FIXTURE), true);
        self::assertIsArray($fixture);
        $cases = [];
        foreach ($fixture['tools'] as $tool) {
            $cases[(string) $tool['name']] = [$tool];
        }

        return $cases;
    }

    /**
     * @param array<string, mixed> $emdash
     */
    #[DataProvider('emdashTools')]
    public function test_every_emdash_tool_has_a_wordpress_counterpart(array $emdash): void
    {
        $name = (string) $emdash['name'];
        self::assertTrue(ToolCatalog::has($name), $name . ' has no WordPress tool');
        $tool = ToolCatalog::tools()[$name];

        // The ability, the REST route and the WP-CLI command all name it.
        self::assertSame('flux-importer/' . str_replace('_', '-', $name), $tool['ability']);
        self::assertMatchesRegularExpression('/^[a-z0-9-]+\/[a-z0-9-]+$/', $tool['ability']);
        self::assertSame($name, ToolCatalog::fromName($tool['ability']));
        self::assertSame($name, ToolCatalog::fromName($name));
        self::assertSame($name, ToolCatalog::fromName(str_replace('_', '-', $name)));
        self::assertMatchesRegularExpression('#^agent/(?P<tool>[a-z_]+)$#', 'agent/' . $name);

        // Clients ask before the same tools.
        self::assertSame((bool) $emdash['destructive'], $tool['destructive'], $name);
        self::assertSame(! $emdash['destructive'] && 'dry_run' !== $name, $tool['readonly'], $name);

        // The same inputs.
        $theirs = $emdash['input'];
        $ours = $tool['input'];
        self::assertSame('object', $ours['type']);
        self::assertSame(array_keys($theirs['properties']), array_keys($ours['properties']), $name);
        self::assertSame($theirs['required'] ?? [], $ours['required'] ?? [], $name);
        self::assertSame(
            $theirs['additionalProperties'] ?? null,
            $ours['additionalProperties'] ?? null,
            $name . ': strictness',
        );
        foreach ($theirs['properties'] as $property => $schema) {
            if ((self::JOB_IDS[$name] ?? null) === $property) {
                self::assertSame(['integer', 'string'], $ours['properties'][$property]['type'], $name . '.' . $property);
                continue;
            }
            foreach (self::KEYWORDS as $keyword) {
                self::assertSame(
                    $schema[$keyword] ?? null,
                    $ours['properties'][$property][$keyword] ?? null,
                    sprintf('%s.%s %s', $name, $property, $keyword),
                );
            }
        }
    }

    public function test_wordpress_has_no_tool_emdash_lacks(): void
    {
        $names = array_keys(self::emdashTools());
        sort($names);
        $ours = array_keys(ToolCatalog::tools());
        sort($ours);

        self::assertSame($names, $ours);
        self::assertCount(8, $ours);
    }

    public function test_the_rest_route_takes_every_tool_name(): void
    {
        $GLOBALS['wp_test_calls']['register_rest_route'] = [];
        (new AgentEndpoint(static fn (): AgentTools => self::fail('no tool runs')))->register();

        $routes = $GLOBALS['wp_test_calls']['register_rest_route'];
        self::assertCount(1, $routes);
        self::assertSame('flux-importer/v1', $routes[0]['namespace']);
        self::assertSame('POST', $routes[0]['args']['methods']);
        foreach (array_keys(ToolCatalog::tools()) as $tool) {
            self::assertMatchesRegularExpression('#^' . $routes[0]['route'] . '$#', '/agent/' . $tool);
        }
    }

    public function test_requires_manage_options(): void
    {
        $h = new SourcesHarness();
        try {
            $tools = self::tools($h);
            $GLOBALS['wp_test_calls']['rest_validate_value_from_schema'] = [];
            $GLOBALS['wp_test_current_user_can'] = false;
            foreach (array_keys(ToolCatalog::tools()) as $tool) {
                try {
                    $tools->call($tool, ['id' => 1, 'templateId' => 't', 'text' => 'a', 'dryRunId' => 1]);
                    self::fail($tool . ' ran without manage_options');
                } catch (AgentError $e) {
                    self::assertSame('forbidden', $e->errorCode, $tool);
                    self::assertSame(403, $e->status, $tool);
                }
            }
            // Refused before the input is even read.
            self::assertSame([], $GLOBALS['wp_test_calls']['rest_validate_value_from_schema']);

            // The plugin's filter can take the capability away, as from its REST routes.
            $GLOBALS['wp_test_current_user_can'] = true;
            $deny = static fn (): bool => false;
            add_filter('flux-importer/user/can-manage-options', $deny);
            try {
                $tools->call('list_templates', []);
                self::fail('list_templates ran with the capability filtered away');
            } catch (AgentError $e) {
                self::assertSame('forbidden', $e->errorCode);
            }
            remove_filter('flux-importer/user/can-manage-options', $deny);

            // With it, the same call runs.
            self::assertSame(['items' => [], 'hasMore' => false], $tools->call('list_templates', []));
        } finally {
            $h->cleanup();
        }
    }

    public function test_an_unknown_tool_is_refused_and_input_must_be_an_object(): void
    {
        $h = new SourcesHarness();
        try {
            $tools = self::tools($h);
            $GLOBALS['wp_test_current_user_can'] = true;
            try {
                $tools->call('delete_everything', []);
                self::fail('an unknown tool ran');
            } catch (AgentError $e) {
                self::assertSame('unknown_tool', $e->errorCode);
                self::assertSame(404, $e->status);
            }
            try {
                $tools->call('get_template', ['a', 'b']);
                self::fail('a list was taken as input');
            } catch (AgentError $e) {
                self::assertSame('invalid_input', $e->errorCode);
            }
            $GLOBALS['wp_test_rest_validate'] = new \WP_Error('rest_invalid_param', 'input[id] is not of type string.');
            try {
                $tools->call('get_template', ['id' => 5]);
                self::fail('an invalid input ran');
            } catch (AgentError $e) {
                self::assertSame('invalid_input', $e->errorCode);
                self::assertSame('input[id] is not of type string.', $e->getMessage());
            }
        } finally {
            $h->cleanup();
        }
    }

    public function test_an_unexpected_failure_is_internal_error_without_its_text(): void
    {
        $h = new SourcesHarness();
        try {
            $GLOBALS['wp_test_current_user_can'] = true;
            $broken = new class () extends \wpdb {
                /** @return list<array<string, mixed>> */
                public function get_results(string $query, string $output = ARRAY_A): array
                {
                    unset($query, $output);
                    throw new \RuntimeException('secret /srv/www/wp-config.php detail');
                }
            };
            try {
                self::tools($h, new TemplateRepository($broken))->call('list_templates', []);
                self::fail('the failure was not reported');
            } catch (AgentError $e) {
                self::assertSame('internal_error', $e->errorCode);
                self::assertSame(500, $e->status);
                self::assertStringNotContainsString('secret', $e->getMessage());
            }
        } finally {
            $h->cleanup();
        }
    }

    /**
     * The tools over the unit suite's in-memory database; `$broken` replaces the templates' repository.
     */
    private static function tools(SourcesHarness $h, ?TemplateRepository $broken = null): AgentTools
    {
        /** @var wpdb $db */
        $db = $GLOBALS['wpdb'];
        $templates = new TemplateRepository($db);
        $jobs = new JobRepository($db);
        $records = new RecordRepository($db);
        $journal = new Journal($db);
        $terms = new TermResolver();
        $writer = new RecordWriter($terms);
        $runner = new JobRunner(
            $templates,
            $jobs,
            $records,
            new RecordPlanner($writer, $terms),
            $writer,
            new TemplateEngine(),
            new ReaderFactory(),
            new TemplateValidator(),
            new FileRepository($db),
            $h->sources,
            $h->staged,
            new MemoryLock(),
            $journal,
            new Revert($writer, $journal, $records),
        );

        return new AgentTools(
            $runner,
            $jobs,
            $records,
            $broken ?? $templates,
            $h->sources,
            new ScheduleRepository($db),
            $h->runner,
            $h->staged,
        );
    }
}
