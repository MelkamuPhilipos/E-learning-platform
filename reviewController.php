<?php

namespace Modules\Reviews;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\Logger;

/**
 * Review & Rating Controller
 * Handles: submit review, list reviews per course, approve/reject (admin),
 *          instructor reply, flag/report review, rating summary
 */
class ReviewController {

    private Database $db;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
    }

    // ── POST /api/courses/{courseId}/reviews ──────────────────────────────────
    public function store(Request $req, int $courseId): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        // Must be enrolled
        $enrollment = $this->db->fetchOne(
            "SELECT id, status FROM enrollments WHERE user_id = ? AND course_id = ?",
            [$user['id'], $courseId]
        );
        if (!$enrollment) {
            Response::forbidden('You must be enrolled in this course to leave a review.');
        }

        // Only one review per student per course
        if ($this->db->count('reviews', 'user_id = ? AND course_id = ?', [$user['id'], $courseId]) > 0) {
            Response::error('You have already reviewed this course.', 409);
        }

        $v = Validator::make($req->all(), [
            'rating' => 'required|integer|min:1|max:5',
            'title'  => 'nullable|string|max:150',
            'body'   => 'nullable|string|max:3000',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $id = $this->db->insert('reviews', [
            'user_id'    => $user['id'],
            'course_id'  => $courseId,
            'rating'     => (int) $req->input('rating'),
            'title'      => $req->input('title'),
            'body'       => $req->input('body'),
            'is_approved'=> 1,   // auto-approve; set 0 for moderation workflow
        ]);

        $this->recalcRating($courseId);

        Response::created(['review_id' => $id], 'Review submitted. Thank you!');
    }

    // ── PUT /api/courses/{courseId}/reviews/{id} ──────────────────────────────
    public function update(Request $req, int $courseId, int $id): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $review = $this->db->fetchOne(
            "SELECT * FROM reviews WHERE id = ? AND course_id = ? AND user_id = ?",
            [$id, $courseId, $user['id']]
        );
        if (!$review) {
            Response::notFound('Review not found.');
        }

        $v = Validator::make($req->all(), [
            'rating' => 'nullable|integer|min:1|max:5',
            'title'  => 'nullable|string|max:150',
            'body'   => 'nullable|string|max:3000',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $fields = array_filter([
            'rating' => $req->input('rating') !== null ? (int) $req->input('rating') : null,
            'title'  => $req->input('title'),
            'body'   => $req->input('body'),
        ], fn($v) => $v !== null);

        if (empty($fields)) {
            Response::error('No fields to update.');
        }

        $this->db->update('reviews', $fields, 'id = ?', [$id]);
        $this->recalcRating($courseId);

        Response::success(null, 'Review updated.');
    }

    // ── DELETE /api/courses/{courseId}/reviews/{id} ───────────────────────────
    public function destroy(Request $req, int $courseId, int $id): never {
        $user = AuthMiddleware::require();

        $review = $this->db->fetchOne("SELECT * FROM reviews WHERE id = ? AND course_id = ?", [$id, $courseId]);
        if (!$review) {
            Response::notFound('Review not found.');
        }

        // Students can delete their own; admins can delete any
        if ($user['role'] !== ROLE_ADMIN && $review['user_id'] !== $user['id']) {
            Response::forbidden();
        }

        $this->db->delete('reviews', 'id = ?', [$id]);
        $this->recalcRating($courseId);

        Response::success(null, 'Review deleted.');
    }

    // ── GET /api/courses/{courseId}/reviews ───────────────────────────────────
    public function index(Request $req, int $courseId): never {
        [$page, $perPage, $offset] = $req->pagination();

        $ratingFilter = $req->query('rating');
        $where  = ['r.course_id = ?', 'r.is_approved = 1'];
        $params = [$courseId];

        if ($ratingFilter) {
            $where[]  = 'r.rating = ?';
            $params[] = (int) $ratingFilter;
        }

        $whereStr = implode(' AND ', $where);

        $total = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM reviews r WHERE $whereStr", $params
        )['c'];

        $reviews = $this->db->fetchAll(
            "SELECT r.id, r.rating, r.title, r.body, r.instructor_reply,
                    r.instructor_replied_at, r.created_at,
                    u.first_name, u.last_name, u.avatar
             FROM reviews r
             JOIN users u ON u.id = r.user_id
             WHERE $whereStr
             ORDER BY r.created_at DESC
             LIMIT ? OFFSET ?",
            [...$params, $perPage, $offset]
        );

        // Rating breakdown
        $breakdown = $this->db->fetchAll(
            "SELECT rating, COUNT(*) AS count FROM reviews
             WHERE course_id = ? AND is_approved = 1
             GROUP BY rating ORDER BY rating DESC",
            [$courseId]
        );

        Response::paginated($reviews, $total, $page, $perPage, 'Reviews loaded.');
    }

    // ── POST /api/instructor/reviews/{id}/reply ───────────────────────────────
    public function reply(Request $req, int $id): never {
        $user = AuthMiddleware::requireRole(ROLE_INSTRUCTOR);

        $review = $this->db->fetchOne("SELECT r.*, c.instructor_id FROM reviews r JOIN courses c ON c.id = r.course_id WHERE r.id = ?", [$id]);
        if (!$review) {
            Response::notFound('Review not found.');
        }
        if ((int) $review['instructor_id'] !== (int) $user['id']) {
            Response::forbidden('You can only reply to reviews on your own courses.');
        }

        $v = Validator::make($req->all(), [
            'reply' => 'required|string|max:2000',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $this->db->update('reviews', [
            'instructor_reply'       => $req->input('reply'),
            'instructor_replied_at'  => date('Y-m-d H:i:s'),
        ], 'id = ?', [$id]);

        Response::success(null, 'Reply posted.');
    }

    // ── POST /api/admin/reviews/{id}/approve ──────────────────────────────────
    public function approve(Request $req, int $id): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $action = $req->input('action', 'approve'); // approve | reject
        $this->db->update('reviews', [
            'is_approved' => $action === 'approve' ? 1 : 0,
        ], 'id = ?', [$id]);

        $review = $this->db->fetchOne("SELECT course_id FROM reviews WHERE id = ?", [$id]);
        if ($review) {
            $this->recalcRating($review['course_id']);
        }

        Response::success(null, "Review {$action}d.");
    }

    // ── GET /api/admin/reviews (pending moderation) ───────────────────────────
    public function adminIndex(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        [$page, $perPage, $offset] = $req->pagination();

        $approved = $req->query('approved', '0');
        $total    = $this->db->count('reviews', 'is_approved = ?', [(int) $approved]);
        $rows     = $this->db->fetchAll(
            "SELECT r.id, r.rating, r.title, r.body, r.is_approved, r.created_at,
                    u.first_name, u.last_name, u.email,
                    c.title AS course_title
             FROM reviews r
             JOIN users u   ON u.id = r.user_id
             JOIN courses c ON c.id = r.course_id
             WHERE r.is_approved = ?
             ORDER BY r.created_at DESC
             LIMIT ? OFFSET ?",
            [(int) $approved, $perPage, $offset]
        );

        Response::paginated($rows, $total, $page, $perPage);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function recalcRating(int $courseId): void {
        $stats = $this->db->fetchOne(
            "SELECT AVG(rating) AS avg, COUNT(*) AS total FROM reviews
             WHERE course_id = ? AND is_approved = 1",
            [$courseId]
        );
        $this->db->update('courses', [
            'avg_rating'   => round((float) ($stats['avg'] ?? 0), 2),
            'total_ratings'=> (int) ($stats['total'] ?? 0),
        ], 'id = ?', [$courseId]);
    }
}