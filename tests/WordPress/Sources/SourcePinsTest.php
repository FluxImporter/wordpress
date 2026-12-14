<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Sources;

use FluxImporter\Api\Endpoints\SourcesEndpoint;
use FluxImporter\Plugin;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Sources\Url\WpHttpTransport;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\WordPress\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * A provider's pin on a real site: the pinned key and `pinned_keys` (version 19) round-trip through MySQL, the
 * schedule's source pin leaves the key out, and Forget (`PATCH sources/{id}` without it) clears both.
 */
final class SourcePinsTest extends TestCase
{
    private const KEY = 'SHA256:ht+qb8ckV14AvQbgJldN09NwZ23vdwTiRnXHtaFRcEY';

    protected function tearDown(): void
    {
        remove_all_filters(ProviderRegistry::FILTER);
        parent::tearDown();
    }

    public function test_a_pin_is_stored_on_a_real_site_and_forget_clears_it(): void
    {
        wp_set_current_user(1);
        add_filter(ProviderRegistry::FILTER, static fn (array $providers): array => array_merge($providers, [
            new class implements SourceProviderInterface {
                private const KEY = 'SHA256:ht+qb8ckV14AvQbgJldN09NwZ23vdwTiRnXHtaFRcEY';

                public function kind(): string
                {
                    return 'pin-files';
                }

                public function parseConfig(array $config): array
                {
                    return $config;
                }

                public function fetchStep(FetchStepInput $in): FetchStepResult
                {
                    if ('refuse' === ($in->config['path'] ?? null)) {
                        throw new ProviderError('AUTH_FAILED', 'refused', 503, null, null, ['hostKey' => self::KEY]);
                    }
                    file_put_contents($in->partPath, "a\n1\n");
                    return FetchStepResult::changed(new LastFetch(
                        LastFetch::iso($in->now()),
                        200,
                        null,
                        null,
                        hash('sha256', "a\n1\n"),
                        4,
                        '',
                    ))->withPin(['hostKey' => self::KEY]);
                }
            },
        ]));
        $c = Plugin::getInstance()->container();
        $sources = $c->get(SourceRepository::class);
        $registry = ProviderRegistry::forSite(new UrlProvider(UrlGuard::forSite(), new WpHttpTransport()));
        $runner = new FetchRunner($sources, $registry, $c->get(CredentialStore::class), $c->get(StagedFiles::class));
        $endpoint = new SourcesEndpoint(
            $sources,
            $registry,
            $c->get(CredentialStore::class),
            $runner,
            $c->get(ScheduleRepository::class),
            new TemplateValidator(),
        );
        $row = $sources->create(['name' => 'Pinned ' . wp_generate_password(6, false), 'kind' => 'pin-files', 'config' => ['path' => 'a.csv']]);
        self::assertIsArray($row);
        $id = (string) $row['id'];
        $armed = Scheduler::sourcePin($row);

        $runner->run($id);

        $pinned = $sources->find($id);
        self::assertIsArray($pinned);
        self::assertSame(['path' => 'a.csv', 'hostKey' => self::KEY], $pinned['config']);
        self::assertSame(['hostKey'], $pinned['pinnedKeys']);
        self::assertSame($armed, Scheduler::sourcePin($pinned));
        self::assertSame(['hostKey'], SourcesEndpoint::json($pinned)['pinnedKeys'] ?? null);

        $request = new WP_REST_Request('PATCH', '/flux-importer/v1/sources/' . $id);
        $request->set_url_params(['id' => $id]);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode(['config' => ['path' => 'refuse']]));
        $answer = $endpoint->update($request);
        self::assertInstanceOf(WP_REST_Response::class, $answer);
        self::assertArrayNotHasKey('pinnedKeys', $answer->get_data());
        $forgotten = $sources->find($id);
        self::assertIsArray($forgotten);
        self::assertSame(['path' => 'refuse'], $forgotten['config']);
        self::assertSame([], $forgotten['pinnedKeys']);

        // A fetch that fails after the key exchange pins too.
        try {
            $runner->run($id);
            self::fail('The fetch should have failed');
        } catch (ProviderError $e) {
            self::assertSame('AUTH_FAILED', $e->errorCode);
        }
        $failed = $sources->find($id);
        self::assertIsArray($failed);
        self::assertSame(self::KEY, $failed['config']['hostKey'] ?? null);
        self::assertSame(['hostKey'], $failed['pinnedKeys']);
        self::assertSame('AUTH_FAILED', $failed['lastError']['code'] ?? null);
    }
}
