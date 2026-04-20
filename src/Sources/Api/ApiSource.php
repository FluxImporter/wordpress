<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Api;

use FluxImporter\Api\Services\JsonProcessor;
use FluxImporter\Sources\SourceInterface;
use JsonException;

final class ApiSource implements SourceInterface
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config,
        private readonly JsonProcessor $json = new JsonProcessor()
    ) {
    }

    public function fetch(): array
    {
        if (! $this->validate()) {
            return [];
        }

        $pagination = (array) ($this->config['pagination'] ?? []);
        $type = (string) ($pagination['type'] ?? 'none');
        $param = (string) ($pagination['param'] ?? 'page');
        $limit = (int) ($pagination['limit'] ?? 50);
        $maxPages = (int) ($pagination['max_pages'] ?? 1);

        $records = [];
        $page = 1;
        $offset = 0;
        $pagesFetched = 0;

        while (true) {
            $url = (string) $this->config['url'];
            if ('page' === $type) {
                $url = add_query_arg($param, (string) $page, $url);
            } elseif ('offset' === $type) {
                $url = add_query_arg($param, (string) $offset, $url);
            }

            $batch = $this->fetchOnce($url);
            $records = array_merge($records, $batch);
            $pagesFetched++;

            if ('page' !== $type && 'offset' !== $type) {
                break;
            }
            if ([] === $batch) {
                break;
            }
            if ($pagesFetched >= $maxPages) {
                break;
            }

            if ('page' === $type) {
                $page++;
            } else {
                $offset += $limit;
            }
        }

        return $records;
    }

    public function validate(): bool
    {
        return isset($this->config['url']) && '' !== $this->config['url'];
    }

    public function getMetadata(): array
    {
        $records = $this->fetch();
        $fields = [] === $records ? [] : array_keys($records[0]);
        return [
            'count'  => count($records),
            'fields' => array_map('strval', $fields),
        ];
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function fetchOnce(string $url): array
    {
        $args = [
            'method'  => strtoupper((string) ($this->config['method'] ?? 'GET')),
            'headers' => $this->buildHeaders(),
            'timeout' => 30,
        ];

        if ('POST' === $args['method'] && isset($this->config['body'])) {
            $args['body'] = $this->config['body'];
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            return [];
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            return [];
        }

        $body = wp_remote_retrieve_body($response);

        try {
            $decoded = $this->json->decode($body);
        } catch (JsonException) {
            return [];
        }

        $path = (string) ($this->config['data_path'] ?? '');
        return $this->json->extract($decoded, $path);
    }

    /**
     * @return array<string, string>
     */
    private function buildHeaders(): array
    {
        /** @var array<string, string> $headers */
        $headers = (array) ($this->config['headers'] ?? []);
        $auth = (array) ($this->config['auth'] ?? []);
        $type = (string) ($auth['type'] ?? 'none');

        if ('basic' === $type) {
            $username = (string) ($auth['username'] ?? '');
            $password = (string) ($auth['password'] ?? '');
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
            $headers['Authorization'] = 'Basic ' . base64_encode($username . ':' . $password);
        } elseif ('bearer' === $type) {
            $headers['Authorization'] = 'Bearer ' . (string) ($auth['token'] ?? '');
        }

        return $headers;
    }
}
