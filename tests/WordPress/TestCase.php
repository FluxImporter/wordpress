<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress;

use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Base class for the real-WordPress suite: every test starts from the same state, whatever ran before it.
 *
 * Each test runs inside a database transaction that is rolled back afterwards, as WP_UnitTestCase does. The object
 * cache is flushed and the current user reset to nobody, so cached options and a user set by one test can't leak.
 *
 * MySQL commits implicitly on DDL (CREATE, ALTER, DROP TABLE), which ends the transaction. A test that creates or
 * alters tables, a migration test for instance, must drop or restore them itself in tearDown().
 */
abstract class TestCase extends PHPUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        global $wpdb;
        $wpdb->query('SET autocommit = 0');
        $wpdb->query('START TRANSACTION');

        wp_cache_flush();
        wp_set_current_user(0);
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->query('ROLLBACK');
        $wpdb->query('SET autocommit = 1');

        wp_cache_flush();
        wp_set_current_user(0);

        parent::tearDown();
    }
}
