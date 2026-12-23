<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Api\CsvResponse;
use FluxImporter\Jobs\Journal;
use FluxImporter\Jobs\LogCsv;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Plugin;
use FluxImporter\Tests\WordPress\TestCase;
use WP_REST_Request;
use WP_REST_Server;

/**
 * `GET flux-importer/v1/jobs/<id>/log.csv` (parity slice 12; EmDash `jobs/log.csv`): the job's records in
 * `LOG_COLUMNS` order, each cell as EmDash's `csvCell` writes it, streamed a page of rows at a time as
 * `fluximporter-<id>.csv`.
 */
final class LogCsvTest extends TestCase
{
    use JobFixtures;

    private const HEADER = "record,status,source_key,entry_id,action,error_code,error_field,message,warnings,map,parent_key\r\n";

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function test_streams_without_loading_all_rows(): void
    {
        $jobId = 990001;
        $records = Plugin::getInstance()->container()->get(RecordRepository::class);
        for ($seq = 0; $seq < 250; ++$seq) {
            $row = new RecordRow(RecordRow::CREATED, 'K' . $seq, 100 + $seq, 'create', [
                ['field' => 'post_content', 'before' => null, 'after' => str_repeat('x', 2000)],
            ]);
            self::assertTrue($records->put($jobId, $seq, $row));
        }
        $log = new LogCsv(
            self::jobRows(),
            $records,
            Plugin::getInstance()->container()->get(Journal::class),
        );
        $out = fopen('php://temp', 'w+b');
        self::assertIsResource($out);
        // Where the output stood each time a page of rows was read.
        $reads = [];
        $watch = static function (string $query) use (&$reads, $out): string {
            if (str_contains($query, 'fluximporter_records') && str_starts_with(ltrim($query), 'SELECT')) {
                $reads[] = ['at' => ftell($out), 'sql' => $query];
            }
            return $query;
        };
        add_filter('query', $watch);
        try {
            $log->write(['id' => $jobId, 'kind' => 'import', 'stats' => ['missing' => ['fromSeq' => 249]]], null, $out);
        } finally {
            remove_filter('query', $watch);
        }

        // Three pages of at most 100 rows, without the rows' changes; each read after the page before was written.
        self::assertCount(3, $reads);
        foreach ($reads as $read) {
            self::assertStringContainsString('LIMIT 100', $read['sql']);
            self::assertStringNotContainsString('changes', $read['sql']);
            self::assertStringNotContainsString('*', $read['sql']);
        }
        self::assertSame(strlen(self::HEADER), $reads[0]['at']);
        self::assertGreaterThan($reads[0]['at'], $reads[1]['at']);
        self::assertGreaterThan($reads[1]['at'], $reads[2]['at']);

        rewind($out);
        $lines = explode("\r\n", (string) stream_get_contents($out));
        self::assertSame(252, count($lines), '250 rows, the header and the empty piece after the last CRLF');
        self::assertSame('1,created,K0,100,create,,,,,,', $lines[1]);
        self::assertSame('249,created,K248,348,create,,,,,,', $lines[249]);
        // The missing phase's row reads no record: its record cell is empty.
        self::assertSame(',created,K249,349,create,,,,,,', $lines[250]);
    }

    public function test_route_answers_the_log_as_a_csv_file(): void
    {
        $templateId = $this->saveTemplate('Log CSV');
        $job = $this->import($templateId, $this->upload("sku,name,price\n=L1,Lamp,12\nL2,Clock,abc\n"));
        $id = (int) $job['id'];
        $lamp = self::postFor('=L1')->ID;
        self::assertSame([], self::postsFor('L2'), 'the clock failed');

        $response = $this->call('GET', '/jobs/' . $id . '/log.csv');
        self::assertInstanceOf(CsvResponse::class, $response);
        self::assertSame(200, $response->get_status());
        self::assertSame('text/csv; charset=utf-8', $response->get_headers()['Content-Type']);
        self::assertSame(
            sprintf('attachment; filename="fluximporter-%d.csv"', $id),
            $response->get_headers()['Content-Disposition'],
        );
        $failed = '2,failed,L2,,,invalid_number,meta:price,"""abc"" is not a number",,,' . "\r\n";
        self::assertSame(self::HEADER . "1,created,'=L1,{$lamp},create,,,,,,\r\n" . $failed, self::body($response));

        // One status only, as "Download failed records" asks.
        self::assertSame(
            self::HEADER . $failed,
            self::body($this->call('GET', '/jobs/' . $id . '/log.csv?status=failed')),
        );
        self::assertSame(self::HEADER, self::body($this->call('GET', '/jobs/' . $id . '/log.csv?status=unchanged')));

        // The row count goes before the body, with the same filter, so the admin can tell a log cut off part-way.
        $rows = fn (string $query): string => (string) $this->call('GET', '/jobs/' . $id . '/log.csv' . $query)
            ->get_headers()['X-Flux-Log-Rows'];
        self::assertSame('2', $rows(''));
        self::assertSame('1', $rows('?status=failed'));
        self::assertSame('0', $rows('?status=unchanged'));

        $bad = $this->call('GET', '/jobs/' . $id . '/log.csv?status=nonsense');
        self::assertSame(400, $bad->get_status());
        self::assertSame('rest_invalid_param', $bad->get_data()['code']);

        $missing = $this->call('GET', '/jobs/999999999/log.csv');
        self::assertSame(404, $missing->get_status());
        self::assertSame('job_not_found', $missing->get_data()['code']);

        wp_set_current_user(0);
        self::assertSame(401, $this->call('GET', '/jobs/' . $id . '/log.csv')->get_status());
    }

    public function test_rollback_log_names_the_import_records(): void
    {
        $templateId = $this->saveTemplate('Log CSV rollback');
        $job = $this->import($templateId, $this->upload("sku,name,price\nB1,Lamp,12\nB2,Clock,7\n"));
        $created = $this->call('POST', '/jobs/' . $job['id'] . '/rollback');
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $rollback = $this->drive((int) $created->get_data()['id']);
        self::assertSame('completed', $rollback['status']);

        $lines = explode("\r\n", self::body($this->call('GET', '/jobs/' . $rollback['id'] . '/log.csv')));
        // Newest journal row first is how the rollback ran; the log lists them in journal order.
        $records = array_map(static fn (string $line): string => explode(',', $line)[0], array_slice($lines, 1, 2));
        sort($records);
        self::assertSame(['1', '2'], $records);
        self::assertStringContainsString(',reverted,', $lines[1]);
    }

    public function test_the_rest_server_streams_the_file_instead_of_json(): void
    {
        $templateId = $this->saveTemplate('Log CSV served');
        $job = $this->import($templateId, $this->upload("sku,name,price\nS1,Lamp,12\n"));
        $lamp = self::postFor('S1')->ID;

        $server = new class () extends WP_REST_Server {
            /** @var array<string, string> What was sent besides the body. */
            public array $sent = [];

            // phpcs:ignore Squiz.Commenting.FunctionComment.Missing -- WP_REST_Server's own.
            public function send_header($key, $value)
            {
                $this->sent[$key] = $value;
            }

            // phpcs:ignore Squiz.Commenting.FunctionComment.Missing -- WP_REST_Server's own.
            public function remove_header($key)
            {
                unset($this->sent[$key]);
            }

            // phpcs:ignore Squiz.Commenting.FunctionComment.Missing -- WP_REST_Server's own.
            protected function set_status($code)
            {
                $this->sent['status'] = (string) $code;
            }
        };
        $previous = $GLOBALS['wp_rest_server'] ?? null;
        $method = $_SERVER['REQUEST_METHOD'] ?? null;
        $GLOBALS['wp_rest_server'] = $server;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        try {
            do_action('rest_api_init', $server);
            // This test's buffer holds a mark, so serve() keeps it; the empty one above it (a caching plugin's) is
            // ended, so the body isn't held back in it.
            ob_start();
            echo '#';
            $level = ob_get_level();
            ob_start();
            set_time_limit(30);
            $server->serve_request('/flux-importer/v1/jobs/' . $job['id'] . '/log.csv');
            $limit = ini_get('max_execution_time');
            $levelAfter = ob_get_level();
            $body = substr((string) ob_get_clean(), 1);
        } finally {
            set_time_limit(0);
            $GLOBALS['wp_rest_server'] = $previous;
            if (null === $method) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $method;
            }
        }
        $sent = $server->sent;

        self::assertSame(self::HEADER . "1,created,S1,{$lamp},create,,,,,,\r\n", $body);
        self::assertSame($level, $levelAfter, 'the empty buffer above was ended');
        self::assertSame('0', $limit, 'the time limit is lifted for the stream');
        self::assertSame('1', $sent['X-Flux-Log-Rows'] ?? null);
        self::assertSame('200', $sent['status'] ?? null);
        self::assertSame('text/csv; charset=utf-8', $sent['Content-Type'] ?? null);
        self::assertSame(
            sprintf('attachment; filename="fluximporter-%d.csv"', $job['id']),
            $sent['Content-Disposition'] ?? null,
        );
    }

    private static function body(mixed $response): string
    {
        self::assertInstanceOf(CsvResponse::class, $response);
        $out = fopen('php://temp', 'w+b');
        self::assertIsResource($out);
        $response->stream($out);
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
