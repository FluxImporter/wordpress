<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Schedules;

use FluxImporter\Importer\JobRunner;
use FluxImporter\Plugin;
use FluxImporter\Schedules\SliceOneJobs;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Slice 1's jobs as the tick drives them (spec C12): create, one chunk a step within the seconds the tick has left,
 * the template's unfinished job, and how a refused step reads. Here, not in the unit suite: `JobRunner` is final and
 * runs only against WordPress's tables.
 */
final class SliceOneJobsTest extends TestCase
{
    private string $csv = '';

    private SliceOneJobs $jobs;

    private string $templateId = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->jobs = new SliceOneJobs(Plugin::getInstance()->container()->get(JobRunner::class));
        $this->csv = (string) tempnam(get_temp_dir(), 'flux-jobs-');
        file_put_contents($this->csv, "sku,name\nA-1,Lamp\nA-2,Clock\nA-3,Board\n");
        $row = (new TemplateRepository($GLOBALS['wpdb']))->create('Jobs ' . wp_rand(), '', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
        ]);
        $this->templateId = (string) ($row['id'] ?? '');
    }

    protected function tearDown(): void
    {
        wp_delete_file($this->csv);
        parent::tearDown();
    }

    public function test_creates_runs_and_reports_the_templates_unfinished_job(): void
    {
        self::assertNull($this->jobs->active($this->templateId));
        $before = gmdate('Y-m-d\TH:i:s.000\Z', time() - 1);
        $id = $this->jobs->create($this->templateId, $this->csv, ['publish' => false]);

        $active = $this->jobs->active($this->templateId);
        self::assertSame($id, $active['id'] ?? null);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.000Z$/', $active['createdAt'] ?? '');
        self::assertGreaterThanOrEqual(0, strcmp($active['createdAt'], $before), 'created now');
        self::assertArrayHasKey('launch', (array) $active);
        self::assertNull($active['launch'], 'a job no schedule launched has no marker');

        self::assertSame('completed', $this->jobs->step($id, 20.0));
        self::assertNull($this->jobs->active($this->templateId), 'an ended job is not unfinished');
        self::assertSame('completed', $this->jobs->step($id, 20.0), 'a step of an ended job keeps its status');
        self::assertNull($this->jobs->step(999999, 20.0), 'no such job');
    }

    public function test_a_step_runs_within_the_seconds_it_is_given(): void
    {
        $id = $this->jobs->create($this->templateId, $this->csv, []);

        // No time left: the chunk stops after its first record, as `ImportBudget` checks after each one.
        self::assertSame('paused', $this->jobs->step($id, 0.0));
        $job = Plugin::getInstance()->container()->get(JobRunner::class)->get($id);
        self::assertSame(1, $job['stats']['created'] ?? null);
        self::assertSame('completed', $this->jobs->step($id, 20.0));
    }

    public function test_a_step_the_runner_refuses_reads_as_failed(): void
    {
        $id = $this->jobs->create($this->templateId, $this->csv, []);
        $templates = new TemplateRepository($GLOBALS['wpdb']);
        $templates->delete($this->templateId, (int) ($templates->find($this->templateId)['revision'] ?? 1));

        self::assertSame('failed', $this->jobs->step($id, 20.0), 'the job\'s template was deleted');
    }

    public function test_a_launchs_job_carries_its_marker(): void
    {
        $id = $this->jobs->create($this->templateId, $this->csv, ['launch' => 'schedule-1:0123abcd']);

        self::assertSame(['id' => $id, 'launch' => 'schedule-1:0123abcd'], array_intersect_key(
            (array) $this->jobs->active($this->templateId),
            ['id' => true, 'launch' => true],
        ));
    }
}
