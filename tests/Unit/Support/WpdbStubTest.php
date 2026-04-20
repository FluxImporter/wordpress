<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

final class WpdbStubTest extends TestCase
{
    /** @var \wpdb */
    private $wpdb;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->wpdb = $wpdb;
    }

    public function test_insert_assigns_insert_id_and_stores_row(): void
    {
        $this->wpdb->insert('wp_things', ['name' => 'first'], ['%s']);
        self::assertSame(1, $this->wpdb->insert_id);

        $this->wpdb->insert('wp_things', ['name' => 'second'], ['%s']);
        self::assertSame(2, $this->wpdb->insert_id);
    }

    public function test_get_row_matches_string_column(): void
    {
        $this->wpdb->insert('wp_things', ['id' => 'abc', 'name' => 'x'], ['%s', '%s']);
        $row = $this->wpdb->get_row("SELECT * FROM wp_things WHERE id = 'abc'", ARRAY_A);
        self::assertSame(['id' => 'abc', 'name' => 'x'], $row);
    }

    public function test_get_row_returns_null_when_missing(): void
    {
        self::assertNull($this->wpdb->get_row("SELECT * FROM wp_things WHERE id = 'nope'", ARRAY_A));
    }

    public function test_get_results_returns_all_rows_for_select_star(): void
    {
        $this->wpdb->insert('wp_things', ['id' => '1', 'name' => 'a'], ['%s', '%s']);
        $this->wpdb->insert('wp_things', ['id' => '2', 'name' => 'b'], ['%s', '%s']);
        $rows = $this->wpdb->get_results('SELECT * FROM wp_things', ARRAY_A);
        self::assertCount(2, $rows);
        self::assertSame('a', $rows[0]['name']);
    }

    public function test_get_var_returns_scalar_first_column_first_row(): void
    {
        $this->wpdb->insert('wp_things', ['id' => '7', 'name' => 'only'], ['%s', '%s']);
        self::assertSame('7', $this->wpdb->get_var("SELECT id FROM wp_things WHERE name = 'only'"));
    }

    public function test_update_replaces_matching_rows(): void
    {
        $this->wpdb->insert('wp_things', ['id' => '9', 'name' => 'old'], ['%s', '%s']);
        $affected = $this->wpdb->update('wp_things', ['name' => 'new'], ['id' => '9'], ['%s'], ['%s']);
        self::assertSame(1, $affected);
        $row = $this->wpdb->get_row("SELECT * FROM wp_things WHERE id = '9'", ARRAY_A);
        self::assertSame('new', $row['name']);
    }

    public function test_delete_removes_matching_rows(): void
    {
        $this->wpdb->insert('wp_things', ['id' => '5', 'name' => 'gone'], ['%s', '%s']);
        $affected = $this->wpdb->delete('wp_things', ['id' => '5'], ['%s']);
        self::assertSame(1, $affected);
        self::assertNull($this->wpdb->get_row("SELECT * FROM wp_things WHERE id = '5'", ARRAY_A));
    }

    public function test_prepare_renders_placeholders(): void
    {
        $sql = $this->wpdb->prepare("SELECT * FROM wp_things WHERE id = %s AND n = %d", 'x', 3);
        self::assertSame("SELECT * FROM wp_things WHERE id = 'x' AND n = 3", $sql);
    }

    public function test_insert_with_string_id_returns_zero_insert_id_and_keeps_int_counter(): void
    {
        $this->wpdb->insert('wp_things', ['id' => 'uuid-1', 'name' => 'a'], ['%s', '%s']);
        self::assertSame(0, $this->wpdb->insert_id);

        // Int counter should be untouched by a string-id row.
        $this->wpdb->insert('wp_things', ['name' => 'b'], ['%s']);
        self::assertSame(1, $this->wpdb->insert_id);
    }
}
