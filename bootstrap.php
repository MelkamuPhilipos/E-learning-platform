<?php

declare(strict_types=1);

spl_autoload_register(function (string $class): void {
    
    $map = [
        'Core\\'       => __DIR__ . '/core/',
        'Modules\\'    => __DIR__ . '/modules/',
        'Middleware\\' => __DIR__ . '/middleware/',
        'Utils\\'      => __DIR__ . '/utils/',
    ];

    foreach ($map as $prefix => $base) {
        if (str_starts_with($class, $prefix)) {
            $relative = substr($class, strlen($prefix));
            $file     = $base . str_replace('\\', '/', $relative) . '.php';
            if (file_exists($file)) {
                require_once $file;
                return;
            }
        }
    }
});

require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/config/database.php';

set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): bool {
    if (!(error_reporting() & $errno)) {
        return false;
    }
    $logger = new Utils\Logger();
    $logger->error("PHP Error [$errno]: $errstr in $errfile:$errline");
    return true;
});

set_exception_handler(function (Throwable $e): void {
    $logger = new Utils\Logger();
    $logger->error('Uncaught Exception: ' . $e->getMessage(), [
        'file'  => $e->getFile(),
        'line'  => $e->getLine(),
        'trace' => $e->getTraceAsString(),
    ]);

    if (!headers_sent()) {
        header('Content-Type: application/json', true, 500);
    }

    $body = ['success' => false, 'message' => 'Internal server error'];
    if (APP_DEBUG) {
        $body['debug'] = $e->getMessage();
        $body['trace'] = explode("\n", $e->getTraceAsString());
    }
    echo json_encode($body);
    exit;
});

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_secure',   '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime',  (string) SESSION_LIFETIME);
    session_start();
}