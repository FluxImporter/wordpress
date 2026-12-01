<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress;

use FluxImporter\Plugin;
use FluxImporter\Sources\Readers\XlsxReader;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Tests\Support\XlsxBuilder;
use WP_REST_Request;
use WP_REST_Response;

/**
 * An XLSX job end to end (parity slice 2): the sheet and header row the template names, dates, booleans, a renamed
 * header and `_row` written into posts, the conversion's warnings in the job's, and a workbook over its limit refused.
 */
final class XlsxImportTest extends TestCase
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

    public function test_a_workbook_imports_its_named_sheet_below_the_header_row(): void
    {
        $rows = '<row r="1">' . XlsxBuilder::text('A1', 'Products, December') . '</row>'
            . '<row r="2"><c r="A2" t="s"><v>0</v></c><c r="B2" t="s"><v>1</v></c><c r="C2" t="s"><v>2</v></c>'
            . '<c r="D2" t="s"><v>3</v></c><c r="E2" t="s"><v>1</v></c></row>'
            . '<row r="3"><c r="A3" t="s"><v>4</v></c><c r="B3" t="s"><v>5</v></c><c r="C3" s="1"><v>46082</v></c>'
            . '<c r="D3" t="b"><v>1</v></c>' . XlsxBuilder::text('E3', 'Lampe') . '</row>'
            . '<row r="5">' . XlsxBuilder::text('A5', 'X-2') . XlsxBuilder::text('B5', 'Clock')
            . '<c r="C5" s="1"><v>46082.5</v></c><c r="D5" t="b"><v>0</v></c><c r="G5"><v>9</v></c></row>';
        $entries = XlsxBuilder::entries($rows, ['sku', 'Name', 'Released', 'Active', 'X-1', 'Lamp'], [0, 14]);
        $entries[1]['data'] = str_replace('name="Sheet1"', 'name="Products"', (string) $entries[1]['data']);
        $fileId = $this->upload(XlsxBuilder::zip($entries));

        $templateId = $this->save([
            'version' => 1,
            'source'  => ['format' => 'xlsx', 'sheet' => 'PRODUCTS', 'headerRow' => 2],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => [
                'post_title'    => ['type' => 'text', 'from' => 'Name'],
                'meta:released' => ['type' => 'text', 'from' => 'Released'],
                'meta:active'   => ['type' => 'boolean', 'from' => 'Active'],
                'meta:german'   => ['type' => 'text', 'from' => 'Name_2'],
                'meta:row'      => ['type' => 'number', 'from' => '_row'],
            ],
        ]);

        $job = $this->call('POST', '/jobs', ['templateId' => $templateId, 'fileId' => $fileId, 'dryRun' => true]);
        self::assertSame(201, $job->get_status(), (string) wp_json_encode($job->get_data()));
        self::assertSame(2, $job->get_data()['recordTotal'], 'the workbook is converted when the job is created');
        self::assertSame(
            [
                'The header "Name" in column E repeats; it is named "Name_2"',
                '1 cell right of the last header column (E) was ignored',
            ],
            $job->get_data()['warnings'],
        );
        $dry = $this->call('POST', '/jobs/' . $job->get_data()['id'] . '/run')->get_data();
        self::assertSame(['completed', 2], [$dry['status'], $dry['counters']['created']], (string) wp_json_encode($dry));
        $real = $this->call('POST', '/jobs/' . $job->get_data()['id'] . '/start')->get_data();
        self::assertSame($job->get_data()['warnings'], $real['warnings']);
        $ran = $this->call('POST', '/jobs/' . $real['id'] . '/run')->get_data();
        self::assertSame('completed', $ran['status'], (string) wp_json_encode($ran));
        self::assertSame(2, $ran['counters']['created']);

        $lamp = $this->postFor('X-1');
        self::assertSame('Lamp', $lamp->post_title);
        self::assertSame(
            ['2026-03-01', '1', 'Lampe', '3'],
            array_map(
                static fn (string $key): string => (string) get_post_meta($lamp->ID, $key, true),
                ['released', 'active', 'german', 'row'],
            ),
        );
        $clock = $this->postFor('X-2');
        self::assertSame(
            ['2026-03-01T12:00:00', '0', '', '5'],
            array_map(
                static fn (string $key): string => (string) get_post_meta($clock->ID, $key, true),
                ['released', 'active', 'german', 'row'],
            ),
        );
    }

    public function test_a_workbook_that_cannot_be_read_or_is_too_large_is_refused(): void
    {
        $templateId = $this->save([
            'version' => 1,
            'source'  => ['format' => 'xlsx'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'Name']],
        ]);

        $encrypted = $this->upload("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 504));
        $job = $this->call('POST', '/jobs', ['templateId' => $templateId, 'fileId' => $encrypted, 'dryRun' => true]);
        self::assertSame([422, 'source_error'], [$job->get_status(), $job->get_data()['code']]);
        self::assertSame('invalid_source', $job->get_data()['data']['code']);

        $large = $this->upload('PK' . str_repeat("\0", XlsxReader::maxBytes() - 1));
        $job = $this->call('POST', '/jobs', ['templateId' => $templateId, 'fileId' => $large, 'dryRun' => true]);
        self::assertSame([413, 'too_large'], [$job->get_status(), $job->get_data()['code']]);
    }

    /**
     * @param array<string, mixed> $template
     */
    private function save(array $template): string
    {
        $row = Plugin::getInstance()->container()->get(TemplateRepository::class)
            ->create('XLSX ' . wp_generate_password(6, false), '', $template);
        self::assertIsArray($row);

        return (string) $row['id'];
    }

    private function upload(string $bytes): int
    {
        $path = get_temp_dir() . 'flux-xlsx-' . wp_generate_password(8, false) . '.xlsx';
        file_put_contents($path, $bytes);
        $this->paths[] = $path;

        return (int) Plugin::getInstance()->container()->get(FileRepository::class)->create([
            'name'     => basename($path),
            'filename' => basename($path),
            'path'     => $path,
            'type'     => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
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

    private function postFor(string $key): \WP_Post
    {
        $posts = get_posts([
            'post_type'   => 'post',
            'post_status' => 'any',
            'meta_key'    => '_flux_importer_key', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value'  => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
        ]);
        self::assertCount(1, $posts);

        return $posts[0];
    }
}
