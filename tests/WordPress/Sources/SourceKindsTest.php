<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Sources;

use FluxImporter\Api\Endpoints\SourcesEndpoint;
use FluxImporter\Plugin;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\DescribesForm;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Sources\Url\WpHttpTransport;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\WordPress\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET flux-importer/v1/sources/kinds` on a real WordPress: the route is matched before `sources/{id}`, whose pattern
 * also takes "kinds", it checks the capability the other source routes check, a provider a plugin adds through
 * `flux_importer/source_providers` is listed with its form, and a setup added through `flux_importer/source_setups`
 * is listed in `setups`.
 */
final class SourceKindsTest extends TestCase
{
    protected function tearDown(): void
    {
        remove_all_filters(ProviderRegistry::FILTER);
        remove_all_filters(ProviderRegistry::SETUPS_FILTER);
        parent::tearDown();
    }

    public function test_the_kinds_route_answers_and_is_not_taken_for_a_source(): void
    {
        wp_set_current_user(1);

        $answer = $this->call('GET', '/sources/kinds');

        self::assertSame(200, $answer->get_status(), (string) wp_json_encode($answer->get_data()));
        self::assertIsArray($answer->get_data()['kinds'] ?? null);
        self::assertNotContains('url', array_column($answer->get_data()['kinds'], 'kind'));
    }

    public function test_the_kinds_route_refuses_anonymous_users_and_subscribers(): void
    {
        $subscriber = wp_insert_user([
            'user_login' => 'flux-kinds-' . wp_generate_password(6, false),
            'user_pass'  => wp_generate_password(),
            'role'       => 'subscriber',
        ]);
        self::assertIsInt($subscriber);

        foreach ([0 => 401, $subscriber => 403] as $user => $status) {
            wp_set_current_user($user);
            $answer = $this->call('GET', '/sources/kinds');
            self::assertSame($status, $answer->get_status());
            self::assertSame('rest_forbidden', $answer->get_data()['code'] ?? null);
        }
    }

    public function test_a_provider_added_through_the_filter_is_listed_with_its_form(): void
    {
        $form = [
            'label'  => 'Test files',
            'fields' => [
                ['name' => 'host', 'label' => 'Host', 'type' => 'text', 'required' => true],
                ['name' => 'password', 'label' => 'Password', 'type' => 'secret', 'required' => true],
            ],
        ];
        add_filter(ProviderRegistry::FILTER, static fn (array $providers): array => array_merge($providers, [
            new class ($form) implements SourceProviderInterface, DescribesForm {
                /**
                 * @param array<string, mixed> $form
                 */
                public function __construct(private readonly array $form)
                {
                }

                public function kind(): string
                {
                    return 'test-files';
                }

                public function form(): array
                {
                    return $this->form;
                }

                public function parseConfig(array $config): array
                {
                    return $config;
                }

                public function fetchStep(FetchStepInput $in): FetchStepResult
                {
                    return FetchStepResult::more([]);
                }
            },
        ]));
        $c = Plugin::getInstance()->container();
        $endpoint = new SourcesEndpoint(
            $c->get(SourceRepository::class),
            ProviderRegistry::forSite(new UrlProvider(UrlGuard::forSite(), new WpHttpTransport())),
            $c->get(CredentialStore::class),
            $c->get(FetchRunner::class),
            $c->get(ScheduleRepository::class),
            new TemplateValidator(),
        );

        $kinds = $endpoint->kinds()->get_data()['kinds'];

        self::assertContains(['kind' => 'test-files', 'label' => 'Test files', 'form' => $form], $kinds);
        self::assertSame(
            '{"kind":"test-files","label":"Test files","form":{"label":"Test files","fields":[{"name":"host",'
            . '"label":"Host","type":"text","required":true},{"name":"password","label":"Password","type":"secret",'
            . '"required":true}]}}',
            wp_json_encode($kinds[array_search('test-files', array_column($kinds, 'kind'), true)]),
        );
    }

    public function test_a_sql_provider_s_form_keeps_its_format_in_the_kinds_answer(): void
    {
        $form = [
            'label'  => 'MySQL or MariaDB',
            'fields' => [
                ['name' => 'host', 'label' => 'Host', 'type' => 'text', 'required' => true],
                ['name' => 'query', 'label' => 'Query', 'type' => 'textarea', 'required' => true],
            ],
            'format' => 'jsonl',
        ];
        add_filter(ProviderRegistry::FILTER, static fn (array $providers): array => array_merge($providers, [
            new class ($form) implements SourceProviderInterface, DescribesForm {
                /**
                 * @param array<string, mixed> $form
                 */
                public function __construct(private readonly array $form)
                {
                }

                public function kind(): string
                {
                    return 'mysql';
                }

                public function form(): array
                {
                    return $this->form;
                }

                public function parseConfig(array $config): array
                {
                    return $config;
                }

                public function fetchStep(FetchStepInput $in): FetchStepResult
                {
                    return FetchStepResult::more([]);
                }
            },
        ]));

        $c = Plugin::getInstance()->container();
        $endpoint = new SourcesEndpoint(
            $c->get(SourceRepository::class),
            ProviderRegistry::forSite(new UrlProvider(UrlGuard::forSite(), new WpHttpTransport())),
            $c->get(CredentialStore::class),
            $c->get(FetchRunner::class),
            $c->get(ScheduleRepository::class),
            new TemplateValidator(),
        );

        $kinds = $endpoint->kinds()->get_data()['kinds'];

        $mysql = array_column($kinds, null, 'kind')['mysql'] ?? null;
        self::assertIsArray($mysql);
        self::assertSame('jsonl', $mysql['form']['format'], 'The wizard proposes the format the form names.');
        self::assertSame($form, $mysql['form']);
    }

    public function test_a_setup_added_through_the_filter_is_listed_and_a_malformed_one_left_out(): void
    {
        wp_set_current_user(1);
        $setup = [
            'id'       => 'test-relay',
            'label'    => 'Test relay',
            'form'     => [
                'label'  => 'Test relay',
                'fields' => [
                    ['name' => 'address', 'label' => 'Address', 'type' => 'text', 'required' => true],
                    ['name' => 'token', 'label' => 'Token', 'type' => 'secret', 'required' => true],
                ],
            ],
            'endpoint' => 'test-plugin/v1/relay/setup',
        ];
        add_filter(ProviderRegistry::SETUPS_FILTER, static fn (array $setups): array => array_merge($setups, [
            ['id' => 'broken', 'label' => 'Broken', 'form' => [], 'endpoint' => 'test-plugin/v1/broken'],
            $setup,
        ]));
        $doingItWrong = [];
        $listen = static function (string $function, string $message) use (&$doingItWrong): void {
            $doingItWrong[] = $function . ': ' . $message;
        };
        add_action('doing_it_wrong_run', $listen, 10, 2);
        add_filter('doing_it_wrong_trigger_error', '__return_false');
        $c = Plugin::getInstance()->container();
        $endpoint = new SourcesEndpoint(
            $c->get(SourceRepository::class),
            ProviderRegistry::forSite(new UrlProvider(UrlGuard::forSite(), new WpHttpTransport())),
            $c->get(CredentialStore::class),
            $c->get(FetchRunner::class),
            $c->get(ScheduleRepository::class),
            new TemplateValidator(),
        );

        $answer = $endpoint->kinds()->get_data();
        $logged = $doingItWrong;
        $route = $this->call('GET', '/sources/kinds')->get_data();
        remove_action('doing_it_wrong_run', $listen, 10);
        remove_filter('doing_it_wrong_trigger_error', '__return_false');

        self::assertSame([$setup], $answer['setups']);
        self::assertCount(1, $logged);
        self::assertStringContainsString('Source setup 1 is left out', $logged[0]);
        self::assertIsArray($route['setups'] ?? null, 'the route answers setups too');
    }

    /**
     * @param array<string, mixed> $body
     */
    private function call(string $method, string $route, array $body = []): WP_REST_Response
    {
        $request = new WP_REST_Request($method, '/flux-importer/v1' . $route);
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_ensure_response(rest_do_request($request));
    }
}
