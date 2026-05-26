<?php

namespace Modules\Admin;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\{Logger, Cache};

/**
 * System Settings & Admin Dashboard Controller
 *
 * Routes:
 *   GET    /api/admin/settings              – get platform settings
 *   POST   /api/admin/settings              – update platform settings
 *   GET    /api/admin/dashboard             – admin dashboard overview summary
 */
class SettingsController {

    private Database $db;
    private Logger   $logger;
    private Cache    $cache;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
        $this->cache  = new Cache();
    }

    // ── GET /api/admin/settings ───────────────────────────────────────────────
    public function index(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $rows = $this->db->fetchAll("SELECT `key`, `value`, `type` FROM settings ORDER BY `group`, `key`");

        // Return as a key => value map for easy frontend consumption
        $settings = [];
        foreach ($rows as $row) {
            $settings[$row['key']] = $this->castValue($row['value'], $row['type']);
        }

        Response::success($settings);
    }

    // ── POST /api/admin/settings ──────────────────────────────────────────────
    public function update(Request $req): never {
        $admin = AuthMiddleware::requireRole(ROLE_ADMIN);

        $data = $req->all();
        if (empty($data)) {
            Response::error('No settings provided.', 422);
        }

        // Validate known safe keys (whitelist approach)
        $allowedKeys = [
            'platform_name', 'platform_tagline', 'platform_logo', 'platform_favicon',
            'contact_email', 'support_email', 'platform_currency',
            'maintenance_mode', 'registration_enabled', 'instructor_self_register',
            'email_verification_required', 'two_factor_enabled',
            'max_upload_size_mb', 'allowed_video_types',
            'platform_fee_percent', 'min_payout_amount',
            'smtp_host', 'smtp_port', 'smtp_user', 'smtp_encryption',
            'cdn_url', 'storage_driver',
            'google_analytics_id', 'facebook_pixel_id',
        ];

        $this->db->beginTransaction();
        try {
            foreach ($data as $key => $value) {
                if (!in_array($key, $allowedKeys, true)) continue; // skip unknown keys

                $existing = $this->db->fetchOne("SELECT id FROM settings WHERE `key` = ?", [$key]);
                if ($existing) {
                    $this->db->update('settings', ['value' => (string)$value], '`key` = ?', [$key]);
                } else {
                    $this->db->insert('settings', [
                        'key'   => $key,
                        'value' => (string) $value,
                        'type'  => is_bool($value) ? 'boolean' : (is_numeric($value) ? 'integer' : 'string'),
                        'group' => 'general',
                    ]);
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            $this->logger->error('Settings update failed', ['error' => $e->getMessage()]);
            Response::error('Failed to save settings.');
        }

        // Clear settings cache
        $this->cache->delete('platform_settings');

        $this->logger->info('Settings updated', ['admin' => $admin['id'], 'keys' => array_keys($data)]);

        Response::success(null, 'Settings saved successfully.');
    }

    // ── GET /api/admin/dashboard ──────────────────────────────────────────────
    public function dashboard(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $cacheKey = 'admin_dashboard_summary';
        $cached   = $this->cache->get($cacheKey);
        if ($cached) {
            Response::success(json_decode($cached, true));
        }

        $totalUsers = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM users WHERE deleted_at IS NULL"
        )['c'];

        $newUsersToday = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM users WHERE DATE(created_at) = CURDATE() AND deleted_at IS NULL"
        )['c'];

        $totalCourses = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM courses WHERE deleted_at IS NULL"
        )['c'];

        $publishedCourses = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM courses WHERE status = 'published' AND deleted_at IS NULL"
        )['c'];

        $pendingCourses = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM courses WHERE status = 'pending_review' AND deleted_at IS NULL"
        )['c'];

        $totalEnrollments = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM enrollments"
        )['c'];

        $totalRevenue = (float) ($this->db->fetchOne(
            "SELECT COALESCE(SUM(amount), 0) AS r FROM payments WHERE status = 'completed'"
        )['r'] ?? 0);

        $revenueThisMonth = (float) ($this->db->fetchOne(
            "SELECT COALESCE(SUM(amount), 0) AS r FROM payments
             WHERE status = 'completed' AND YEAR(created_at) = YEAR(NOW()) AND MONTH(created_at) = MONTH(NOW())"
        )['r'] ?? 0);

        $pendingInstructors = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM instructor_profiles WHERE approval_status = 'pending'"
        )['c'];

        $pendingReports = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM reports WHERE status = 'pending'"
        )['c'];

        $summary = [
            'users' => [
                'total'     => $totalUsers,
                'new_today' => $newUsersToday,
            ],
            'courses' => [
                'total'     => $totalCourses,
                'published' => $publishedCourses,
                'pending'   => $pendingCourses,
            ],
            'enrollments' => [
                'total' => $totalEnrollments,
            ],
            'revenue' => [
                'total'       => round($totalRevenue, 2),
                'this_month'  => round($revenueThisMonth, 2),
            ],
            'pending_approvals' => [
                'instructors' => $pendingInstructors,
                'reports'     => $pendingReports,
            ],
        ];

        $this->cache->set($cacheKey, json_encode($summary), CACHE_TTL_SHORT);

        Response::success($summary);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────
    private function castValue(string $value, string $type): mixed {
        return match($type) {
            'boolean' => (bool)(int)$value,
            'integer' => (int)$value,
            'float'   => (float)$value,
            default   => $value,
        };
    }
}
