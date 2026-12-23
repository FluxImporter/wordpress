<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\CredentialsEndpoint;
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
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The OAuth checks the credential and source routes make (connectors.md §10.2): a form's credential field, wired into
 * saving a source, and the URLs an OAuth credential may hold.
 */
final class OAuthEndpointsTest extends TestCase
{
    private SourcesHarness $h;

    protected function setUp(): void
    {
        $this->h = new SourcesHarness(oauth: true);
        self::assertNotNull($this->h->oauth);
        $this->h->oauth->signIn('api');
        $this->h->credentials->setOAuth('sheets', 'oauth2-code', ['profile' => 'google', 'clientId' => 'test-google-client-not-real'], 'test-google-secret-not-real');
        $this->h->credentials->set('feed-key', 'test-header-value-not-real', 'header', 'X-Api-Key');
    }

    protected function tearDown(): void
    {
        $this->h->cleanup();
    }

    public function test_saving_a_source_whose_credential_field_names_a_wrong_kind_or_profile_is_bad_config(): void
    {
        foreach (['api' => 'google profile', 'feed-key' => 'must be oauth2-code'] as $name => $says) {
            $answer = $this->create(['account' => $name]);
            self::assertInstanceOf(WP_Error::class, $answer, $name);
            self::assertSame('BAD_CONFIG', $answer->get_error_code());
            self::assertStringContainsString($says, $answer->get_error_message());
        }

        $saved = $this->create(['account' => 'sheets']);
        self::assertInstanceOf(WP_REST_Response::class, $saved);
        self::assertSame(201, $saved->get_status());
    }

    public function test_an_oauth_url_is_https_or_http_on_localhost_on_a_development_site(): void
    {
        $dev = new CredentialsEndpoint($this->h->credentials, $this->h->sources, new UrlGuard(true));
        $live = new CredentialsEndpoint($this->h->credentials, $this->h->sources, new UrlGuard(false));
        $fields = static fn (string $authorize, string $token): array => [
            'authorizeUrl' => $authorize,
            'tokenUrl'     => $token,
            'clientId'     => 'test-client-not-real',
        ];

        $plainHost = $this->put($dev, $fields('http://auth.example.com/authorize', 'https://auth.example.com/token'));
        self::assertInstanceOf(WP_Error::class, $plainHost);
        self::assertStringContainsString('https', $plainHost->get_error_message());
        $plainLive = $this->put($live, $fields('http://localhost:8080/authorize', 'https://auth.example.com/token'));
        self::assertInstanceOf(WP_Error::class, $plainLive);
        self::assertInstanceOf(
            WP_REST_Response::class,
            $this->put($dev, $fields('http://localhost:8080/authorize', 'http://127.0.0.1:8080/token')),
        );
    }

    /**
     * @param array<string, string> $fields
     */
    private function put(CredentialsEndpoint $endpoint, array $fields): WP_REST_Response|WP_Error
    {
        $request = new WP_REST_Request('PUT', '/flux-importer/v1/credentials/local');
        $request->set_url_params(['name' => 'local']);
        $request->set_param('kind', 'oauth2-code');
        $request->set_param('fields', $fields);

        return $endpoint->set($request);
    }

    /**
     * `POST sources` for a Sheets-like source whose form has a Google sign-in field.
     *
     * @param array<string, string> $credentials
     */
    private function create(array $credentials): WP_REST_Response|WP_Error
    {
        $wpdb = $GLOBALS['wpdb'];
        if (! $wpdb instanceof \wpdb) {
            throw new RuntimeException('No wpdb');
        }
        $registry = new ProviderRegistry(new UrlProvider(new UrlGuard(false), $this->h->server), [self::provider()]);
        $endpoint = new SourcesEndpoint(
            $this->h->sources,
            $registry,
            $this->h->credentials,
            $this->h->runner,
            new ScheduleRepository($wpdb),
            new TemplateValidator(),
        );
        $body = ['name' => 'Sheet ' . bin2hex(random_bytes(4)), 'kind' => 'sheets', 'config' => ['credentials' => $credentials]];
        $request = new WP_REST_Request('POST', '/flux-importer/v1/sources');
        foreach ($body as $key => $value) {
            $request->set_param($key, $value);
        }
        $request->set_body((string) wp_json_encode($body));

        return $endpoint->create($request);
    }

    private static function provider(): SourceProviderInterface
    {
        return new class () implements SourceProviderInterface, DescribesForm {
            public function kind(): string
            {
                return 'sheets';
            }

            public function parseConfig(array $config): array
            {
                return $config;
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                throw new RuntimeException('Not fetched here');
            }

            public function form(): array
            {
                return [
                    'label'  => 'Sheets',
                    'fields' => [
                        [
                            'name'     => 'account',
                            'label'    => 'Google account',
                            'type'     => 'credential',
                            'kinds'    => ['oauth2-code'],
                            'profile'  => 'google',
                            'required' => true,
                        ],
                    ],
                ];
            }
        };
    }
}
