<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Importer\JobException;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Plugin;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\PublishWarnings;
use FluxImporter\Tests\WordPress\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/templates` save, delete, export and import (spec T6-T10), against WordPress's REST server.
 */
final class TemplatesApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    public function test_saves_by_revision_and_warns_about_pinned_schedules(): void
    {
        $id = $this->create('Products');
        $schedule = $this->schedule($id, 1);

        $stale = $this->call('PATCH', '/templates/' . $id, ['revision' => 3, 'description' => 'x']);
        self::assertSame(409, $stale->get_status());
        self::assertSame('template_changed', $stale->get_data()['code']);
        self::assertSame(1, $stale->get_data()['data']['revision']);

        $template = self::template();
        $template['fields']['post_excerpt'] = ['type' => 'text', 'from' => 'name'];
        $saved = $this->call('PATCH', '/templates/' . $id, [
            'revision'    => 1,
            'name'        => 'Products v2',
            'description' => 'Two fields',
            'template'    => $template,
        ]);
        self::assertSame(200, $saved->get_status(), (string) wp_json_encode($saved->get_data()));
        $row = $saved->get_data()['template'];
        self::assertSame(['Products v2', 'Two fields', 2], [$row['name'], $row['description'], $row['revision']]);
        self::assertSame(['post_title', 'post_excerpt'], array_keys($row['template']['fields']));
        self::assertSame([], $saved->get_data()['check']['problems']);
        self::assertSame(
            ['Schedule Nightly (' . $schedule . ') runs revision 1; update it to run this revision'],
            $saved->get_data()['check']['warnings'],
        );
        self::assertSame(2, $this->call('GET', '/templates/' . $id)->get_data()['revision']);
        self::assertSame(400, $this->call('PATCH', '/templates/' . $id, ['name' => 'No revision'])->get_status());
        self::assertSame(404, $this->call('PATCH', '/templates/nope', ['revision' => 1])->get_status());
    }

    public function test_the_size_cap_applies_on_update(): void
    {
        $id = $this->create('Small');
        $big = self::template();
        for ($i = 0; $i < 70; ++$i) {
            $big['fields']['meta:f' . $i] = ['type' => 'text', 'expr' => "'" . str_repeat('a', 4000) . "'"];
        }

        $given = $this->call('PATCH', '/templates/' . $id, ['revision' => 1, 'template' => $big]);
        self::assertSame(413, $given->get_status());
        self::assertSame('template_too_large', $given->get_data()['code']);

        // A stored template over the cap (saved before the cap, or by hand) is checked again by any save.
        $stored = Plugin::getInstance()->container()->get(TemplateRepository::class)->create('Stored big', '', $big);
        self::assertIsArray($stored);
        $renamed = $this->call('PATCH', '/templates/' . $stored['id'], ['revision' => 1, 'name' => 'Renamed']);
        self::assertSame(413, $renamed->get_status());
        self::assertSame('template_too_large', $renamed->get_data()['code']);
        self::assertSame('Stored big', $this->call('GET', '/templates/' . $stored['id'])->get_data()['name']);
    }

    public function test_delete_refuses_a_template_a_schedule_uses_then_deletes_by_revision(): void
    {
        $id = $this->create('Feed');
        $schedule = $this->schedule($id, 1);

        $inUse = $this->call('DELETE', '/templates/' . $id . '?revision=1');
        self::assertSame(409, $inUse->get_status());
        self::assertSame('template_in_use', $inUse->get_data()['code']);
        self::assertSame([$schedule], $inUse->get_data()['data']['scheduleIds']);

        $schedules = Plugin::getInstance()->container()->get(ScheduleRepository::class);
        self::assertTrue($schedules->delete($schedule, 1));
        $stale = $this->call('DELETE', '/templates/' . $id . '?revision=2');
        self::assertSame(409, $stale->get_status());
        self::assertSame('template_changed', $stale->get_data()['code']);
        self::assertSame(400, $this->call('DELETE', '/templates/' . $id)->get_status());

        $gone = $this->call('DELETE', '/templates/' . $id . '?revision=1');
        self::assertSame(200, $gone->get_status(), (string) wp_json_encode($gone->get_data()));
        self::assertSame(['deleted' => true], $gone->get_data());
        self::assertSame(404, $this->call('GET', '/templates/' . $id)->get_status());
        self::assertSame(404, $this->call('DELETE', '/templates/' . $id . '?revision=1')->get_status());
    }

    public function test_exports_and_imports_a_file(): void
    {
        $id = $this->create('Lamps & clocks');

        $exported = $this->call('GET', '/templates/' . $id . '/export');
        self::assertSame(200, $exported->get_status());
        self::assertSame('fluximporter-template-lamps-clocks.json', $exported->get_data()['filename']);
        $file = $exported->get_data()['file'];
        self::assertSame('fluximporter.template', $file['format']);
        self::assertSame('flux-importer', $file['generator']['plugin']);
        self::assertSame(404, $this->call('GET', '/templates/nope/export')->get_status());

        $taken = $this->call('POST', '/templates/import', ['file' => $file]);
        self::assertSame(409, $taken->get_status());
        self::assertSame('name_taken', $taken->get_data()['code']);
        $imported = $this->call('POST', '/templates/import', ['file' => $file, 'name' => 'Lamps again']);
        self::assertSame(201, $imported->get_status(), (string) wp_json_encode($imported->get_data()));
        self::assertFalse($imported->get_data()['template']['needsRemap']);
        self::assertSame(1, $imported->get_data()['template']['revision']);
        self::assertSame(['problems' => [], 'warnings' => []], $imported->get_data()['check']);

        $notFile = $this->call('POST', '/templates/import', ['file' => ['format' => 'csv']]);
        self::assertSame(400, $notFile->get_status());
        self::assertSame('invalid_file', $notFile->get_data()['code']);
        $badName = $this->call('POST', '/templates/import', ['file' => $file, 'name' => ' padded']);
        self::assertSame('invalid_name', $badName->get_data()['code']);
        $version = $this->call('POST', '/templates', ['name' => 'Future', 'template' => ['version' => 2]]);
        self::assertSame(400, $version->get_status());
        self::assertSame('unsupported_template_version', $version->get_data()['code']);
    }

    public function test_a_template_needing_a_remap_never_runs(): void
    {
        $emdash = JsonValue::decodeTemplate(
            (string) file_get_contents(__DIR__ . '/../../Fixtures/shared/templates/emdash-posts-csv.json'),
        );
        $imported = $this->call('POST', '/templates/import', ['file' => $emdash]);
        self::assertSame(201, $imported->get_status(), (string) wp_json_encode($imported->get_data()));
        $row = $imported->get_data()['template'];
        self::assertTrue($row['needsRemap']);
        self::assertContains('target: Choose what this template imports into: posts, users or terms', $imported->get_data()['check']['problems']);
        $listed = array_values(array_filter(
            $this->call('GET', '/templates')->get_data()['items'],
            static fn (array $t): bool => $row['id'] === $t['id'],
        ));
        self::assertTrue($listed[0]['needsRemap']);

        $csv = (string) tempnam(get_temp_dir(), 'remap-');
        file_put_contents($csv, "id,title\n1,A\n");
        try {
            Plugin::getInstance()->container()->get(JobRunner::class)->create((string) $row['id'], new JobSource(JobSource::FILE, $csv));
            self::fail('A job ran a template that needs re-mapping');
        } catch (JobException $e) {
            self::assertSame(['template_needs_remap', 409], [$e->errorCode, $e->status]);
        } finally {
            unlink($csv);
        }

        $source = Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => 'Feed ' . wp_rand(),
            'url'  => 'https://feeds.example.com/posts.csv',
        ]);
        self::assertIsArray($source);
        $scheduled = $this->call('POST', '/schedules', [
            'name'             => 'Remap nightly',
            'templateId'       => $row['id'],
            'templateRevision' => 1,
            'sourceId'         => $source['id'],
            'cron'             => '0 6 * * *',
        ]);
        self::assertSame(409, $scheduled->get_status());
        self::assertSame('template_needs_remap', $scheduled->get_data()['code']);
    }

    public function test_names_and_descriptions_are_counted_in_utf16_units(): void
    {
        // An emoji is two UTF-16 units, as EmDash and the file import count it.
        $long = $this->call('POST', '/templates', [
            'name'        => 'Emoji',
            'description' => str_repeat("\u{1F600}", 1001),
            'template'    => self::template(),
        ]);
        self::assertSame(400, $long->get_status());
        self::assertSame('invalid_description', $long->get_data()['code']);
        $name = $this->call('POST', '/templates', ['name' => str_repeat("\u{1F600}", 51), 'template' => self::template()]);
        self::assertSame(400, $name->get_status());
        self::assertSame('invalid_name', $name->get_data()['code']);

        $fits = $this->call('POST', '/templates', [
            'name'        => str_repeat("\u{1F600}", 50),
            'description' => str_repeat("\u{1F600}", 1000),
            'template'    => self::template(),
        ]);
        self::assertSame(201, $fits->get_status(), (string) wp_json_encode($fits->get_data()));
        $id = (string) $fits->get_data()['template']['id'];
        $file = $this->call('GET', '/templates/' . $id . '/export')->get_data()['file'];
        $again = $this->call('POST', '/templates/import', ['file' => $file, 'name' => 'Emoji again']);
        self::assertSame(201, $again->get_status(), (string) wp_json_encode($again->get_data()));
        $renamed = $this->call('PATCH', '/templates/' . $id, ['revision' => 1, 'name' => str_repeat("\u{1F600}", 51)]);
        self::assertSame('invalid_name', $renamed->get_data()['code']);
    }

    public function test_template_bodies_over_2_mib_are_refused(): void
    {
        $id = $this->create('Body cap');
        $padding = str_repeat('a', 2 * 1024 * 1024);

        foreach (
            [
                ['POST', '/templates/import', ['file' => ['pad' => $padding]]],
                ['PATCH', '/templates/' . $id, ['revision' => 1, 'description' => $padding]],
                ['POST', '/templates', ['name' => 'Big', 'description' => $padding, 'template' => self::template()]],
            ] as [$method, $route, $body]
        ) {
            $refused = $this->call($method, $route, $body);
            self::assertSame(413, $refused->get_status(), $method . ' ' . $route);
            self::assertSame('template_too_large', $refused->get_data()['code']);
        }
        self::assertSame(1, $this->call('GET', '/templates/' . $id)->get_data()['revision']);
    }

    public function test_a_schedule_cannot_switch_to_a_template_needing_a_remap(): void
    {
        $ready = $this->create('Ready');
        $emdash = JsonValue::decodeTemplate(
            (string) file_get_contents(__DIR__ . '/../../Fixtures/shared/templates/emdash-posts-csv.json'),
        );
        $waiting = $this->call('POST', '/templates/import', ['file' => $emdash, 'name' => 'Waiting'])->get_data();
        self::assertTrue($waiting['template']['needsRemap']);
        $source = Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => 'Switch feed ' . wp_rand(),
            'url'  => 'https://feeds.example.com/switch.csv',
        ]);
        self::assertIsArray($source);
        $created = $this->call('POST', '/schedules', [
            'name'             => 'Switching',
            'templateId'       => $ready,
            'templateRevision' => 1,
            'sourceId'         => $source['id'],
            'cron'             => '0 6 * * *',
        ]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $schedule = $created->get_data()['schedule'];

        $switched = $this->call('PATCH', '/schedules/' . $schedule['id'], [
            'revision'         => $schedule['revision'],
            'templateId'       => $waiting['template']['id'],
            'templateRevision' => 1,
        ]);

        self::assertSame(409, $switched->get_status());
        self::assertSame('template_needs_remap', $switched->get_data()['code']);
        $kept = $this->call('GET', '/schedules/' . $schedule['id'])->get_data()['schedule'];
        self::assertSame($ready, $kept['templateId']);
    }

    public function test_the_wordpress_publish_warning_s_record_and_dismissal_are_kept_beside_the_template(): void
    {
        // connectors.md §2.18.5 (D43): "inserted by the wizard" is recorded when the wizard inserts the filter, and
        // lapses when source.filter is edited; the record and the dismissal live beside the template, not in it.
        $filter = "status = 'publish' and protected = false";
        $template = self::template();
        $template['source'] = ['format' => 'jsonl', 'filter' => $filter];
        $created = $this->call('POST', '/templates', [
            'name'           => 'WordPress posts',
            'template'       => $template,
            'publishWarning' => ['insertedFilter' => $filter, 'dismissed' => false],
        ]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $row = $created->get_data()['template'];
        self::assertSame(['filterInserted' => true, 'dismissed' => false], $row['publishWarning']);
        self::assertArrayNotHasKey('publishWarning', $row['template']);
        $id = (string) $row['id'];
        self::assertStringNotContainsString('publishWarning', (string) wp_json_encode($this->call('GET', '/templates/' . $id . '/export')->get_data()));

        // A filter the request names but the template doesn't hold is never recorded.
        $other = $this->call('POST', '/templates', [
            'name'           => 'Hand-made',
            'template'       => $template,
            'publishWarning' => ['insertedFilter' => 'status = \'publish\''],
        ]);
        self::assertSame(['filterInserted' => false, 'dismissed' => false], $other->get_data()['template']['publishWarning']);

        // Dismissed, then the filter edited: the record lapses, the dismissal stays, and editing it back doesn't revive it.
        $dismissed = $this->call('PATCH', '/templates/' . $id, ['revision' => 1, 'publishWarning' => ['dismissed' => true]]);
        self::assertSame(['filterInserted' => true, 'dismissed' => true], $dismissed->get_data()['template']['publishWarning']);
        // Saved beside the template: its revision stays, and a stale one is still refused.
        self::assertSame(1, $dismissed->get_data()['template']['revision']);
        // An empty publishWarning, an empty JSON object, changes nothing and keeps the revision too.
        $empty = $this->call('PATCH', '/templates/' . $id, ['revision' => 1, 'publishWarning' => new \stdClass()]);
        self::assertSame([200, 1], [$empty->get_status(), $empty->get_data()['template']['revision']]);
        self::assertSame(['filterInserted' => true, 'dismissed' => true], $empty->get_data()['template']['publishWarning']);
        $stale = $this->call('PATCH', '/templates/' . $id, ['revision' => 9, 'publishWarning' => ['dismissed' => true]]);
        self::assertSame([409, 'template_changed'], [$stale->get_status(), $stale->get_data()['code']]);
        $edited = $template;
        $edited['source']['filter'] = "status = 'publish'";
        $this->call('PATCH', '/templates/' . $id, ['revision' => 1, 'template' => $edited]);
        $back = $this->call('PATCH', '/templates/' . $id, ['revision' => 2, 'template' => $template]);
        self::assertSame(['filterInserted' => false, 'dismissed' => true], $back->get_data()['template']['publishWarning']);
        self::assertSame(['filterInserted' => false, 'dismissed' => true], $this->call('GET', '/templates/' . $id)->get_data()['publishWarning']);

        $bad = $this->call('PATCH', '/templates/' . $id, ['revision' => 3, 'publishWarning' => ['dismissed' => 'yes']]);
        self::assertSame([400, 'invalid_publish_warning'], [$bad->get_status(), $bad->get_data()['code']]);

        self::assertSame(200, $this->call('DELETE', '/templates/' . $id . '?revision=3')->get_status());
        self::assertFalse(get_option(PublishWarnings::OPTION_PREFIX . $id));
    }

    private function create(string $name): string
    {
        $created = $this->call('POST', '/templates', ['name' => $name, 'template' => self::template()]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));

        return (string) $created->get_data()['template']['id'];
    }

    private function schedule(string $templateId, int $revision): string
    {
        $row = Plugin::getInstance()->container()->get(ScheduleRepository::class)->create([
            'name'             => 'Nightly',
            'templateId'       => $templateId,
            'templateRevision' => $revision,
            'sourceId'         => 'src',
            'sourcePin'        => str_repeat('a', 64),
            'cron'             => '0 6 * * *',
        ]);
        self::assertIsArray($row);

        return (string) $row['id'];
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
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function call(string $method, string $route, array $body = []): WP_REST_Response
    {
        $path = (string) strtok($route, '?');
        $request = new WP_REST_Request($method, '/flux-importer/v1' . $path);
        $query = (string) parse_url($route, PHP_URL_QUERY);
        if ('' !== $query) {
            parse_str($query, $params);
            $request->set_query_params($params);
        }
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_ensure_response(rest_do_request($request));
    }
}
