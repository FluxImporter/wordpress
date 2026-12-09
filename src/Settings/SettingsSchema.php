<?php

declare(strict_types=1);

namespace FluxImporter\Settings;

/**
 * The single source of truth for plugin settings: every field's key, type,
 * default, range, secret flag and the wp-config constant that can lock it.
 *
 * Keys are dotted "section.name" paths; the option stores them nested by section.
 */
final class SettingsSchema
{
    public const OPTION_NAME = 'flux_importer_settings';

    /** A post type's name, as `register_post_type()` takes it: at most 20 lowercase letters, digits, `_` and `-`. */
    public const POST_TYPE_PATTERN = '/^[a-z0-9_-]{1,20}$/';

    /**
     * @var array<string, array<string, mixed>>
     */
    private const FIELDS = [
        // Kept for clean-up only (Task 24d): a job's steps are bounded by time (`StepBudget`), so nothing reads it and
        // Settings no longer offers it, but Reset and uninstall must still remove a value saved before. Remove it and
        // SettingsStore::chunkSize() together in a later release, with the Redis keys below.
        'general.chunk_size' => [
            'type'    => 'int',
            'default' => 50,
            'min'     => 1,
            'max'     => 1000,
        ],
        // WordPress Task 31: the post types whose lists show a "Last import" column; none by default.
        'general.last_import_columns' => [
            'type'      => 'list',
            'default'   => [],
            'max_items' => 100,
            'pattern'   => self::POST_TYPE_PATTERN,
        ],
        // Kept for clean-up only (Task 24 fix round 1): nothing queues imports in Redis and Settings no longer offers
        // these, but Reset and uninstall must still remove a password saved before. Remove them, the constants and
        // SettingsStore::redis() together in a later release.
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
        // Task 19 fix round 1 (Ruling 64): AI agents may use the import tools as abilities. Off until an administrator
        // turns it on; `AgentAccess` also needs the opt-in to name the tools as they are.
        'agent.enabled' => [
            'type'    => 'bool',
            'default' => false,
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
