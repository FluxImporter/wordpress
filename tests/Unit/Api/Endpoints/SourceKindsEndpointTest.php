<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use Closure;
use FluxImporter\Api\Endpoints\SourcesEndpoint;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\DescribesForm;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\Support\SourcesHarness;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use wpdb;

/**
 * `GET flux-importer/v1/sources/kinds` (EmDash `sources/kinds`): the kinds Pro's providers add through
 * `flux_importer/source_providers`, each with its label and form, for the admin's Sources dialog and wizard.
 */
final class SourceKindsEndpointTest extends TestCase
{
    private const FORM = [
        'label'  => 'Test files',
        'notice' => 'Test files are sent in clear text.',
        'fields' => [
            ['name' => 'host', 'label' => 'Host', 'type' => 'text', 'required' => true],
            ['name' => 'port', 'label' => 'Port', 'type' => 'number', 'default' => 2121],
            ['name' => 'password', 'label' => 'Password', 'type' => 'secret', 'required' => true],
        ],
    ];

    private SourcesHarness $h;

    protected function setUp(): void
    {
        $this->h = new SourcesHarness();
        $GLOBALS['wp_test_current_user_can'] = true;
        $GLOBALS['wp_test_calls'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_test_filters'][ProviderRegistry::FILTER]);
        unset($GLOBALS['wp_test_filters'][ProviderRegistry::SETUPS_FILTER]);
        $this->h->cleanup();
    }

    public function test_the_kinds_route_lists_a_provider_added_through_the_filter(): void
    {
        $this->providers([
            self::described('test-files', static fn (): array => self::FORM),
            self::plain('bare'),
        ]);

        $answer = $this->endpoint()->kinds();

        self::assertSame(200, $answer->get_status());
        self::assertSame(['kinds' => [
            ['kind' => 'bare', 'label' => 'bare', 'form' => null],
            ['kind' => 'test-files', 'label' => 'Test files', 'form' => self::FORM],
        ], 'setups' => []], $answer->get_data());
        self::assertSame([], $GLOBALS['wp_test_calls']['_doing_it_wrong'] ?? []);
    }

    public function test_a_form_s_choice_fields_format_and_suggestion_hints_are_listed(): void
    {
        $form = [
            'label'   => 'Airtable',
            'fields'  => [
                ['name' => 'token', 'label' => 'Token', 'type' => 'secret', 'required' => true],
                ['name' => 'base', 'label' => 'Base', 'type' => 'choice', 'required' => true, 'choices' => [
                    'route' => 'flux-importer-pro/v1/airtable/bases', 'after' => ['token'],
                ]],
            ],
            'format'  => 'jsonl',
            'suggest' => ['key' => '_id', 'referenceMatch' => 'key'],
        ];
        $this->providers([self::described('airtable', static fn (): array => $form)]);

        $kinds = $this->endpoint()->kinds()->get_data()['kinds'];

        self::assertSame([['kind' => 'airtable', 'label' => 'Airtable', 'form' => $form]], $kinds);
    }

    public function test_the_kinds_are_ordered_by_kind_as_emdash_orders_them(): void
    {
        $this->providers([
            self::described('sftp', static fn (): array => ['label' => 'SFTP', 'fields' => []]),
            self::described('ftps', static fn (): array => ['label' => 'FTPS (explicit TLS)', 'fields' => []]),
            self::described('ftp', static fn (): array => ['label' => 'FTP', 'fields' => []]),
        ]);

        $kinds = $this->endpoint()->kinds()->get_data()['kinds'];

        self::assertSame(['ftp', 'ftps', 'sftp'], array_column($kinds, 'kind'));
    }

    public function test_a_malformed_form_is_listed_as_null_without_a_fatal_error(): void
    {
        $this->providers([
            self::described('no-label', static fn (): array => ['fields' => []]),
            self::described('bad-type', static fn (): array => ['label' => 'Bad', 'fields' => [
                ['name' => 'host', 'label' => 'Host', 'type' => 'select'],
            ]]),
            self::described('throws', static function (): array {
                throw new RuntimeException('the form broke');
            }),
            self::described('fine', static fn (): array => self::FORM),
        ]);

        $kinds = $this->endpoint()->kinds()->get_data()['kinds'];

        self::assertSame([
            ['kind' => 'bad-type', 'label' => 'bad-type', 'form' => null],
            ['kind' => 'fine', 'label' => 'Test files', 'form' => self::FORM],
            ['kind' => 'no-label', 'label' => 'no-label', 'form' => null],
            ['kind' => 'throws', 'label' => 'throws', 'form' => null],
        ], $kinds);
        $logged = array_map(
            static fn (string $m): string => html_entity_decode($m, ENT_QUOTES),
            array_column($GLOBALS['wp_test_calls']['_doing_it_wrong'] ?? [], 'message'),
        );
        self::assertCount(3, $logged, 'each malformed form is logged once');
        self::assertStringContainsString('"bad-type" has a malformed form', $logged[1]);
        self::assertStringContainsString('form() failed', $logged[2]);
        self::assertStringNotContainsString('the form broke', $logged[2]);
    }

    public function test_a_form_is_checked_once_when_the_kinds_are_first_listed_not_when_the_registry_loads(): void
    {
        $calls = 0;
        $this->providers([self::described('counted', static function () use (&$calls): array {
            $calls++;
            return ['fields' => []];
        })]);
        $endpoint = $this->endpoint();

        // Under WP-CLI the registry is built as the free plugin loads, before a provider may translate its form.
        self::assertSame(0, $calls);
        $endpoint->kinds();
        $endpoint->kinds();

        self::assertSame(1, $calls);
        self::assertCount(1, $GLOBALS['wp_test_calls']['_doing_it_wrong'] ?? []);
    }

    public function test_url_is_never_listed(): void
    {
        $this->providers([self::described('url', static fn (): array => self::FORM)]);

        self::assertSame(['kinds' => [], 'setups' => []], $this->endpoint()->kinds()->get_data());
    }

    public function test_setups_are_listed_after_the_kinds_in_the_order_they_were_added(): void
    {
        $this->providers([self::described('test-files', static fn (): array => self::FORM)]);
        $relay = self::setupOf('relay-sqlserver', 'SQL Server (through Flux Relay)', 'flux-importer-pro/v1/relay/setup');
        $other = self::setupOf('another', 'Another setup', 'other-plugin/v2/sources/setup');
        $this->setups([$relay, $other]);

        $answer = $this->endpoint()->kinds()->get_data();

        self::assertSame(['test-files'], array_column($answer['kinds'], 'kind'));
        self::assertSame([$relay, $other], $answer['setups']);
        self::assertSame([], $GLOBALS['wp_test_calls']['_doing_it_wrong'] ?? []);
    }

    public function test_a_malformed_setup_is_left_out_without_a_fatal_error(): void
    {
        $good = self::setupOf('good', 'Good', 'my-plugin/v1/setup');
        $this->setups([
            'not an object',
            ['label' => 'No id', 'form' => self::FORM, 'endpoint' => 'my-plugin/v1/setup'],
            self::setupOf('Bad_Id', 'Bad id', 'my-plugin/v1/setup'),
            self::setupOf('no-label', '  ', 'my-plugin/v1/setup'),
            self::setupOf('long-label', str_repeat('x', 101), 'my-plugin/v1/setup'),
            self::setupOf('slash', 'Leading slash', '/my-plugin/v1/setup'),
            self::setupOf('query', 'Query', 'my-plugin/v1/setup?x=1'),
            self::setupOf('no-version', 'No version', 'my-plugin/setup'),
            self::setupOf('long', 'Long endpoint', 'my-plugin/v1/' . str_repeat('a', 190)),
            ['form' => ['label' => 'Bad', 'fields' => [['name' => 'x', 'label' => 'X', 'type' => 'select']]]]
                + self::setupOf('bad-form', 'Bad form', 'my-plugin/v1/setup'),
            $good,
            self::setupOf('good', 'Good again', 'my-plugin/v1/again'),
        ]);

        $setups = $this->endpoint()->kinds()->get_data()['setups'];

        self::assertSame([$good], $setups);
        $logged = array_map(
            static fn (string $m): string => html_entity_decode($m, ENT_QUOTES),
            array_column($GLOBALS['wp_test_calls']['_doing_it_wrong'] ?? [], 'message'),
        );
        self::assertCount(11, $logged, 'each malformed setup is logged once');
        self::assertStringContainsString('Source setup 12 is left out: the id "good" is given twice', $logged[10]);
        self::assertStringContainsString('Source setup 10 is left out: field "x"\'s type', $logged[9]);
    }

    public function test_a_setups_listener_that_throws_lists_none_without_a_fatal_error(): void
    {
        $this->providers([self::described('test-files', static fn (): array => self::FORM)]);
        $GLOBALS['wp_test_filters'][ProviderRegistry::SETUPS_FILTER] = static function (): array {
            throw new RuntimeException('the listener broke');
        };

        $answer = $this->endpoint()->kinds()->get_data();

        self::assertSame(['test-files'], array_column($answer['kinds'], 'kind'), 'the kinds are still listed');
        self::assertSame([], $answer['setups']);
        $logged = array_column($GLOBALS['wp_test_calls']['_doing_it_wrong'] ?? [], 'message');
        self::assertSame(['A listener failed, so no setup is listed'], $logged);
    }

    public function test_setups_are_read_once_when_the_kinds_are_first_listed(): void
    {
        $calls = 0;
        $GLOBALS['wp_test_filters'][ProviderRegistry::SETUPS_FILTER] = static function (array $setups) use (&$calls): array {
            $calls++;
            return $setups;
        };
        $endpoint = $this->endpoint();

        self::assertSame(0, $calls);
        $endpoint->kinds();
        $endpoint->kinds();

        self::assertSame(1, $calls);
    }

    public function test_the_route_comes_before_a_source_s_and_checks_the_capability_as_they_do(): void
    {
        $this->endpoint()->register();
        $routes = $GLOBALS['wp_test_calls']['register_rest_route'];
        $paths = array_column($routes, 'route');
        $kinds = array_search('/sources/kinds', $paths, true);
        $source = array_search('/sources/(?P<id>[A-Za-z0-9-]+)', $paths, true);

        self::assertIsInt($kinds);
        self::assertIsInt($source);
        self::assertLessThan($source, $kinds, 'WordPress takes the first route that matches');
        self::assertSame('GET', $routes[$kinds]['args']['methods']);

        foreach ([true, false] as $can) {
            $GLOBALS['wp_test_current_user_can'] = $can;
            self::assertSame($can, ($routes[$kinds]['args']['permission_callback'])());
            self::assertSame($can, ($routes[$source]['args']['permission_callback'])());
        }
    }

    /**
     * @param list<SourceProviderInterface> $providers
     */
    private function providers(array $providers): void
    {
        $GLOBALS['wp_test_filters'][ProviderRegistry::FILTER] = static fn (array $others): array =>
            array_merge($others, $providers);
    }

    /**
     * @param list<mixed> $setups
     */
    private function setups(array $setups): void
    {
        $GLOBALS['wp_test_filters'][ProviderRegistry::SETUPS_FILTER] = static fn (array $others): array =>
            array_merge($others, $setups);
    }

    /**
     * @return array{id: string, label: string, form: array<string, mixed>, endpoint: string}
     */
    private static function setupOf(string $id, string $label, string $endpoint): array
    {
        return ['id' => $id, 'label' => $label, 'form' => self::FORM, 'endpoint' => $endpoint];
    }

    private function endpoint(): SourcesEndpoint
    {
        $registry = ProviderRegistry::forSite(new UrlProvider(new UrlGuard(false), $this->h->server));
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);

        return new SourcesEndpoint(
            $this->h->sources,
            $registry,
            $this->h->credentials,
            $this->h->runner,
            new ScheduleRepository($wpdb),
            new TemplateValidator(),
        );
    }

    /**
     * @param Closure(): array<string, mixed> $form
     */
    private static function described(string $kind, Closure $form): SourceProviderInterface
    {
        return new class ($kind, $form) implements SourceProviderInterface, DescribesForm {
            public function __construct(private readonly string $kind, private readonly Closure $form)
            {
            }

            public function kind(): string
            {
                return $this->kind;
            }

            public function form(): array
            {
                return ($this->form)();
            }

            public function parseConfig(array $config): array
            {
                return $config;
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                return FetchStepResult::more([]);
            }
        };
    }

    private static function plain(string $kind): SourceProviderInterface
    {
        return new class ($kind) implements SourceProviderInterface {
            public function __construct(private readonly string $kind)
            {
            }

            public function kind(): string
            {
                return $this->kind;
            }

            public function parseConfig(array $config): array
            {
                return $config;
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                return FetchStepResult::more([]);
            }
        };
    }
}
