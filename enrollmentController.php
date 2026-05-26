<?php

namespace Modules\Enrollments;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\{Helpers, Logger, Mailer};

/**
 * Enrollment Controller
 * Handles: free enrollment, enrollment lookup, my-courses list,
 *          course access check, cancellation, admin overview
 *
 * Paid enrollment is triggered automatically by PaymentController
 * after a successful payment — see PaymentController::handleSuccess().
 */
class EnrollmentController {

    private Database $db;
    private Logger   $logger;
    private Mailer   $mailer;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
        $this->mailer = new Mailer();
    }

    // ── POST /api/courses/{courseId}/enroll  (free courses only) ─────────────
    public function enroll(Request $req, int $courseId): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $course = $this->db->fetchOne(
            "SELECT id, title, slug, price, is_free, status FROM courses
             WHERE id = ? AND deleted_at IS NULL",
            [$courseId]
        );

        if (!$course) {
            Response::notFound('Course not found.');
        }
        if ($course['status'] !== COURSE_PUBLISHED) {
            Response::error('This course is not available for enrollment.', 400);
        }
        if (!$course['is_free'] && (float) $course['price'] > 0) {
            Response::error('This is a paid course. Please complete payment to enroll.', 402);
        }

        // Already enrolled?
        $existing = $this->db->fetchOne(
            "SELECT id, status FROM enrollments WHERE user_id = ? AND course_id = ?",
            [$user['id'], $courseId]
        );

        if ($existing) {
            if ($existing['status'] === ENROLL_CANCELLED) {
                // Re-activate
                $this->db->update('enrollments',
                    ['status' => ENROLL_ACTIVE, 'enrolled_at' => date('Y-m-d H:i:s')],
                    'id = ?', [$existing['id']]
                );
                Response::success(['enrollment_id' => $existing['id']], 'Re-enrolled successfully.');
            }
            Response::error('You are already enrolled in this course.', 409);
        }

        $enrollId = $this->db->insert('enrollments', [
            'user_id'     => $user['id'],
            'course_id'   => $courseId,
            'status'      => ENROLL_ACTIVE,
            'enrolled_at' => date('Y-m-d H:i:s'),
        ]);

        // Bump enrollment count
        $this->db->query(
            "UPDATE courses SET total_enrolled = total_enrolled + 1 WHERE id = ?",
            [$courseId]
        );

        $this->mailer->sendEnrollmentConfirmation($user, $course);
        $this->logger->info('Free enrollment', ['user' => $user['id'], 'course' => $courseId]);

        Response::created(['enrollment_id' => $enrollId], 'Enrolled successfully. Happy learning!');
    }

    // ── GET /api/student/courses  (my enrolled courses) ──────────────────────
    public function myCourses(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        [$page, $perPage, $offset] = $req->pagination();

        $status = $req->query('status'); // active | completed | cancelled
        $where  = 'e.user_id = ?';
        $params = [$user['id']];

        if ($status) {
            $where   .= ' AND e.status = ?';
            $params[] = $status;
        }

        $total = $this->db->count('enrollments e', $where, $params);

        $courses = $this->db->fetchAll(
            "SELECT e.id AS enrollment_id, e.status, e.progress_pct,
                    e.enrolled_at, e.completed_at, e.last_accessed,
                    c.id AS course_id, c.title, c.slug, c.thumbnail,
                    c.total_lessons, c.total_duration_sec, c.level,
                    u.first_name AS instructor_first, u.last_name AS instructor_last
             FROM enrollments e
             JOIN courses c ON c.id = e.course_id
             JOIN users u   ON u.id = c.instructor_id
             WHERE $where
             ORDER BY e.last_accessed DESC, e.enrolled_at DESC
             LIMIT ? OFFSET ?",
            [...$params, $perPage, $offset]
        );

        Response::paginated($courses, $total, $page, $perPage);
    }

    // ── GET /api/student/courses/{courseId}/access  (check access) ───────────
    public function checkAccess(Request $req, int $courseId): never {
        $user = AuthMiddleware::require();

        $enrollment = $this->db->fetchOne(
            "SELECT id, status, progress_pct, last_accessed FROM enrollments
             WHERE user_id = ? AND course_id = ? AND status = 'active'",
            [$user['id'], $courseId]
        );

        if (!$enrollment) {
            Response::success(['has_access' => false]);
        }

        // Update last_accessed
        $this->db->update('enrollments',
            ['last_accessed' => date('Y-m-d H:i:s')],
            'id = ?', [$enrollment['id']]
        );

        Response::success(['has_access' => true, 'enrollment' => $enrollment]);
    }

    // ── DELETE /api/student/enrollments/{id}  (cancel) ────────────────────────
    public function cancel(Request $req, int $id): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $enrollment = $this->db->fetchOne(
            "SELECT * FROM enrollments WHERE id = ? AND user_id = ?",
            [$id, $user['id']]
        );

        if (!$enrollment) {
            Response::notFound('Enrollment not found.');
        }
        if ($enrollment['status'] === ENROLL_CANCELLED) {
            Response::error('Enrollment is already cancelled.', 400);
        }

        $this->db->update('enrollments',
            ['status' => ENROLL_CANCELLED],
            'id = ?', [$id]
        );

        Response::success(null, 'Enrollment cancelled.');
    }

    // ── GET /api/admin/enrollments  (admin: all enrollments) ─────────────────
    public function adminIndex(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        [$page, $perPage, $offset] = $req->pagination();

        $where  = ['1'];
        $params = [];

        if ($courseId = $req->query('course_id')) {
            $where[]  = 'e.course_id = ?';
            $params[] = (int) $courseId;
        }
        if ($status = $req->query('status')) {
            $where[]  = 'e.status = ?';
            $params[] = $status;
        }

        $whereStr = implode(' AND ', $where);
        $total    = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM enrollments e WHERE $whereStr", $params
        )['c'];

        $rows = $this->db->fetchAll(
            "SELECT e.id, e.status, e.progress_pct, e.enrolled_at, e.completed_at,
                    u.id AS user_id, u.first_name, u.last_name, u.email,
                    c.id AS course_id, c.title AS course_title
             FROM enrollments e
             JOIN users u   ON u.id = e.user_id
             JOIN courses c ON c.id = e.course_id
             WHERE $whereStr
             ORDER BY e.enrolled_at DESC
             LIMIT ? OFFSET ?",
            [...$params, $perPage, $offset]
        );

        Response::paginated($rows, $total, $page, $perPage);
    }
}