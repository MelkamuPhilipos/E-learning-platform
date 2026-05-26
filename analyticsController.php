<?php

namespace Modules\Analytics;

use Core\{Request, Response};
use Database;
use Middleware\AuthMiddleware;
use Utils\{Cache, Logger};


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

            // New users last 30 days
            $newUsers = $this->db->fetchAll(
                "SELECT DATE(created_at) AS day, COUNT(*) AS count
                 FROM users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                 GROUP BY day ORDER BY day ASC"
            );

            // Revenue last 12 months
            $monthlyRevenue = $this->db->fetchAll(
                "SELECT DATE_FORMAT(paid_at, '%Y-%m') AS month,
                        SUM(amount) AS revenue, COUNT(*) AS transactions
                 FROM payments WHERE status = 'completed'
                   AND paid_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
                 GROUP BY month ORDER BY month ASC"
            );

            // Top categories by enrollment
            $topCategories = $this->db->fetchAll(
                "SELECT cat.name, COUNT(e.id) AS enrollments
                 FROM enrollments e
                 JOIN courses c   ON c.id  = e.course_id
                 JOIN categories cat ON cat.id = c.category_id
                 GROUP BY cat.id ORDER BY enrollments DESC LIMIT 5"
            );

            return [
                'total_users'       => (int) $users['c'],
                'total_courses'     => (int) $courses['c'],
                'total_enrollments' => (int) $enrolls['c'],
                'total_revenue'     => (float) $revenue['total'],
                'total_certificates'=> (int) $certs['c'],
                'new_users_30d'     => $newUsers,
                'monthly_revenue'   => $monthlyRevenue,
                'top_categories'    => $topCategories,
            ];
        }, CACHE_TTL_SHORT);

        Response::success($data);
    }

    // ── GET /api/admin/analytics/users ────────────────────────────────────────
    public function userGrowth(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $period = $req->query('period', '30'); // days
        $period = min(365, max(7, (int) $period));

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

        // Enrollment over time
        $enrollTrend = $this->db->fetchAll(
            "SELECT DATE(enrolled_at) AS day, COUNT(*) AS count
             FROM enrollments WHERE course_id = ?
               AND enrolled_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)
             GROUP BY day ORDER BY day ASC",
            [$courseId]
        );

        // Lesson completion rates
        $lessonStats = $this->db->fetchAll(
            "SELECT l.id, l.title, l.sort_order,
                    COUNT(lp.id) AS views,
                    SUM(lp.is_completed) AS completions
             FROM lessons l
             LEFT JOIN lesson_progress lp ON lp.lesson_id = l.id
             WHERE l.course_id = ?
             GROUP BY l.id ORDER BY l.sort_order",
            [$courseId]
        );

        // Rating distribution
        $ratingBreakdown = $this->db->fetchAll(
            "SELECT rating, COUNT(*) AS count FROM reviews WHERE course_id = ? AND is_approved = 1
             GROUP BY rating ORDER BY rating DESC",
            [$courseId]
        );

        Response::success([
            'course'           => [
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

    // ── POST /api/analytics/event  (track frontend events) ───────────────────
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
                'ua'    => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 300),
                'ref'   => substr($_SERVER['HTTP_REFERER'] ?? '', 0, 300),
            ]),
        ]);

        Response::success(null, 'Event tracked.');
    }
}