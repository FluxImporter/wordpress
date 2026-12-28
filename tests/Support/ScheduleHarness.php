<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Jobs\JobSource;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Storage\Repositories\TemplateRepository;
use RuntimeException;

/**
 * The scheduler wired as `Plugin` wires it, over `SourcesHarness` (the stub `wpdb`, `FakeServer`, `FakeClock`), with
 * `FakeScheduleJobs` for the runner's jobs and `MemoryLock` for the options-row lock.
 */
final class ScheduleHarness
{
    public const OWNER = 7;

    public readonly SourcesHarness $s;

    public readonly TemplateRepository $templates;

    public readonly ScheduleRepository $schedules;

    public readonly FakeScheduleJobs $jobs;

    public readonly MemoryLock $lock;

    public readonly Scheduler $scheduler;

    /** @var list<string> */
    public array $logged = [];

    public float $budget = 20.0;

    /**
     * @param list<mixed> $providers Providers of other kinds for the runner's registry.
     */
    public function __construct(array $providers = [])
    {
        $this->s = new SourcesHarness(providers: $providers);
        $this->templates = new TemplateRepository($GLOBALS['wpdb']);
        $this->schedules = new ScheduleRepository($GLOBALS['wpdb']);
        $this->jobs = new FakeScheduleJobs($this->s->clock, 1, 1.0, function (JobSource $source): ?array {
            $fetch = $this->s->sources->find($source->id)['lastFetch'] ?? null;
            $path = $fetch instanceof LastFetch ? $this->s->staged->path($fetch->stagedId) : null;

            return null === $path || ! $fetch instanceof LastFetch
                ? null
                : ['path' => $path, 'sha256' => $fetch->sha256, 'stagedId' => $fetch->stagedId];
        });
        $this->lock = new MemoryLock();
        $this->scheduler = new Scheduler(
            $this->schedules,
            $this->templates,
            $this->s->sources,
            $this->s->runner,
            $this->s->staged,
            $this->jobs,
            $this->lock,
            $this->s->clock->reader(),
            fn (): float => $this->budget,
            function (string $line): void {
                $this->logged[] = $line;
            },
        );
        $GLOBALS['wp_test_users'][self::OWNER] = ['ID' => self::OWNER, 'user_login' => 'owner'];
        $GLOBALS['wp_test_user_caps'][self::OWNER] = ['manage_options' => true];
        $GLOBALS['wp_test_current_user_id'] = 0;
        $GLOBALS['wp_test_cron'] = [];
    }

    /**
     * A saved template and its id.
     */
    public function template(string $name = 'Products'): string
    {
        $row = $this->templates->create($name, '', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
        ]);
        if (null === $row) {
            throw new RuntimeException('The template was not saved');
        }

        return (string) $row['id'];
    }

    /**
     * A schedule of the template on the source, due now (its next run a minute ago), and its id.
     *
     * @param array<string, mixed> $fields
     */
    public function schedule(string $templateId, string $sourceId, array $fields = []): string
    {
        $template = $this->templates->find($templateId);
        $source = $this->s->sources->find($sourceId);
        $row = $this->schedules->create($fields + [
            'name'             => 'Nightly',
            'templateId'       => $templateId,
            'templateRevision' => (int) ($template['revision'] ?? 1),
            'sourceId'         => $sourceId,
            'sourcePin'        => null === $source ? str_repeat('0', 64) : Scheduler::sourcePin($source, $this->s->runner->providers()),
            'cron'             => '0 6 * * *',
            'publish'          => true,
            'enabled'          => true,
            'nextRunAt'        => gmdate('Y-m-d\TH:i:s.000\Z', (int) $this->s->clock->now - 60),
            'armedBy'          => self::OWNER,
            'createdBy'        => self::OWNER,
        ]);
        if (null === $row) {
            throw new RuntimeException('The schedule was not saved');
        }

        return (string) $row['id'];
    }

    /**
     * @return array<string, mixed>
     */
    public function row(string $id): array
    {
        $row = $this->schedules->find($id);
        if (null === $row) {
            throw new RuntimeException('No schedule ' . $id);
        }

        return $row;
    }

    /**
     * Makes the schedule due again, as its next time passing does.
     */
    public function dueAgain(string $id): void
    {
        $row = $this->row($id);
        $this->schedules->write($id, (int) $row['version'], [
            'nextRunAt' => gmdate('Y-m-d\TH:i:s.000\Z', (int) $this->s->clock->now - 1),
        ]);
    }

    public function cleanup(): void
    {
        $this->s->cleanup();
    }
}
