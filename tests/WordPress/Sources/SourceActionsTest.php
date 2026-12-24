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
use RuntimeException;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The source actions an add-on follows (`connectors.md` §11.6, Wave 5 Task 24): `flux_importer_source_saved` after
 * each save of a source through its routes, and `flux_importer_source_deleted` after a delete. A refused save fires
 * nothing, and neither does a write a fetch makes. A listener that throws never undoes the save.
 */
final class SourceActionsTest extends TestCase
{
    /** @var list<array{string, array<int, mixed>}> */
    private array $fired = [];

    private SourcesEndpoint $endpoint;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        add_filter(ProviderRegistry::FILTER, [self::class, 'addProvider']);
        $c = Plugin::getInstance()->container();
        $this->endpoint = new SourcesEndpoint(
            $c->get(SourceRepository::class),
            ProviderRegistry::forSite(new UrlProvider(UrlGuard::forSite(), new WpHttpTransport())),
            $c->get(CredentialStore::class),
            $c->get(FetchRunner::class),
            $c->get(ScheduleRepository::class),
            new TemplateValidator(),
        );
        add_action(SourcesEndpoint::SOURCE_SAVED, [$this, 'saved'], 10, 4);
        add_action(SourcesEndpoint::SOURCE_DELETED, [$this, 'deleted'], 10, 3);
    }

    protected function tearDown(): void
    {
        remove_all_actions(SourcesEndpoint::SOURCE_SAVED);
        remove_all_actions(SourcesEndpoint::SOURCE_DELETED);
        remove_filter(ProviderRegistry::FILTER, [self::class, 'addProvider']);
        parent::tearDown();
    }

    public function test_source_saved_and_deleted_actions_fire(): void
    {
        $created = $this->send('create', ['name' => 'Shop', 'kind' => 'test-shop', 'config' => ['store' => 'a.example.com']]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $id = (string) $created->get_data()['id'];
        $first = ['store' => 'a.example.com'];
        self::assertSame([[SourcesEndpoint::SOURCE_SAVED, [$id, $first, null, 'test-shop']]], $this->fired, 'a new source has no previous config');

        $this->fired = [];
        $changed = $this->send('update', ['config' => ['store' => 'b.example.com', 'push' => true]], $id);
        self::assertSame(200, $changed->get_status(), (string) wp_json_encode($changed->get_data()));
        $second = ['store' => 'b.example.com', 'push' => true];
        self::assertSame([[SourcesEndpoint::SOURCE_SAVED, [$id, $second, $first, 'test-shop']]], $this->fired);

        $this->fired = [];
        self::assertSame(200, $this->send('update', ['name' => 'Shop products'], $id)->get_status());
        self::assertSame([[SourcesEndpoint::SOURCE_SAVED, [$id, $second, $second, 'test-shop']]], $this->fired, 'a rename is a save too');

        // A refused save fires nothing: a name taken, a source that isn't there.
        $this->fired = [];
        self::assertSame(409, $this->send('create', ['name' => 'Shop products', 'kind' => 'test-shop', 'config' => $first])->get_status());
        self::assertSame(404, $this->send('update', ['name' => 'Other'], 'no-such-source')->get_status());
        self::assertSame([], $this->fired);

        // A write a fetch makes goes through the repository, not the routes: no action.
        $repository = Plugin::getInstance()->container()->get(SourceRepository::class);
        $row = $repository->find($id);
        self::assertIsArray($row);
        self::assertNotNull($repository->update($id, (int) $row['revision'], ['lastError' => ['code' => 'HTTP_ERROR']]));
        self::assertSame([], $this->fired);

        // A URL source has no config: its actions carry [] and the kind url.
        $url = $this->send('create', ['name' => 'Feed', 'url' => 'https://example.com/feed.csv']);
        self::assertSame(201, $url->get_status(), (string) wp_json_encode($url->get_data()));
        $urlId = (string) $url->get_data()['id'];
        self::assertSame([[SourcesEndpoint::SOURCE_SAVED, [$urlId, [], null, 'url']]], $this->fired);

        $this->fired = [];
        self::assertSame(200, $this->send('delete', [], $id)->get_status());
        self::assertSame(200, $this->send('delete', [], $urlId)->get_status());
        self::assertSame([
            [SourcesEndpoint::SOURCE_DELETED, [$id, $second, 'test-shop']],
            [SourcesEndpoint::SOURCE_DELETED, [$urlId, [], 'url']],
        ], $this->fired);
        self::assertSame(404, $this->send('delete', [], $id)->get_status());
        self::assertCount(2, $this->fired, 'a delete of a source that is gone fires nothing');
    }

    public function test_a_listener_with_fewer_arguments_gets_the_first_ones(): void
    {
        $short = [];
        add_action(SourcesEndpoint::SOURCE_SAVED, static function (string $id, array $config, ?array $previous) use (&$short): void {
            $short[] = [$id, $config, $previous];
        }, 10, 3);
        add_action(SourcesEndpoint::SOURCE_DELETED, static function (string $id, array $config) use (&$short): void {
            $short[] = [$id, $config];
        }, 10, 2);

        $id = (string) $this->send('create', ['name' => 'Shop', 'kind' => 'test-shop', 'config' => ['store' => 'a.example.com']])->get_data()['id'];
        $this->send('delete', [], $id);

        self::assertSame([[$id, ['store' => 'a.example.com'], null], [$id, ['store' => 'a.example.com']]], $short);
    }

    public function test_a_throwing_listener_never_undoes_the_save(): void
    {
        $throw = static function (): void {
            throw new RuntimeException('the add-on broke');
        };
        add_action(SourcesEndpoint::SOURCE_SAVED, $throw);
        add_action(SourcesEndpoint::SOURCE_DELETED, $throw);

        $created = $this->send('create', ['name' => 'Shop', 'kind' => 'test-shop', 'config' => ['store' => 'a.example.com']]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $id = (string) $created->get_data()['id'];
        $updated = $this->send('update', ['config' => ['store' => 'b.example.com']], $id);
        self::assertSame(200, $updated->get_status(), (string) wp_json_encode($updated->get_data()));
        $repository = Plugin::getInstance()->container()->get(SourceRepository::class);
        self::assertSame(['store' => 'b.example.com'], $repository->find($id)['config'] ?? null);

        self::assertSame(200, $this->send('delete', [], $id)->get_status());
        self::assertNull($repository->find($id));
    }

    /**
     * @param array<int, mixed> $args
     */
    public function saved(mixed ...$args): void
    {
        $this->fired[] = [SourcesEndpoint::SOURCE_SAVED, $args];
    }

    /**
     * @param array<int, mixed> $args
     */
    public function deleted(mixed ...$args): void
    {
        $this->fired[] = [SourcesEndpoint::SOURCE_DELETED, $args];
    }

    /**
     * A provider with a form, as an add-on registers one.
     *
     * @param  list<SourceProviderInterface> $providers
     * @return list<SourceProviderInterface>
     */
    public static function addProvider(array $providers): array
    {
        $providers[] = new class () implements SourceProviderInterface, DescribesForm {
            public function kind(): string
            {
                return 'test-shop';
            }

            public function form(): array
            {
                return [
                    'label'  => 'Test shop',
                    'fields' => [
                        ['name' => 'store', 'label' => 'Store', 'type' => 'text', 'required' => true],
                        ['name' => 'push', 'label' => 'Push changes', 'type' => 'boolean'],
                    ],
                ];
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

        return $providers;
    }

    /**
     * Calls one of the endpoint's handlers as WordPress's routing does.
     *
     * @param array<string, mixed> $body
     */
    private function send(string $handler, array $body, ?string $id = null): WP_REST_Response
    {
        $request = new WP_REST_Request('create' === $handler ? 'POST' : ('delete' === $handler ? 'DELETE' : 'PATCH'));
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }
        if (null !== $id) {
            $request->set_url_params(['id' => $id]);
        }

        $answer = $this->endpoint->{$handler}($request);

        return $answer instanceof \WP_Error ? rest_convert_error_to_response($answer) : rest_ensure_response($answer);
    }
}
