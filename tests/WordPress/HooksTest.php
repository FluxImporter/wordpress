<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress;

use FluxImporter\Importer\JobException;
use FluxImporter\Importer\JobRunner;
use FluxImporter\Plugin;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Storage\Repositories\TemplateRepository;
use RuntimeException;

/**
 * The frozen hooks (spec S15) still fire through a template job, with the template array where they passed the
 * mapping: what an extension written against 0.x sees after the rewrite. Replaces the importer-era
 * ExtensionSurfaceTest, whose mapping hooks are retired.
 */
final class HooksTest extends TestCase
{
    private const HOOKS = [
        'flux_importer/find_existing_post',
        'flux_importer/before_import',
        'flux_importer/after_import',
        'flux_importer/import/started',
        'flux_importer/import/record_created',
        'flux_importer/import/record_updated',
        'flux_importer/import/record_skipped',
        'flux_importer/import/chunk_completed',
        'flux_importer/import/completed',
        'flux_importer/import/failed',
    ];

    private string $csv = '';

    /** @var list<array{0: string, 1: list<mixed>}> */
    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->csv = (string) tempnam(get_temp_dir(), 'hooks-');
        file_put_contents($this->csv, "sku,name,note\nsku-1,Widget,hello\nsku-2,Gadget,\n");
        foreach (self::HOOKS as $hook) {
            if ('flux_importer/find_existing_post' === $hook) {
                continue;
            }
            add_action($hook, function (mixed ...$args) use ($hook): void {
                $this->seen[] = [$hook, $args];
            }, 10, 4);
        }
    }

    protected function tearDown(): void
    {
        foreach (self::HOOKS as $hook) {
            remove_all_filters($hook);
        }
        if (is_file($this->csv)) {
            unlink($this->csv);
        }
        parent::tearDown();
    }

    public function test_the_frozen_hooks_fire_in_order_with_the_template(): void
    {
        // A post Flux Importer never wrote: only the extension's own lookup knows it is sku-1.
        $legacy = wp_insert_post(['post_title' => 'Legacy Widget', 'post_type' => 'post', 'post_status' => 'publish']);
        self::assertIsInt($legacy);
        $lookups = [];
        add_filter(
            'flux_importer/find_existing_post',
            static function (?int $existing, mixed $value, string $field, string $postType) use ($legacy, &$lookups): ?int {
                $lookups[] = [$existing, $value, $field, $postType];
                return 'sku-1' === $value ? $legacy : $existing;
            },
            10,
            4,
        );

        $templateId = $this->template('Hooks');
        $job = $this->runner()->runToEnd((int) $this->runner()->create($templateId, $this->csv)['id']);

        self::assertSame('completed', $job['status']);
        self::assertSame([[null, 'sku-1', 'sku', 'post'], [null, 'sku-2', 'sku', 'post']], $lookups);
        self::assertSame(
            [
                'flux_importer/import/started',
                'flux_importer/before_import',
                'flux_importer/after_import',
                'flux_importer/import/record_updated',
                'flux_importer/before_import',
                'flux_importer/after_import',
                'flux_importer/import/record_created',
                'flux_importer/import/chunk_completed',
                'flux_importer/import/completed',
            ],
            array_column($this->seen, 0),
        );

        [, $started] = $this->seen[0];
        self::assertSame($templateId, $started[0]);
        self::assertSame(['format' => 'csv'], $started[1]);

        [, $before] = $this->seen[1];
        self::assertSame(['sku' => 'sku-1', 'name' => 'Widget', 'note' => 'hello'], $before[0]);
        self::assertSame('post', $before[1]['target']['postType']);
        self::assertSame('post', $before[2]);

        [, $after] = $this->seen[2];
        self::assertSame([$legacy, 'updated'], [$after[0], $after[1]]);

        [, $updated] = $this->seen[3];
        self::assertSame($legacy, $updated[0]);
        self::assertSame('sku-1', $updated[1]['sku']);
        self::assertSame(['from' => 'sku'], $updated[2]['key']);

        // The extension's answer was used: sku-1 updated the legacy post rather than creating a second one.
        self::assertSame('Widget', get_post($legacy)->post_title ?? null);
        self::assertSame('sku-1', get_post_meta($legacy, Migrator::META_KEY, true));
        self::assertSame('hello', get_post_meta($legacy, 'note', true));
    }

    public function test_a_listener_that_throws_ends_the_job_failed(): void
    {
        add_action('flux_importer/before_import', static function (): void {
            throw new RuntimeException('listener broke');
        });
        $runner = $this->runner();
        $job = $runner->create($this->template('Hooks (throws)'), $this->csv);

        try {
            $runner->run((int) $job['id']);
            self::fail('The run should have stopped');
        } catch (JobException $e) {
            self::assertSame('import_failed', $e->errorCode);
        }

        $hooks = array_column($this->seen, 0);
        self::assertSame('flux_importer/import/started', $hooks[0]);
        self::assertSame('flux_importer/import/failed', end($hooks));
        self::assertNotContains('flux_importer/import/completed', $hooks);
        self::assertNotContains('flux_importer/import/record_created', $hooks);

        $failed = $runner->get((int) $job['id']);
        self::assertSame('failed', $failed['status'] ?? null);
        self::assertNotNull($failed['completedAt'] ?? null);
        self::assertSame('listener broke', $failed['stats']['failure']['message'] ?? null);
    }

    private function template(string $name): string
    {
        $row = Plugin::getInstance()->container()->get(TemplateRepository::class)->create($name, '', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => [
                'post_title' => ['type' => 'text', 'from' => 'name'],
                'meta:note'  => ['type' => 'text', 'from' => 'note'],
            ],
            'rules'   => ['mode' => 'upsert', 'updateFields' => ['post_title', 'meta:note']],
        ]);
        self::assertIsArray($row);

        return (string) $row['id'];
    }

    private function runner(): JobRunner
    {
        return Plugin::getInstance()->container()->get(JobRunner::class);
    }
}
