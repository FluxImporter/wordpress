<?php

declare(strict_types=1);

namespace FluxImporter\Settings;

/**
 * Reads and writes the settings option, applying defaults and wp-config constants.
 *
 * Effective values are defaults, then whatever is stored, then any defined constant,
 * so a consumer never sees a missing key and a constant always wins. The option name
 * is shared with the predecessor plugin, so this class touches only what the schema
 * declares: a read returns the declared fields and nothing else, a write merges over
 * whatever the option holds without disturbing a single other key or scalar sibling,
 * and reset removes the declared keys, drops a declared section once it is empty, and
 * deletes the option only when nothing remains.
 */
final class SettingsStore
{
    /**
     * @param SettingsSchema            $schema           Field definitions.
     * @param array<string, mixed>|null $definedConstants Test seam: constant name => value to treat as
     *                                                    defined. Null reads the real constants.
     */
    public function __construct(
        private readonly SettingsSchema $schema,
        private readonly ?array $definedConstants = null
    ) {
    }

    /**
     * Effective values for every schema field, nested by section: the default, then what
     * is stored, then a defined constant. Sections and keys the schema does not declare are
     * never returned — the option name is shared with the predecessor plugin, whose data
     * must survive writes (see update()) but must not leave the server through a read.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $raw = $this->raw();
        $values = [];
        foreach ($this->schema->fields() as $key => $field) {
            [$section, $name] = SettingsSchema::parts($key);
            $constant = $this->constantValue($field);
            if (null !== $constant) {
                $values[$section][$name] = $this->castToFieldType($field, $constant);
                continue;
            }
            $sectionValues = is_array($raw[$section] ?? null) ? $raw[$section] : [];
            $values[$section][$name] = array_key_exists($name, $sectionValues)
                ? $sectionValues[$name]
                : $field['default'];
        }
        return $values;
    }

    /**
     * @param array<string, array<string, mixed>> $values Validated, coerced values nested by section.
     */
    public function update(array $values): void
    {
        $merged = array_replace_recursive($this->raw(), $values);
        // A list replaces the stored one whole: merged by index, a shorter list would keep the old tail.
        foreach ($values as $section => $fields) {
            foreach ($fields as $name => $value) {
                if ('list' === ($this->schema->field($section . '.' . $name)['type'] ?? null)) {
                    $merged[$section][$name] = $value;
                }
            }
        }
        update_option(SettingsSchema::OPTION_NAME, $merged);
    }

    /**
     * Removes the keys this schema declares and the ones it retired, one key at a time, and drops a declared
     * section once removing them left it empty. A declared section that is not an array
     * is corrupt and goes whole. Everything else under the option belongs to someone
     * else and survives; the option is deleted only when nothing remains.
     */
    public function reset(): void
    {
        $this->remove([...array_keys($this->schema->fields()), ...SettingsSchema::RETIRED]);
    }

    /**
     * Removes the keys the plugin no longer has (`SettingsSchema::RETIRED`) from the stored option, leaving the rest.
     */
    public function forgetRetired(): void
    {
        $this->remove(SettingsSchema::RETIRED);
    }

    /**
     * Removes `$keys` from the stored option, and a section left empty; the option itself when nothing is left.
     *
     * @param list<string> $keys Dotted keys.
     */
    private function remove(array $keys): void
    {
        $stored = $this->raw();
        $remaining = $stored;
        $sections = [];
        foreach ($keys as $key) {
            [$section, $name] = SettingsSchema::parts($key);
            $sections[$section] = true;
            if (! array_key_exists($section, $remaining)) {
                continue;
            }
            if (! is_array($remaining[$section])) {
                unset($remaining[$section]);
                continue;
            }
            unset($remaining[$section][$name]);
        }
        foreach (array_keys($sections) as $section) {
            if ([] === ($remaining[$section] ?? null)) {
                unset($remaining[$section]);
            }
        }
        if ($remaining === $stored && [] !== $remaining) {
            return;
        }
        if ([] === $remaining) {
            delete_option(SettingsSchema::OPTION_NAME);
            return;
        }
        update_option(SettingsSchema::OPTION_NAME, $remaining);
    }

    /**
     * @return list<string> Dotted keys whose wp-config constant is defined.
     */
    public function locked(): array
    {
        $locked = [];
        foreach ($this->schema->fields() as $key => $field) {
            if (null !== $this->constantValue($field)) {
                $locked[] = $key;
            }
        }
        return $locked;
    }

    /**
     * @return array<string, bool> Secret dotted key => whether a non-empty value is in effect.
     */
    public function secretsSet(): array
    {
        $all = $this->all();
        $set = [];
        foreach ($this->schema->secretKeys() as $key) {
            [$section, $name] = SettingsSchema::parts($key);
            $set[$key] = '' !== (string) ($all[$section][$name] ?? '');
        }
        return $set;
    }

    /**
     * The saved `general.chunk_size`. Nothing uses it (Task 24d): a job's steps are bounded by time, not by a record
     * count. Kept with the schema key for clean-up only.
     *
     * @return positive-int
     */
    public function chunkSize(): int
    {
        return max(1, (int) ($this->all()['general']['chunk_size'] ?? 1));
    }

    /**
     * The post types whose lists show the "Last import" column (WordPress Task 31): what is stored, keeping only post
     * type names, each once.
     *
     * @return list<string>
     */
    public function lastImportColumns(): array
    {
        $types = $this->all()['general']['last_import_columns'] ?? [];
        if (! is_array($types)) {
            return [];
        }
        $out = [];
        foreach ($types as $type) {
            if (is_string($type) && 1 === preg_match(SettingsSchema::POST_TYPE_PATTERN, $type)) {
                $out[] = $type;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * @return array{host: string, port: int, password: string}
     */
    public function redis(): array
    {
        $queue = $this->all()['queue'] ?? [];
        return [
            'host'     => (string) ($queue['redis_host'] ?? ''),
            'port'     => (int) ($queue['redis_port'] ?? 6379),
            'password' => (string) ($queue['redis_password'] ?? ''),
        ];
    }

    /**
     * @return array{instructions: string}
     */
    public function ai(): array
    {
        $ai = $this->all()['ai'] ?? [];
        return [
            'instructions' => (string) ($ai['instructions'] ?? ''),
        ];
    }

    /**
     * The option exactly as it is stored, nothing filtered out: a write merges over this,
     * so a section, a key or a scalar sibling another plugin put there survives untouched.
     *
     * @return array<array-key, mixed> The stored option, or an empty array when it is not one.
     */
    private function raw(): array
    {
        $raw = get_option(SettingsSchema::OPTION_NAME, []);
        return is_array($raw) ? $raw : [];
    }

    /**
     * A wp-config constant is whatever the site wrote there, so it goes through the
     * field's own type before a consumer sees it.
     *
     * @param array<string, mixed> $field
     */
    private function castToFieldType(array $field, mixed $value): mixed
    {
        return match ($field['type'] ?? 'string') {
            'int'   => (int) $value,
            'bool'  => (bool) $value,
            'list'  => array_values((array) $value),
            default => (string) $value,
        };
    }

    /**
     * @param array<string, mixed> $field
     */
    private function constantValue(array $field): mixed
    {
        $name = $field['constant'] ?? null;
        if (! is_string($name)) {
            return null;
        }
        if (null !== $this->definedConstants) {
            return array_key_exists($name, $this->definedConstants) ? $this->definedConstants[$name] : null;
        }
        return defined($name) ? constant($name) : null;
    }
}
