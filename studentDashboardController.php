<?php

namespace Modules\Student;

use Core\{Request, Response};
use Database;
use Middleware\AuthMiddleware;

class StudentDashboardController {

    private Database $db;

    public function __construct() {
        $this->db = Database::getInstance();
    }

    // ── GET /api/student/dashboard ────────────────────────────────────────────
    public function overview(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);
        $uid  = $user['id'];

        // Active enrollments with progress
        $enrollments = $this->db->fetchAll(
            "SELECT e.id AS enrollment_id, e.progress_pct, e.last_accessed,
                    e.enrolled_at, e.completed_at, e.status,
                    c.id AS course_id, c.title, c.slug, c.thumbnail,
                    c.total_lessons, c.total_duration_sec, c.level,
                    u.first_name AS instructor_first, u.last_name AS instructor_last
             FROM enrollments e
             JOIN courses c ON c.id = e.course_id
             JOIN users u ON u.id = c.instructor_id
             WHERE e.user_id = ? AND e.status = 'active'
             ORDER BY e.last_accessed DESC
             LIMIT 6",
            [$uid]
        );

        // Summary counts
        $stats = $this->db->fetchOne(
            "SELECT
                COUNT(*) AS total_enrolled,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS total_completed,
                ROUND(AVG(progress_pct), 1) AS avg_progress
             FROM enrollments WHERE user_id = ?",
            [$uid]
        );

        // Certificates count
        $certCount = $this->db->count('certificates', 'user_id = ? AND revoked = 0', [$uid]);

        // Unread notifications
        $unreadNotifications = $this->db->count(
            'notifications', 'user_id = ? AND is_read = 0', [$uid]
        );

        // Recently watched
        $recentlyWatched = $this->recentlyWatchedData($uid, 5);

        // Badges
        $badges = $this->badgesData($uid);

        Response::success([
            'enrollments'          => $enrollments,
            'stats' => [
                'total_enrolled'     => (int) ($stats['total_enrolled'] ?? 0),
                'total_completed'    => (int) ($stats['total_completed'] ?? 0),
                'avg_progress'       => (float) ($stats['avg_progress'] ?? 0),
                'total_certificates' => $certCount,
            ],
            'unread_notifications' => $unreadNotifications,
            'recently_watched'     => $recentlyWatched,
            'badges'               => $badges,
        ]);
    }

    // ── GET /api/student/recently-watched ─────────────────────────────────────
    // Returns the last-accessed lesson per enrolled course, plus cross-course
    // recently-watched sorted by access time.
    public function recentlyWatched(Request $req): never {
        $user  = AuthMiddleware::requireRole(ROLE_STUDENT);
        $limit = min((int) ($req->query('limit') ?? 10), 30);

        Response::success($this->recentlyWatchedData($user['id'], $limit));
    }

    // ── GET /api/student/learning-stats ──────────────────────────────────────
    public function learningStats(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);
        $uid  = $user['id'];

        // Total watch time (sum of seconds watched across all lessons)
        $watchTime = $this->db->fetchOne(
            "SELECT COALESCE(SUM(watch_time_sec), 0) AS total_sec
             FROM lesson_progress
             WHERE user_id = ?",
            [$uid]
        );

        // Lessons completed
        $lessonsCompleted = $this->db->count(
            'lesson_progress', 'user_id = ? AND completed = 1', [$uid]
        );

        // Courses completed
        $coursesCompleted = $this->db->count(
            'enrollments', "user_id = ? AND status = 'completed'", [$uid]
        );

        // Total certificates
        $certificates = $this->db->count('certificates', 'user_id = ? AND revoked = 0', [$uid]);

        // Daily learning activity for the last 30 days
        $dailyActivity = $this->db->fetchAll(
            "SELECT DATE(lp.updated_at) AS day,
                    COUNT(DISTINCT lp.lesson_id) AS lessons_watched,
                    COALESCE(SUM(lp.watch_time_sec), 0) AS seconds_watched
             FROM lesson_progress lp
             WHERE lp.user_id = ? AND lp.updated_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
             GROUP BY day
             ORDER BY day ASC",
            [$uid]
        );

        // Learning streak (consecutive days with activity)
        $streak = $this->calculateStreak($uid);

        // Subject distribution (time spent per category)
        $subjectDistribution = $this->db->fetchAll(
            "SELECT cat.name AS category, COALESCE(SUM(lp.watch_time_sec), 0) AS seconds
             FROM lesson_progress lp
             JOIN lessons l ON l.id = lp.lesson_id
             JOIN sections s ON s.id = l.section_id
             JOIN courses c ON c.id = s.course_id
             JOIN categories cat ON cat.id = c.category_id
             WHERE lp.user_id = ?
             GROUP BY cat.id
             ORDER BY seconds DESC
             LIMIT 8",
            [$uid]
        );

        $totalSec = (int) ($watchTime['total_sec'] ?? 0);

        Response::success([
            'total_watch_time_sec' => $totalSec,
            'total_watch_time_fmt' => $this->formatDuration($totalSec),
            'lessons_completed'    => $lessonsCompleted,
            'courses_completed'    => $coursesCompleted,
            'certificates'         => $certificates,
            'current_streak_days'  => $streak['current'],
            'longest_streak_days'  => $streak['longest'],
            'daily_activity'       => $dailyActivity,
            'subject_distribution' => $subjectDistribution,
        ]);
    }

    // ── GET /api/student/badges ───────────────────────────────────────────────
    public function badges(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        Response::success($this->badgesData($user['id']));
    }

    // ── GET /api/student/saved-courses ────────────────────────────────────────
    // Dashboard-friendly version of the wishlist (compact, no pagination overhead)
    public function savedCourses(Request $req): never {
        $user  = AuthMiddleware::requireRole(ROLE_STUDENT);
        $limit = min((int) ($req->query('limit') ?? 8), 20);

        $saved = $this->db->fetchAll(
            "SELECT w.added_at,
                    c.id AS course_id, c.title, c.slug, c.thumbnail,
                    c.price, c.discounted_price, c.discount_expiry, c.currency, c.is_free,
                    c.avg_rating, c.level,
                    u.first_name AS instructor_first, u.last_name AS instructor_last
             FROM wishlists w
             JOIN courses c ON c.id = w.course_id
             JOIN users u ON u.id = c.instructor_id
             WHERE w.user_id = ? AND c.deleted_at IS NULL
             ORDER BY w.added_at DESC
             LIMIT ?",
            [$user['id'], $limit]
        );

        Response::success($saved);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function recentlyWatchedData(int $userId, int $limit): array {
        // Most recently updated lesson_progress rows joined with lesson/course info
        return $this->db->fetchAll(
            "SELECT lp.lesson_id, lp.watch_time_sec, lp.completed,
                    lp.updated_at AS last_watched_at,
                    l.title AS lesson_title, l.video_duration_sec,
                    s.course_id,
                    c.title AS course_title, c.slug AS course_slug, c.thumbnail,
                    u.first_name AS instructor_first, u.last_name AS instructor_last,
                    e.progress_pct AS course_progress
             FROM lesson_progress lp
             JOIN lessons l ON l.id = lp.lesson_id
             JOIN sections s ON s.id = l.section_id
             JOIN courses c ON c.id = s.course_id
             JOIN users u ON u.id = c.instructor_id
             JOIN enrollments e ON e.user_id = lp.user_id AND e.course_id = s.course_id
             WHERE lp.user_id = ?
             ORDER BY lp.updated_at DESC
             LIMIT ?",
            [$userId, $limit]
        );
    }

    private function badgesData(int $userId): array {
        $allBadges  = $this->allBadgeDefinitions();
        $earned     = $this->evaluateBadges($userId, $allBadges);
        return $earned;
    }

    private function allBadgeDefinitions(): array {
        return [
            [
                'id'          => 'first_enrollment',
                'name'        => 'First Step',
                'description' => 'Enrolled in your first course',
                'icon'        => '🎓',
                'category'    => 'enrollment',
            ],
            [
                'id'          => 'course_complete_1',
                'name'        => 'Graduate',
                'description' => 'Completed your first course',
                'icon'        => '🏆',
                'category'    => 'completion',
            ],
            [
                'id'          => 'course_complete_5',
                'name'        => 'Scholar',
                'description' => 'Completed 5 courses',
                'icon'        => '📚',
                'category'    => 'completion',
            ],
            [
                'id'          => 'course_complete_10',
                'name'        => 'Academic',
                'description' => 'Completed 10 courses',
                'icon'        => '🎯',
                'category'    => 'completion',
            ],
            [
                'id'          => 'first_certificate',
                'name'        => 'Certified',
                'description' => 'Earned your first certificate',
                'icon'        => '📜',
                'category'    => 'certificate',
            ],
            [
                'id'          => 'streak_7',
                'name'        => 'Week Warrior',
                'description' => 'Maintained a 7-day learning streak',
                'icon'        => '🔥',
                'category'    => 'streak',
            ],
            [
                'id'          => 'streak_30',
                'name'        => 'Monthly Champion',
                'description' => 'Maintained a 30-day learning streak',
                'icon'        => '⚡',
                'category'    => 'streak',
            ],
            [
                'id'          => 'watch_10h',
                'name'        => '10-Hour Club',
                'description' => 'Watched 10 hours of content',
                'icon'        => '⏱️',
                'category'    => 'watch_time',
            ],
            [
                'id'          => 'quiz_master',
                'name'        => 'Quiz Master',
                'description' => 'Passed 10 quizzes',
                'icon'        => '🧠',
                'category'    => 'quiz',
            ],
            [
                'id'          => 'reviewer',
                'name'        => 'Reviewer',
                'description' => 'Left your first course review',
                'icon'        => '⭐',
                'category'    => 'community',
            ],
        ];
    }

    private function evaluateBadges(int $userId, array $definitions): array {
        // Fetch stats once
        $enrollCount  = $this->db->count('enrollments', 'user_id = ?', [$userId]);
        $completeCount= $this->db->count('enrollments', "user_id = ? AND status = 'completed'", [$userId]);
        $certCount    = $this->db->count('certificates', 'user_id = ? AND revoked = 0', [$userId]);
        $quizPassed   = $this->db->count(
            'quiz_attempts', "user_id = ? AND passed = 1", [$userId]
        );
        $reviewCount  = $this->db->count('reviews', 'user_id = ?', [$userId]);

        $watchRow     = $this->db->fetchOne(
            "SELECT COALESCE(SUM(watch_time_sec), 0) AS t FROM lesson_progress WHERE user_id = ?",
            [$userId]
        );
        $watchSec     = (int) ($watchRow['t'] ?? 0);

        $streak       = $this->calculateStreak($userId);

        $conditions = [
            'first_enrollment'  => $enrollCount >= 1,
            'course_complete_1' => $completeCount >= 1,
            'course_complete_5' => $completeCount >= 5,
            'course_complete_10'=> $completeCount >= 10,
            'first_certificate' => $certCount >= 1,
            'streak_7'          => $streak['longest'] >= 7,
            'streak_30'         => $streak['longest'] >= 30,
            'watch_10h'         => $watchSec >= 36000,
            'quiz_master'       => $quizPassed >= 10,
            'reviewer'          => $reviewCount >= 1,
        ];

        $result = [];
        foreach ($definitions as $badge) {
            $earned = $conditions[$badge['id']] ?? false;
            $result[] = array_merge($badge, [
                'earned'    => $earned,
                'earned_at' => $earned ? null : null,  // could store in a badges table for precise timestamp
            ]);
        }

        return $result;
    }

    private function calculateStreak(int $userId): array {
        // Get distinct active-learning days (has at least one lesson_progress update)
        $rows = $this->db->fetchAll(
            "SELECT DISTINCT DATE(updated_at) AS day
             FROM lesson_progress
             WHERE user_id = ?
             ORDER BY day DESC",
            [$userId]
        );

        if (empty($rows)) {
            return ['current' => 0, 'longest' => 0];
        }

        $days    = array_column($rows, 'day');
        $current = 1;
        $longest = 1;
        $today   = date('Y-m-d');
        $streak  = ($days[0] === $today || $days[0] === date('Y-m-d', strtotime('-1 day'))) ? 1 : 0;

        for ($i = 1; $i < count($days); $i++) {
            $diff = (strtotime($days[$i - 1]) - strtotime($days[$i])) / 86400;
            if ($diff == 1) {
                $current++;
                if ($i === 1 || $streak > 0) $streak++;
                $longest = max($longest, $current);
            } else {
                $current = 1;
                if ($i === 1) $streak = 0;
            }
        }

        $longest = max($longest, $streak);

        return ['current' => $streak, 'longest' => $longest];
    }

    private function formatDuration(int $seconds): string {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        if ($h > 0) return "{$h}h {$m}m";
        return "{$m}m";
    }
}