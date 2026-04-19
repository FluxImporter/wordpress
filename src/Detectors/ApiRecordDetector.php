<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

use WP_Error;

final class ApiRecordDetector implements RecordPathDetectorInterface
{
    public function __construct(private readonly JsonRecordDetector $json)
    {
    }

    /**
     * @param  array<string, mixed> $config Expects `url`; optional `auth_type` + `auth`.
     * @return list<array{path: string, sample_count: int, sample_keys: list<string>}>
     */
    public function detect(array $config): array
    {
        $url = (string) ($config['url'] ?? '');
        if ('' === $url) {
            return [];
        }

        $response = wp_remote_get($url, $this->buildArgs($config));
        if ($response instanceof WP_Error) {
            return [];
        }

        $body = wp_remote_retrieve_body($response);
        return $this->json->detect(['body' => $body]);
    }

    /**
     * @param  array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function buildArgs(array $config): array
    {
        $args = ['timeout' => 15, 'headers' => []];
        $authType = (string) ($config['auth_type'] ?? 'none');
        $auth = (array) ($config['auth'] ?? []);

        if ('bearer' === $authType && isset($auth['token'])) {
            $args['headers']['Authorization'] = 'Bearer ' . (string) $auth['token'];
        }
        if ('basic' === $authType && isset($auth['username'], $auth['password'])) {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
            $args['headers']['Authorization'] = 'Basic ' . base64_encode($auth['username'] . ':' . $auth['password']);
        }

        return $args;
    }
}
