<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\SiteInterface;
use FluxImporter\Template\TemplateError;
use FluxImporter\Template\TemplateFiles;
use FluxImporter\Template\TemplateValidator;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * Templates as files, with revisions (spec T1-T9): the file shape, import and the remap state, save and delete by
 * revision.
 */
final class TemplateFilesTest extends TestCase
{
    private const NOW = '2026-11-30T12:00:00.000Z';

    private wpdb $wpdb;

    private TemplateRepository $templates;

    private ScheduleRepository $schedules;

    private TemplateFiles $files;

    protected function setUp(): void
    {
        parent::setUp();
        $this->wpdb = new wpdb();
        $this->templates = new TemplateRepository($this->wpdb);
        $this->schedules = new ScheduleRepository($this->wpdb);
        $this->files = new TemplateFiles(
            $this->templates,
            $this->schedules,
            new TemplateValidator(self::site(), []),
            static fn (): float => (float) strtotime(self::NOW),
            '0.0.0-fixture',
        );
    }

    public function test_export_matches_emdash_file_shape(): void
    {
        $fixture = self::emdashFile();
        $row = $this->templates->create($fixture['name'], $fixture['description'], $fixture['template']);
        self::assertIsArray($row);

        $exported = $this->files->export((string) $row['id']);

        self::assertSame('fluximporter-template-posts-from-csv.json', $exported['filename']);
        $file = $exported['file'];
        self::assertSame(array_keys($fixture), array_keys($file), 'the keys, in EmDash\'s order');
        foreach (array_keys($fixture) as $key) {
            if (in_array($key, ['generator', 'exportedAt'], true)) {
                continue;
            }
            self::assertSame(JsonValue::encode($fixture[$key]), JsonValue::encode($file[$key]), $key);
        }
        self::assertSame(['plugin' => 'flux-importer', 'version' => '0.0.0-fixture'], $file['generator']);
        self::assertSame(self::NOW, $file['exportedAt']);

        // An empty description is no description, as EmDash leaves out a missing one.
        $bare = $this->templates->create('Bare', '', $fixture['template']);
        self::assertArrayNotHasKey('description', $this->files->export((string) ($bare['id'] ?? ''))['file']);
    }

    public function test_export_writes_the_template_as_stored(): void
    {
        $stored = ['version' => 1, 'fields' => []];
        $row = $this->templates->create('Broken', '', $stored);

        self::assertSame($stored, $this->files->export((string) ($row['id'] ?? ''))['file']['template']);
        self::assertSame(404, self::refusal(fn () => $this->files->export('nope'))->status());
    }

    public function test_filename_follows_emdash(): void
    {
        self::assertSame('fluximporter-template-posts-from-csv.json', TemplateFiles::filename('Posts from CSV'));
        self::assertSame('fluximporter-template-template.json', TemplateFiles::filename('!!!'));
        self::assertSame('fluximporter-template-cafe-creme.json', TemplateFiles::filename('Café crème'));
        // The slug is cut to 80 characters, then loses a hyphen the cut left at its end.
        self::assertSame(
            'fluximporter-template-' . substr(str_repeat('abcd-', 20), 0, 79) . '.json',
            TemplateFiles::filename(str_repeat('abcd-', 20)),
        );
    }

    public function test_import_over_max_bytes_refused(): void
    {
        // A template in the remap state is held to the cap too.
        $big = self::emdashFile();
        $big['template']['locale'] = str_repeat('a', 262145);
        $error = self::refusal(fn () => $this->files->import($big, null));
        self::assertSame('template_too_large', $error->errorCode());
        self::assertSame(413, $error->status());

        $answered = self::refusal(fn () => $this->files->import($big, null, self::answers()));
        self::assertSame('template_too_large', $answered->errorCode());

        $own = self::wordpressFile();
        $own['template']['locale'] = str_repeat('a', 262145);
        self::assertSame('template_too_large', self::refusal(fn () => $this->files->import($own, null))->errorCode());
        self::assertSame([], $this->templates->all(), 'nothing is saved');
    }

    public function test_stale_revision_refused(): void
    {
        $id = $this->files->import(self::wordpressFile(), null)->id;

        $stale = self::refusal(fn () => $this->files->save($id, 2, ['name' => 'Renamed']));
        self::assertSame('template_changed', $stale->errorCode());
        self::assertSame(409, $stale->status());
        self::assertSame(['revision' => 1], $stale->data());
        self::assertSame('Template ' . $id . ' is at revision 1, not 2; read it again', $stale->getMessage());

        $gone = self::refusal(fn () => $this->files->delete($id, 7));
        self::assertSame('template_changed', $gone->errorCode());
        self::assertSame(['revision' => 1], $gone->data());

        // A write that lands between the read and the compare-and-set: the save writes nothing.
        $this->wpdb->onUpdate = function () use ($id): void {
            $this->wpdb->onUpdate = null;
            $this->wpdb->update($this->wpdb->prefix . 'fluximporter_templates', ['revision' => 2], ['id' => $id]);
        };
        $lost = self::refusal(fn () => $this->files->save($id, 1, ['name' => 'Renamed']));
        self::assertSame('template_changed', $lost->errorCode());
        self::assertSame(['revision' => 2], $lost->data());
        self::assertSame('Books from WordPress', $this->templates->find($id)['name'] ?? null);

        $saved = $this->files->save($id, 2, ['name' => 'Renamed']);
        self::assertSame(3, $saved['template']['revision']);
        self::assertSame('template_changed', self::refusal(fn () => $this->files->delete($id, 2))->errorCode());
        $this->files->delete($id, 3);
        self::assertNull($this->templates->find($id));
        self::assertSame('template_not_found', self::refusal(fn () => $this->files->delete($id, 3))->errorCode());
    }

    public function test_a_save_needs_a_whole_number_revision(): void
    {
        $id = $this->files->import(self::wordpressFile(), null)->id;

        foreach ([null, '1', 1.5] as $revision) {
            $error = self::refusal(fn () => $this->files->save($id, $revision, ['name' => 'X']));
            self::assertSame('invalid_options', $error->errorCode());
            self::assertSame(400, $error->status());
        }
        self::assertSame('invalid_options', self::refusal(fn () => $this->files->delete($id, null))->errorCode());
    }

    public function test_importing_an_emdash_file_keeps_it_in_the_remap_state(): void
    {
        $result = $this->files->import(self::emdashFile(), null);

        self::assertTrue($result->needsRemap);
        self::assertSame(['target' => true, 'fields' => [
            ['key' => 'title', 'type' => 'text', 'reason' => 'remap'],
            ['key' => 'excerpt', 'type' => 'text', 'reason' => 'remap'],
            ['key' => 'reading_minutes', 'type' => 'number', 'reason' => 'remap'],
            ['key' => 'featured', 'type' => 'boolean', 'reason' => 'remap'],
            ['key' => 'content', 'type' => 'portableText', 'reason' => 'remap'],
        ], 'taxonomies' => [], 'updateFields' => ['title', 'excerpt', 'reading_minutes', 'taxonomies.category']], $result->needs);
        self::assertSame(
            ['target', 'fields.title', 'fields.excerpt', 'fields.reading_minutes', 'fields.featured', 'fields.content'],
            array_map(static fn ($p): string => $p->path, $result->problems),
        );
        self::assertSame(['remap'], array_values(array_unique(array_map(static fn ($p) => $p->code, $result->problems))));
        $row = $this->templates->find($result->id);
        self::assertIsArray($row);
        self::assertTrue($row['needs_remap']);
        self::assertSame('Posts from CSV', $row['name']);
        self::assertSame($result->needs, $this->files->needsOf($row));

        // A save of the name alone keeps the state; a save with the answers ends it.
        $renamed = $this->files->save($result->id, 1, ['name' => 'Posts']);
        self::assertTrue($renamed['template']['needs_remap']);
        $saved = $this->files->save($result->id, 2, ['remap' => self::answers()]);
        self::assertFalse($saved['template']['needs_remap']);
        self::assertSame(3, $saved['template']['revision']);
        self::assertSame(['entity' => 'post', 'postType' => 'post'], $saved['template']['template']['target']);
        self::assertSame([], $saved['check']['problems']);
        self::assertNull($this->files->needsOf($saved['template']));
    }

    public function test_an_import_with_answers_saves_out_of_the_remap_state(): void
    {
        $result = $this->files->import(self::emdashFile(), 'Posts', self::answers());

        self::assertFalse($result->needsRemap);
        self::assertNull($result->needs);
        self::assertSame([], $result->problems);
        self::assertSame(
            ['post_title', 'post_excerpt', 'meta:reading_minutes', 'meta:featured', 'post_content'],
            array_keys($this->templates->find($result->id)['template']['fields'] ?? []),
        );
        self::assertSame('name_taken', self::refusal(fn () => $this->files->import(self::emdashFile(), 'Posts'))->errorCode());
    }

    public function test_a_wordpress_file_imports_without_re_mapping(): void
    {
        $result = $this->files->import(self::wordpressFile(), null);

        self::assertFalse($result->needsRemap);
        self::assertSame('Books from WordPress', $this->templates->find($result->id)['name'] ?? null);
        self::assertSame(
            ['target.postType: Post type "book" is not registered'],
            array_slice(array_map('strval', $result->problems), 0, 1),
            'the site check runs, as on create',
        );
    }

    public function test_the_file_is_checked_as_emdash_checks_it(): void
    {
        $file = self::wordpressFile();
        $cases = [
            ['invalid_file', 400, 'The file is not a Flux Importer template file', [1, 2]],
            ['invalid_file', 400, 'The file\'s format is not "fluximporter.template"', ['format' => 'x'] + $file],
            [
                'unsupported_file_version',
                400,
                'This file was written by a newer Flux Importer (file format 2, generator 0.0.0-fixture); this site '
                . 'reads file format 1',
                ['formatVersion' => 2] + $file,
            ],
            ['invalid_file', 400, 'formatVersion must be the integer 1', ['formatVersion' => '1'] + $file],
            ['invalid_file', 400, 'The file has no template', array_diff_key($file, ['template' => 0])],
            [
                'invalid_file',
                400,
                'The file\'s description must be text of at most 2,000 characters',
                ['description' => str_repeat('d', 2001)] + $file,
            ],
            ['invalid_file', 400, 'The file has no name; give one with name', array_diff_key($file, ['name' => 0])],
            [
                'unsupported_template_version',
                400,
                'This template has format version 2; this version of Flux Importer reads version 1',
                ['template' => ['version' => 2]] + $file,
            ],
        ];
        foreach ($cases as [$code, $status, $message, $input]) {
            $error = self::refusal(fn () => $this->files->import($input, null));
            self::assertSame([$code, $status, $message], [$error->errorCode(), $error->status(), $error->getMessage()]);
        }
        $badName = self::refusal(fn () => $this->files->import(['name' => ' padded'] + $file, null));
        self::assertSame('invalid_file', $badName->errorCode());
        self::assertStringEndsWith('; give one with name', $badName->getMessage());
        self::assertFalse($this->files->import(['name' => ' padded'] + $file, 'Named')->needsRemap);
        self::assertFalse(
            $this->files->import(['formatVersion' => 1.0, 'name' => 'Float'] + $file, null)->needsRemap,
            '1.0 is the integer 1 in JSON',
        );
    }

    public function test_a_template_in_the_remap_state_must_be_a_template_apart_from_what_is_asked(): void
    {
        $file = self::emdashFile();
        $file['template']['rules']['mode'] = 'merge';

        $error = self::refusal(fn () => $this->files->import($file, null));

        self::assertSame('invalid_template', $error->errorCode());
        self::assertSame(400, $error->status());
        self::assertSame(['rules.mode: Invalid option: expected one of "upsert"|"create"|"update"'], $error->data()['problems']);
    }

    public function test_saving_checks_the_stored_template_again(): void
    {
        $row = $this->templates->create('Big', '', self::big());
        self::assertIsArray($row);

        $error = self::refusal(fn () => $this->files->save((string) $row['id'], 1, ['description' => 'Now described']));

        self::assertSame('template_too_large', $error->errorCode());
        self::assertSame(413, $error->status());
        $given = self::refusal(fn () => $this->files->save((string) $row['id'], 1, ['template' => self::big()]));
        self::assertSame('template_too_large', $given->errorCode());
        self::assertSame(1, $this->templates->find((string) $row['id'])['revision'] ?? null);
    }

    public function test_save_refuses_template_and_remap_together_and_a_taken_name(): void
    {
        $id = $this->files->import(self::wordpressFile(), null)->id;
        $this->files->import(self::wordpressFile(), 'Other');

        $both = self::refusal(fn () => $this->files->save($id, 1, ['template' => [], 'remap' => self::answers()]));
        self::assertSame('validation_error', $both->errorCode());
        self::assertSame('name_taken', self::refusal(fn () => $this->files->save($id, 1, ['name' => 'Other']))->errorCode());
        self::assertSame('invalid_name', self::refusal(fn () => $this->files->save($id, 1, ['name' => '']))->errorCode());
        self::assertSame(
            'invalid_description',
            self::refusal(fn () => $this->files->save($id, 1, ['description' => str_repeat('d', 2001)]))->errorCode(),
        );
        self::assertSame(
            'template_not_found',
            self::refusal(fn () => $this->files->save('nope', 1, ['name' => 'X']))->errorCode(),
        );
    }

    public function test_save_warns_about_schedules_on_another_revision(): void
    {
        $id = $this->files->import(self::wordpressFile(), null)->id;
        $schedule = $this->schedule($id, 1);

        $saved = $this->files->save($id, 1, ['description' => 'Changed']);

        self::assertSame(2, $saved['template']['revision']);
        self::assertContains(
            'Schedule Nightly (' . $schedule . ') runs revision 1; update it to run this revision',
            $saved['check']['warnings'],
        );
    }

    public function test_delete_refuses_a_template_a_schedule_uses(): void
    {
        $id = $this->files->import(self::wordpressFile(), null)->id;
        $schedule = $this->schedule($id, 1);

        $error = self::refusal(fn () => $this->files->delete($id, 1));

        self::assertSame('template_in_use', $error->errorCode());
        self::assertSame(409, $error->status());
        self::assertSame(['scheduleIds' => [$schedule]], $error->data());
        self::assertSame(
            'Template Books from WordPress is used by schedule(s) Nightly; delete or change them first',
            $error->getMessage(),
        );
        self::assertNotNull($this->templates->find($id));
    }

    public function test_saving_a_filter_clears_the_filter_rewrite_note(): void
    {
        $file = self::wordpressFile();
        $row = $this->templates->create('Migrated', '', $file['template'], null, [
            'importer'            => 'imp',
            'notes'               => [],
            'filterRewriteNeeded' => true,
        ]);
        self::assertIsArray($row);
        $template = $file['template'];
        $template['source']['filter'] = "price > 0";

        $saved = $this->files->save((string) $row['id'], 1, ['template' => $template]);

        self::assertFalse($saved['template']['migration_notes']['filterRewriteNeeded']);
        self::assertSame('imp', $saved['template']['migration_notes']['importer']);
    }

    public function test_removing_the_filter_clears_the_filter_rewrite_note(): void
    {
        $template = self::wordpressFile()['template'];
        $template['source']['filter'] = 'price > 0';
        $row = $this->templates->create('Migrated', '', $template, null, [
            'importer'            => 'imp',
            'notes'               => [],
            'filterRewriteNeeded' => true,
        ]);
        self::assertIsArray($row);

        // A save that keeps the stored filter keeps the note: the rules are not rewritten yet.
        $kept = $this->files->save((string) $row['id'], 1, ['template' => $template]);
        self::assertTrue($kept['template']['migration_notes']['filterRewriteNeeded']);

        unset($template['source']['filter']);
        $saved = $this->files->save((string) $row['id'], 2, ['template' => $template]);

        self::assertFalse($saved['template']['migration_notes']['filterRewriteNeeded']);
    }

    public function test_a_whole_template_ends_the_remap_state_only_with_wordpress_targets(): void
    {
        $result = $this->files->import(self::emdashFile(), null);
        $stored = $this->templates->find($result->id);
        self::assertIsArray($stored);

        // The stored body sent back whole validates (a target is optional) but still has no target.
        $same = $this->files->save($result->id, 1, ['template' => $stored['template']]);
        self::assertTrue($same['template']['needs_remap']);
        self::assertSame($result->needs, $this->files->needsOf($same['template']));
        self::assertSame(
            ['target', 'fields.title', 'fields.excerpt', 'fields.reading_minutes', 'fields.featured', 'fields.content'],
            array_map(static fn (string $p): string => explode(':', $p)[0], $same['check']['problems']),
        );

        // WordPress field keys on a post type this site lacks still wait for a target.
        $answered = $this->files->import(self::emdashFile(), 'Answered', self::answers());
        $whole = $this->templates->find($answered->id)['template'] ?? null;
        self::assertIsArray($whole);
        $elsewhere = $whole;
        $elsewhere['target'] = ['entity' => 'post', 'postType' => 'book'];
        $half = $this->files->save($result->id, 2, ['template' => $elsewhere]);
        self::assertTrue($half['template']['needs_remap']);
        self::assertTrue($this->files->needsOf($half['template'])['target'] ?? false);

        $done = $this->files->save($result->id, 3, ['template' => $whole]);
        self::assertFalse($done['template']['needs_remap']);
        self::assertNull($this->files->needsOf($done['template']));
    }

    public function test_bylines_and_translation_of_survive_an_emdash_import(): void
    {
        $file = self::emdashFile();
        $bylines = ['from' => 'authors', 'match' => 'name'];
        $translation = ['from' => 'source_id', 'locale' => 'fr'];
        $file['template']['bylines'] = $bylines;
        $file['template']['translationOf'] = $translation;

        $waiting = $this->files->import($file, 'Waiting');
        self::assertTrue($waiting->needsRemap);
        $row = $this->templates->find($waiting->id);
        self::assertSame($bylines, $row['template']['bylines'] ?? null);
        self::assertSame($translation, $row['template']['translationOf'] ?? null);

        $saved = $this->files->save($waiting->id, 1, ['remap' => self::answers()]);
        self::assertFalse($saved['template']['needs_remap']);
        self::assertSame($bylines, $saved['template']['template']['bylines'] ?? null);
        self::assertSame($translation, $saved['template']['template']['translationOf'] ?? null);

        $answered = $this->files->import($file, 'Answered', self::answers());
        $template = $this->templates->find($answered->id)['template'] ?? [];
        self::assertSame($bylines, $template['bylines'] ?? null);
        self::assertSame($translation, $template['translationOf'] ?? null);
    }

    private function schedule(string $templateId, int $revision): string
    {
        $row = $this->schedules->create([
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

    private static function refusal(callable $call): TemplateError
    {
        try {
            $call();
        } catch (TemplateError $e) {
            return $e;
        }
        self::fail('Expected a TemplateError');
    }

    /**
     * The shared EmDash file, decoded as the routes decode it.
     *
     * @return array<string, mixed>
     */
    public static function emdashFile(): array
    {
        $json = (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/shared/templates/emdash-posts-csv.json');
        $file = JsonValue::decodeTemplate($json);
        self::assertIsArray($file);

        return $file;
    }

    /**
     * The re-map answers that give the EmDash posts template WordPress targets.
     *
     * @return array<string, mixed>
     */
    public static function answers(): array
    {
        return [
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'fields' => [
                'title'           => 'post_title',
                'excerpt'         => 'post_excerpt',
                'reading_minutes' => 'meta:reading_minutes',
                'featured'        => 'meta:featured',
                'content'         => 'post_content',
            ],
            'taxonomies' => ['tag' => 'post_tag'],
        ];
    }

    /**
     * A file this plugin wrote: a target and WordPress field targets.
     *
     * @return array<string, mixed>
     */
    private static function wordpressFile(): array
    {
        return [
            'format'        => 'fluximporter.template',
            'formatVersion' => 1,
            'exportedAt'    => self::NOW,
            'generator'     => ['plugin' => 'flux-importer', 'version' => '0.0.0-fixture'],
            'name'          => 'Books from WordPress',
            'template'      => [
                'version' => 1,
                'source'  => ['format' => 'csv'],
                'target'  => ['entity' => 'post', 'postType' => 'book'],
                'key'     => ['from' => 'isbn'],
                'fields'  => [
                    'post_title' => ['type' => 'text', 'from' => 'title'],
                    'meta:price' => ['type' => 'number', 'from' => 'price'],
                ],
                'rules'   => ['mode' => 'upsert', 'updateFields' => ['meta:price']],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function big(): array
    {
        $template = self::wordpressFile()['template'];
        for ($i = 0; $i < 70; ++$i) {
            $template['fields']['meta:f' . $i] = ['type' => 'text', 'expr' => "'" . str_repeat('a', 4000) . "'"];
        }

        return $template;
    }

    private static function site(): SiteInterface
    {
        return new class implements SiteInterface {
            public function postTypeExists(string $postType): bool
            {
                return in_array($postType, ['post', 'page'], true);
            }

            public function taxonomyExists(string $taxonomy): bool
            {
                return in_array($taxonomy, ['category', 'post_tag'], true);
            }

            public function taxonomiesOf(string $postType): array
            {
                return 'post' === $postType ? ['category', 'post_tag'] : [];
            }

            public function isHierarchical(string $taxonomy): bool
            {
                return 'category' === $taxonomy;
            }

            public function acfActive(): bool
            {
                return false;
            }

            public function supportsThumbnails(string $postType): bool
            {
                return true;
            }

            public function layout(string $pattern): ?array
            {
                return null;
            }

            public function timezone(): string
            {
                return 'Europe/Bucharest';
            }

            public function isCapabilityMeta(string $key): bool
            {
                return \FluxImporter\Template\FieldTarget::isCapabilityKey($key, 'wp_');
            }
        };
    }
}
