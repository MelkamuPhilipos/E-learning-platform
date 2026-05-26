<?php

namespace Middleware;

use Core\Response;

/**
 * Simple IP-based rate limiter using file storage
 * For production: replace file storage with Redis
 */
class RateLimiter {

    private string $storageDir;

    public function __construct() {
        $this->storageDir = CACHE_PATH . '/ratelimit';
        if (!is_dir($this->storageDir)) {
            mkdir($this->storageDir, 0750, true);
        }
    }

    /**
     * Check and record a request. Abort with 429 if limit exceeded.
     *
     * @param string $key     Identifier (e.g. 'login', 'api')
     * @param string $ip      Client IP
     * @param int    $limit   Max requests
     * @param int    $window  Window in seconds
     */
    public function check(string $key, string $ip, int $limit = 60, int $window = 60): void {
        $identifier = md5($key . ':' . $ip);
        $file       = $this->storageDir . '/' . $identifier . '.json';

        $now    = time();
        $record = $this->load($file);

        // Discard entries outside the window
        $record['hits'] = array_filter($record['hits'] ?? [], fn($t) => $t > $now - $window);

        if (count($record['hits']) >= $limit) {
            $retryAfter = $window - ($now - min($record['hits']));
            header('Retry-After: ' . $retryAfter);
            header('X-RateLimit-Limit: ' . $limit);
            header('X-RateLimit-Remaining: 0');
            Response::error('Too many requests. Please try again later.', 429);
        }

        $record['hits'][] = $now;
        $this->save($file, $record);

        $remaining = $limit - count($record['hits']);
        header('X-RateLimit-Limit: ' . $limit);
        header('X-RateLimit-Remaining: ' . $remaining);
    }

    private function load(string $file): array {
        if (!file_exists($file)) {
            return ['hits' => []];
        }
        return (array) json_decode(file_get_contents($file), true);
    }

    private function save(string $file, array $data): void {
        file_put_contents($file, json_encode($data), LOCK_EX);
    }
}