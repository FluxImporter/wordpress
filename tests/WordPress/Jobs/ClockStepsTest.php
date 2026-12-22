<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use Closure;
use FluxImporter\Importer\RecordWriter;
use FluxImporter\Importer\TermResolver;
use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\Journal;
use FluxImporter\Jobs\RecordPlanner;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Jobs\Revert;
use FluxImporter\Media\MediaImporter;
use FluxImporter\Plugin;
use FluxImporter\Schedules\OptionLock;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\TemplateEngine;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * A step's time budget runs on the steady clock (`hrtime()`), so a wall clock that steps (NTP, a VM resumed, an admin
 * changing the time) neither cuts a step short nor stretches it; the lease stays on the wall clock, and a step stops
 * `JobRunner::LEASE_MARGIN_SECONDS` before its lease ends (EmDash #153 and #155).
 */
final class ClockStepsTest extends TestCase
{
    use JobFixtures;

    /** Records written so far; the clocks below step once the first is written. */
    private int $written = 0;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        add_action('wp_insert_post', [$this, 'written']);
    }

    protected function tearDown(): void
    {
        remove_action('wp_insert_post', [$this, 'written']);
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function written(): void
    {
        $this->written++;
    }

    public function test_a_forward_wall_clock_step_does_not_cut_the_step(): void
    {
        $base = (float) time();
        $steady = 100.0;
        // 15 s forward once the first record is written: past the 4 s budget, short of the lease's margin.
        $runner = self::runnerWithClocks(
            fn (): float => $base + ($this->written > 0 ? 15.0 : 0.0),
            static function () use (&$steady): float {
                $steady += 0.01;
                return $steady;
            },
        );
        $id = $this->job('CF');

        $runner->step($id, 4.0);

        $job = $runner->get($id);
        self::assertIsArray($job);
        self::assertSame(['completed', 10], [$job['status'], $job['counters']['created']], 'all 10 in one step');
    }

    public function test_a_backward_wall_clock_step_does_not_stretch_the_step(): void
    {
        $base = (float) time();
        $steady = 100.0;
        // 60 s back once the first record is written, while each look at the steady clock costs a second.
        $runner = self::runnerWithClocks(
            fn (): float => $base - ($this->written > 0 ? 60.0 : 0.0),
            static function () use (&$steady): float {
                $steady += 1.0;
                return $steady;
            },
        );
        $id = $this->job('CB');

        $first = $runner->step($id, 4.0);

        self::assertTrue($first->more, 'the step ended at its budget');
        $job = $runner->get($id);
        self::assertIsArray($job);
        self::assertSame('running', $job['status']);
        self::assertGreaterThan(0, $job['counters']['created']);
        self::assertLessThan(10, $job['counters']['created'], 'the 4 s budget held although the wall clock went back');

        for ($i = 0; $i < 20 && $runner->step($id, 4.0)->more; ++$i) {
            // Stepped on, as the admin or a schedule would.
        }
        $done = $runner->get($id);
        self::assertIsArray($done);
        self::assertSame(['completed', 10], [$done['status'], $done['counters']['created']]);
    }

    public function test_a_step_stops_before_its_lease_ends_with_budget_left(): void
    {
        $base = (float) time();
        $steady = 100.0;
        // The lease runs to floor(start) + 4 + 30. Once the first record is written, the wall clock is 6 s before
        // that: inside the margin, though the steady clock says almost no time went by.
        $lease = floor($base) + 4 + JobRunner::LEASE_GRACE_SECONDS;
        $runner = self::runnerWithClocks(
            fn (): float => $this->written > 0 ? $lease - 6.0 : $base,
            static function () use (&$steady): float {
                $steady += 0.01;
                return $steady;
            },
        );
        $id = $this->job('CL');

        $first = $runner->step($id, 4.0);

        self::assertTrue($first->more);
        $job = $runner->get($id);
        self::assertIsArray($job);
        self::assertSame(['running', 1], [$job['status'], $job['counters']['created']], 'stopped after the first');
        self::assertSame(
            (float) JobRunner::LEASE_MARGIN_SECONDS,
            JobRunner::LEASE_GRACE_SECONDS - MediaImporter::DEADLINE_GRACE_SECONDS,
            'the lease\'s grace less the media grace: one record\'s write and publish',
        );
    }

    private function job(string $prefix): int
    {
        $csv = "sku,name,price\n";
        foreach (range(1, 10) as $n) {
            $csv .= sprintf("%s%d,Item %d,%d\n", $prefix, $n, $n, $n);
        }

        return self::runner()->create(
            $this->saveTemplate('Clock steps ' . $prefix),
            new JobSource(JobSource::FILE, $this->tempFile($csv)),
            ['origin' => 'cli'],
        );
    }

    /**
     * The plugin's job runner on a wall clock and a steady clock of the test's.
     *
     * @param Closure(): float $wall
     * @param Closure(): float $steady
     */
    private static function runnerWithClocks(Closure $wall, Closure $steady): JobRunner
    {
        $c = Plugin::getInstance()->container();
        $terms = new TermResolver();
        $writer = new RecordWriter($terms);
        global $wpdb;

        return new JobRunner(
            $c->get(TemplateRepository::class),
            $c->get(JobRepository::class),
            $c->get(RecordRepository::class),
            new RecordPlanner($writer, $terms),
            $writer,
            new TemplateEngine(),
            new ReaderFactory(),
            $c->get(TemplateValidator::class),
            $c->get(FileRepository::class),
            $c->get(SourceRepository::class),
            $c->get(StagedFiles::class),
            new OptionLock($wpdb, null, JobRunner::LOCK_TTL_SECONDS),
            $c->get(Journal::class),
            new Revert($writer, $c->get(Journal::class), $c->get(RecordRepository::class)),
            $wall,
            null,
            $steady,
        );
    }
}
