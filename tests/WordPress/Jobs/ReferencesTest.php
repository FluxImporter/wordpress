<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\RecordRow;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * The `reference` mapping type (parity slice 11, spec D1-D6, D8): posts of the template's own post type, found by ID,
 * slug or import key, written as one ID into `post_parent` and as a list of IDs into meta; and `post_parent` from text.
 */
final class ReferencesTest extends TestCase
{
    use JobFixtures;

    private const HEADER = "sku,name,slug,parent,related,ids\n";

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

    public function test_reference_by_key_slug_id(): void
    {
        $templateId = $this->saveTemplate('Pages', self::pages());
        $first = $this->import($templateId, $this->upload(self::HEADER . "R1,Root,root-page,,,\nR2,Other,other-page,,,\n"));
        self::assertSame(2, $first['counters']['created'], (string) wp_json_encode(self::rows((int) $first['id'])));
        $root = self::postFor('R1')->ID;
        $other = self::postFor('R2')->ID;

        $csv = self::HEADER . "C1,Child,child-page,R1,other-page,{$root}|{$other}\n";
        $job = $this->import($templateId, $this->upload($csv));

        self::assertSame(1, $job['counters']['created'], (string) wp_json_encode(self::rows((int) $job['id'])));
        $child = self::postFor('C1');
        self::assertSame($root, $child->post_parent, 'post_parent by import key');
        self::assertSame([$other], get_post_meta($child->ID, 'related', true), 'meta by slug, as a list of IDs');
        self::assertSame([$root, $other], get_post_meta($child->ID, 'ids', true), 'meta by ID, in the source order');

        $again = $this->import($templateId, $this->upload($csv));
        self::assertSame(1, $again['counters']['unchanged'], 'a second run of the same feed changes nothing');
    }

    public function test_misses_and_limits_fail_the_record(): void
    {
        $templateId = $this->saveTemplate('Pages', self::pages());
        $this->import($templateId, $this->upload(self::HEADER . "R1,Root,root-page,,,\nR2,Other,other-page,,,\n"));
        $csv = self::HEADER
            . "M1,Missing key,m1,NOPE,,\n"
            . "M2,Missing slug,m2,,no-such-page,\n"
            . "M3,Not an ID,m3,,,abc\n"
            . "M4,Two parents,m4,\"R1,R2\",,\n"
            . "M5,Long key,m5," . str_repeat('k', 257) . ",,\n";

        $job = $this->import($templateId, $this->upload($csv));

        self::assertSame(5, $job['counters']['failed']);
        $errors = array_map(static fn (RecordRow $r): array => $r->errors[0] ?? [], self::rows((int) $job['id']));
        self::assertSame(
            [
                ['post_parent', 'reference_not_found'],
                ['meta:related', 'reference_not_found'],
                ['meta:ids', 'reference_not_found'],
                ['post_parent', 'too_many_items'],
                ['post_parent', 'too_long'],
            ],
            array_map(static fn (array $e): array => [$e['field'] ?? null, $e['code'] ?? null], $errors),
        );
        self::assertSame('No post of type "page" was imported with the key "NOPE"', $errors[0]['message']);
        self::assertSame('No post of type "page" has the slug "no-such-page"', $errors[1]['message']);
        self::assertSame('No post of type "page" has the ID "abc"', $errors[2]['message']);
        self::assertSame('2 items; at most 1 is allowed', $errors[3]['message']);
        self::assertSame([], self::postsFor('M1'), 'a failed record writes nothing');
    }

    public function test_only_posts_of_the_template_type_are_found(): void
    {
        $post = (int) wp_insert_post(['post_type' => 'post', 'post_title' => 'A post', 'post_name' => 'a-post', 'post_status' => 'publish']);
        $trashed = (int) wp_insert_post(['post_type' => 'page', 'post_title' => 'Gone', 'post_name' => 'gone', 'post_status' => 'trash']);
        $templateId = $this->saveTemplate('Pages', self::pages());

        $job = $this->import($templateId, $this->upload(self::HEADER . "T1,One,t1,,a-post,\nT2,Two,t2,,,{$post}\nT3,Three,t3,,,{$trashed}\n"));

        self::assertSame(3, $job['counters']['failed']);
        self::assertSame(
            ['reference_not_found', 'reference_not_found', 'reference_not_found'],
            array_map(static fn (RecordRow $r): ?string => $r->errors[0]['code'] ?? null, self::rows((int) $job['id'])),
        );
    }

    public function test_ambiguous_slug_and_key(): void
    {
        $a = (int) wp_insert_post(['post_type' => 'page', 'post_title' => 'A', 'post_status' => 'publish']);
        $b = (int) wp_insert_post(['post_type' => 'page', 'post_title' => 'B', 'post_status' => 'publish']);
        foreach ([$a, $b] as $parent) {
            $child = (int) wp_insert_post([
                'post_type' => 'page',
                'post_title' => 'Shared',
                'post_name' => 'shared',
                'post_parent' => $parent,
                'post_status' => 'publish',
            ]);
            update_post_meta($child, Migrator::META_KEY, 'TWICE');
        }
        $templateId = $this->saveTemplate('Pages', self::pages());

        $job = $this->import($templateId, $this->upload(self::HEADER . "D1,Slug,d1,,shared,\nD2,Key,d2,TWICE,,\n"));

        $rows = self::rows((int) $job['id']);
        self::assertSame(['ambiguous_reference', 'ambiguous_source_id'], [$rows[0]->errors[0]['code'] ?? null, $rows[1]->errors[0]['code'] ?? null]);
        self::assertSame('More than one post of type "page" has the slug "shared"', $rows[0]->errors[0]['message']);
        self::assertSame('More than one post of type "page" has the key "TWICE"', $rows[1]->errors[0]['message']);
    }

    public function test_a_key_is_matched_as_written(): void
    {
        $upper = (int) wp_insert_post(['post_type' => 'page', 'post_title' => 'Upper', 'post_status' => 'publish']);
        update_post_meta($upper, Migrator::META_KEY, 'CASE');
        $accent = (int) wp_insert_post(['post_type' => 'page', 'post_title' => 'Accent', 'post_status' => 'publish']);
        update_post_meta($accent, Migrator::META_KEY, 'cäse');
        $templateId = $this->saveTemplate('Pages', self::pages());

        $job = $this->import($templateId, $this->upload(self::HEADER . "E1,Exact,e1,CASE,,\nE2,Lower,e2,case,,\n"));

        self::assertSame($upper, self::postFor('E1')->post_parent, 'not ambiguous with the accented key');
        self::assertSame(['reference_not_found'], array_column(self::rows((int) $job['id'])[1]->errors, 'code'));
    }

    public function test_dry_run_counts_a_key_an_earlier_record_would_create(): void
    {
        $templateId = $this->saveTemplate('Pages', self::pages());
        $csv = self::HEADER . "P1,Parent,p1,,,\nK1,Kid,k1,P1,,\nK2,Early,k2,K3,,\nK3,Late,k3,,,\n";

        $dry = $this->dryRun($templateId, $this->upload($csv));

        $rows = self::rows((int) $dry['id']);
        self::assertSame([RecordRow::PLANNED, 'create'], [$rows[1]->status, $rows[1]->action]);
        $parent = array_values(array_filter($rows[1]->changes, static fn (array $c): bool => 'post_parent' === $c['field']));
        self::assertSame('P1 (new post)', $parent[0]['after'] ?? null);
        self::assertSame(['reference_not_found'], array_column($rows[2]->errors, 'code'), 'a later record is not foreseen');

        $started = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
        $real = $this->drive((int) $started->get_data()['id']);
        self::assertSame([3, 1], [$real['counters']['created'], $real['counters']['failed']]);
        self::assertSame(self::postFor('P1')->ID, self::postFor('K1')->post_parent);
    }

    public function test_post_parent_from_text_is_a_post_id_of_the_type(): void
    {
        $page = (int) wp_insert_post(['post_type' => 'page', 'post_title' => 'Page', 'post_status' => 'publish']);
        $post = (int) wp_insert_post(['post_type' => 'post', 'post_title' => 'Post', 'post_status' => 'publish']);
        $template = self::pages();
        $template['fields']['post_parent'] = ['type' => 'text', 'from' => 'parent'];

        $job = $this->import(
            $this->saveTemplate('Pages', $template),
            $this->upload(self::HEADER . "X1,By ID,x1,{$page},,\nX2,Top,x2,0,,\nX3,Post,x3,{$post},,\nX4,Word,x4,root,,\n"),
        );

        self::assertSame([2, 2], [$job['counters']['created'], $job['counters']['failed']]);
        self::assertSame($page, self::postFor('X1')->post_parent);
        self::assertSame(0, self::postFor('X2')->post_parent);
        $rows = self::rows((int) $job['id']);
        self::assertSame(['parent_not_found', 'parent_not_found'], [$rows[2]->errors[0]['code'] ?? null, $rows[3]->errors[0]['code'] ?? null]);
        self::assertSame('No post of type "page" has the ID "' . $post . '"', $rows[2]->errors[0]['message']);
    }

    public function test_a_parent_loop_fails_the_record_in_the_dry_run_and_the_real_run(): void
    {
        $templateId = $this->saveTemplate('Pages', self::pages());
        $this->import($templateId, $this->upload(self::HEADER . "LA,A,la,,,\nLB,B,lb,LA,,\n"));
        $a = self::postFor('LA')->ID;
        $b = self::postFor('LB')->ID;
        self::assertSame($a, self::postFor('LB')->post_parent);

        $self = $this->dryRun($templateId, $this->upload(self::HEADER . "LA,A,la,LA,,\n"));
        $cycle = $this->import($templateId, $this->upload(self::HEADER . "LA,A,la,LB,,\n"));

        $selfRow = self::rows((int) $self['id'])[0];
        self::assertSame([RecordRow::FAILED, 'post_parent', 'parent_loop'], [$selfRow->status, $selfRow->errors[0]['field'] ?? null, $selfRow->errors[0]['code'] ?? null]);
        self::assertSame('The post ' . $a . ' can\'t be its own parent', $selfRow->errors[0]['message']);
        $dry = self::rows((int) $cycle['dryRunOf'])[0];
        $real = self::rows((int) $cycle['id'])[0];
        self::assertSame(['parent_loop', 'parent_loop'], [$dry->errors[0]['code'] ?? null, $real->errors[0]['code'] ?? null], 'dry run and real run agree');
        self::assertSame('The parent ' . $b . ' is below the post ' . $a . ', so it would make a loop', $real->errors[0]['message']);
        self::assertSame(0, self::postFor('LA')->post_parent, 'nothing is written');

        $text = self::pages();
        $text['fields']['post_parent'] = ['type' => 'number', 'from' => 'parent'];
        $byId = $this->import($this->saveTemplate('Pages by ID', $text), $this->upload(self::HEADER . "LA,A,la,{$a},,\n"));
        self::assertSame('parent_loop', self::rows((int) $byId['id'])[0]->errors[0]['code'] ?? null, 'by ID too');
    }

    public function test_the_dry_run_reads_the_parents_earlier_records_plan_as_the_real_run_writes_them(): void
    {
        $templateId = $this->saveTemplate('Pages', self::pages());
        $this->import($templateId, $this->upload(self::HEADER . "IZ,Z,iz,,,\nIY,Y,iy,IZ,,\nIA,A,ia,,,\nIB,B,ib,,,\n"));
        $z = self::postFor('IZ')->ID;
        $y = self::postFor('IY')->ID;
        self::assertSame($z, self::postFor('IY')->post_parent);

        // Y moves to the top, then Z under Y: an inversion, not a loop. A goes under B, then B under A: a loop made by
        // the feed itself, which only the second record closes. Each record is its own step of the dry run.
        $feed = self::HEADER . "IY,Y,iy,,,\nIZ,Z,iz,IY,,\nIA,A,ia,IB,,\nIB,B,ib,IA,,\n";
        [$dry, $real] = $this->stepByStep($templateId, $this->upload($feed));

        $outcome = static fn (array $rows): array => array_map(
            static fn (RecordRow $r): string => $r->errors[0]['code'] ?? (string) $r->action,
            $rows,
        );
        self::assertSame(['update', 'update', 'update', 'parent_loop'], $outcome($dry), 'the dry run');
        self::assertSame(['update', 'update', 'update', 'parent_loop'], $outcome($real), 'the real run agrees');
        self::assertSame([0, $y], [self::postFor('IY')->post_parent, self::postFor('IZ')->post_parent]);
        self::assertSame(self::postFor('IB')->ID, self::postFor('IA')->post_parent);
        self::assertSame(0, self::postFor('IB')->post_parent);
    }

    /**
     * A dry run taken one record per step, then its real run to the end: the rows of each.
     *
     * @return array{0: list<RecordRow>, 1: list<RecordRow>}
     */
    private function stepByStep(string $templateId, int $fileId): array
    {
        $dry = $this->call('POST', '/jobs', ['templateId' => $templateId, 'fileId' => $fileId, 'dryRun' => true]);
        self::assertSame(201, $dry->get_status(), (string) wp_json_encode($dry->get_data()));
        $id = (int) $dry->get_data()['id'];
        $steps = 0;
        do {
            $step = self::runner()->step($id, 0.0);
        } while ($step->more && ++$steps < 20);
        self::assertSame('completed', $step->status);
        $started = $this->call('POST', '/jobs/' . $id . '/start');
        self::assertSame(201, $started->get_status(), (string) wp_json_encode($started->get_data()));
        $real = $this->drive((int) $started->get_data()['id']);

        return [self::rows($id), self::rows((int) $real['id'])];
    }

    public function test_a_reference_needs_a_post_target_and_a_field_that_holds_ids(): void
    {
        $users = [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'user'],
            'key' => ['from' => 'sku'],
            'fields' => ['meta:friends' => ['type' => 'reference', 'from' => 'friends']],
        ];
        $pages = self::pages();
        $pages['fields']['post_excerpt'] = ['type' => 'reference', 'from' => 'related'];

        foreach (['user' => $users, 'title' => $pages] as $name => $template) {
            $created = $this->call('POST', '/templates', ['name' => 'Refs ' . $name, 'template' => $template]);
            self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
            $job = $this->call('POST', '/jobs', [
                'templateId' => $created->get_data()['template']['id'],
                'fileId' => $this->upload(self::HEADER),
                'dryRun' => true,
            ]);
            self::assertSame([422, 'template_not_runnable'], [$job->get_status(), $job->get_data()['code'] ?? null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function pages(): array
    {
        return [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'post', 'postType' => 'page'],
            'key' => ['from' => 'sku'],
            'slug' => ['from' => 'slug'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'name'],
                'post_parent' => ['type' => 'reference', 'from' => 'parent', 'match' => 'key'],
                'meta:related' => ['type' => 'reference', 'from' => 'related', 'match' => 'slug'],
                'meta:ids' => ['type' => 'reference', 'from' => 'ids', 'separator' => '|'],
            ],
        ];
    }
}
