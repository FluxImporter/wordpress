<?php

declare(strict_types=1);

namespace FluxImporter\Storage\Database;

final class Migrator
{
    public const OPTION_NAME = 'flux_importer_db_version';

    public function __construct(private readonly int $currentVersion)
    {
    }

    public function run(): void
    {
        $stored = (int) get_option(self::OPTION_NAME, 0);
        if ($stored >= $this->currentVersion) {
            return;
        }

        if (! function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        /** @var \wpdb $wpdb */
        global $wpdb;
        $prefix = $wpdb->prefix;
        $charsetCollate = $wpdb->get_charset_collate();

        $importers = "CREATE TABLE {$prefix}fluximporter_importers (
            id varchar(36) NOT NULL,
            name varchar(255) NOT NULL,
            description text,
            source_type varchar(50) NOT NULL,
            source_config longtext,
            field_mapping longtext,
            post_type varchar(50) DEFAULT 'post',
            entity_type varchar(20) NOT NULL DEFAULT 'post',
            unique_field varchar(255) DEFAULT NULL,
            status varchar(20) DEFAULT 'draft',
            settings longtext,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_status (status),
            KEY idx_created (created_at)
        ) {$charsetCollate};";

        $logs = "CREATE TABLE {$prefix}fluximporter_logs (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            importer_id varchar(36) NOT NULL,
            status varchar(20) DEFAULT 'pending',
            total_records int DEFAULT 0,
            total_chunks int DEFAULT 0,
            stats longtext,
            started_at datetime,
            completed_at datetime,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_importer (importer_id),
            KEY idx_status (status)
        ) {$charsetCollate};";

        $files = "CREATE TABLE {$prefix}fluximporter_files (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            filename varchar(255) NOT NULL,
            path text NOT NULL,
            type varchar(100) NOT NULL,
            size bigint(20) NOT NULL,
            uploaded_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_uploaded (uploaded_at)
        ) {$charsetCollate};";

        dbDelta([$importers, $logs, $files]);

        update_option(self::OPTION_NAME, $this->currentVersion);
    }
}
