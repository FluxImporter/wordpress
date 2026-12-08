<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Tests\WordPress\TestCase;
use WP_Term;

/**
 * A term's `parent` (parity slice 11, spec D9): a term of the target taxonomy, by slug, then name, then ID.
 */
final class TermsTest extends TestCase
{
    use JobFixtures;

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

    public function test_parent_by_slug_name_id(): void
    {
        $kitchen = self::term('Kitchen', 'kitchen-things');
        $cookware = self::term('Pots & Pans', 'cookware');
        $garden = self::term('Garden', 'garden-zone');
        // A slug that looks like another term's ID wins over that ID.
        $numbered = self::term('Numbered', (string) $garden);
        $csv = "sku,name,parent\n"
            . "T1,Mugs,kitchen-things\n" // by slug
            . "T2,Woks,Pots & Pans\n" // by name
            . "T3,Seeds,garden\n" // by name, ignoring case
            . "T4,Odd,{$garden}\n" // a slug made of digits comes before the ID it looks like
            . "T5,Rakes,{$cookware}\n" // by ID
            . "T6,Top,\n"; // the top level

        $templateId = $this->saveTemplate('Categories', self::template());
        $job = $this->import($templateId, $this->upload($csv));

        self::assertSame(6, $job['counters']['created'], (string) wp_json_encode(self::rows((int) $job['id'])));
        self::assertSame(
            [$kitchen, $cookware, $garden, $numbered, $cookware, 0],
            array_map(
                static fn (string $name): int => self::termNamed($name)->parent,
                ['Mugs', 'Woks', 'Seeds', 'Odd', 'Rakes', 'Top'],
            ),
        );

        $again = $this->import($templateId, $this->upload($csv));
        self::assertSame(6, $again['counters']['unchanged'], 'a second run of the same feed changes nothing');
    }

    public function test_missing_and_ambiguous_parents_fail(): void
    {
        $a = self::term('Shelf A', 'shelf-a');
        $b = self::term('Shelf B', 'shelf-b');
        self::term('Mugs', 'mugs-a', $a);
        self::term('Mugs', 'mugs-b', $b);
        $tag = wp_insert_term('Elsewhere', 'post_tag');
        self::assertIsArray($tag);

        $job = $this->import(
            $this->saveTemplate('Categories', self::template()),
            $this->upload("sku,name,parent\nF1,Lost,nowhere\nF2,Cups,mugs\nF3,Tagged,{$tag['term_id']}\n"),
        );

        self::assertSame(3, $job['counters']['failed']);
        $rows = self::rows((int) $job['id']);
        self::assertSame(
            [['parent', 'parent_not_found'], ['parent', 'ambiguous_term'], ['parent', 'parent_not_found']],
            array_map(static fn ($r): array => [$r->errors[0]['field'] ?? null, $r->errors[0]['code'] ?? null], $rows),
        );
        self::assertSame('No category term has the slug, name or ID "nowhere"', $rows[0]->errors[0]['message']);
        self::assertSame('More than one category term is named "mugs"', $rows[1]->errors[0]['message']);
        self::assertNull(term_exists('Lost', 'category'), 'a failed record writes nothing');
    }

    public function test_a_parent_loop_fails_the_record(): void
    {
        $templateId = $this->saveTemplate('Categories', self::template());
        $this->import($templateId, $this->upload("sku,name,parent\nL1,Loop top,\nL2,Loop child,Loop top\n"));
        $top = self::termNamed('Loop top')->term_id;
        $child = self::termNamed('Loop child')->term_id;
        self::assertSame($top, self::termNamed('Loop child')->parent);

        $job = $this->import($templateId, $this->upload("sku,name,parent\nL1,Loop top,Loop child\nL2,Loop child,Loop child\n"));

        $rows = self::rows((int) $job['id']);
        self::assertSame(
            [['parent', 'parent_loop'], ['parent', 'parent_loop']],
            array_map(static fn ($r): array => [$r->errors[0]['field'] ?? null, $r->errors[0]['code'] ?? null], $rows),
        );
        self::assertSame('The parent ' . $child . ' is below the category term ' . $top . ', so it would make a loop', $rows[0]->errors[0]['message']);
        self::assertSame('The category term ' . $child . ' can\'t be its own parent', $rows[1]->errors[0]['message']);
        self::assertSame(0, self::termNamed('Loop top')->parent, 'nothing is written');
        $dry = self::rows((int) $job['dryRunOf']);
        self::assertSame(['parent_loop', 'parent_loop'], array_map(static fn ($r): ?string => $r->errors[0]['code'] ?? null, $dry), 'the dry run agrees');
    }

    public function test_the_dry_run_reads_the_parents_earlier_records_plan(): void
    {
        $templateId = $this->saveTemplate('Categories', self::template());
        $this->import($templateId, $this->upload("sku,name,parent\nTZ,Inv Z,\nTY,Inv Y,Inv Z\nTA,Inv A,\nTB,Inv B,\n"));
        $y = self::termNamed('Inv Y')->term_id;

        $feed = "sku,name,parent\nTY,Inv Y,\nTZ,Inv Z,Inv Y\nTA,Inv A,Inv B\nTB,Inv B,Inv A\n";
        $dry = $this->dryRun($templateId, $this->upload($feed));
        $started = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
        $real = $this->drive((int) $started->get_data()['id']);

        $outcome = static fn (array $rows): array => array_map(
            static fn ($r): string => $r->errors[0]['code'] ?? (string) $r->action,
            $rows,
        );
        self::assertSame(['update', 'update', 'update', 'parent_loop'], $outcome(self::rows((int) $dry['id'])));
        self::assertSame(['update', 'update', 'update', 'parent_loop'], $outcome(self::rows((int) $real['id'])));
        self::assertSame([0, $y], [self::termNamed('Inv Y')->parent, self::termNamed('Inv Z')->parent]);
        self::assertSame(self::termNamed('Inv B')->term_id, self::termNamed('Inv A')->parent);
    }

    private static function term(string $name, string $slug, int $parent = 0): int
    {
        $made = wp_insert_term($name, 'category', ['slug' => $slug, 'parent' => $parent]);
        self::assertIsArray($made, $made instanceof \WP_Error ? $made->get_error_message() : '');

        return (int) $made['term_id'];
    }

    private static function termNamed(string $name): WP_Term
    {
        $terms = get_terms(['taxonomy' => 'category', 'hide_empty' => false, 'name' => $name]);
        self::assertIsArray($terms);
        self::assertCount(1, $terms, $name);
        self::assertInstanceOf(WP_Term::class, $terms[0]);

        return $terms[0];
    }

    /**
     * @return array<string, mixed>
     */
    private static function template(): array
    {
        return [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'term', 'taxonomy' => 'category'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'name' => ['type' => 'text', 'from' => 'name'],
                'parent' => ['type' => 'text', 'from' => 'parent'],
            ],
        ];
    }
}
