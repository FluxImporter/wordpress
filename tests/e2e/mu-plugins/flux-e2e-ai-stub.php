<?php

declare(strict_types=1);

/**
 * Plugin Name: FluxImporter e2e AI stub
 * Description: Browser-walk only — an AI provider for WordPress's AI Client that answers on this machine.
 */

// Copied into wp-content/mu-plugins/ for the browser walk only; never shipped with the plugin. It registers the
// suite's stub provider (tests/Support/StubAiProvider.php) with WordPress 7.0's AI Client, so the plugin's prompts go
// through core's real builder and no request leaves the site. The walk sets its mode through
// POST /wp-json/flux-e2e/v1/ai {"mode": "off"|"fail"|"map"}: off is not connected (the start), fail is connected and
// answers every prompt with a 503, map is connected and answers a mapping suggestion.

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// A test double: it does nothing on a site whose environment type is production (Task 24 fix round 1).
if ( 'production' === wp_get_environment_type() ) {
    return;
}

const FLUX_E2E_AI_OPTION = 'flux_e2e_ai_mode';

add_action(
    'plugins_loaded',
    static function (): void {
        if ( ! function_exists( 'wp_ai_client_prompt' ) || ! defined( 'FLUX_IMPORTER_PLUGIN_DIR' ) ) {
            return;
        }
        $file = FLUX_IMPORTER_PLUGIN_DIR . 'tests/Support/StubAiProvider.php';
        if ( ! is_readable( $file ) ) {
            return;
        }
        require_once $file;
        $stub = \FluxImporter\Tests\Support\StubAiProvider::class;
        $stub::register();
        $stub::$configured = in_array( get_option( FLUX_E2E_AI_OPTION, 'off' ), [ 'fail', 'map' ], true );
        $stub::$answer     = Closure::fromCallable( 'flux_e2e_ai_answer' );
    }
);

add_action(
    'rest_api_init',
    static function (): void {
        register_rest_route(
            'flux-e2e/v1',
            '/ai',
            [
                'methods'             => 'POST',
                'permission_callback' => static fn (): bool => current_user_can( 'manage_options' ),
                'callback'            => static function ( WP_REST_Request $request ) {
                    $mode = (string) $request->get_param( 'mode' );
                    if ( ! in_array( $mode, [ 'off', 'fail', 'map' ], true ) ) {
                        return new WP_Error( 'flux_e2e_mode', 'mode is off, fail or map', [ 'status' => 400 ] );
                    }
                    update_option( FLUX_E2E_AI_OPTION, $mode, false );
                    // Every walk spends several suggestion calls, so a few walks in one hour would reach the
                    // plugin's limit of 30: connecting starts the hour afresh, for the walk only.
                    delete_option( 'flux_importer_ai_usage' );

                    return [ 'mode' => $mode ];
                },
            ]
        );
    }
);

/**
 * The provider's answer. In the fail mode, a 503. To a mapping suggestion (the plugin's system instruction, a JSON schema, the sample between
 * <import_data> tags): Title from `name`, Order from `price` with a decimal comma its values don't have (dropped), and
 * two targets that were never sent (dropped). To anything else: a short JSON object.
 *
 * @param list<\WordPress\AiClient\Messages\DTO\Message> $prompt The prompt's messages.
 * @param \WordPress\AiClient\Providers\Models\DTO\ModelConfig $config The model's config.
 */
function flux_e2e_ai_answer( array $prompt, $config ): string {
    if ( 'map' !== get_option( FLUX_E2E_AI_OPTION, 'off' ) ) {
        throw new \WordPress\AiClient\Providers\Http\Exception\ServerException( 'The stub provider is down.', 503 );
    }
    $user = '';
    foreach ( $prompt as $message ) {
        foreach ( $message->getParts() as $part ) {
            $user .= (string) $part->getText();
        }
    }
    $mapping = str_starts_with( (string) $config->getSystemInstruction(), 'You map columns of a data feed' )
        && is_array( $config->getOutputSchema() )
        && str_starts_with( $user, "<import_data>\n" );
    if ( ! $mapping ) {
        return (string) wp_json_encode( [ 'answer' => 'stub' ] );
    }
    $item = static fn ( string $field, ?string $from, array $extra = [] ): array => $extra + [
        'field'              => $field,
        'from'               => $from,
        'confidence'         => 'high',
        'rationale'          => 'The column names this field.',
        'dateFormat'         => null,
        'decimalComma'       => null,
        'portableTextFormat' => null,
    ];

    return (string) wp_json_encode(
        [
            'key'    => 'sku',
            'slug'   => null,
            'fields' => [
                $item( 'post_title', 'name' ),
                $item( 'menu_order', 'price', [ 'confidence' => 'low', 'decimalComma' => true ] ),
                $item( 'post_author', 'sku' ),
                $item( 'meta:invented', 'price' ),
            ],
        ]
    );
}

add_action(
    'admin_notices',
    static function (): void {
        echo '<div class="notice notice-warning"><p>'
            . 'FluxImporter e2e AI stub is active: a stub AI provider answers on this machine. '
            . 'Remove wp-content/mu-plugins/flux-e2e-ai-stub.php when the browser walk is done.'
            . '</p></div>';
    }
);
