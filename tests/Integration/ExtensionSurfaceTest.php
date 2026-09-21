<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Integration;

use FluxImporter\Api\Endpoints\PrepareImportEndpoint;
use FluxImporter\Api\Endpoints\ProcessImportEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\ImporterValidator;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Core\SourceRegistry;
use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Importer\ImportBudget;
use FluxImporter\Destination\DestinationFactory;
use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Importer\ImportEngine;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Importer\ReconciliationService;
use FluxImporter\Queue\TransientChunkQueue;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use FluxImporter\Tests\Support\FakeExtension;
use FluxImporter\Tests\Support\ThrowingDestination;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;
use wpdb;

/**
 * Tasks 1-6 each proved one hook fires with the right arguments. That proves almost nothing
 * about what a third party cares about: whether an extension that claims a field, reshapes a
 * value, persists it, resolves an existing entity, adds a transform, and watches a run all at
 * once actually sees every one of those take effect in a single import. FakeExtension registers
 * against the whole §19.4 surface the way a real plugin's Hooks/ classes would, and this test
 * runs one small import through it end to end.
 */
final class ExtensionSurfaceTest extends TestCase
{
    private wpdb $wpdb;
    private ImporterRepository $importers;
    private LogRepository $logs;
    private PrepareImportEndpoint $prepare;
    private ProcessImportEndpoint $process;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_actions'] = [];
        $GLOBALS['wp_test_http_calls'] = [];
        $GLOBALS['wp_test_http_queue'] = [];
        $GLOBALS['wp_test_transients'] = [];
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];
        $GLOBALS['wp_test_terms'] = [];
        $GLOBALS['wp_test_post_id_seq'] = 0;
        $GLOBALS['wp_test_users'] = [];
        $GLOBALS['wp_test_usermeta'] = [];
        $GLOBALS['wp_test_user_id_seq'] = 0;
        $GLOBALS['wp_test_term_store'] = [];
        $GLOBALS['wp_test_termmeta'] = [];
        $GLOBALS['wp_test_term_id_seq'] = 0;
        $GLOBALS['wp_test_insert_override'] = null;
        $GLOBALS['wp_test_update_override'] = null;
        $GLOBALS['wp_test_set_terms_override'] = null;
        SourceRegistry::reset();
        DestinationRegistry::reset();

        $this->wpdb = new wpdb();
        $this->importers = new ImporterRepository($this->wpdb);
        $this->logs = new LogRepository($this->wpdb);
        $files = new FileRepository($this->wpdb);
        $queue = new TransientChunkQueue();

        $factory = new SourceFactory();
        $resolver = new FileResolver($files);
        $validator = new ImporterValidator($factory, SourceRegistry::getInstance());
        $reconciliation = new ReconciliationService();
        $filter = new RecordFilter();
        $processor = new ChunkedProcessor(
            $queue,
            new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance())),
            new ImportBudget(memoryLimitBytes: 1024 * 1024 * 1024),
        );

        $this->prepare = new PrepareImportEndpoint(
            $this->importers,
            $this->logs,
            $factory,
            $resolver,
            $validator,
            $filter,
            $reconciliation,
            $queue,
            new SettingsStore(new SettingsSchema()),
        );
        $this->process = new ProcessImportEndpoint($this->importers, $this->logs, $processor);
    }

    /**
     * @return array<string, mixed>
     */
    private function fieldMapping(): array
    {
        return [
            'title_source' => 'name',
            'sku'          => 'meta_sku',
            'price'        => ['field' => 'meta_price_raw', 'transform' => FakeExtension::TRANSFORM_NAME],
            'note'         => 'meta_note',
            'extra'        => 'demo_custom',
        ];
    }

    private function queueOneRecord(): void
    {
        $payload = json_encode([
            ['name' => 'Widget', 'sku' => 'sku-1', 'price' => '10', 'note' => 'hello', 'extra' => 'club-priority'],
        ]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];
    }

    public function test_a_registered_extension_composes_across_the_whole_surface(): void
    {
        // A post that already exists, but not through Flux Importer -- it carries neither the
        // importer-id nor the unique-value meta the core lookup keys on. Only the extension's
        // own lookup (the WooCommerce-SKU case §3.4 names) knows it is the record's match.
        $legacyId = wp_insert_post(['post_title' => 'Legacy Widget', 'post_type' => 'post']);
        self::assertIsInt($legacyId);

        // Keyed on the raw SKU, not on "sku=sku-1": the frozen hook hands a listener the bare
        // value for a single-field identity, which is the only shape a real SKU index has.
        $extension = new FakeExtension(['sku-1' => $legacyId]);
        $extension->register();

        $this->queueOneRecord();

        $importerId = $this->importers->create([
            'id'            => 'imp-extension-surface',
            'name'          => 'Extension surface',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/widgets'],
            'field_mapping' => $this->fieldMapping(),
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $importerId);
        $prep = $this->prepare->handle($req);
        self::assertSame(1, $prep->get_data()['data']['total_records']);
        $logId = (int) $prep->get_data()['data']['log_id'];

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->process->handle($req);
        self::assertSame('completed', $resp->get_data()['data']['status']);

        // Exact membership and order, not "contains": a paused/failure action anywhere here, a
        // missing stage, or a duplicated one would all be regressions this must catch. The
        // second entry is record_updated rather than record_created precisely because
        // find_existing_post resolved the legacy post above -- disable that hook and the core
        // lookup alone finds nothing, so the run creates instead, and this sequence changes.
        self::assertSame(
            [
                'flux_importer/import/started',
                'flux_importer/import/record_updated',
                'flux_importer/import/chunk_completed',
                'flux_importer/import/completed',
            ],
            $extension->actions(),
        );

        $row = $this->logs->find($logId);
        self::assertSame('completed', $row['status']);
        // No unknown_destination or unknown_transform warning slipped through -- every field
        // and transform this record touched was actually claimed by something.
        self::assertSame([], $row['stats']['warnings']);

        // Exactly one post exists, and it is the legacy one: a second post here would mean
        // find_existing_post's answer was ignored and the run created a duplicate instead of
        // updating the entity the extension pointed at.
        self::assertCount(1, $GLOBALS['wp_test_posts']);
        self::assertArrayHasKey($legacyId, $GLOBALS['wp_test_posts']);
        self::assertSame('Widget', $GLOBALS['wp_test_posts'][$legacyId]['post_title']);

        $meta = $GLOBALS['wp_test_postmeta'][$legacyId];
        self::assertSame('sku-1', $meta['sku']);
        // flux_importer/mapping/transform/{name}: the registry has never heard of
        // FakeExtension::TRANSFORM_NAME; only the per-name filter could have doubled this.
        self::assertSame('20', $meta['price_raw']);
        // flux_importer/map_field_value: reshaped independently of the transform above.
        self::assertSame('HELLO!', $meta['note']);
        // flux_importer/mapped_data: a meta key the mapping never named.
        self::assertSame(FakeExtension::ADDED_META_VALUE, $meta[FakeExtension::ADDED_META_KEY]);
        // flux_importer/is_custom_handler_field + flux_importer/handle_custom_field: a
        // demo_-prefixed field core has no routing for, claimed and persisted by the
        // extension alone -- without either half of that pair this key would not exist.
        self::assertSame('club-priority', $meta[FakeExtension::CUSTOM_FIELD_TARGET]);
    }

    public function test_the_same_extension_against_a_throwing_destination_ends_the_run_failed(): void
    {
        $extension = new FakeExtension();
        $extension->register();

        add_filter(
            'flux_importer/destinations',
            static fn (array $destinations): array => array_merge(
                $destinations,
                ['post' => ThrowingDestination::class],
            ),
        );

        $this->queueOneRecord();

        $importerId = $this->importers->create([
            'id'            => 'imp-extension-surface-fails',
            'name'          => 'Extension surface (throws)',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/widgets'],
            'field_mapping' => $this->fieldMapping(),
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $importerId);
        $prep = $this->prepare->handle($req);
        $logId = (int) $prep->get_data()['data']['log_id'];

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->process->handle($req);

        // Without ProcessImportEndpoint's failure path this throw reaches the REST
        // dispatcher instead of coming back as a clean error.
        self::assertInstanceOf(WP_Error::class, $resp);

        // The run never gets far enough to touch a record: no record_* action, no
        // chunk_completed, no completed -- started, then straight to failed.
        self::assertSame(
            ['flux_importer/import/started', 'flux_importer/import/failed'],
            $extension->actions(),
        );

        $row = $this->logs->find($logId);
        self::assertSame('failed', $row['status'], 'a dead run must not stay on running for ever');
        self::assertNotNull($row['completed_at']);
        self::assertSame(ThrowingDestination::MESSAGE, $row['stats']['failure']['message']);
    }
}
