<?php

namespace Modules\Analytics;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\{Cache, Helpers, Logger};

class AnalyticsController {

    private Database $db;
    private Cache    $cache;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->cache  = new Cache();
        $this->logger = new Logger();
    }


    public function adminOverview(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $data = $this->cache->remember('analytics:admin:overview', function () {
            $users    = $this->db->fetchOne("SELECT COUNT(*) AS c FROM users WHERE deleted_at IS NULL");
            $courses  = $this->db->fetchOne("SELECT COUNT(*) AS c FROM courses WHERE status = 'published' AND deleted_at IS NULL");
            $enrolls  = $this->db->fetchOne("SELECT COUNT(*) AS c FROM enrollments");
            $revenue  = $this->db->fetchOne("SELECT COALESCE(SUM(amount),0) AS total FROM payments WHERE status = 'completed'");
            $certs    = $this->db->fetchOne("SELECT COUNT(*) AS c FROM certificates WHERE revoked = 0");

            $newUsers = $this->db->fetchAll(
                "SELECT DATE(created_at) AS day, COUNT(*) AS count
                 FROM users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                 GROUP BY day ORDER BY day ASC"
            );

            $monthlyRevenue = $this->db->fetchAll(
                "SELECT DATE_FORMAT(paid_at, '%Y-%m') AS month,
                        SUM(amount) AS revenue, COUNT(*) AS transactions
                 FROM payments WHERE status = 'completed'
                   AND paid_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
                 GROUP BY month ORDER BY month ASC"
            );

            $topCategories = $this->db->fetchAll(
                "SELECT cat.name, COUNT(e.id) AS enrollments
                 FROM enrollments e
                 JOIN courses c   ON c.id  = e.course_id
                 JOIN categories cat ON cat.id = c.category_id
                 GROUP BY cat.id ORDER BY enrollments DESC LIMIT 5"
            );

            return [
                'total_users'        => (int) $users['c'],
                'total_courses'      => (int) $courses['c'],
                'total_enrollments'  => (int) $enrolls['c'],
                'total_revenue'      => (float) $revenue['total'],
                'total_certificates' => (int) $certs['c'],
                'new_users_30d'      => $newUsers,
                'monthly_revenue'    => $monthlyRevenue,
                'top_categories'     => $topCategories,
            ];
        }, CACHE_TTL_SHORT);

        Response::success($data);
    }

    // ── GET /api/admin/analytics/users ────────────────────────────────────────
    public function userGrowth(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $period = min(365, max(7, (int) $req->query('period', 30)));

        $rows = $this->db->fetchAll(
            "SELECT DATE(created_at) AS day, role, COUNT(*) AS registrations
             FROM users
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
               AND deleted_at IS NULL
             GROUP BY day, role
             ORDER BY day ASC",
            [$period]
        );

        Response::success($rows);
    }

    // ── GET /api/admin/analytics/revenue ──────────────────────────────────────
    public function revenueReport(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $from = $req->query('from', date('Y-m-01', strtotime('-11 months')));
        $to   = $req->query('to', date('Y-m-d'));

        $monthly = $this->db->fetchAll(
            "SELECT DATE_FORMAT(paid_at, '%Y-%m') AS month,
                    SUM(amount) AS gross,
                    SUM(platform_fee) AS platform_fee,
                    SUM(instructor_amount) AS instructor_payout,
                    COUNT(*) AS transactions,
                    gateway
             FROM payments
             WHERE status = 'completed' AND paid_at BETWEEN ? AND ?
             GROUP BY month, gateway
             ORDER BY month ASC",
            [$from, $to . ' 23:59:59']
        );

        $refunds = $this->db->fetchAll(
            "SELECT DATE_FORMAT(refunded_at, '%Y-%m') AS month, COUNT(*) AS count, SUM(amount) AS total
             FROM payments WHERE status = 'refunded' AND refunded_at BETWEEN ? AND ?
             GROUP BY month",
            [$from, $to . ' 23:59:59']
        );

        $topCourses = $this->db->fetchAll(
            "SELECT c.title, c.slug, COUNT(p.id) AS sales, SUM(p.amount) AS revenue
             FROM payments p JOIN courses c ON c.id = p.course_id
             WHERE p.status = 'completed' AND p.paid_at BETWEEN ? AND ?
             GROUP BY c.id ORDER BY revenue DESC LIMIT 10",
            [$from, $to . ' 23:59:59']
        );

        Response::success([
            'monthly'     => $monthly,
            'refunds'     => $refunds,
            'top_courses' => $topCourses,
        ]);
    }

    // ── GET /api/instructor/analytics/courses ─────────────────────────────────
    public function instructorCourseAnalytics(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_INSTRUCTOR);

        $courses = $this->db->fetchAll(
            "SELECT c.id, c.title, c.slug, c.thumbnail, c.status,
                    c.total_enrolled, c.avg_rating, c.total_ratings, c.total_lessons,
                    c.published_at,
                    COALESCE(SUM(p.instructor_amount), 0) AS total_revenue,
                    COUNT(p.id) AS total_sales
             FROM courses c
             LEFT JOIN payments p ON p.course_id = c.id AND p.status = 'completed'
             WHERE c.instructor_id = ? AND c.deleted_at IS NULL
             GROUP BY c.id
             ORDER BY total_revenue DESC",
            [$user['id']]
        );

        Response::success($courses);
    }

    // ── GET /api/instructor/analytics/courses/{courseId} ─────────────────────
    public function instructorCourseDetail(Request $req, int $courseId): never {
        $user = AuthMiddleware::requireRole(ROLE_INSTRUCTOR);

        $course = $this->db->fetchOne(
            "SELECT * FROM courses WHERE id = ? AND instructor_id = ? AND deleted_at IS NULL",
            [$courseId, $user['id']]
        );
        if (!$course) {
            Response::notFound('Course not found.');
        }

        $enrollTrend = $this->db->fetchAll(
            "SELECT DATE(enrolled_at) AS day, COUNT(*) AS count
             FROM enrollments WHERE course_id = ?
               AND enrolled_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)
             GROUP BY day ORDER BY day ASC",
            [$courseId]
        );

        $lessonStats = $this->db->fetchAll(
            "SELECT l.id, l.title, l.sort_order,
                    COUNT(lp.id) AS views,
                    SUM(lp.completed) AS completions
             FROM lessons l
             LEFT JOIN lesson_progress lp ON lp.lesson_id = l.id
             JOIN sections s ON s.id = l.section_id
             WHERE s.course_id = ?
             GROUP BY l.id ORDER BY l.sort_order",
            [$courseId]
        );

        $ratingBreakdown = $this->db->fetchAll(
            "SELECT rating, COUNT(*) AS count FROM reviews WHERE course_id = ? AND is_approved = 1
             GROUP BY rating ORDER BY rating DESC",
            [$courseId]
        );

        Response::success([
            'course' => [
                'id'             => $course['id'],
                'title'          => $course['title'],
                'total_enrolled' => $course['total_enrolled'],
                'avg_rating'     => $course['avg_rating'],
                'total_ratings'  => $course['total_ratings'],
            ],
            'enrollment_trend' => $enrollTrend,
            'lesson_stats'     => $lessonStats,
            'rating_breakdown' => $ratingBreakdown,
        ]);
    }

    // ── GET /api/admin/analytics/platform-traffic ─────────────────────────────
    public function platformTraffic(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $period = min(90, max(7, (int) $req->query('period', 30)));

        $events = $this->db->fetchAll(
            "SELECT DATE(created_at) AS day, event_type, COUNT(*) AS count
             FROM analytics_events
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
             GROUP BY day, event_type
             ORDER BY day ASC",
            [$period]
        );

        Response::success($events);
    }

    // ── GET /api/admin/analytics/completion-rates ─────────────────────────────
    public function completionRates(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $rates = $this->db->fetchAll(
            "SELECT c.id, c.title, c.slug,
                    COUNT(e.id) AS total_enrolled,
                    SUM(CASE WHEN e.status = 'completed' THEN 1 ELSE 0 END) AS completed,
                    ROUND(SUM(CASE WHEN e.status = 'completed' THEN 1 ELSE 0 END) / COUNT(e.id) * 100, 1) AS completion_rate
             FROM courses c
             JOIN enrollments e ON e.course_id = c.id
             WHERE c.status = 'published' AND c.deleted_at IS NULL
             GROUP BY c.id
             HAVING total_enrolled >= 10
             ORDER BY completion_rate DESC
             LIMIT 50"
        );

        Response::success($rates);
    }

    // ── POST /api/analytics/event ─────────────────────────────────────────────
    public function trackEvent(Request $req): never {
        $eventType  = $req->input('event_type', 'page_view');
        $entityType = $req->input('entity_type');
        $entityId   = $req->input('entity_id') ? (int) $req->input('entity_id') : null;

        $userId = null;
        try {
            $token = $req->bearerToken();
            if ($token) {
                $payload = \Utils\JWT::decode($token);
                $userId  = (int) ($payload['sub'] ?? 0) ?: null;
            }
        } catch (\Throwable) {}

        $this->db->insert('analytics_events', [
            'event_type'  => substr($eventType, 0, 60),
            'entity_type' => $entityType ? substr($entityType, 0, 60) : null,
            'entity_id'   => $entityId,
            'user_id'     => $userId,
            'ip_address'  => $_SERVER['REMOTE_ADDR'] ?? null,
            'metadata'    => json_encode([
                'ua'  => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 300),
                'ref' => substr($_SERVER['HTTP_REFERER'] ?? '', 0, 300),
            ]),
        ]);

        Response::success(null, 'Event tracked.');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // SYSTEM SETTINGS
    // ─────────────────────────────────────────────────────────────────────────

    // ── GET /api/admin/settings ───────────────────────────────────────────────
    public function getSettings(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $group = $req->query('group');
        $where = $group ? 'WHERE `group` = ?' : '';
        $params = $group ? [$group] : [];

        $rows = $this->db->fetchAll(
            "SELECT `key`, `value`, `group`, updated_at FROM settings $where ORDER BY `group`, `key`",
            $params
        );

        // Group into nested structure
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['group']][$row['key']] = [
                'value'      => $row['value'],
                'updated_at' => $row['updated_at'],
            ];
        }

        Response::success($grouped);
    }

    // ── GET /api/admin/settings/{key} ─────────────────────────────────────────
    public function getSetting(Request $req, string $key): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $row = $this->db->fetchOne(
            "SELECT `key`, `value`, `group`, updated_at FROM settings WHERE `key` = ?",
            [$key]
        );

        if (!$row) {
            Response::notFound("Setting '{$key}' not found.");
        }

        Response::success($row);
    }

    // ── PUT /api/admin/settings/{key} ─────────────────────────────────────────
    public function updateSetting(Request $req, string $key): never {
        $admin = AuthMiddleware::requireRole(ROLE_ADMIN);

        $v = Validator::make($req->all(), [
            'value' => 'required',
            'group' => 'nullable|string|max:60',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $value = $req->input('value');
        // Encode arrays/objects as JSON
        if (is_array($value)) {
            $value = json_encode($value);
        }

        $existing = $this->db->fetchOne("SELECT `key` FROM settings WHERE `key` = ?", [$key]);

        if ($existing) {
            $this->db->update('settings', ['value' => $value], '`key` = ?', [$key]);
        } else {
            $this->db->insert('settings', [
                'key'   => $key,
                'value' => $value,
                'group' => $req->input('group', 'general'),
            ]);
        }

        // Clear any cached config
        $this->cache->delete('settings:all');
        $this->cache->delete('settings:' . $key);

        $this->logger->info('Admin updated setting', ['admin' => $admin['id'], 'key' => $key]);

        Response::success(['key' => $key, 'value' => $value], 'Setting updated.');
    }

    // ── PUT /api/admin/settings  (bulk update) ────────────────────────────────
    public function bulkUpdateSettings(Request $req): never {
        $admin = AuthMiddleware::requireRole(ROLE_ADMIN);

        $settings = $req->input('settings');
        if (!is_array($settings) || empty($settings)) {
            Response::error('settings must be a non-empty key-value object.', 400);
        }

        $updated = [];
        $this->db->beginTransaction();
        try {
            foreach ($settings as $key => $value) {
                $key = (string) $key;
                if (strlen($key) > 100) continue;

                if (is_array($value)) {
                    $value = json_encode($value);
                }

                $existing = $this->db->fetchOne("SELECT `key` FROM settings WHERE `key` = ?", [$key]);
                if ($existing) {
                    $this->db->update('settings', ['value' => $value], '`key` = ?', [$key]);
                } else {
                    $this->db->insert('settings', [
                        'key'   => $key,
                        'value' => $value,
                        'group' => 'general',
                    ]);
                }
                $updated[] = $key;
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            $this->logger->error('Bulk settings update failed', ['error' => $e->getMessage()]);
            Response::error('Settings update failed.');
        }

        $this->cache->delete('settings:all');
        $this->logger->info('Admin bulk-updated settings', ['admin' => $admin['id'], 'keys' => $updated]);

        Response::success(['updated' => $updated], count($updated) . ' setting(s) updated.');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // REPORT EXPORT
    // ─────────────────────────────────────────────────────────────────────────

    // ── GET /api/admin/reports/export ─────────────────────────────────────────
    // ?type=revenue|users|enrollments|courses   &format=csv|json
    // &from=YYYY-MM-DD  &to=YYYY-MM-DD
    public function exportReport(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $type   = $req->query('type', 'revenue');
        $format = strtolower($req->query('format', 'csv'));
        $from   = $req->query('from', date('Y-m-01', strtotime('-1 month')));
        $to     = $req->query('to', date('Y-m-d'));

        if (!in_array($format, ['csv', 'json'])) {
            Response::error('format must be csv or json.', 400);
        }

        [$rows, $filename] = match ($type) {
            'revenue'     => [$this->revenueExportRows($from, $to), "revenue-$from-$to"],
            'users'       => [$this->usersExportRows($from, $to), "users-$from-$to"],
            'enrollments' => [$this->enrollmentsExportRows($from, $to), "enrollments-$from-$to"],
            'courses'     => [$this->coursesExportRows(), "courses-" . date('Y-m-d')],
            default       => Response::error('Invalid report type. Use: revenue, users, enrollments, courses.', 400),
        };

        if ($format === 'json') {
            header('Content-Type: application/json');
            header("Content-Disposition: attachment; filename=\"{$filename}.json\"");
            echo json_encode(['data' => $rows, 'generated_at' => date('c'), 'count' => count($rows)]);
            exit;
        }

        // CSV output
        header('Content-Type: text/csv; charset=UTF-8');
        header("Content-Disposition: attachment; filename=\"{$filename}.csv\"");
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        // BOM for Excel compatibility
        fputs($out, "\xEF\xBB\xBF");

        if (!empty($rows)) {
            fputcsv($out, array_keys($rows[0]));
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
        }

        fclose($out);
        exit;
    }

    // ── Private export query helpers ──────────────────────────────────────────

    private function revenueExportRows(string $from, string $to): array {
        return $this->db->fetchAll(
            "SELECT p.id, p.uuid, p.gateway, p.amount, p.platform_fee, p.instructor_amount,
                    p.currency, p.status, p.paid_at, p.refunded_at,
                    u.email AS student_email,
                    u.first_name AS student_first, u.last_name AS student_last,
                    c.title AS course_title,
                    inst.email AS instructor_email
             FROM payments p
             JOIN users u ON u.id = p.user_id
             LEFT JOIN courses c ON c.id = p.course_id
             LEFT JOIN users inst ON inst.id = c.instructor_id
             WHERE p.paid_at BETWEEN ? AND ?
             ORDER BY p.paid_at DESC",
            [$from, $to . ' 23:59:59']
        );
    }

    private function usersExportRows(string $from, string $to): array {
        return $this->db->fetchAll(
            "SELECT id, uuid, role, first_name, last_name, email,
                    country, is_verified, is_active, last_login_at, created_at
             FROM users
             WHERE created_at BETWEEN ? AND ? AND deleted_at IS NULL
             ORDER BY created_at DESC",
            [$from, $to . ' 23:59:59']
        );
    }

    private function enrollmentsExportRows(string $from, string $to): array {
        return $this->db->fetchAll(
            "SELECT e.id, e.status, e.progress_pct, e.enrolled_at, e.completed_at,
                    u.email AS student_email, u.first_name, u.last_name,
                    c.title AS course_title, c.slug AS course_slug,
                    inst.email AS instructor_email
             FROM enrollments e
             JOIN users u ON u.id = e.user_id
             JOIN courses c ON c.id = e.course_id
             JOIN users inst ON inst.id = c.instructor_id
             WHERE e.enrolled_at BETWEEN ? AND ?
             ORDER BY e.enrolled_at DESC",
            [$from, $to . ' 23:59:59']
        );
    }

    private function coursesExportRows(): array {
        return $this->db->fetchAll(
            "SELECT c.id, c.title, c.slug, c.status, c.level, c.price, c.currency,
                    c.total_enrolled, c.avg_rating, c.total_ratings, c.total_lessons,
                    c.published_at, c.created_at,
                    u.email AS instructor_email, u.first_name AS instructor_first, u.last_name AS instructor_last,
                    cat.name AS category
             FROM courses c
             JOIN users u ON u.id = c.instructor_id
             LEFT JOIN categories cat ON cat.id = c.category_id
             WHERE c.deleted_at IS NULL
             ORDER BY c.created_at DESC"
        );
    }
}