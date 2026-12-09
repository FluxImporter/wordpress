<?php

declare(strict_types=1);

/**
 * Plugin Name: FluxImporter e2e feed
 * Description: Browser-walk only — serves a small CSV feed a walk's schedule fetches from the site itself, images a
 * walk's import downloads, and runs the scheduler's tick on request.
 */

// Copied into wp-content/mu-plugins/ for the browser walk only; never shipped with the plugin.
// `/?flux_e2e_feed=<prefix>` answers `sku,name` rows `<prefix>-<n>,Feed walk <n>` for the keys last set
// with `/?flux_e2e_feed_set=<prefix>&keys=1,2,3` (by a signed-in administrator), and the header alone
// for none (an empty feed); the feed's address stays the same, as a schedule's source must. `&sep=semicolon`
// answers the same rows with semicolons; after `/?flux_e2e_feed_set=<prefix>&fail=1` it answers 404, a feed that can't be
// fetched. It answers
// before WordPress routes the request, so the site's own address inside its container
// (http://localhost on wp-env) serves it.
// `/flux-e2e-images/<name>-<colour>.png` (red, blue or green) answers a 480 x 320 PNG in that colour, for the
// walk's media import (parity slice 9); it too answers before WordPress routes the request.
// `/flux-e2e-pages/<prefix>.json?page=N` (WordPress Task 28) answers page N of the same keys as JSON, two records a
// page: `{"items": [{"sku": "<prefix>-<n>", "name": "Paged walk <n>"}, ...], "page": N}`, and no items past the last.
// `/?flux_e2e_tick=1`, from a signed-in administrator, runs the scheduler's tick in that request, so
// the walk need not wait for WP-Cron (whose loopback a container cannot always make).
// `/?flux_e2e_keyed=<prefix>` (Task 24c) answers `sku,name,category` with one row, `<prefix>-1,Keyed walk <prefix>,
// E2E Keyed <prefix>`, only when the request sends the header `X-Flux-E2e-Key` with the value last set with
// `/?flux_e2e_feed_set=<prefix>&key=<value>`; otherwise 401. A source's header credential is what sends it.

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// A test double: it does nothing on a site whose environment type is production (Task 24 fix round 1).
if ( 'production' === wp_get_environment_type() ) {
    return;
}

add_action(
    'muplugins_loaded',
    static function (): void {
        $uri = (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( 1 !== preg_match( '#^/flux-e2e-images/[a-z0-9-]*?(red|blue|green)\.png(?:\?|$)#', $uri, $m ) ) {
            return;
        }
        $colours = [ 'red' => [ 200, 60, 50 ], 'blue' => [ 40, 90, 200 ], 'green' => [ 40, 150, 80 ] ];
        [ $r, $g, $b ] = $colours[ $m[1] ];
        $width = 480;
        $height = 320;
        $raw = '';
        for ( $y = 0; $y < $height; $y++ ) {
            $raw .= "\0";
            for ( $x = 0; $x < $width; $x++ ) {
                // A lighter diagonal band, so the picture is not one flat colour.
                $light = abs( $x - intdiv( $y * 3, 2 ) ) % 160 < 40 ? 50 : 0;
                $raw .= chr( min( 255, $r + $light ) ) . chr( min( 255, $g + $light ) ) . chr( min( 255, $b + $light ) );
            }
        }
        $chunk = static fn ( string $type, string $data ): string =>
            pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
        $png = "\x89PNG\r\n\x1a\n"
            . $chunk( 'IHDR', pack( 'NNCCCCC', $width, $height, 8, 2, 0, 0, 0 ) )
            . $chunk( 'IDAT', (string) gzcompress( $raw, 9 ) )
            . $chunk( 'IEND', '' );
        header( 'Content-Type: image/png' );
        header( 'Content-Length: ' . strlen( $png ) );
        echo $png; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    },
    0
);

add_action(
    'muplugins_loaded',
    static function (): void {
        $uri = (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( 1 !== preg_match( '#^/flux-e2e-pages/([A-Za-z0-9-]+)\.json(?:\?|$)#', $uri, $m ) ) {
            return;
        }
        $page  = max( 1, (int) ( $_GET['page'] ?? 1 ) ); // phpcs:ignore WordPress.Security
        $keys  = array_values( array_filter( explode( ',', (string) get_option( 'flux_e2e_feed_' . $m[1], '' ) ), 'ctype_digit' ) );
        $items = array_map(
            static fn ( string $n ): array => [ 'sku' => $m[1] . '-' . $n, 'name' => 'Paged walk ' . $n ],
            array_slice( $keys, ( $page - 1 ) * 2, 2 )
        );
        $json = (string) wp_json_encode( [ 'items' => $items, 'page' => $page ] );
        header( 'Content-Type: application/json' );
        header( 'Content-Length: ' . strlen( $json ) );
        echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    },
    0
);

add_action(
    'muplugins_loaded',
    static function (): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        if ( ! isset( $_GET['flux_e2e_feed'] ) ) {
            return;
        }
        $prefix = preg_replace( '/[^A-Za-z0-9-]/', '', (string) wp_unslash( $_GET['flux_e2e_feed'] ) );
        // phpcs:enable
        $sep  = 'semicolon' === ( $_GET['sep'] ?? '' ) ? ';' : ','; // phpcs:ignore WordPress.Security
        if ( 'fail' === get_option( 'flux_e2e_feed_' . $prefix, '' ) ) {
            http_response_code( 404 );
            header( 'Content-Type: text/plain' );
            echo 'gone';
            exit;
        }
        $keys = array_filter( explode( ',', (string) get_option( 'flux_e2e_feed_' . $prefix, '' ) ), 'ctype_digit' );
        $csv = "sku{$sep}name\n";
        foreach ( $keys as $n ) {
            $csv .= sprintf( "%s-%d%sFeed walk %d\n", $prefix, (int) $n, $sep, (int) $n );
        }
        header( 'Content-Type: text/csv' );
        header( 'Content-Length: ' . strlen( $csv ) );
        echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }
);

add_action(
    'muplugins_loaded',
    static function (): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        if ( ! isset( $_GET['flux_e2e_keyed'] ) ) {
            return;
        }
        $prefix = preg_replace( '/[^A-Za-z0-9-]/', '', (string) wp_unslash( $_GET['flux_e2e_keyed'] ) );
        // phpcs:enable
        $expected = (string) get_option( 'flux_e2e_key_' . $prefix, '' );
        $sent     = (string) wp_unslash( $_SERVER['HTTP_X_FLUX_E2E_KEY'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( '' === $expected || ! hash_equals( $expected, $sent ) ) {
            http_response_code( 401 );
            header( 'Content-Type: text/plain' );
            echo 'key needed';
            exit;
        }
        $csv = "sku,name,category\n{$prefix}-1,Keyed walk {$prefix},E2E Keyed {$prefix}\n";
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
            if ( isset( $_GET['key'] ) ) {
                $key = preg_replace( '/[^A-Za-z0-9-]/', '', (string) wp_unslash( $_GET['key'] ) );
                update_option( 'flux_e2e_key_' . $prefix, $key, false );
            } elseif ( isset( $_GET['fail'] ) ) {
                update_option( 'flux_e2e_feed_' . $prefix, 'fail', false );
            } elseif ( '' === $keys && isset( $_GET['delete'] ) ) {
                delete_option( 'flux_e2e_feed_' . $prefix );
                delete_option( 'flux_e2e_key_' . $prefix );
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
