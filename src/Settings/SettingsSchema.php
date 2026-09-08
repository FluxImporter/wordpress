<?php

declare(strict_types=1);

namespace FluxImporter\Settings;

use FluxImporter\Importer\ChunkedProcessor;

/**
 * The single source of truth for plugin settings: every field's key, type,
 * default, range, secret flag and the wp-config constant that can lock it.
 *
 * Keys are dotted "section.name" paths; the option stores them nested by section.
 */
final class SettingsSchema
{
    public const OPTION_NAME = 'flux_importer_settings';

    /**
     * @var array<string, array<string, mixed>>
     */
    private const FIELDS = [
        'general.chunk_size' => [
            'type'    => 'int',
            'default' => ChunkedProcessor::DEFAULT_CHUNK_SIZE,
            'min'     => 1,
            'max'     => 1000,
        ],
        'reconciliation.enabled' => [
            'type'    => 'bool',
            'default' => true,
        ],
        'queue.redis_host' => [
            'type'       => 'string',
            'default'    => '',
            'max_length' => 255,
            'constant'   => 'FLUXIMPORTER_REDIS_HOST',
        ],
        'queue.redis_port' => [
            'type'     => 'int',
            'default'  => 6379,
            'min'      => 1,
            'max'      => 65535,
            'constant' => 'FLUXIMPORTER_REDIS_PORT',
        ],
        'queue.redis_password' => [
            'type'       => 'string',
            'default'    => '',
            'max_length' => 255,
            'secret'     => true,
            'constant'   => 'FLUXIMPORTER_REDIS_PASSWORD',
        ],
        'ai.provider' => [
            'type'    => 'enum',
            'default' => '',
            'values'  => ['', 'openai', 'anthropic'],
        ],
        'ai.api_key' => [
            'type'       => 'string',
            'default'    => '',
            'max_length' => 512,
            'secret'     => true,
            'constant'   => 'FLUXIMPORTER_AI_API_KEY',
        ],
        'ai.model' => [
            'type'       => 'string',
            'default'    => '',
            'max_length' => 128,
        ],
        'ai.instructions' => [
            'type'       => 'text',
            'default'    => '',
            'max_length' => 4000,
        ],
    ];

    /**
     * @return array<string, array<string, mixed>> Field definitions keyed by dotted key.
     */
    public function fields(): array
    {
        return self::FIELDS;
    }

    public function has(string $key): bool
    {
        return isset(self::FIELDS[$key]);
    }

    /**
     * @return array<string, mixed> The field definition, or an empty array for an unknown key.
     */
    public function field(string $key): array
    {
        return self::FIELDS[$key] ?? [];
    }

    /**
     * @return array<string, array<string, mixed>> Defaults nested by section.
     */
    public function defaults(): array
    {
        $defaults = [];
        foreach (self::FIELDS as $key => $field) {
            [$section, $name] = self::parts($key);
            $defaults[$section][$name] = $field['default'];
        }
        return $defaults;
    }

    /**
     * @return list<string> Dotted keys of fields whose value must never leave the server.
     */
    public function secretKeys(): array
    {
        $keys = [];
        foreach (self::FIELDS as $key => $field) {
            if (true === ($field['secret'] ?? false)) {
                $keys[] = $key;
            }
        }
        return $keys;
    }

    /**
     * Splits "section.name" into its two parts.
     *
     * @return array{0: string, 1: string}
     */
    public static function parts(string $key): array
    {
        $dot = strpos($key, '.');
        if (false === $dot) {
            return [$key, ''];
        }
        return [substr($key, 0, $dot), substr($key, $dot + 1)];
    }
}
