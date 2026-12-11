<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Jobs\Rollback;
use FluxImporter\Jobs\Rules;
use FluxImporter\Plugin;
use FluxImporter\Template\PublishedAt;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * The published date on a real WordPress (template-format.md §11): `publishedAt` writes `post_date_gmt` and the local
 * `post_date`, never schedules, compares whole seconds, leaves a scheduled post's date alone, gives way to a
 * `publishAt` schedule, follows the record rules and is put back by a rollback.
 */
final class PublishedAtTest extends TestCase
{
    use JobFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        update_option('timezone_string', 'Europe/Bucharest');
    }

    protected function tearDown(): void
    {
        $this->removeTempFiles();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed> $publishedAt
     * @param  array<string, mixed> $more
     * @return array<string, mixed>
     */
    private static function dated(array $publishedAt = ['from' => 'date'], array $more = []): array
    {
        return [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
            'publishedAt' => $publishedAt,
        ] + $more;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function dates(int $id): array
    {
        clean_post_cache($id);
        $post = get_post($id);
        self::assertNotNull($post);

        return [$post->post_date_gmt, $post->post_date];
    }

    private static function iso(int $at): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $at);
    }

    public function test_a_new_post_is_published_with_the_date_in_both_columns(): void
    {
        $templateId = $this->saveTemplate('Dated', self::dated());

        $job = $this->import($templateId, $this->upload("sku,name,date\nPA1,Lamp,2024-03-01T09:30:00Z\n"));

        self::assertSame(1, $job['counters']['created']);
        self::assertSame([], $job['warnings'], 'the value named its timezone');
        $lamp = self::postFor('PA1')->ID;
        self::assertSame(['2024-03-01 09:30:00', '2024-03-01 11:30:00'], self::dates($lamp));
        self::assertSame('publish', get_post_status($lamp));
        $change = array_values(array_filter(
            self::rows((int) $job['id'])[0]->changes,
            static fn (array $c): bool => 'publishedAt' === $c['field'],
        ));
        self::assertSame([['field' => 'publishedAt', 'before' => null, 'after' => '2024-03-01T09:30:00.000Z']], $change);
    }

    public function test_a_draft_keeps_the_date_and_publishing_it_later_too(): void
    {
        $templateId = $this->saveTemplate('Dated drafts', self::dated());

        $job = $this->import($templateId, $this->upload("sku,name,date\nPA2,Lamp,2024-03-01T09:30:00Z\n"), ['publish' => false]);

        self::assertSame(1, $job['counters']['created']);
        $lamp = self::postFor('PA2')->ID;
        self::assertSame('draft', get_post_status($lamp));
        self::assertSame(['2024-03-01 09:30:00', '2024-03-01 11:30:00'], self::dates($lamp));

        wp_publish_post($lamp);
        self::assertSame('publish', get_post_status($lamp));
        self::assertSame(['2024-03-01 09:30:00', '2024-03-01 11:30:00'], self::dates($lamp));
    }

    public function test_an_update_writes_another_date_and_the_same_second_is_unchanged(): void
    {
        $templateId = $this->saveTemplate('Dated updates', self::dated());
        $this->import($templateId, $this->upload("sku,name,date\nPA3,Lamp,2024-03-01T09:30:00Z\n"));
        $lamp = self::postFor('PA3')->ID;

        $dry = $this->dryRun($templateId, $this->upload("sku,name,date\nPA3,Lamp,2024-04-02T08:00:00Z\n"));
        self::assertSame(
            [['field' => 'publishedAt', 'before' => '2024-03-01T09:30:00.000Z', 'after' => '2024-04-02T08:00:00.000Z']],
            self::rows((int) $dry['id'])[0]->changes,
            'the dry run shows the change as publishedAt, in UTC',
        );
        $job = $this->import($templateId, $this->upload("sku,name,date\nPA3,Lamp,2024-04-02T08:00:00Z\n"));
        self::assertSame(1, $job['counters']['updated']);
        self::assertSame(['2024-04-02 08:00:00', '2024-04-02 11:00:00'], self::dates($lamp));

        // Milliseconds are cut to the second (D16): the stored :00 is the same date, run after run.
        foreach (['2024-04-02T08:00:00.250Z', '2024-04-02T08:00:00.999Z'] as $date) {
            $again = $this->import($templateId, $this->upload("sku,name,date\nPA3,Lamp,{$date}\n"));
            self::assertSame(1, $again['counters']['unchanged'], $date);
        }
        self::assertSame(['2024-04-02 08:00:00', '2024-04-02 11:00:00'], self::dates($lamp));

        // A runner's second run, as a schedule makes it, from the same staged file.
        $file = $this->tempFile("sku,name,date\nPA3,Lamp,2024-04-02T08:00:00.250Z\n");
        $runner = self::runner();
        foreach ([1, 2] as $run) {
            $id = $runner->create($templateId, new JobSource(JobSource::FILE, $file));
            self::assertSame(1, $runner->runToEnd($id)['counters']['unchanged'], 'run ' . $run);
        }
    }

    public function test_an_empty_or_zero_date_writes_nothing(): void
    {
        $templateId = $this->saveTemplate('Undated', self::dated());
        $this->import($templateId, $this->upload("sku,name,date\nPA4,Lamp,2024-03-01T09:30:00Z\n"));
        $lamp = self::postFor('PA4')->ID;
        $before = time();

        $job = $this->import(
            $templateId,
            $this->upload("sku,name,date\nPA4,Lamp,\nPA5,Clock,0000-00-00 00:00:00\nPA6,Board,0000-00-00\n"),
        );

        self::assertSame([1, 2, 0], [$job['counters']['unchanged'], $job['counters']['created'], $job['counters']['failed']]);
        self::assertSame(['2024-03-01 09:30:00', '2024-03-01 11:30:00'], self::dates($lamp), 'the existing date stays');
        foreach (['PA5', 'PA6'] as $key) {
            $gmt = strtotime(self::dates(self::postFor($key)->ID)[0] . ' UTC');
            self::assertGreaterThanOrEqual($before - 5, $gmt, 'a new post is dated now');
            self::assertLessThanOrEqual(time() + 5, $gmt);
        }
    }

    public function test_publish_at_schedules_and_published_at_dates_the_rest(): void
    {
        // One column for both (D15): a future time schedules, a past one publishes with its date.
        $templateId = $this->saveTemplate('Both', self::dated(['from' => 'date'], ['publishAt' => ['from' => 'date']]));
        $future = time() + 86400 * 30;
        $job = $this->import(
            $templateId,
            $this->upload("sku,name,date\nPB1,Lamp," . self::iso($future) . "\nPB2,Clock,2024-03-01T09:30:00Z\n"),
        );
        self::assertSame([2, 0], [$job['counters']['created'], $job['counters']['failed']]);
        $lamp = self::postFor('PB1')->ID;
        self::assertSame('future', get_post_status($lamp));
        self::assertSame(gmdate('Y-m-d H:i:s', $future), self::dates($lamp)[0], 'the schedule is its date');
        self::assertSame('publish', get_post_status(self::postFor('PB2')->ID));
        self::assertSame('2024-03-01 09:30:00', self::dates(self::postFor('PB2')->ID)[0]);

        // Two columns: publishAt's past time backdates, and the published date replaces it.
        $twoId = $this->saveTemplate('Both columns', self::dated(['from' => 'date'], ['publishAt' => ['from' => 'go']]));
        $this->import($twoId, $this->upload(
            "sku,name,date,go\nPB3,Board,2024-03-01T09:30:00Z,2025-01-01T00:00:00Z\nPB4,Desk,,2025-01-01T00:00:00Z\n"
        ));
        $board = self::postFor('PB3')->ID;
        self::assertSame('publish', get_post_status($board));
        self::assertSame(['2024-03-01 09:30:00', '2024-03-01 11:30:00'], self::dates($board));
        // An empty published date leaves the date to publishAt's own rule: on WordPress, its past time (§11.3).
        self::assertSame('2025-01-01 00:00:00', self::dates(self::postFor('PB4')->ID)[0]);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function publishAtUpdates(): array
    {
        return [
            'every field' => [[], 'PJ1'],
            'updateFields without publishedAt' => [['updateFields' => ['post_title']], 'PJ2'],
            'protectEdited' => [['protectEdited' => true], 'PJ3'],
        ];
    }

    /**
     * D15: an update where only a past publishAt changed keeps the published date (review I1), whatever the record
     * rules, and the next run with the same date changes nothing.
     *
     * @param array<string, mixed> $rules
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('publishAtUpdates')]
    public function test_a_past_publish_at_never_replaces_the_published_date(array $rules, string $key): void
    {
        $template = self::dated(['from' => 'date'], ['publishAt' => ['from' => 'go']] + ([] === $rules ? [] : ['rules' => $rules]));
        $templateId = $this->saveTemplate('Both columns ' . $key, $template);
        $this->import($templateId, $this->upload("sku,name,date,go\n{$key},Lamp,2024-03-01T09:30:00Z,2025-01-01T00:00:00Z\n"));
        $lamp = self::postFor($key)->ID;
        self::assertSame(['2024-03-01 09:30:00', '2024-03-01 11:30:00'], self::dates($lamp));

        $csv = "sku,name,date,go\n{$key},Lamp,2024-03-01T09:30:00Z,2025-02-01T00:00:00Z\n";
        $dry = $this->dryRun($templateId, $this->upload($csv));
        self::assertSame([], self::rows((int) $dry['id'])[0]->changes, 'a published post: nothing to change');
        $job = $this->import($templateId, $this->upload($csv));

        self::assertSame(0, $job['counters']['failed']);
        self::assertSame(['2024-03-01 09:30:00', '2024-03-01 11:30:00'], self::dates($lamp), 'the published date stays');
        self::assertSame('publish', get_post_status($lamp));
        self::assertSame([], self::rows((int) $job['id'])[0]->warnings);

        // A real change of the published date is still written (no false field_edited after the publishAt run).
        if (isset($rules['updateFields'])) {
            return;
        }
        $moved = $this->import($templateId, $this->upload("sku,name,date,go\n{$key},Lamp,2024-04-02T08:00:00Z,2025-02-01T00:00:00Z\n"));
        self::assertSame(1, $moved['counters']['updated']);
        self::assertSame([], self::rows((int) $moved['id'])[0]->warnings);
        self::assertSame(['2024-04-02 08:00:00', '2024-04-02 11:00:00'], self::dates($lamp));
    }

    public function test_values_without_a_timezone_warn_the_job_once(): void
    {
        $csv = "sku,name,date\nPC1,Lamp,2024-03-01T09:30:00\nPC2,Clock,2024-03-02\nPC3,Board,2024-03-03T10:00:00Z\n";
        $templateId = $this->saveTemplate('Zoneless', self::dated());

        $dry = $this->dryRun($templateId, $this->upload($csv));
        self::assertSame([PublishedAt::NO_TIMEZONE_WARNING], $dry['warnings'], 'a dry run says it too');
        $job = $this->import($templateId, $this->upload($csv));
        self::assertSame(3, $job['counters']['created']);
        self::assertSame([PublishedAt::NO_TIMEZONE_WARNING], $job['warnings'], 'once');
        self::assertSame('2024-03-01 09:30:00', self::dates(self::postFor('PC1')->ID)[0], 'read as UTC');
        // §11.1 counts every date read, written or not: the same dates again, unchanged, still warn once.
        $again = $this->import($templateId, $this->upload($csv));
        self::assertSame([3, [PublishedAt::NO_TIMEZONE_WARNING]], [$again['counters']['unchanged'], $again['warnings']]);

        // A record that fails the future rule, and one publishAt schedules, read their dates too.
        $ahead = gmdate('Y-m-d\\TH:i:s', time() + 86400 * 30);
        $failId = $this->saveTemplate('Zoneless ahead', self::dated());
        $fail = $this->dryRun($failId, $this->upload("sku,name,date\nPC9,Lamp,{$ahead}\n"));
        self::assertSame([1, [PublishedAt::NO_TIMEZONE_WARNING]], [$fail['counters']['failed'], $fail['warnings']]);
        $schedId = $this->saveTemplate('Zoneless scheduled', self::dated(['from' => 'date'], ['publishAt' => ['from' => 'date', 'tz' => 'UTC']]));
        $sched = $this->dryRun($schedId, $this->upload("sku,name,date\nPC8,Lamp,{$ahead}\n"));
        self::assertSame([1, [PublishedAt::NO_TIMEZONE_WARNING]], [$sched['counters']['created'], $sched['warnings']]);
        self::assertSame(
            'Some publishedAt values had no timezone and were read as UTC. Set publishedAt.tz to the source\'s '
            . 'timezone, or to UTC if that is right.',
            PublishedAt::NO_TIMEZONE_WARNING,
        );

        $utcId = $this->saveTemplate('Zoneless UTC', self::dated(['from' => 'date', 'tz' => 'UTC']));
        $utc = $this->import($utcId, $this->upload(str_replace('PC', 'PD', $csv)));
        self::assertSame([3, []], [$utc['counters']['created'], $utc['warnings']], 'an explicit UTC chose');
    }

    public function test_a_future_or_too_early_date_fails_the_record_only(): void
    {
        $templateId = $this->saveTemplate('Bad dates', self::dated());
        $soon = self::iso(time() + 30);
        $later = self::iso(time() + 3600);

        $job = $this->import(
            $templateId,
            $this->upload("sku,name,date\nPE1,Lamp,2024-03-01T09:30:00Z\nPE2,Clock,{$later}\nPE3,Board,0999-12-31T00:00:00Z\nPE4,Desk,{$soon}\n"),
        );

        self::assertSame([2, 2], [$job['counters']['created'], $job['counters']['failed']]);
        $rows = self::rows((int) $job['id']);
        self::assertSame(
            [['field' => 'publishedAt', 'code' => 'published_in_future', 'message' => PublishedAt::FUTURE_MESSAGE]],
            $rows[1]->errors,
        );
        self::assertSame(
            [['field' => 'publishedAt', 'code' => 'invalid_date', 'message' => PublishedAt::FLOOR_MESSAGE]],
            $rows[2]->errors,
        );
        self::assertSame([], self::postsFor('PE2'));
        // Under a minute ahead is written as it is, and WordPress publishes it rather than schedule it.
        $desk = self::postFor('PE4')->ID;
        self::assertSame('publish', get_post_status($desk));
        self::assertSame(gmdate('Y-m-d H:i:s', (int) strtotime($soon)), self::dates($desk)[0]);
    }

    public function test_a_scheduled_post_the_write_leaves_scheduled_keeps_its_date(): void
    {
        $future = time() + 86400 * 30;
        $schedule = $this->saveTemplate('Schedule', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
            'publishAt' => ['from' => 'go'],
        ]);
        $this->import($schedule, $this->upload("sku,name,go\nPF1,Lamp," . self::iso($future) . "\n"));
        $lamp = self::postFor('PF1')->ID;
        self::assertSame('future', get_post_status($lamp));
        $scheduled = self::dates($lamp);

        $templateId = $this->saveTemplate('Dated schedule', self::dated());
        $csv = "sku,name,date\nPF1,Lamp Two,2024-03-01T09:30:00Z\n";
        $dry = $this->dryRun($templateId, $this->upload($csv), ['publish' => false]);
        $warning = [
            'field' => 'publishedAt',
            'code' => 'published_date_scheduled',
            'message' => 'The entry is scheduled, so its date was left as it is',
        ];
        $planned = self::rows((int) $dry['id'])[0];
        self::assertSame(['post_title'], array_column($planned->changes, 'field'));
        self::assertSame([$warning], $planned->warnings);

        $job = $this->import($templateId, $this->upload($csv), ['publish' => false]);
        self::assertSame(1, $job['counters']['updated']);
        self::assertSame([$warning], self::rows((int) $job['id'])[0]->warnings);
        self::assertSame('future', get_post_status($lamp));
        self::assertSame($scheduled, self::dates($lamp), 'the schedule is kept');
        self::assertSame('Lamp Two', get_post($lamp)->post_title, 'the rest is written');

        // An empty date warns of nothing (§11.3). A scheduled post's date is a minute or more ahead and a published
        // date never is, so a date that is read always differs from the schedule and is warned of.
        $empty = $this->import($templateId, $this->upload("sku,name,date\nPF1,Lamp Three,\n"), ['publish' => false]);
        self::assertSame([], self::rows((int) $empty['id'])[0]->warnings);
        self::assertSame($scheduled, self::dates($lamp));

        // A write that publishes it writes the date.
        $published = $this->import($templateId, $this->upload($csv));
        self::assertSame(1, $published['counters']['updated']);
        self::assertSame([], self::rows((int) $published['id'])[0]->warnings);
        self::assertSame('publish', get_post_status($lamp));
        self::assertSame(['2024-03-01 09:30:00', '2024-03-01 11:30:00'], self::dates($lamp));
    }

    public function test_update_fields_without_it_leaves_the_date(): void
    {
        $templateId = $this->saveTemplate('Dated titles', self::dated(['from' => 'date'], [
            'rules' => ['updateFields' => ['post_title']],
        ]));
        $this->import($templateId, $this->upload("sku,name,date\nPG1,Lamp,2024-03-01T09:30:00Z\n"));
        $lamp = self::postFor('PG1')->ID;
        self::assertSame('2024-03-01 09:30:00', self::dates($lamp)[0], 'a new post gets it');

        $job = $this->import($templateId, $this->upload("sku,name,date\nPG1,Lamp Two,2024-04-02T08:00:00Z\n"));

        self::assertSame(['post_title'], array_column(self::rows((int) $job['id'])[0]->changes, 'field'));
        self::assertSame(['2024-03-01 09:30:00', '2024-03-01 11:30:00'], self::dates($lamp));
    }

    public function test_protect_edited_keeps_a_date_changed_in_the_editor(): void
    {
        $templateId = $this->saveTemplate('Dated protected', self::dated(['from' => 'date'], [
            'rules' => ['protectEdited' => true],
        ]));
        $this->import($templateId, $this->upload("sku,name,date\nPH1,Lamp,2024-03-01T09:30:00Z\n"));
        $lamp = self::postFor('PH1')->ID;

        // The editor sends both columns when the date changes.
        wp_update_post([
            'ID' => $lamp,
            'post_date' => '2023-01-01 12:00:00',
            'post_date_gmt' => '2023-01-01 10:00:00',
            'edit_date' => true,
        ]);
        $edited = self::dates($lamp);
        self::assertSame(['2023-01-01 10:00:00', '2023-01-01 12:00:00'], $edited);

        $job = $this->import($templateId, $this->upload("sku,name,date\nPH1,Lamp Two,2024-04-02T08:00:00Z\n"));

        $row = self::rows((int) $job['id'])[0];
        self::assertSame(['post_title'], array_column($row->changes, 'field'));
        self::assertSame(
            [['field' => 'publishedAt', 'code' => 'field_edited', 'message' => Rules::FIELD_EDITED_MESSAGE]],
            $row->warnings,
        );
        self::assertSame($edited, self::dates($lamp));
    }

    public function test_a_rollback_restores_the_date_and_names_it_published_at(): void
    {
        $templateId = $this->saveTemplate('Dated rollback', self::dated());
        $this->import($templateId, $this->upload("sku,name,date\nPI1,Lamp,2024-03-01T09:30:00Z\n"));
        $lamp = self::postFor('PI1')->ID;
        $job = $this->import(
            $templateId,
            $this->upload("sku,name,date\nPI1,Lamp,2024-04-02T08:00:00Z\nPI2,Clock,2024-05-01T00:00:00Z\n"),
        );
        $clock = self::postFor('PI2')->ID;
        self::assertSame(['2024-04-02 08:00:00', '2024-04-02 11:00:00'], self::dates($lamp));

        $rollback = Plugin::getInstance()->container()->get(Rollback::class);
        $dry = $rollback->dry((int) $job['id']);
        self::runner()->runToEnd($dry);
        $restore = array_values(array_filter(
            self::rows($dry),
            static fn (RecordRow $r): bool => $lamp === $r->entityId,
        ));
        self::assertSame(
            [['field' => 'publishedAt', 'before' => '2024-04-02T08:00:00.000Z', 'after' => '2024-03-01T09:30:00.000Z']],
            $restore[0]->changes,
            'the rollback plan names the change publishedAt, as the dry run does',
        );

        $done = self::runner()->runToEnd($rollback->start((int) $job['id']));

        self::assertSame('completed', $done['status']);
        self::assertSame(['2024-03-01 09:30:00', '2024-03-01 11:30:00'], self::dates($lamp));
        self::assertSame('publish', get_post_status($lamp));
        self::assertSame('trash', get_post_status($clock), 'a created post is removed');
    }
}
