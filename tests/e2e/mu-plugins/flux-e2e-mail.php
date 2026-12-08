<?php

declare(strict_types=1);

/**
 * Plugin Name: FluxImporter e2e mail
 * Description: Browser-walk only — keeps every wp_mail() in an option instead of sending it, and shows them to an
 * administrator.
 */

// Copied into wp-content/mu-plugins/ for the browser walk only; never shipped with the plugin.
// Every `wp_mail()` is answered by `pre_wp_mail` (nothing is sent) and kept, the last 100, in the option
// `flux_e2e_mail`. `/?flux_e2e_mail=1`, from a signed-in administrator, answers them as JSON;
// `/?flux_e2e_mail=clear` forgets them.

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// A test double: it does nothing on a site whose environment type is production (Task 24 fix round 1).
if ( 'production' === wp_get_environment_type() ) {
    return;
}

add_filter(
    'pre_wp_mail',
    static function ( $short, array $atts ) {
        $mails   = (array) get_option( 'flux_e2e_mail', [] );
        $mails[] = [
            'to'      => $atts['to'],
            'subject' => $atts['subject'],
            'message' => $atts['message'],
            'headers' => $atts['headers'],
            'at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
        ];
        update_option( 'flux_e2e_mail', array_slice( $mails, -100 ), false );

        return true;
    },
    10,
    2
);

add_action(
    'init',
    static function (): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        if ( ! isset( $_GET['flux_e2e_mail'] ) || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( 'clear' === $_GET['flux_e2e_mail'] ) {
            delete_option( 'flux_e2e_mail' );
        }
        // phpcs:enable
        header( 'Content-Type: application/json' );
        echo wp_json_encode( array_values( (array) get_option( 'flux_e2e_mail', [] ) ) );
        exit;
    },
    999
);
