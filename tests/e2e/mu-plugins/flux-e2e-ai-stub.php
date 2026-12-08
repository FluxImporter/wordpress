<?php

declare(strict_types=1);

/**
 * Plugin Name: FluxImporter e2e AI stub
 * Description: Browser-walk only — answers AI provider requests locally so the walk makes no outbound call.
 */

// Copied into wp-content/mu-plugins/ for the browser walk only; never shipped with the
// plugin. It intercepts requests to the two AI provider hosts and answers 401 locally,
// echoing back the key the request presented so the walk's redaction assertion is real.

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// A test double: it does nothing on a site whose environment type is production (Task 24 fix round 1).
if ( 'production' === wp_get_environment_type() ) {
    return;
}

add_filter(
    'pre_http_request',
    static function ( $preempt, array $parsed_args, string $url ) {
        $host = wp_parse_url( $url, PHP_URL_HOST );
        if ( 'api.anthropic.com' !== $host && 'api.openai.com' !== $host ) {
            return $preempt;
        }

        $headers = is_array( $parsed_args['headers'] ?? null ) ? $parsed_args['headers'] : [];
        $api_key = '';
        foreach ( $headers as $name => $value ) {
            $name = strtolower( (string) $name );
            if ( 'x-api-key' === $name ) {
                $api_key = (string) $value;
            } elseif ( 'authorization' === $name && 0 === stripos( (string) $value, 'Bearer ' ) ) {
                $api_key = substr( (string) $value, strlen( 'Bearer ' ) );
            }
        }

        // The mapping walk's key: answer a mapping suggestion as a model would, once the request is the one EmDash
        // sends (its system prompt, the JSON schema output, the payload between <import_data> tags).
        if ( 'sk-ant-e2e-mapping' === $api_key && 'api.anthropic.com' === $host ) {
            return flux_e2e_ai_mapping_answer( $parsed_args, $headers );
        }

        if ( 'api.anthropic.com' === $host ) {
            $body = wp_json_encode(
                [
                    'type'  => 'error',
                    'error' => [
                        'type'    => 'authentication_error',
                        'message' => 'invalid x-api-key: ' . $api_key,
                    ],
                ]
            );
        } else {
            $body = wp_json_encode(
                [
                    'error' => [
                        'message' => 'Incorrect API key provided: ' . $api_key,
                        'type'    => 'invalid_request_error',
                        'code'    => 'invalid_api_key',
                    ],
                ]
            );
        }

        return [
            'headers'       => [],
            'body'          => $body,
            'response'      => [
                'code'    => 401,
                'message' => 'Unauthorized',
            ],
            'cookies'       => [],
            'http_response' => null,
        ];
    },
    10,
    3
);

/**
 * A Messages API answer to a mapping suggestion: Title from `name`, Order from `price` with a decimal comma its
 * values don't have (dropped), and two targets that were never sent (dropped). A request that isn't EmDash's shape
 * is refused with a 400, so the walk fails.
 *
 * @param array<string, mixed>  $parsed_args The request.
 * @param array<string, string> $headers     Its headers.
 * @return array<string, mixed>
 */
function flux_e2e_ai_mapping_answer( array $parsed_args, array $headers ): array {
    $request = json_decode( (string) ( $parsed_args['body'] ?? '' ), true );
    $lower   = array_change_key_case( $headers );
    $user    = (string) ( $request['messages'][0]['content'] ?? '' );
    $shaped  = is_array( $request )
        && str_starts_with( (string) ( $request['system'] ?? '' ), 'You map columns of a data feed' )
        && 'json_schema' === ( $request['output_config']['format']['type'] ?? '' )
        && str_starts_with( $user, "<import_data>\n" )
        && '2026-10-21' === ( $lower['anthropic-version'] ?? '' );
    if ( ! $shaped ) {
        return [
            'headers'  => [],
            'body'     => wp_json_encode( [ 'type' => 'error', 'error' => [ 'message' => 'not the mapping request' ] ] ),
            'response' => [ 'code' => 400, 'message' => 'Bad Request' ],
            'cookies'  => [],
            'http_response' => null,
        ];
    }
    $item  = static fn ( string $field, ?string $from, array $extra = [] ): array => $extra + [
        'field'              => $field,
        'from'               => $from,
        'confidence'         => 'high',
        'rationale'          => 'The column names this field.',
        'dateFormat'         => null,
        'decimalComma'       => null,
        'portableTextFormat' => null,
    ];
    $reply = [
        'key'    => 'sku',
        'slug'   => null,
        'fields' => [
            $item( 'post_title', 'name' ),
            $item( 'menu_order', 'price', [ 'confidence' => 'low', 'decimalComma' => true ] ),
            $item( 'post_author', 'sku' ),
            $item( 'meta:invented', 'price' ),
        ],
    ];
    $message = [
        'id'          => 'msg_e2e',
        'type'        => 'message',
        'role'        => 'assistant',
        'model'       => (string) ( $request['model'] ?? '' ),
        'stop_reason' => 'end_turn',
        'content'     => [ [ 'type' => 'text', 'text' => wp_json_encode( $reply ) ] ],
        'usage'       => [ 'input_tokens' => 500, 'output_tokens' => 120 ],
    ];

    return [
        'headers'       => [ 'content-type' => 'application/json' ],
        'body'          => wp_json_encode( $message ),
        'response'      => [ 'code' => 200, 'message' => 'OK' ],
        'cookies'       => [],
        'http_response' => null,
    ];
}

// Every walk spends several suggestion calls (each Map step asks, and the invalid key's 401s count too), so a few walks
// in one hour reach the plugin's limit of 30 and the mapping step would see "the hourly limit is reached". Saving the
// mapping walk's key starts the hour afresh, for the walk only.
add_action(
    'update_option_flux_importer_settings',
    static function ( $old_value, $value ): void {
        if ( is_array( $value ) && 'sk-ant-e2e-mapping' === ( $value['ai']['api_key'] ?? null ) ) {
            delete_option( 'flux_importer_ai_usage' );
        }
    },
    10,
    2
);

add_action(
    'admin_notices',
    static function (): void {
        echo '<div class="notice notice-warning"><p>'
            . 'FluxImporter e2e AI stub is active: requests to the AI provider hosts are intercepted '
            . 'locally. Remove wp-content/mu-plugins/flux-e2e-ai-stub.php when the browser walk is done.'
            . '</p></div>';
    }
);
