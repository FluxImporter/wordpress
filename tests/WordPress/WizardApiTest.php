<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress;

use FluxImporter\Expressions\CompiledExpression;
use FluxImporter\Expressions\ExpressionCompiler;
use FluxImporter\Plugin;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Tests\Support\XlsxBuilder;
use WP_REST_Request;
use WP_REST_Response;

/**
 * What the New import wizard asks of the server (Task 15, spec §7): `POST sample` reads a sample of an upload with the
 * draft's `source` block, and `POST jobs` runs a template the wizard holds inline (a one-off run).
 */
final class WizardApiTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    public function test_sample_reads_csv_columns_in_header_order(): void
    {
        $fileId = $this->upload('csv', "sku,Name,Price\nA1,Lamp,12\nA2,\"Clock, red\",3.5\n");

        $sample = $this->call('POST', '/sample', ['fileId' => $fileId, 'source' => ['format' => 'csv']]);

        self::assertSame(200, $sample->get_status(), (string) wp_json_encode($sample->get_data()));
        $data = $sample->get_data();
        self::assertSame(['sku', 'Name', 'Price'], array_column($data['columns'], 'key'));
        self::assertSame(['Lamp', 'Clock, red'], $data['columns'][1]['values']);
        self::assertCount(2, $data['records']);
        self::assertFalse($data['more']);
    }

    public function test_sample_reads_a_semicolon_csv_with_its_delimiter(): void
    {
        $fileId = $this->upload('csv', "sku;Name\nA1;Lamp\n");

        $sample = $this->call(
            'POST',
            '/sample',
            ['fileId' => $fileId, 'source' => ['format' => 'csv'], 'delimiter' => ';'],
        );

        self::assertSame(['sku', 'Name'], array_column($sample->get_data()['columns'], 'key'));
    }

    public function test_sample_lists_json_paths_under_the_records_path_and_says_there_is_more(): void
    {
        $records = [];
        for ($i = 0; $i < 25; ++$i) {
            $records[] = ['sku' => 'A' . $i, 'price' => ['amount' => $i, 'currency' => 'EUR']];
        }
        $fileId = $this->upload('json', (string) wp_json_encode(['data' => ['items' => $records]]));

        $sample = $this->call(
            'POST',
            '/sample',
            ['fileId' => $fileId, 'source' => ['format' => 'json', 'records' => 'data.items'], 'n' => 5],
        );

        $data = $sample->get_data();
        self::assertSame(['sku', 'price.amount', 'price.currency'], array_column($data['columns'], 'key'));
        self::assertSame([0, 1, 2, 3, 4], $data['columns'][1]['values']);
        self::assertCount(5, $data['records']);
        self::assertTrue($data['more']);
    }

    public function test_sample_lists_a_dotted_json_lines_key_as_an_expression_and_skips_one_with_a_backtick(): void
    {
        $fileId = $this->upload('jsonl', implode("\n", [
            '{"_id":"rec1","No. of units":3,"meta":{"a.b":"x","c":1},"it`s":"no","price.eur":{"net":9.5}}',
            '{"_id":"rec2","No. of units":5,"meta":{"a.b":"y","c":2},"it`s":"no","price.eur":{"net":7}}',
        ]) . "\n");

        $sample = $this->call('POST', '/sample', ['fileId' => $fileId, 'source' => ['format' => 'jsonl']]);

        self::assertSame(200, $sample->get_status(), (string) wp_json_encode($sample->get_data()));
        $columns = $sample->get_data()['columns'];
        self::assertSame(
            ['_id', '`No. of units`', 'meta.`a.b`', 'meta.c', '`price.eur`.net'],
            array_column($columns, 'key'),
        );
        self::assertSame([3, 5], $columns[1]['values']);
        self::assertSame(['x', 'y'], $columns[2]['values']);
        self::assertSame([9.5, 7], $columns[4]['values']);
    }

    public function test_sample_quotes_every_key_of_a_dotted_path_that_is_not_a_plain_name(): void
    {
        // template-format.md §7.1 and design §4.3: once a key holds a dot, every key that isn't a plain JSONata name
        // is in backticks; a path with no dot stays a `from` path.
        $fileId = $this->upload('jsonl', implode("\n", [
            '{"product-info":{"No. of units":3,"name":"Lamp"},"Sale price":{"a.b":8},"2024":{"a.b":5},'
                . '"$meta":{"a.b":7},"a.b":{"my-key":1,"plain":2},"and":{"x.y":4},"true":{"x.y":6},'
                . '"meta":{"a.b":9,"c`d":1,"deep":{"e.f":{"g":true}}},"v1.2`x":2}',
            '{"product-info":{"No. of units":5,"name":"Clock"},"Sale price":{"a.b":3},"2024":{"a.b":1},'
                . '"$meta":{"a.b":2},"a.b":{"my-key":0,"plain":4},"and":{"x.y":8},"true":{"x.y":7},'
                . '"meta":{"a.b":6,"c`d":2,"deep":{"e.f":{"g":false}}},"v1.2`x":3}',
        ]) . "\n");

        $sample = $this->call('POST', '/sample', ['fileId' => $fileId, 'source' => ['format' => 'jsonl']]);

        self::assertSame(200, $sample->get_status(), (string) wp_json_encode($sample->get_data()));
        $data = $sample->get_data();
        self::assertSame(
            [
                '`product-info`.`No. of units`',
                'product-info.name',
                '`Sale price`.`a.b`',
                '`2024`.`a.b`',
                '`$meta`.`a.b`',
                '`a.b`.`my-key`',
                '`a.b`.plain',
                '`and`.`x.y`',
                '`true`.`x.y`',
                'meta.`a.b`',
                'meta.deep.`e.f`.g',
            ],
            array_column($data['columns'], 'key'),
        );
        // Every offered quoted path reads, through the plugin's JSONata, the values the sample shows.
        foreach ($data['columns'] as $column) {
            if (! str_contains($column['key'], '`')) {
                continue;
            }
            $compiled = (new ExpressionCompiler())->compile($column['key']);
            self::assertInstanceOf(CompiledExpression::class, $compiled, $column['key']);
            $read = array_map(
                static fn (mixed $record): mixed => $compiled->evaluate(
                    json_decode((string) wp_json_encode($record), true),
                )->value,
                $data['records'],
            );
            self::assertNotContains(null, $column['values'], $column['key']);
            self::assertSame($column['values'], $read, $column['key']);
        }
    }

    public function test_sample_keeps_a_csv_header_with_a_dot_as_its_column_name(): void
    {
        $fileId = $this->upload('csv', "sku,price.eur\nA1,9.5\n");

        $sample = $this->call('POST', '/sample', ['fileId' => $fileId, 'source' => ['format' => 'csv']]);

        self::assertSame(['sku', 'price.eur'], array_column($sample->get_data()['columns'], 'key'));
    }

    public function test_a_csv_header_with_a_backtick_and_a_dot_is_a_column_and_a_saved_mapping_of_it_still_runs(): void
    {
        $fileId = $this->upload('csv', "sku,`Title`.v1,Customer`s name\nB1,Backtick lamp,Ann\n");

        $sample = $this->call('POST', '/sample', ['fileId' => $fileId, 'source' => ['format' => 'csv']]);
        $columns = $sample->get_data()['columns'];
        self::assertSame(['sku', '`Title`.v1', 'Customer`s name'], array_column($columns, 'key'));
        self::assertSame(['Backtick lamp'], $columns[1]['values']);

        // A 1.0.0 template that maps these headers with `from` runs as it did.
        $template = self::template();
        $template['fields'] = [
            'post_title'   => ['type' => 'text', 'from' => '`Title`.v1'],
            'post_excerpt' => ['type' => 'text', 'from' => 'Customer`s name'],
        ];
        $dry = $this->call('POST', '/jobs', ['template' => $template, 'fileId' => $fileId, 'dryRun' => true]);
        self::assertSame(201, $dry->get_status(), (string) wp_json_encode($dry->get_data()));
        $step = $this->call('POST', '/jobs/' . $dry->get_data()['id'] . '/run');
        self::assertSame('completed', $step->get_data()['status']);
        self::assertSame(0, $step->get_data()['counters']['failed'] ?? 0, (string) wp_json_encode($step->get_data()));
        $real = $this->call('POST', '/jobs/' . $dry->get_data()['id'] . '/start');
        self::assertSame(201, $real->get_status(), (string) wp_json_encode($real->get_data()));
        $this->call('POST', '/jobs/' . $real->get_data()['id'] . '/run');

        $posts = get_posts(['title' => 'Backtick lamp', 'post_type' => 'post', 'post_status' => 'any']);
        self::assertCount(1, $posts);
        self::assertSame('Ann', $posts[0]->post_excerpt);
    }

    public function test_sample_reads_xml_records_and_their_attributes(): void
    {
        $xml = '<feed><item id="1"><title>Lamp</title></item><item id="2"><title>Clock</title></item></feed>';
        $fileId = $this->upload('xml', $xml);

        $sample = $this->call(
            'POST',
            '/sample',
            ['fileId' => $fileId, 'source' => ['format' => 'xml', 'records' => 'feed/item']],
        );

        $data = $sample->get_data();
        self::assertSame(['@id', 'title'], array_column($data['columns'], 'key'));
        self::assertSame(['Lamp', 'Clock'], $data['columns'][1]['values']);
    }

    public function test_sample_reads_a_workbook_sheet(): void
    {
        $rows = '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>'
            . '<row r="2">' . XlsxBuilder::text('A2', 'A1') . XlsxBuilder::text('B2', 'Lamp') . '</row>';
        $fileId = $this->upload('xlsx', XlsxBuilder::zip(XlsxBuilder::entries($rows, ['sku', 'Name'])));

        $sample = $this->call('POST', '/sample', ['fileId' => $fileId, 'source' => ['format' => 'xlsx']]);

        self::assertSame(200, $sample->get_status(), (string) wp_json_encode($sample->get_data()));
        $columns = $sample->get_data()['columns'];
        self::assertSame(['sku', 'Name'], array_slice(array_column($columns, 'key'), 0, 2));
        self::assertSame(['Lamp'], $columns[1]['values']);
    }

    public function test_sample_refuses_a_broken_source_with_its_reader_error(): void
    {
        $fileId = $this->upload('json', '{"data": [1, 2');

        $sample = $this->call('POST', '/sample', ['fileId' => $fileId, 'source' => ['format' => 'json']]);

        self::assertSame(422, $sample->get_status());
        self::assertSame('source_error', $sample->get_data()['code']);
    }

    public function test_sample_refuses_a_missing_upload_and_an_invalid_source_block(): void
    {
        $missing = $this->call('POST', '/sample', ['fileId' => 999999, 'source' => ['format' => 'csv']]);
        self::assertSame(404, $missing->get_status());
        self::assertSame('file_not_found', $missing->get_data()['code']);

        $fileId = $this->upload('csv', "a\n1\n");
        $invalid = $this->call('POST', '/sample', ['fileId' => $fileId, 'source' => ['format' => 'pdf']]);
        self::assertSame(400, $invalid->get_status());
        self::assertSame('invalid_source', $invalid->get_data()['code']);
    }

    public function test_sample_needs_manage_options(): void
    {
        wp_set_current_user(0);
        $fileId = $this->upload('csv', "a\n1\n");

        $sample = $this->call('POST', '/sample', ['fileId' => $fileId, 'source' => ['format' => 'csv']]);

        self::assertSame(401, $sample->get_status());
    }

    public function test_a_one_off_dry_run_runs_an_inline_template_and_starts(): void
    {
        $fileId = $this->upload('csv', "sku,name\nW1,One-off lamp\n");

        $dry = $this->call('POST', '/jobs', [
            'template' => self::template(),
            'fileId'   => $fileId,
            'dryRun'   => true,
            'origin'   => 'wizard',
        ]);

        self::assertSame(201, $dry->get_status(), (string) wp_json_encode($dry->get_data()));
        $job = $dry->get_data();
        self::assertSame('', $job['templateId']);
        self::assertNull($job['templateName']);
        self::assertSame('wizard', $job['origin']);

        $step = $this->call('POST', '/jobs/' . $job['id'] . '/run');
        self::assertSame('completed', $step->get_data()['status']);
        self::assertSame(1, $step->get_data()['counters']['created']);

        $real = $this->call('POST', '/jobs/' . $job['id'] . '/start');
        self::assertSame(201, $real->get_status(), (string) wp_json_encode($real->get_data()));
        self::assertSame('', $real->get_data()['templateId']);
        $this->call('POST', '/jobs/' . $real->get_data()['id'] . '/run');

        $posts = get_posts(['title' => 'One-off lamp', 'post_type' => 'post', 'post_status' => 'any']);
        self::assertCount(1, $posts);
    }

    public function test_a_one_off_run_refuses_an_invalid_template_and_both_template_kinds(): void
    {
        $fileId = $this->upload('csv', "sku,name\nW1,Lamp\n");

        $invalid = $this->call('POST', '/jobs', [
            'template' => ['version' => 1, 'source' => ['format' => 'csv']],
            'fileId'   => $fileId,
            'dryRun'   => true,
        ]);
        self::assertSame(422, $invalid->get_status());
        self::assertSame('invalid_template', $invalid->get_data()['code']);

        $both = $this->call('POST', '/jobs', [
            'template'   => self::template(),
            'templateId' => 'abc',
            'fileId'     => $fileId,
            'dryRun'     => true,
        ]);
        self::assertSame(400, $both->get_status());
        self::assertSame('invalid_options', $both->get_data()['code']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function template(): array
    {
        return [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
            'rules'   => ['owner' => 'wizard-post'],
        ];
    }

    private function upload(string $ext, string $bytes): int
    {
        $path = get_temp_dir() . 'flux-wizard-' . wp_generate_password(8, false) . '.' . $ext;
        file_put_contents($path, $bytes);
        $this->paths[] = $path;

        return (int) Plugin::getInstance()->container()->get(FileRepository::class)->create([
            'name'     => basename($path),
            'filename' => basename($path),
            'path'     => $path,
            'type'     => 'text/plain',
            'size'     => strlen($bytes),
        ]);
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
