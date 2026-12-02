<?php

declare(strict_types=1);

/**
 * Plugin Name: FluxImporter e2e feed
 * Description: Browser-walk only — serves a small CSV feed a walk's schedule fetches from the site itself, and runs
 * the scheduler's tick on request.
 */

// Copied into wp-content/mu-plugins/ for the browser walk only; never shipped with the plugin.
// `/?flux_e2e_feed=<prefix>` answers `sku,name` rows `<prefix>-<n>,Feed walk <n>` for the keys last set
// with `/?flux_e2e_feed_set=<prefix>&keys=1,2,3` (by a signed-in administrator), and the header alone
// for none (an empty feed); the feed's address stays the same, as a schedule's source must. It answers
// before WordPress routes the request, so the site's own address inside its container
// (http://localhost on wp-env) serves it.
// `/?flux_e2e_tick=1`, from a signed-in administrator, runs the scheduler's tick in that request, so
// the walk need not wait for WP-Cron (whose loopback a container cannot always make).

add_action(
    'muplugins_loaded',
    static function (): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        if ( ! isset( $_GET['flux_e2e_feed'] ) ) {
            return;
        }
        $prefix = preg_replace( '/[^A-Za-z0-9-]/', '', (string) wp_unslash( $_GET['flux_e2e_feed'] ) );
        // phpcs:enable
        $keys = array_filter( explode( ',', (string) get_option( 'flux_e2e_feed_' . $prefix, '' ) ), 'ctype_digit' );
        $csv = "sku,name\n";
        foreach ( $keys as $n ) {
            $csv .= sprintf( "%s-%d,Feed walk %d\n", $prefix, (int) $n, (int) $n );
        }
        header( 'Content-Type: text/csv' );
        header( 'Content-Length: ' . strlen( $csv ) );
        echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }
);

add_action(
    'init',
    static function (): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        if ( isset( $_GET['flux_e2e_feed_set'] ) ) {
            $prefix = preg_replace( '/[^A-Za-z0-9-]/', '', (string) wp_unslash( $_GET['flux_e2e_feed_set'] ) );
            $keys   = preg_replace( '/[^0-9,]/', '', (string) wp_unslash( $_GET['keys'] ?? '' ) );
            if ( '' === $keys && isset( $_GET['delete'] ) ) {
                delete_option( 'flux_e2e_feed_' . $prefix );
            } else {
                update_option( 'flux_e2e_feed_' . $prefix, $keys, false );
            }
            header( 'Content-Type: text/plain' );
            echo 'set';
            exit;
        }
        if ( ! isset( $_GET['flux_e2e_tick'] ) ) {
            return;
        }
        // phpcs:enable
        do_action( 'flux_importer_tick', 'now' );
        header( 'Content-Type: text/plain' );
        echo 'ticked';
        exit;
    },
    999
);
