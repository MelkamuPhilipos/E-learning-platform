<?php

namespace Modules\Auth;

use Core\{Request, Response, Validator};
use Database;
use Middleware\{AuthMiddleware, RateLimiter};
use Utils\{Helpers, JWT, Mailer, Logger};

/**
 * Authentication Controller
 * Handles: register, login, logout, email verification,
 *          password reset, token refresh, profile fetch,
 *          two-factor authentication (TOTP), social / OAuth login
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

        if ($user && $user['locked_until'] && strtotime($user['locked_until']) > time()) {
            $wait = ceil((strtotime($user['locked_until']) - time()) / 60);
            Response::error("Account temporarily locked. Try again in {$wait} minute(s).", 429);
        }

        if (!$user || !Helpers::verifyPassword($req->input('password'), $user['password_hash'])) {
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

        // If 2FA is enabled, issue a short-lived pre-auth token instead of full tokens
        $tfa = $this->db->fetchOne(
            "SELECT * FROM user_two_factor WHERE user_id = ? AND is_enabled = 1",
            [$user['id']]
        );
        if ($tfa) {
            $preToken = JWT::encode(
                ['sub' => $user['id'], 'type' => 'pre_auth'],
                null,
                300  // 5-minute window to complete 2FA
            );
            Response::success([
                'requires_2fa' => true,
                'pre_auth_token' => $preToken,
            ], 'Two-factor authentication required.');
        }

        // Reset lockout, update last login
        $this->db->update('users', [
            'login_attempts' => 0,
            'locked_until'   => null,
            'last_login_at'  => date('Y-m-d H:i:s'),
        ], 'id = ?', [$user['id']]);

        [$accessToken, $refreshRaw] = $this->issueTokenPair($user);

        Response::success([
            'access_token'  => $accessToken,
            'refresh_token' => $refreshRaw,
            'token_type'    => 'Bearer',
            'expires_in'    => JWT_EXPIRY,
            'user'          => $this->safeUserFields($user),
        ], 'Login successful.');
    }

    // ── POST /api/auth/2fa/verify  (complete login when 2FA is required) ─────
    public function twoFactorVerify(Request $req): never {
        $v = Validator::make($req->all(), [
            'pre_auth_token' => 'required|string',
            'code'           => 'required|string|min:6|max:8',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        // Validate the pre-auth token
        try {
            $payload = JWT::decode($req->input('pre_auth_token'));
        } catch (\Throwable) {
            Response::unauthorized('Pre-auth token is invalid or expired.');
        }

        if (($payload['type'] ?? '') !== 'pre_auth') {
            Response::unauthorized('Invalid token type.');
        }

        $userId = (int) $payload['sub'];
        $user   = $this->db->fetchOne(
            "SELECT * FROM users WHERE id = ? AND deleted_at IS NULL AND is_active = 1",
            [$userId]
        );
        if (!$user) {
            Response::unauthorized('User not found or account suspended.');
        }

        $tfa = $this->db->fetchOne(
            "SELECT * FROM user_two_factor WHERE user_id = ? AND is_enabled = 1",
            [$userId]
        );
        if (!$tfa) {
            Response::error('2FA is not enabled on this account.', 400);
        }

        $code = trim($req->input('code'));

        // Check backup codes first
        if (strlen($code) === 8) {
            $backupCodes = Helpers::jsonDecode($tfa['backup_codes'] ?? '[]', []);
            $codeHash    = hash('sha256', $code);
            $matched     = false;
            $remaining   = [];
            foreach ($backupCodes as $bc) {
                if (!$matched && hash_equals($bc, $codeHash)) {
                    $matched = true;
                } else {
                    $remaining[] = $bc;
                }
            }
            if (!$matched) {
                Response::error('Invalid backup code.', 401);
            }
            $this->db->update('user_two_factor',
                ['backup_codes' => json_encode($remaining)],
                'user_id = ?', [$userId]
            );
        } else {
            // TOTP verification (6-digit)
            if (!$this->verifyTotp($tfa['secret'], $code)) {
                Response::error('Invalid or expired authentication code.', 401);
            }
        }

        $this->db->update('users', [
            'login_attempts' => 0,
            'locked_until'   => null,
            'last_login_at'  => date('Y-m-d H:i:s'),
        ], 'id = ?', [$userId]);

        [$accessToken, $refreshRaw] = $this->issueTokenPair($user);

        Response::success([
            'access_token'  => $accessToken,
            'refresh_token' => $refreshRaw,
            'token_type'    => 'Bearer',
            'expires_in'    => JWT_EXPIRY,
            'user'          => $this->safeUserFields($user),
        ], 'Login successful.');
    }

    // ── POST /api/auth/2fa/setup  (generate TOTP secret, return QR URI) ──────
    public function twoFactorSetup(Request $req): never {
        $user = AuthMiddleware::require();

        $existing = $this->db->fetchOne(
            "SELECT * FROM user_two_factor WHERE user_id = ?",
            [$user['id']]
        );
        if ($existing && $existing['is_enabled']) {
            Response::error('Two-factor authentication is already enabled.', 409);
        }

        // Generate a base32-encoded random secret (20 bytes = 160 bits)
        $secret    = $this->generateTotpSecret();
        $label     = rawurlencode(APP_NAME . ':' . $user['email']);
        $issuer    = rawurlencode(APP_NAME);
        $qrUri     = "otpauth://totp/{$label}?secret={$secret}&issuer={$issuer}&algorithm=SHA1&digits=6&period=30";

        if ($existing) {
            $this->db->update('user_two_factor',
                ['secret' => $secret, 'is_enabled' => 0, 'backup_codes' => null],
                'user_id = ?', [$user['id']]
            );
        } else {
            $this->db->insert('user_two_factor', [
                'user_id'    => $user['id'],
                'secret'     => $secret,
                'is_enabled' => 0,
            ]);
        }

        Response::success([
            'secret' => $secret,
            'qr_uri' => $qrUri,
        ], 'Scan the QR code with your authenticator app, then confirm with /2fa/enable.');
    }

    // ── POST /api/auth/2fa/enable  (confirm setup with a valid TOTP code) ────
    public function twoFactorEnable(Request $req): never {
        $user = AuthMiddleware::require();

        $v = Validator::make($req->all(), ['code' => 'required|string|size:6']);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $tfa = $this->db->fetchOne(
            "SELECT * FROM user_two_factor WHERE user_id = ? AND is_enabled = 0",
            [$user['id']]
        );
        if (!$tfa) {
            Response::error('No pending 2FA setup found. Call /2fa/setup first.', 400);
        }

        if (!$this->verifyTotp($tfa['secret'], $req->input('code'))) {
            Response::error('Invalid code. Please try again.', 401);
        }

        // Generate 10 one-time backup codes
        $backupCodes    = [];
        $backupHashes   = [];
        for ($i = 0; $i < 10; $i++) {
            $plain          = strtoupper(bin2hex(random_bytes(4)));
            $backupCodes[]  = $plain;
            $backupHashes[] = hash('sha256', $plain);
        }

        $this->db->update('user_two_factor', [
            'is_enabled'   => 1,
            'backup_codes' => json_encode($backupHashes),
            'enabled_at'   => date('Y-m-d H:i:s'),
        ], 'user_id = ?', [$user['id']]);

        Response::success([
            'backup_codes' => $backupCodes,
        ], 'Two-factor authentication enabled. Save your backup codes — they will not be shown again.');
    }

    // ── DELETE /api/auth/2fa/disable  (requires current password) ────────────
    public function twoFactorDisable(Request $req): never {
        $user = AuthMiddleware::require();

        $v = Validator::make($req->all(), ['password' => 'required|string']);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $full = $this->db->fetchOne("SELECT password_hash FROM users WHERE id = ?", [$user['id']]);
        if (!Helpers::verifyPassword($req->input('password'), $full['password_hash'])) {
            Response::error('Incorrect password.', 401);
        }

        $this->db->update('user_two_factor',
            ['is_enabled' => 0, 'backup_codes' => null],
            'user_id = ?', [$user['id']]
        );

        Response::success(null, 'Two-factor authentication disabled.');
    }

    // ── GET /api/auth/2fa/status ──────────────────────────────────────────────
    public function twoFactorStatus(): never {
        $user = AuthMiddleware::require();

        $tfa = $this->db->fetchOne(
            "SELECT is_enabled, enabled_at FROM user_two_factor WHERE user_id = ?",
            [$user['id']]
        );

        Response::success([
            'is_enabled' => $tfa ? (bool) $tfa['is_enabled'] : false,
            'enabled_at' => $tfa['enabled_at'] ?? null,
        ]);
    }

    // ── POST /api/auth/social  (Google / Facebook / GitHub OAuth) ─────────────
    // Expects the frontend to complete the OAuth flow and send the provider + access token.
    // The backend verifies the token with the provider and upserts the user.
    public function socialLogin(Request $req): never {
        (new RateLimiter())->check('social_login', $req->ip(), 30, 3600);

        $v = Validator::make($req->all(), [
            'provider'       => 'required|in:google,facebook,github',
            'access_token'   => 'required|string',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $provider = $req->input('provider');
        $token    = $req->input('access_token');

        // Verify the token with the OAuth provider and get user info
        $providerUser = match ($provider) {
            'google'   => $this->verifyGoogleToken($token),
            'facebook' => $this->verifyFacebookToken($token),
            'github'   => $this->verifyGithubToken($token),
        };

        if (!$providerUser) {
            Response::error('Could not verify social login token.', 401);
        }

        $providerId = $providerUser['id'];
        $email      = strtolower(trim($providerUser['email'] ?? ''));

        // Look for existing social identity
        $identity = $this->db->fetchOne(
            "SELECT * FROM social_identities WHERE provider = ? AND provider_user_id = ?",
            [$provider, $providerId]
        );

        $this->db->beginTransaction();
        try {
            if ($identity) {
                // Known social identity — load the linked user
                $user = $this->db->fetchOne(
                    "SELECT * FROM users WHERE id = ? AND deleted_at IS NULL",
                    [$identity['user_id']]
                );
                if (!$user) {
                    $this->db->rollback();
                    Response::error('Linked account not found.', 404);
                }
                if (!$user['is_active']) {
                    $this->db->rollback();
                    Response::forbidden('Account suspended.');
                }
                // Keep provider data fresh
                $this->db->update('social_identities', [
                    'access_token' => $token,
                    'name'         => $providerUser['name'] ?? null,
                    'avatar_url'   => $providerUser['avatar'] ?? null,
                    'updated_at'   => date('Y-m-d H:i:s'),
                ], 'id = ?', [$identity['id']]);
            } else {
                // New social identity — find or create the user account
                $user = $email ? $this->db->fetchOne(
                    "SELECT * FROM users WHERE email = ? AND deleted_at IS NULL",
                    [$email]
                ) : null;

                if (!$user) {
                    // Create new account
                    $nameParts = explode(' ', $providerUser['name'] ?? 'New User', 2);
                    $userId = $this->db->insert('users', [
                        'uuid'        => Helpers::uuid(),
                        'role'        => ROLE_STUDENT,
                        'first_name'  => $nameParts[0],
                        'last_name'   => $nameParts[1] ?? '',
                        'email'       => $email ?: (Helpers::uuid() . '@social.invalid'),
                        'password_hash' => Helpers::hashPassword(bin2hex(random_bytes(24))),
                        'avatar'      => $providerUser['avatar'] ?? null,
                        'is_verified' => 1,  // social accounts are pre-verified
                    ]);
                    $user = $this->db->fetchOne("SELECT * FROM users WHERE id = ?", [$userId]);
                } elseif (!$user['is_active']) {
                    $this->db->rollback();
                    Response::forbidden('Account suspended.');
                }

                // Link the social identity
                $this->db->insert('social_identities', [
                    'user_id'          => $user['id'],
                    'provider'         => $provider,
                    'provider_user_id' => $providerId,
                    'access_token'     => $token,
                    'name'             => $providerUser['name'] ?? null,
                    'avatar_url'       => $providerUser['avatar'] ?? null,
                ]);
            }

            $this->db->update('users', [
                'last_login_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$user['id']]);

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            $this->logger->error('Social login failed', ['error' => $e->getMessage()]);
            Response::error('Social login failed. Please try again.');
        }

        [$accessToken, $refreshRaw] = $this->issueTokenPair($user);

        Response::success([
            'access_token'  => $accessToken,
            'refresh_token' => $refreshRaw,
            'token_type'    => 'Bearer',
            'expires_in'    => JWT_EXPIRY,
            'user'          => $this->safeUserFields($user),
        ], 'Social login successful.');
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
            'password_hash'         => Helpers::hashPassword($req->input('password')),
            'password_reset_token'  => null,
            'password_reset_expiry' => null,
            'login_attempts'        => 0,
            'locked_until'          => null,
        ], 'id = ?', [$user['id']]);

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

        $full['two_factor_enabled'] = (bool) $this->db->count(
            'user_two_factor', 'user_id = ? AND is_enabled = 1', [$user['id']]
        );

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

    // ── Private helpers ───────────────────────────────────────────────────────

    private function issueTokenPair(array $user): array {
        $accessToken = JWT::encode(['sub' => $user['id'], 'role' => $user['role']], null, JWT_EXPIRY);
        $refreshRaw  = JWT::randomToken(48);
        $refreshHash = hash('sha256', $refreshRaw);

        $this->db->insert('refresh_tokens', [
            'user_id'    => $user['id'],
            'token_hash' => $refreshHash,
            'expires_at' => date('Y-m-d H:i:s', time() + REFRESH_EXPIRY),
        ]);

        return [$accessToken, $refreshRaw];
    }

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

    // ── TOTP helpers (RFC 6238 / Google Authenticator compatible) ─────────────

    private function generateTotpSecret(): string {
        $base32Chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret      = '';
        $bytes        = random_bytes(20);
        $n            = strlen($bytes);
        $buffer       = 0;
        $bitsLeft     = 0;

        for ($i = 0; $i < $n; $i++) {
            $buffer   = ($buffer << 8) | ord($bytes[$i]);
            $bitsLeft += 8;
            while ($bitsLeft >= 5) {
                $bitsLeft -= 5;
                $secret   .= $base32Chars[($buffer >> $bitsLeft) & 0x1F];
            }
        }

        return $secret;
    }

    private function base32Decode(string $secret): string {
        $base32Chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret      = strtoupper($secret);
        $buffer      = 0;
        $bitsLeft    = 0;
        $result      = '';

        for ($i = 0; $i < strlen($secret); $i++) {
            $val = strpos($base32Chars, $secret[$i]);
            if ($val === false) continue;
            $buffer   = ($buffer << 5) | $val;
            $bitsLeft += 5;
            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $result   .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        return $result;
    }

    private function verifyTotp(string $secret, string $code, int $window = 1): bool {
        $key      = $this->base32Decode($secret);
        $timeStep = intdiv(time(), 30);

        for ($offset = -$window; $offset <= $window; $offset++) {
            $t    = pack('N*', 0) . pack('N*', $timeStep + $offset);
            $hash = hash_hmac('sha1', $t, $key, true);
            $idx  = ord($hash[19]) & 0x0F;
            $otp  = (
                ((ord($hash[$idx])   & 0x7F) << 24) |
                ((ord($hash[$idx+1]) & 0xFF) << 16) |
                ((ord($hash[$idx+2]) & 0xFF) << 8)  |
                 (ord($hash[$idx+3]) & 0xFF)
            ) % 1_000_000;

            if (hash_equals((string) str_pad($otp, 6, '0', STR_PAD_LEFT), $code)) {
                return true;
            }
        }

        return false;
    }

    // ── Social provider token verification ────────────────────────────────────

    private function verifyGoogleToken(string $token): ?array {
        $url  = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($token);
        $resp = $this->httpGet($url);
        if (!$resp || isset($resp['error'])) return null;
        return [
            'id'     => $resp['sub'],
            'email'  => $resp['email'] ?? null,
            'name'   => trim(($resp['given_name'] ?? '') . ' ' . ($resp['family_name'] ?? '')),
            'avatar' => $resp['picture'] ?? null,
        ];
    }

    private function verifyFacebookToken(string $token): ?array {
        $url  = 'https://graph.facebook.com/me?fields=id,name,email,picture&access_token=' . urlencode($token);
        $resp = $this->httpGet($url);
        if (!$resp || isset($resp['error'])) return null;
        return [
            'id'     => $resp['id'],
            'email'  => $resp['email'] ?? null,
            'name'   => $resp['name'] ?? null,
            'avatar' => $resp['picture']['data']['url'] ?? null,
        ];
    }

    private function verifyGithubToken(string $token): ?array {
        $user  = $this->httpGet('https://api.github.com/user', ["Authorization: token $token"]);
        if (!$user || isset($user['message'])) return null;
        $email = null;
        if (empty($user['email'])) {
            $emails = $this->httpGet('https://api.github.com/user/emails', ["Authorization: token $token"]);
            if (is_array($emails)) {
                foreach ($emails as $e) {
                    if (!empty($e['primary']) && !empty($e['verified'])) {
                        $email = $e['email'];
                        break;
                    }
                }
            }
        } else {
            $email = $user['email'];
        }
        return [
            'id'     => (string) $user['id'],
            'email'  => $email,
            'name'   => $user['name'] ?? $user['login'],
            'avatar' => $user['avatar_url'] ?? null,
        ];
    }

    private function httpGet(string $url, array $headers = []): ?array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $headers),
            CURLOPT_USERAGENT      => APP_NAME . '/1.0',
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
        if (!$body) return null;
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : null;
    }
}