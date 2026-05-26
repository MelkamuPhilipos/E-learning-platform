<?php

namespace Modules\Wishlist;

use Core\{Request, Response};
use Database;
use Middleware\AuthMiddleware;
use Utils\Logger;

/**
 * Wishlist (Saved / Bookmarked Courses) Controller
 *
 * Routes:
 *   GET    /api/students/saved-courses          – list all saved courses
 *   POST   /api/courses/{courseId}/bookmark     – save a course
 *   DELETE /api/courses/{courseId}/bookmark     – remove bookmark
 */
class WishlistController {

    private Database $db;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
    }

    // ── GET /api/students/saved-courses ──────────────────────────────────────
    public function index(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $courses = $this->db->fetchAll(
            "SELECT c.id, c.title, c.slug, c.thumbnail, c.price, c.discounted_price,
                    c.level, c.avg_rating, c.total_ratings, c.total_enrolled,
                    c.total_duration_sec, c.total_lessons, c.is_free,
                    u.first_name, u.last_name,
                    cat.name AS category_name,
                    w.created_at AS saved_at
             FROM wishlists w
             JOIN courses     c   ON c.id  = w.course_id
             JOIN users       u   ON u.id  = c.instructor_id
             LEFT JOIN categories cat ON cat.id = c.category_id
             WHERE w.user_id = ? AND c.deleted_at IS NULL
             ORDER BY w.created_at DESC",
            [$user['id']]
        );

        Response::success($courses);
    }

    // ── POST /api/courses/{courseId}/bookmark ────────────────────────────────
    public function store(Request $req, int $courseId): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $course = $this->db->fetchOne(
            "SELECT id FROM courses WHERE id = ? AND status = 'published' AND deleted_at IS NULL",
            [$courseId]
        );
        if (!$course) {
            Response::notFound('Course not found.');
        }

        $existing = $this->db->fetchOne(
            "SELECT id FROM wishlists WHERE user_id = ? AND course_id = ?",
            [$user['id'], $courseId]
        );
        if ($existing) {
            Response::error('Course is already bookmarked.', 409);
        }

        $this->db->insert('wishlists', [
            'user_id'   => $user['id'],
            'course_id' => $courseId,
        ]);

        Response::success(null, 'Course bookmarked.', 201);
    }

    // ── DELETE /api/courses/{courseId}/bookmark ───────────────────────────────
    public function destroy(Request $req, int $courseId): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $deleted = $this->db->delete(
            'wishlists',
            'user_id = ? AND course_id = ?',
            [$user['id'], $courseId]
        );

        if (!$deleted) {
            Response::notFound('Bookmark not found.');
        }

        Response::success(null, 'Bookmark removed.');
    }
}
