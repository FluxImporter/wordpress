<?php

declare(strict_types=1);

/**
 * Plugin Name: FluxImporter e2e classic editor
 * Description: Browser-walk only: `&flux_e2e_classic=1` on a post's edit screen opens it in the classic editor.
 */

// Copied into wp-content/mu-plugins/ for the browser walk only; never shipped with the plugin. The walk checks the
// import meta box (WordPress Task 31) in both editors without installing the Classic Editor plugin.

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// A test double: it does nothing on a site whose environment type is production (Task 24 fix round 1).
if ( 'production' === wp_get_environment_type() ) {
    return;
}

add_filter(
    'use_block_editor_for_post',
    static function ( bool $use ): bool {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only switch for the walk.
        return isset( $_GET['flux_e2e_classic'] ) ? false : $use;
    },
    100
);
