<?php

declare(strict_types=1);

namespace App\Support;

use Doctrine\DBAL\Connection;

final class Cache
{
    public function __construct(
        private readonly Connection $db,
        private readonly string     $prefix = 'etp_',
    ) {}

    public function get(string $key, mixed $default = null): mixed
    {
        $row = $this->db->fetchAssociative(
            'SELECT value, expires_at FROM cache WHERE `key` = ?',
            [$this->key($key)]
        );

        if (! $row) {
            return $default;
        }

        if ($row['expires_at'] !== null && strtotime($row['expires_at']) < time()) {
            $this->delete($key);
            return $default;
        }

        return unserialize($row['value']);
    }

    public function set(string $key, mixed $value, int $ttlSeconds = 3600): void
    {
        $expiresAt = $ttlSeconds > 0 ? date('Y-m-d H:i:s', time() + $ttlSeconds) : null;

        $this->db->executeStatement(
            'INSERT INTO cache (`key`, value, expires_at)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value), expires_at = VALUES(expires_at)',
            [$this->key($key), serialize($value), $expiresAt]
        );
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    public function delete(string $key): void
    {
        $this->db->executeStatement('DELETE FROM cache WHERE `key` = ?', [$this->key($key)]);
    }

    public function remember(string $key, int $ttl, callable $callback): mixed
    {
        $value = $this->get($key);
        if ($value !== null) {
            return $value;
        }
        $value = $callback();
        $this->set($key, $value, $ttl);
        return $value;
    }

    /** Increment a counter — used for rate limiting */
    public function increment(string $key, int $ttlSeconds = 60): int
    {
        $current = (int) $this->get($key, 0);
        $new     = $current + 1;
        $this->set($key, $new, $ttlSeconds);
        return $new;
    }

    public function flush(): void
    {
        $this->db->executeStatement("DELETE FROM cache WHERE `key` LIKE ?", [$this->prefix . '%']);
    }

    public function pruneExpired(): int
    {
        return (int) $this->db->executeStatement(
            'DELETE FROM cache WHERE expires_at IS NOT NULL AND expires_at < NOW()'
        );
    }

    private function key(string $key): string
    {
        return $this->prefix . $key;
    }
}
