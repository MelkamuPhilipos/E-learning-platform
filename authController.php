<?php

namespace Modules\Auth;

use Core\{Request, Response, Validator};
use Database;
use Middleware\{AuthMiddleware, RateLimiter};
use Utils\{Helpers, JWT, Mailer, Logger};

/**
 * Authentication Controller
 * Handles: register, login, logout, email verification,
 *          password reset, token refresh, profile fetch
 */
class AuthController {

    private Database $db;
    private Mailer   $mailer;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->mailer = new Mailer();
        $this->logger = new Logger();
    }

    // ── POST /api/auth/register ───────────────────────────────────────────────
    public function register(Request $req): never {
        (new RateLimiter())->check('register', $req->ip(), 10, 3600);

        $v = Validator::make($req->all(), [
            'first_name' => 'required|string|max:80',
            'last_name'  => 'required|string|max:80',
            'email'      => 'required|email|max:191',
            'password'   => 'required|string|min:8|confirmed',
            'role'       => 'nullable|in:student,instructor',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        // Unique email
        if ($this->db->count('users', 'email = ?', [$req->input('email')]) > 0) {
            Response::error('Email address is already registered.', 409);
        }

        $role  = $req->input('role', ROLE_STUDENT);
        $token = JWT::randomToken();
        $uuid  = Helpers::uuid();

        $this->db->beginTransaction();
        try {
            $userId = $this->db->insert('users', [
                'uuid'               => $uuid,
                'role'               => $role,
                'first_name'         => trim($req->input('first_name')),
                'last_name'          => trim($req->input('last_name')),
                'email'              => strtolower(trim($req->input('email'))),
                'password_hash'      => Helpers::hashPassword($req->input('password')),
                'email_verify_token' => $token,
            ]);

            // Create instructor profile if registering as instructor
            if ($role === ROLE_INSTRUCTOR) {
                $this->db->insert('instructor_profiles', [
                    'user_id'         => $userId,
                    'approval_status' => 'pending',
                ]);
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            $this->logger->error('Registration failed', ['error' => $e->getMessage()]);
            Response::error('Registration failed. Please try again.');
        }

        $user = $this->db->fetchOne("SELECT * FROM users WHERE id = ?", [$userId]);
        $this->mailer->sendWelcome($user);
        $this->mailer->sendEmailVerification($user, $token);

        $this->logger->info('User registered', ['id' => $userId, 'role' => $role]);

        Response::created(
            ['user_id' => $userId, 'uuid' => $uuid],
            'Registration successful. Please check your email to verify your account.'
        );
    }

    // ── POST /api/auth/login ──────────────────────────────────────────────────
    public function login(Request $req): never {
        (new RateLimiter())->check('login', $req->ip(), 20, 900);

        $v = Validator::make($req->all(), [
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $email = strtolower(trim($req->input('email')));
        $user  = $this->db->fetchOne(
            "SELECT * FROM users WHERE email = ? AND deleted_at IS NULL",
            [$email]
        );

        // Account lockout check
        if ($user && $user['locked_until'] && strtotime($user['locked_until']) > time()) {
            $wait = ceil((strtotime($user['locked_until']) - time()) / 60);
            Response::error("Account temporarily locked. Try again in {$wait} minute(s).", 429);
        }

        if (!$user || !Helpers::verifyPassword($req->input('password'), $user['password_hash'])) {
            // Increment failed attempts
            if ($user) {
                $attempts = $user['login_attempts'] + 1;
                $lock     = $attempts >= MAX_LOGIN_ATTEMPTS
                    ? date('Y-m-d H:i:s', time() + LOCKOUT_DURATION)
                    : null;
                $this->db->update('users',
                    ['login_attempts' => $attempts, 'locked_until' => $lock],
                    'id = ?', [$user['id']]
                );
            }
            Response::error('Invalid email or password.', 401);
        }

        if (!$user['is_active']) {
            Response::forbidden('Your account has been suspended. Contact support.');
        }

        // Issue tokens
        $accessToken  = JWT::encode(['sub' => $user['id'], 'role' => $user['role']], null, JWT_EXPIRY);
        $refreshRaw   = JWT::randomToken(48);
        $refreshHash  = hash('sha256', $refreshRaw);
        $refreshExp   = date('Y-m-d H:i:s', time() + REFRESH_EXPIRY);

        $this->db->insert('refresh_tokens', [
            'user_id'    => $user['id'],
            'token_hash' => $refreshHash,
            'expires_at' => $refreshExp,
        ]);

        // Reset lockout, update last login
        $this->db->update('users', [
            'login_attempts' => 0,
            'locked_until'   => null,
            'last_login_at'  => date('Y-m-d H:i:s'),
        ], 'id = ?', [$user['id']]);

        Response::success([
            'access_token'  => $accessToken,
            'refresh_token' => $refreshRaw,
            'token_type'    => 'Bearer',
            'expires_in'    => JWT_EXPIRY,
            'user'          => $this->safeUserFields($user),
        ], 'Login successful.');
    }

    // ── POST /api/auth/refresh ────────────────────────────────────────────────
    public function refresh(Request $req): never {
        $raw = $req->input('refresh_token');
        if (!$raw) {
            Response::error('Refresh token is required.', 400);
        }

        $hash   = hash('sha256', $raw);
        $record = $this->db->fetchOne(
            "SELECT rt.*, u.role, u.is_active FROM refresh_tokens rt
             JOIN users u ON u.id = rt.user_id
             WHERE rt.token_hash = ? AND rt.revoked = 0 AND rt.expires_at > NOW()",
            [$hash]
        );

        if (!$record) {
            Response::unauthorized('Invalid or expired refresh token.');
        }

        if (!$record['is_active']) {
            Response::forbidden('Account suspended.');
        }

        // Rotate tokens
        $this->db->update('refresh_tokens', ['revoked' => 1], 'id = ?', [$record['id']]);

        $newAccess  = JWT::encode(['sub' => $record['user_id'], 'role' => $record['role']], null, JWT_EXPIRY);
        $newRawRef  = JWT::randomToken(48);
        $newHash    = hash('sha256', $newRawRef);

        $this->db->insert('refresh_tokens', [
            'user_id'    => $record['user_id'],
            'token_hash' => $newHash,
            'expires_at' => date('Y-m-d H:i:s', time() + REFRESH_EXPIRY),
        ]);

        Response::success([
            'access_token'  => $newAccess,
            'refresh_token' => $newRawRef,
            'expires_in'    => JWT_EXPIRY,
        ]);
    }

    // ── POST /api/auth/logout ─────────────────────────────────────────────────
    public function logout(Request $req): never {
        AuthMiddleware::require();

        $raw = $req->input('refresh_token');
        if ($raw) {
            $hash = hash('sha256', $raw);
            $this->db->update('refresh_tokens', ['revoked' => 1], 'token_hash = ?', [$hash]);
        }

        Response::success(null, 'Logged out successfully.');
    }

    // ── POST /api/auth/verify-email ───────────────────────────────────────────
    public function verifyEmail(Request $req): never {
        $token = $req->input('token');
        if (!$token) {
            Response::error('Verification token is required.');
        }

        $user = $this->db->fetchOne(
            "SELECT id FROM users WHERE email_verify_token = ? AND is_verified = 0",
            [$token]
        );

        if (!$user) {
            Response::error('Invalid or expired verification token.', 400);
        }

        $this->db->update('users', [
            'is_verified'        => 1,
            'email_verify_token' => null,
        ], 'id = ?', [$user['id']]);

        Response::success(null, 'Email verified successfully. You can now log in.');
    }

    // ── POST /api/auth/forgot-password ───────────────────────────────────────
    public function forgotPassword(Request $req): never {
        (new RateLimiter())->check('forgot', $req->ip(), 5, 3600);

        $email = strtolower(trim($req->input('email', '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('A valid email address is required.');
        }

        $user = $this->db->fetchOne("SELECT * FROM users WHERE email = ? AND deleted_at IS NULL", [$email]);

        // Always respond the same to prevent email enumeration
        if ($user) {
            $token  = JWT::randomToken();
            $expiry = date('Y-m-d H:i:s', time() + 3600);

            $this->db->update('users', [
                'password_reset_token'  => hash('sha256', $token),
                'password_reset_expiry' => $expiry,
            ], 'id = ?', [$user['id']]);

            $this->mailer->sendPasswordReset($user, $token);
        }

        Response::success(null, 'If that email exists in our system, a reset link has been sent.');
    }

    // ── POST /api/auth/reset-password ────────────────────────────────────────
    public function resetPassword(Request $req): never {
        $v = Validator::make($req->all(), [
            'token'    => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $hashed = hash('sha256', $req->input('token'));
        $user   = $this->db->fetchOne(
            "SELECT id FROM users
             WHERE password_reset_token = ? AND password_reset_expiry > NOW() AND deleted_at IS NULL",
            [$hashed]
        );

        if (!$user) {
            Response::error('Invalid or expired reset token.', 400);
        }

        $this->db->update('users', [
            'password_hash'        => Helpers::hashPassword($req->input('password')),
            'password_reset_token' => null,
            'password_reset_expiry'=> null,
            'login_attempts'       => 0,
            'locked_until'         => null,
        ], 'id = ?', [$user['id']]);

        // Revoke all refresh tokens for security
        $this->db->update('refresh_tokens', ['revoked' => 1], 'user_id = ?', [$user['id']]);

        Response::success(null, 'Password reset successfully. You can now log in.');
    }

    // ── GET /api/auth/me ──────────────────────────────────────────────────────
    public function me(): never {
        $user = AuthMiddleware::require();

        $full = $this->db->fetchOne(
            "SELECT u.*, ip.headline, ip.expertise, ip.approval_status
             FROM users u
             LEFT JOIN instructor_profiles ip ON ip.user_id = u.id
             WHERE u.id = ?",
            [$user['id']]
        );

        unset($full['password_hash'], $full['email_verify_token'],
              $full['password_reset_token'], $full['password_reset_expiry']);

        Response::success($full);
    }

    // ── PUT /api/auth/change-password ─────────────────────────────────────────
    public function changePassword(Request $req): never {
        $user = AuthMiddleware::require();

        $v = Validator::make($req->all(), [
            'current_password' => 'required|string',
            'password'         => 'required|string|min:8|confirmed',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $full = $this->db->fetchOne("SELECT password_hash FROM users WHERE id = ?", [$user['id']]);

        if (!Helpers::verifyPassword($req->input('current_password'), $full['password_hash'])) {
            Response::error('Current password is incorrect.', 401);
        }

        $this->db->update('users', [
            'password_hash' => Helpers::hashPassword($req->input('password')),
        ], 'id = ?', [$user['id']]);

        Response::success(null, 'Password changed successfully.');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function safeUserFields(array $user): array {
        return [
            'id'          => $user['id'],
            'uuid'        => $user['uuid'],
            'role'        => $user['role'],
            'first_name'  => $user['first_name'],
            'last_name'   => $user['last_name'],
            'email'       => $user['email'],
            'avatar'      => $user['avatar'],
            'is_verified' => (bool) $user['is_verified'],
        ];
    }
}