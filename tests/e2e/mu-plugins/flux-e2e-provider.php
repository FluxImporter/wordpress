<?php

declare(strict_types=1);

/**
 * Plugin Name: FluxImporter e2e provider
 * Description: Browser-walk only — adds a fake file connector, the kind `e2e-files`, with a form, as Flux Importer Pro
 * adds its connectors.
 */

// Copied into wp-content/mu-plugins/ for the browser walk only; never shipped with the plugin.
// The kind `e2e-files` describes its config with a form (`DescribesForm`): a host, a port, a user, a password (a
// secret, stored as a credential), a path, passive mode and a read-only fingerprint. A fetch connects to nothing: it
// checks the password is `e2e-pa55`, then answers a 3-record CSV, so the walk can create a source in the Sources
// dialog, pick it in the wizard's Saved tab, confirm the format proposed from the path's extension and reach Map.

use FluxImporter\Sources\Provider\DescribesForm;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\SourceProviderInterface;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// A test double: it does nothing on a site whose environment type is production (Task 24 fix round 1).
if ( 'production' === wp_get_environment_type() ) {
    return;
}

add_filter(
    'flux_importer/source_providers',
    static function ( $providers ) {
        if ( ! interface_exists( DescribesForm::class ) ) {
            return $providers;
        }
        // Declared here, once the free plugin's interfaces can load.
        $provider = new class () implements SourceProviderInterface, DescribesForm {
            private const CSV = "sku,name,price\nE2E-1,Lamp,10\nE2E-2,Clock,20\nE2E-3,Chair,30\n";

            public function kind(): string
            {
                return 'e2e-files';
            }

            public function form(): array
            {
                return [
                    'label'  => 'E2E files',
                    'notice' => 'E2E files are a test connector: nothing is sent anywhere.',
                    'fields' => [
                        [
                            'name'     => 'host',
                            'label'    => 'Host',
                            'type'     => 'text',
                            'required' => true,
                            'help'     => 'A host name or IP address, without scheme, port or path.',
                        ],
                        [ 'name' => 'port', 'label' => 'Port', 'type' => 'number', 'default' => 2121 ],
                        [ 'name' => 'user', 'label' => 'User', 'type' => 'text', 'required' => true ],
                        [ 'name' => 'password', 'label' => 'Password', 'type' => 'secret', 'required' => true ],
                        [
                            'name'     => 'path',
                            'label'    => 'Path',
                            'type'     => 'text',
                            'required' => true,
                            'help'     => 'A file, or a pattern in the last part such as exports/products-*.csv.',
                        ],
                        [
                            'name'    => 'passive',
                            'label'   => 'Passive mode',
                            'type'    => 'boolean',
                            'default' => true,
                            'help'    => 'Turn it off only for a server that needs active mode.',
                        ],
                        [
                            'name'     => 'fingerprint',
                            'label'    => 'Fingerprint',
                            'type'     => 'text',
                            'readOnly' => true,
                            'help'     => 'Stored from the first fetch. Forget it if the server changed.',
                        ],
                    ],
                ];
            }

            public function parseConfig( array $config ): array
            {
                $known = [ 'host', 'port', 'user', 'path', 'passive', 'fingerprint', 'credentials' ];
                foreach ( array_keys( $config ) as $key ) {
                    if ( ! in_array( $key, $known, true ) ) {
                        throw ProviderError::badConfig( sprintf( 'The E2E files configuration has an unknown key "%s"', $key ) );
                    }
                }
                foreach ( [ 'host', 'user', 'path' ] as $key ) {
                    if ( ! is_string( $config[ $key ] ?? null ) || '' === $config[ $key ] ) {
                        throw ProviderError::badConfig( sprintf( 'The E2E files configuration needs "%s"', $key ) );
                    }
                }
                $port = $config['port'] ?? 2121;
                if ( ! is_int( $port ) || $port < 1 || $port > 65535 ) {
                    throw ProviderError::badConfig( 'The E2E files "port" must be from 1 to 65535' );
                }
                $passive = $config['passive'] ?? true;
                if ( ! is_bool( $passive ) ) {
                    throw ProviderError::badConfig( 'The E2E files "passive" must be true or false' );
                }
                $credentials = $config['credentials'] ?? [];
                if ( ! is_array( $credentials ) || [ 'password' ] !== array_keys( $credentials ) ) {
                    throw ProviderError::badConfig( 'E2E files needs a password' );
                }
                $out = [
                    'host'        => $config['host'],
                    'port'        => $port,
                    'user'        => $config['user'],
                    'path'        => $config['path'],
                    'passive'     => $passive,
                    'credentials' => $credentials,
                ];
                if ( is_string( $config['fingerprint'] ?? null ) ) {
                    $out['fingerprint'] = $config['fingerprint'];
                }

                return $out;
            }

            public function fetchStep( FetchStepInput $in ): FetchStepResult
            {
                if ( 'e2e-pa55' !== ( $in->secrets['password'] ?? null ) ) {
                    throw new ProviderError( 'AUTH_FAILED', 'The E2E files server refused the login', 401 );
                }
                file_put_contents( $in->partPath, self::CSV );

                return FetchStepResult::changed(
                    new LastFetch(
                        LastFetch::iso( $in->now() ),
                        200,
                        null,
                        null,
                        hash( 'sha256', self::CSV ),
                        strlen( self::CSV ),
                        '',
                        null,
                        [ 'path' => (string) $in->config['path'], 'size' => strlen( self::CSV ) ],
                    )
                );
            }
        };

        return array_merge( is_array( $providers ) ? $providers : [], [ $provider ] );
    }
);
