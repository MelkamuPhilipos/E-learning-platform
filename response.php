<?php

namespace Core;

class Response {

    public static function json(mixed $data, int $statusCode = 200): never {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code($statusCode);
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function success(mixed $data = null, string $message = 'Success', int $statusCode = 200): never {
        self::json([
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ], $statusCode);
    }

    public static function created(mixed $data = null, string $message = 'Created successfully'): never {
        self::success($data, $message, 201);
    }

    public static function error(string $message, int $statusCode = 400, array $errors = []): never {
        $body = [
            'success' => false,
            'message' => $message,
        ];
        if (!empty($errors)) {
            $body['errors'] = $errors;
        }
        self::json($body, $statusCode);
    }

    public static function unauthorized(string $message = 'Unauthorized'): never {
        self::error($message, 401);
    }

    public static function forbidden(string $message = 'Forbidden'): never {
        self::error($message, 403);
    }

    public static function notFound(string $message = 'Not found'): never {
        self::error($message, 404);
    }

    public static function validationError(array $errors, string $message = 'Validation failed'): never {
        self::error($message, 422, $errors);
    }

    public static function paginated(array $items, int $total, int $page, int $perPage, string $message = 'Success'): never {
        self::json([
            'success'    => true,
            'message'    => $message,
            'data'       => $items,
            'pagination' => [
                'total'        => $total,
                'per_page'     => $perPage,
                'current_page' => $page,
                'last_page'    => (int) ceil($total / max($perPage, 1)),
                'from'         => $total === 0 ? 0 : ($page - 1) * $perPage + 1,
                'to'           => min($page * $perPage, $total),
            ],
        ]);
    }
}