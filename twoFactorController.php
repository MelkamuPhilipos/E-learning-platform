<?php

namespace Modules\Auth;

use Core\{Request, Response, Validator};
use Database;
use Middleware\{AuthMiddleware, RateLimiter};
use Utils\{Helpers, JWT, Mailer, Logger};

/**
 * Two-Factor Authentication Controller
 * Supports email/SMS OTP-based 2FA (no external TOTP app required for the
 * basic implementation; a future iteration can add TOTP via OTPHP library).
 *
 * Routes:
 *   POST   /api/auth/two-factor/enable      – generate and send OTP, enable 2FA
 *   POST   /api/auth/two-factor/disable     – disable 2FA for account
 *   POST   /api/auth/two-factor             – verify OTP code (during login)
 *
 * Social Login (OAuth redirect, provider is google|github|facebook):
 *   GET    /api/auth/social-login/{provider}       – redirect to OAuth provider
 *   GET    /api/auth/social-login/{provider}/callback – OAuth callback
 */
class TwoFactorController {

    private Database $db;
    private Mailer   $mailer;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->mailer = new Mailer();
        $this->logger = new Logger();
    }

    // ── POST /api/auth/two-factor/enable ─────────────────────────────────────
    // Sends an OTP to the user's email and marks 2FA as pending activation.
    public function enable(Request $req): never {
        $user = AuthMiddleware::requireAuth();

        $otp     = (string) random_int(100000, 999999);
        $expires = date('Y-m-d H:i:s', strtotime('+10 minutes'));

        $this->db->update('users', [
            'two_factor_code'        => password_hash($otp, PASSWORD_BCRYPT, ['cost' => 10]),
            'two_factor_expires_at'  => $expires,
            'two_factor_enabled'     => 0, // Not yet confirmed
        ], 'id = ?', [$user['id']]);

        $this->mailer->sendTwoFactorCode($user, $otp);

        Response::success(null, 'A verification code has been sent to your email address.');
    }

    // ── POST /api/auth/two-factor ─────────────────────────────────────────────
    // Verifies OTP during login (when 2FA is active) OR confirms 2FA activation.
    public function verify(Request $req): never {
        (new RateLimiter())->check('2fa', $req->ip(), 5, 300);

        $v = Validator::make($req->all(), [
            'code' => 'required|string|min:6|max:6',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        // During login flow, the user_id is stored in a temporary session key
        $userId = $_SESSION['2fa_pending_user_id'] ?? null;

        // Alternatively, if the user is already authenticated (enabling 2FA)
        if (!$userId) {
            $currentUser = AuthMiddleware::requireAuth();
            $userId      = $currentUser['id'];
        }

        $user = $this->db->fetchOne("SELECT * FROM users WHERE id = ?", [$userId]);
        if (!$user) {
            Response::error('Invalid session. Please log in again.', 401);
        }

        // Check expiry
        if (!$user['two_factor_expires_at'] || strtotime($user['two_factor_expires_at']) < time()) {
            Response::error('Verification code has expired. Please request a new one.', 422);
        }

        // Verify code
        if (!password_verify($req->input('code'), $user['two_factor_code'] ?? '')) {
            Response::error('Invalid verification code.', 422);
        }

        // Clear OTP and enable 2FA
        $this->db->update('users', [
            'two_factor_code'       => null,
            'two_factor_expires_at' => null,
            'two_factor_enabled'    => 1,
        ], 'id = ?', [$userId]);

        // If this was a login-flow 2FA, issue tokens now
        if (isset($_SESSION['2fa_pending_user_id'])) {
            unset($_SESSION['2fa_pending_user_id']);

            [$accessToken, $refreshToken] = $this->issueTokens($user);

            $this->db->update('users', ['last_login_at' => date('Y-m-d H:i:s')], 'id = ?', [$userId]);

            Response::success([
                'access_token'  => $accessToken,
                'refresh_token' => $refreshToken,
                'user'          => $this->publicUser($user),
            ], 'Login successful.');
        }

        Response::success(null, 'Two-factor authentication enabled successfully.');
    }

    // ── POST /api/auth/two-factor/disable ────────────────────────────────────
    public function disable(Request $req): never {
        $user = AuthMiddleware::requireAuth();

        $v = Validator::make($req->all(), [
            'password' => 'required|string',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $dbUser = $this->db->fetchOne("SELECT * FROM users WHERE id = ?", [$user['id']]);
        if (!Helpers::verifyPassword($req->input('password'), $dbUser['password_hash'])) {
            Response::error('Incorrect password.', 422);
        }

        $this->db->update('users', [
            'two_factor_enabled'    => 0,
            'two_factor_code'       => null,
            'two_factor_expires_at' => null,
        ], 'id = ?', [$user['id']]);

        Response::success(null, 'Two-factor authentication disabled.');
    }

    // ── GET /api/auth/social-login/{provider} ─────────────────────────────────
    // Redirects the browser to the OAuth provider's authorization page.
    public function redirectToProvider(Request $req, string $provider): never {
        $provider = strtolower($provider);
        $config   = $this->getProviderConfig($provider);

        $state = bin2hex(random_bytes(16));
        $_SESSION['oauth_state'] = $state;

        $query = http_build_query([
            'client_id'     => $config['client_id'],
            'redirect_uri'  => $config['redirect_uri'],
            'response_type' => 'code',
            'scope'         => $config['scope'],
            'state'         => $state,
        ]);

        header('Location: ' . $config['auth_url'] . '?' . $query);
        exit;
    }

    // ── GET /api/auth/social-login/{provider}/callback ────────────────────────
    public function handleCallback(Request $req, string $provider): never {
        $provider = strtolower($provider);

        // Validate state (CSRF protection)
        $state = $req->query('state');
        if (!$state || $state !== ($_SESSION['oauth_state'] ?? '')) {
            Response::error('Invalid OAuth state parameter.', 422);
        }
        unset($_SESSION['oauth_state']);

        $code = $req->query('code');
        if (!$code) {
            Response::error('Authorization code not provided.', 422);
        }

        $config    = $this->getProviderConfig($provider);
        $tokenData = $this->exchangeCodeForToken($config, $code);

        if (empty($tokenData['access_token'])) {
            Response::error('Failed to obtain access token from provider.', 502);
        }

        $providerUser = $this->fetchProviderUser($provider, $tokenData['access_token'], $config);

        if (empty($providerUser['email'])) {
            Response::error('Could not retrieve email from provider.', 422);
        }

        // Find or create user
        $existing = $this->db->fetchOne(
            "SELECT * FROM users WHERE email = ? AND deleted_at IS NULL",
            [strtolower($providerUser['email'])]
        );

        $this->db->beginTransaction();
        try {
            if ($existing) {
                $userId = $existing['id'];
                // Update avatar if not already set
                if (!$existing['avatar'] && !empty($providerUser['avatar'])) {
                    $this->db->update('users', ['avatar' => $providerUser['avatar']], 'id = ?', [$userId]);
                }
            } else {
                // Create new user from social profile
                $userId = $this->db->insert('users', [
                    'uuid'        => Helpers::uuid(),
                    'role'        => ROLE_STUDENT,
                    'first_name'  => $providerUser['first_name'] ?? 'User',
                    'last_name'   => $providerUser['last_name']  ?? '',
                    'email'       => strtolower($providerUser['email']),
                    'password_hash' => Helpers::hashPassword(bin2hex(random_bytes(20))),
                    'avatar'      => $providerUser['avatar'] ?? null,
                    'is_verified' => 1, // Email verified via OAuth provider
                ]);
            }

            $this->db->update('users', ['last_login_at' => date('Y-m-d H:i:s')], 'id = ?', [$userId]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            $this->logger->error('Social login failed', ['error' => $e->getMessage()]);
            Response::error('Social login failed. Please try again.');
        }

        $user = $this->db->fetchOne("SELECT * FROM users WHERE id = ?", [$userId]);
        [$accessToken, $refreshToken] = $this->issueTokens($user);

        // Redirect to frontend with tokens in query string (or use cookie-based)
        $frontendUrl = (getenv('FRONTEND_URL') ?: 'http://localhost:3000');
        header("Location: $frontendUrl/auth/callback?access_token=$accessToken&refresh_token=$refreshToken");
        exit;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────
    private function getProviderConfig(string $provider): array {
        $configs = [
            'google' => [
                'client_id'     => getenv('GOOGLE_CLIENT_ID')     ?: '',
                'client_secret' => getenv('GOOGLE_CLIENT_SECRET') ?: '',
                'redirect_uri'  => (getenv('APP_URL') ?: '') . '/api/auth/social-login/google/callback',
                'auth_url'      => 'https://accounts.google.com/o/oauth2/v2/auth',
                'token_url'     => 'https://oauth2.googleapis.com/token',
                'user_url'      => 'https://www.googleapis.com/oauth2/v3/userinfo',
                'scope'         => 'openid email profile',
            ],
            'github' => [
                'client_id'     => getenv('GITHUB_CLIENT_ID')     ?: '',
                'client_secret' => getenv('GITHUB_CLIENT_SECRET') ?: '',
                'redirect_uri'  => (getenv('APP_URL') ?: '') . '/api/auth/social-login/github/callback',
                'auth_url'      => 'https://github.com/login/oauth/authorize',
                'token_url'     => 'https://github.com/login/oauth/access_token',
                'user_url'      => 'https://api.github.com/user',
                'scope'         => 'read:user user:email',
            ],
            'facebook' => [
                'client_id'     => getenv('FACEBOOK_CLIENT_ID')     ?: '',
                'client_secret' => getenv('FACEBOOK_CLIENT_SECRET') ?: '',
                'redirect_uri'  => (getenv('APP_URL') ?: '') . '/api/auth/social-login/facebook/callback',
                'auth_url'      => 'https://www.facebook.com/v18.0/dialog/oauth',
                'token_url'     => 'https://graph.facebook.com/v18.0/oauth/access_token',
                'user_url'      => 'https://graph.facebook.com/me?fields=id,name,email,picture',
                'scope'         => 'email public_profile',
            ],
        ];

        if (!isset($configs[$provider])) {
            Response::error("Unsupported OAuth provider: $provider", 422);
        }
        return $configs[$provider];
    }

    private function exchangeCodeForToken(array $config, string $code): array {
        $ch = curl_init($config['token_url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query([
                'client_id'     => $config['client_id'],
                'client_secret' => $config['client_secret'],
                'code'          => $code,
                'redirect_uri'  => $config['redirect_uri'],
                'grant_type'    => 'authorization_code',
            ]),
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
        return json_decode($body ?: '{}', true) ?: [];
    }

    private function fetchProviderUser(string $provider, string $accessToken, array $config): array {
        $ch = curl_init($config['user_url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                "Authorization: Bearer $accessToken",
                'User-Agent: EduPlatform/1.0',
            ],
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
        $data = json_decode($body ?: '{}', true) ?: [];

        // Normalize provider-specific fields
        return match($provider) {
            'google'   => [
                'email'      => $data['email'] ?? '',
                'first_name' => $data['given_name'] ?? ($data['name'] ?? ''),
                'last_name'  => $data['family_name'] ?? '',
                'avatar'     => $data['picture'] ?? null,
            ],
            'github'   => [
                'email'      => $data['email'] ?? '',
                'first_name' => explode(' ', $data['name'] ?? 'GitHub')[0],
                'last_name'  => implode(' ', array_slice(explode(' ', $data['name'] ?? ''), 1)),
                'avatar'     => $data['avatar_url'] ?? null,
            ],
            'facebook' => [
                'email'      => $data['email'] ?? '',
                'first_name' => $data['first_name'] ?? '',
                'last_name'  => $data['last_name'] ?? '',
                'avatar'     => $data['picture']['data']['url'] ?? null,
            ],
            default    => [],
        };
    }

    private function issueTokens(array $user): array {
        $payload      = ['sub' => $user['id'], 'role' => $user['role'], 'uuid' => $user['uuid']];
        $accessToken  = JWT::encode($payload, JWT_SECRET, JWT_EXPIRY);
        $refreshRaw   = JWT::randomToken();
        $this->db->insert('refresh_tokens', [
            'user_id'    => $user['id'],
            'token_hash' => hash('sha256', $refreshRaw),
            'expires_at' => date('Y-m-d H:i:s', time() + REFRESH_EXPIRY),
        ]);
        return [$accessToken, $refreshRaw];
    }

    private function publicUser(array $user): array {
        return [
            'id'         => $user['id'],
            'uuid'       => $user['uuid'],
            'role'       => $user['role'],
            'first_name' => $user['first_name'],
            'last_name'  => $user['last_name'],
            'email'      => $user['email'],
            'avatar'     => $user['avatar'],
            'is_verified'=> (bool) $user['is_verified'],
        ];
    }
}
