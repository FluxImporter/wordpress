<?php

declare(strict_types=1);

/**
 * Plugin Name: FluxImporter e2e AI stub
 * Description: Browser-walk only — answers AI provider requests locally so the walk makes no outbound call.
 */

// Copied into wp-content/mu-plugins/ for the browser walk only; never shipped with the
// plugin. It intercepts requests to the two AI provider hosts and answers 401 locally,
// echoing back the key the request presented so the walk's redaction assertion is real.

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

add_action(
    'admin_notices',
    static function (): void {
        echo '<div class="notice notice-warning"><p>'
            . 'FluxImporter e2e AI stub is active: requests to the AI provider hosts are intercepted '
            . 'locally. Remove wp-content/mu-plugins/flux-e2e-ai-stub.php when the browser walk is done.'
            . '</p></div>';
    }
);
