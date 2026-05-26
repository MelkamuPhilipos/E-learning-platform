<?php

namespace Utils;

/**
 * Simple file-based cache with TTL
 * Can be swapped for Redis by replacing get/set/delete/flush internals
 */
class Cache {

    private string $dir;

    public function __construct(?string $dir = null) {
        $this->dir = $dir ?? CACHE_PATH;
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0750, true);
        }
    }

    /** Retrieve a cached value, or null if missing/expired */
    public function get(string $key): mixed {
        $file = $this->filePath($key);
        if (!file_exists($file)) {
            return null;
        }

        $raw     = file_get_contents($file);
        $payload = unserialize($raw);

        if (!isset($payload['expires_at'], $payload['value'])) {
            return null;
        }

        if ($payload['expires_at'] !== 0 && $payload['expires_at'] < time()) {
            unlink($file);
            return null;
        }

        return $payload['value'];
    }

    /** Store a value in cache */
    public function set(string $key, mixed $value, int $ttl = CACHE_TTL_MEDIUM): bool {
        $payload = [
            'expires_at' => $ttl === 0 ? 0 : time() + $ttl,
            'value'      => $value,
        ];
        return (bool) file_put_contents($this->filePath($key), serialize($payload), LOCK_EX);
    }

    /** Remove a specific key */
    public function delete(string $key): bool {
        $file = $this->filePath($key);
        return file_exists($file) ? unlink($file) : true;
    }

    /** Remove all cached files (optionally matching a prefix) */
    public function flush(string $prefix = ''): void {
        foreach (glob($this->dir . '/*.cache') as $file) {
            if ($prefix === '' || str_contains(basename($file), md5($prefix))) {
                unlink($file);
            }
        }
    }

    /**
     * Get-or-set: if key not cached, execute callback and cache result
     */
    public function remember(string $key, callable $callback, int $ttl = CACHE_TTL_MEDIUM): mixed {
        $value = $this->get($key);
        if ($value !== null) {
            return $value;
        }
        $value = $callback();
        $this->set($key, $value, $ttl);
        return $value;
    }

    private function filePath(string $key): string {
        return $this->dir . '/' . md5($key) . '.cache';
    }
}