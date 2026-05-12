<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

/**
 * \Redis-shaped in-memory fake. Tracks `setex`, `get`, `del`, `keys`, `expire`,
 * and `ping` so tests can verify TTL is set per key.
 */
final class FakeRedis
{
    /** @var array<string, string> */
    public array $store = [];

    /** @var array<string, int> */
    public array $expirations = [];

    public bool $pingReturns = true;

    public function ping(): bool
    {
        return $this->pingReturns;
    }

    public function setex(string $key, int $ttl, string $value): bool
    {
        $this->store[$key] = $value;
        $this->expirations[$key] = $ttl;
        return true;
    }

    public function get(string $key): string|false
    {
        return $this->store[$key] ?? false;
    }

    /**
     * @param string|list<string> $keys
     */
    public function del(string|array $keys): int
    {
        $list = is_array($keys) ? $keys : [$keys];
        $removed = 0;
        foreach ($list as $key) {
            if (array_key_exists($key, $this->store)) {
                unset($this->store[$key], $this->expirations[$key]);
                $removed++;
            }
        }
        return $removed;
    }

    /**
     * @return list<string>
     */
    public function keys(string $pattern): array
    {
        $regex = '/^' . str_replace('\\*', '.*', preg_quote($pattern, '/')) . '$/';
        return array_values(array_filter(
            array_keys($this->store),
            static fn (string $key): bool => 1 === preg_match($regex, $key)
        ));
    }
}
