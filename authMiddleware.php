<?php

namespace Middleware;

use Core\Response;
use Utils\JWT;

/**
 * Authentication Middleware
 * Validates JWT Bearer token and attaches user context to request
 */
class AuthMiddleware {

    private static ?array $currentUser = null;

    /**
     * Require any authenticated user
     */
    public static function require(): array {
        return self::resolve(null);
    }

    /**
     * Require a specific role (or array of roles)
     */
    public static function requireRole(string|array $roles): array {
        return self::resolve($roles);
    }

    /**
     * Get the currently authenticated user (after middleware ran)
     */
    public static function user(): ?array {
        return self::$currentUser;
    }

    /**
     * Get the current user ID
     */
    public static function id(): ?int {
        return self::$currentUser ? (int) self::$currentUser['id'] : null;
    }

    /**
     * Check if current user has a role
     */
    public static function hasRole(string $role): bool {
        return (self::$currentUser['role'] ?? '') === $role;
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    private static function resolve(?array $roles): array {
        // Get token
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        $token  = null;
        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
            $token = $m[1];
        }

        if (!$token) {
            Response::unauthorized('No authentication token provided.');
        }

        // Verify token
        try {
            $payload = JWT::decode($token);
        } catch (\RuntimeException $e) {
            Response::unauthorized('Invalid or expired token: ' . $e->getMessage());
        }

        // Load user from DB (lightweight query)
        $db   = \Database::getInstance();
        $user = $db->fetchOne(
            "SELECT id, uuid, role, first_name, last_name, email, avatar, is_active, is_verified
             FROM users WHERE id = ? AND deleted_at IS NULL",
            [(int) ($payload['sub'] ?? 0)]
        );

        if (!$user) {
            Response::unauthorized('User not found.');
        }

        if (!$user['is_active']) {
            Response::forbidden('Your account has been suspended.');
        }

        // Role check
        if ($roles !== null) {
            $allowed = (array) $roles;
            if (!in_array($user['role'], $allowed, true)) {
                Response::forbidden('You do not have permission to access this resource.');
            }
        }

        self::$currentUser = $user;
        return $user;
    }
}