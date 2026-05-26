<?php

namespace Core;

class Request {

    private array $body   = [];
    private array $query  = [];
    private array $files  = [];
    private array $server = [];

    public function __construct() {

        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input');
            $this->body = (array) json_decode($raw, true);
        } else {
            $this->body = $_POST;
        }

        $this->query  = $_GET;
        $this->files  = $_FILES;
        $this->server = $_SERVER;
    }

    public function input(string $key, mixed $default = null): mixed {
        return $this->body[$key] ?? $default;
    }

    public function all(): array {
        return $this->body;
    }

    public function query(string $key, mixed $default = null): mixed {
        return $this->query[$key] ?? $default;
    }

    public function file(string $key): ?array {
        return isset($this->files[$key]) ? $this->files[$key] : null;
    }

    public function method(): string {
        return strtoupper($this->server['REQUEST_METHOD'] ?? 'GET');
    }

    public function path(): string {
        $uri = $this->server['REQUEST_URI'] ?? '/';
        return parse_url($uri, PHP_URL_PATH) ?: '/';
    }

    public function ip(): string {
        $candidates = [
            'HTTP_CF_CONNECTING_IP',   
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_REAL_IP',
            'REMOTE_ADDR',
        ];
        foreach ($candidates as $key) {
            if (!empty($this->server[$key])) {
                $ip = explode(',', $this->server[$key])[0];
                $ip = trim($ip);
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }
        return '0.0.0.0';
    }

    public function userAgent(): string {
        return substr($this->server['HTTP_USER_AGENT'] ?? '', 0, 500);
    }

    public function bearerToken(): ?string {
        $header = $this->server['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
            return $m[1];
        }
        return null;
    }

    public function pagination(): array {
        $page    = max(1, (int) ($this->query['page'] ?? 1));
        $perPage = min(MAX_PAGE_SIZE, max(1, (int) ($this->query['per_page'] ?? DEFAULT_PAGE_SIZE)));
        return [$page, $perPage, ($page - 1) * $perPage];
    }

    public function wantsJson(): bool {
        $accept = $this->server['HTTP_ACCEPT'] ?? '';
        return str_contains($accept, 'application/json') ||
               str_contains($this->server['CONTENT_TYPE'] ?? '', 'application/json');
    }

    public function server(string $key, mixed $default = null): mixed {
        return $this->server[$key] ?? $default;
    }

    public function referer(): string {
        return substr($this->server['HTTP_REFERER'] ?? '', 0, 500);
    }
}