<?php

namespace Modules\Student;

use Core\{Request, Response};
use Database;
use Middleware\AuthMiddleware;
use Utils\Logger;

/**
 * Student Dashboard Controller
 * Aggregated endpoints consumed by the student dashboard and profile pages.
 *
 * Routes:
 *   GET  /api/students/progress            – overall progress across courses
 *   GET  /api/students/statistics          – key learning stats
 *   GET  /api/students/badges              – earned achievement badges
 *   GET  /api/students/recent-lessons      – recently watched lessons
 *   GET  /api/students/enrolled-courses    – enrolled courses (summary)
 *   GET  /api/students/certificates        – earned certificates (list)
 *   GET  /api/students/notifications       – notification list (alias)
 *   GET  /api/users/activity               – personal audit / activity log
 */
class StudentDashboardController {

    private Database $db;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
    }

    // ── GET /api/students/progress ────────────────────────────────────────────
    public function progress(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $rows = $this->db->fetchAll(
            "SELECT e.course_id, e.progress_pct, e.status,
                    c.title, c.thumbnail, c.total_lessons
             FROM enrollments e
             JOIN courses c ON c.id = e.course_id
             WHERE e.user_id = ? AND e.status IN ('active','completed')
             ORDER BY e.updated_at DESC",
            [$user['id']]
        );

        Response::success($rows);
    }

    // ── GET /api/students/statistics ──────────────────────────────────────────
    public function statistics(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        // Completed courses count
        $completed = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM enrollments
             WHERE user_id = ? AND status = 'completed'",
            [$user['id']]
        )['c'];

        // Total watch time in seconds across all lesson_progress
        $watchSec = (int) ($this->db->fetchOne(
            "SELECT COALESCE(SUM(watch_time_sec), 0) AS t FROM lesson_progress WHERE user_id = ?",
            [$user['id']]
        )['t'] ?? 0);

        // Average quiz score across all submissions
        $avgScore = $this->db->fetchOne(
            "SELECT COALESCE(AVG(score), 0) AS s FROM quiz_attempts
             WHERE user_id = ? AND passed IS NOT NULL",
            [$user['id']]
        )['s'] ?? 0;

        // Total certificates earned
        $certCount = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM certificates WHERE user_id = ? AND revoked_at IS NULL",
            [$user['id']]
        )['c'];

        // Enrolled (active) courses
        $enrolled = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM enrollments WHERE user_id = ? AND status = 'active'",
            [$user['id']]
        )['c'];

        Response::success([
            'completed'    => $completed,
            'enrolled'     => $enrolled,
            'hours'        => round($watchSec / 3600, 1),
            'avg_score'    => round((float) $avgScore, 1),
            'certificates' => $certCount,
        ]);
    }

    // ── GET /api/students/badges ──────────────────────────────────────────────
    // Badges are computed dynamically based on milestones.
    public function badges(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $badges = [];

        // How many courses completed?
        $completed = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM enrollments WHERE user_id = ? AND status = 'completed'",
            [$user['id']]
        )['c'];

        // Milestones
        $milestones = [
            ['threshold' => 1,  'name' => 'First Graduate',   'icon' => '/badges/graduate-1.svg',  'description' => 'Completed your first course'],
            ['threshold' => 5,  'name' => 'Rising Star',       'icon' => '/badges/rising-star.svg', 'description' => 'Completed 5 courses'],
            ['threshold' => 10, 'name' => 'Dedicated Learner', 'icon' => '/badges/dedicated.svg',   'description' => 'Completed 10 courses'],
            ['threshold' => 25, 'name' => 'Scholar',           'icon' => '/badges/scholar.svg',     'description' => 'Completed 25 courses'],
            ['threshold' => 50, 'name' => 'Master Learner',    'icon' => '/badges/master.svg',      'description' => 'Completed 50 courses'],
        ];

        foreach ($milestones as $m) {
            if ($completed >= $m['threshold']) {
                $badges[] = $m;
            }
        }

        // Watch-time badge (100+ hours)
        $watchSec = (int) ($this->db->fetchOne(
            "SELECT COALESCE(SUM(watch_time_sec), 0) AS t FROM lesson_progress WHERE user_id = ?",
            [$user['id']]
        )['t'] ?? 0);
        if ($watchSec >= 360000) { // 100 hours
            $badges[] = [
                'name'        => 'Century Learner',
                'icon'        => '/badges/century.svg',
                'description' => 'Watched over 100 hours of content',
            ];
        }

        // Perfect quiz score badge
        $perfect = $this->db->fetchOne(
            "SELECT id FROM quiz_attempts WHERE user_id = ? AND score = 100 LIMIT 1",
            [$user['id']]
        );
        if ($perfect) {
            $badges[] = [
                'name'        => 'Perfectionist',
                'icon'        => '/badges/perfect.svg',
                'description' => 'Scored 100% on a quiz',
            ];
        }

        Response::success($badges);
    }

    // ── GET /api/students/recent-lessons ──────────────────────────────────────
    public function recentLessons(Request $req): never {
        $user  = AuthMiddleware::requireRole(ROLE_STUDENT);
        $limit = min((int) $req->query('limit', 10), 20);

        $lessons = $this->db->fetchAll(
            "SELECT l.id, l.title, l.type, l.duration_sec,
                    c.id AS course_id, c.title AS course_title, c.thumbnail,
                    lp.last_position, lp.watch_time_sec, lp.is_completed, lp.updated_at
             FROM lesson_progress lp
             JOIN lessons l ON l.id = lp.lesson_id
             JOIN courses c ON c.id = lp.course_id
             WHERE lp.user_id = ?
             ORDER BY lp.updated_at DESC
             LIMIT ?",
            [$user['id'], $limit]
        );

        Response::success($lessons);
    }

    // ── GET /api/students/enrolled-courses ────────────────────────────────────
    public function enrolledCourses(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        [$page, $perPage, $offset] = $req->pagination();

        $total = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM enrollments WHERE user_id = ? AND status IN ('active','completed')",
            [$user['id']]
        )['c'];

        $courses = $this->db->fetchAll(
            "SELECT c.id, c.title, c.slug, c.thumbnail, c.total_lessons,
                    c.total_duration_sec, c.level,
                    u.first_name, u.last_name,
                    e.progress_pct, e.status AS enrollment_status, e.enrolled_at
             FROM enrollments e
             JOIN courses c ON c.id = e.course_id
             JOIN users   u ON u.id = c.instructor_id
             WHERE e.user_id = ? AND e.status IN ('active','completed')
             ORDER BY e.enrolled_at DESC
             LIMIT ? OFFSET ?",
            [$user['id'], $perPage, $offset]
        );

        Response::success([
            'data'     => $courses,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ]);
    }

    // ── GET /api/students/certificates ────────────────────────────────────────
    public function certificates(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $certs = $this->db->fetchAll(
            "SELECT cert.id, cert.certificate_number, cert.issued_at,
                    c.id AS course_id, c.title AS course_title, c.thumbnail,
                    u.first_name AS instructor_first, u.last_name AS instructor_last
             FROM certificates cert
             JOIN courses c ON c.id = cert.course_id
             JOIN users   u ON u.id = c.instructor_id
             WHERE cert.user_id = ? AND cert.revoked_at IS NULL
             ORDER BY cert.issued_at DESC",
            [$user['id']]
        );

        Response::success($certs);
    }

    // ── GET /api/students/notifications ──────────────────────────────────────
    // Alias: delegates to the notifications table
    public function notifications(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        [$page, $perPage, $offset] = $req->pagination();

        $total = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM notifications WHERE user_id = ?",
            [$user['id']]
        )['c'];

        $notifications = $this->db->fetchAll(
            "SELECT id, type, title, body, is_read, created_at
             FROM notifications
             WHERE user_id = ?
             ORDER BY created_at DESC
             LIMIT ? OFFSET ?",
            [$user['id'], $perPage, $offset]
        );

        Response::success([
            'data'     => $notifications,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ]);
    }

    // ── GET /api/users/activity ───────────────────────────────────────────────
    public function activity(Request $req): never {
        $user = AuthMiddleware::requireAuth();

        [$page, $perPage, $offset] = $req->pagination();

        $total = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM audit_logs WHERE user_id = ?",
            [$user['id']]
        )['c'];

        $logs = $this->db->fetchAll(
            "SELECT id, action, meta, ip_address, created_at
             FROM audit_logs
             WHERE user_id = ?
             ORDER BY created_at DESC
             LIMIT ? OFFSET ?",
            [$user['id'], $perPage, $offset]
        );

        Response::success([
            'data'     => $logs,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ]);
    }
}
