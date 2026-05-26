<?php

namespace Modules\Instructors;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\{FileUploader, Helpers, Logger};

class InstructorController {

    private Database $db;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
    }

    public function profile(): never {
        $user = AuthMiddleware::requireRole(ROLE_INSTRUCTOR);

        $profile = $this->db->fetchOne(
            "SELECT u.id, u.first_name, u.last_name, u.email, u.avatar, u.bio,
                    u.country, u.timezone, u.language, u.created_at,
                    ip.headline, ip.expertise, ip.website_url,
                    ip.linkedin_url, ip.twitter_url, ip.youtube_url,
                    ip.approval_status, ip.total_earnings, ip.pending_payout,
                    ip.payout_method
             FROM users u
             JOIN instructor_profiles ip ON ip.user_id = u.id
             WHERE u.id = ?",
            [$user['id']]
        );

        $profile['expertise'] = Helpers::jsonDecode($profile['expertise'] ?? '[]');

        // Stats
        $profile['total_courses']  = $this->db->count('courses', 'instructor_id = ? AND deleted_at IS NULL', [$user['id']]);
        $profile['total_students'] = (int) $this->db->fetchOne(
            "SELECT COUNT(DISTINCT e.user_id) AS c FROM enrollments e
             JOIN courses c ON c.id = e.course_id
             WHERE c.instructor_id = ?",
            [$user['id']]
        )['c'];
        $profile['avg_rating'] = (float) ($this->db->fetchOne(
            "SELECT AVG(r.rating) AS avg FROM reviews r
             JOIN courses c ON c.id = r.course_id
             WHERE c.instructor_id = ? AND r.is_approved = 1",
            [$user['id']]
        )['avg'] ?? 0);

        Response::success($profile);
    }

    // ── PUT /api/instructor/profile ───────────────────────────────────────────
    public function updateProfile(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_INSTRUCTOR);

        $v = Validator::make($req->all(), [
            'headline'     => 'nullable|string|max:200',
            'expertise'    => 'nullable|array',
            'website_url'  => 'nullable|url',
            'linkedin_url' => 'nullable|url',
            'twitter_url'  => 'nullable|url',
            'youtube_url'  => 'nullable|url',
            'bio'          => 'nullable|string|max:3000',
            'payout_method'=> 'nullable|in:bank,paypal,stripe',
            'payout_details'=> 'nullable|string',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $profileFields = array_filter([
            'headline'      => $req->input('headline'),
            'expertise'     => $req->input('expertise') !== null ? json_encode($req->input('expertise')) : null,
            'website_url'   => $req->input('website_url'),
            'linkedin_url'  => $req->input('linkedin_url'),
            'twitter_url'   => $req->input('twitter_url'),
            'youtube_url'   => $req->input('youtube_url'),
            'payout_method' => $req->input('payout_method'),
            'payout_details'=> $req->input('payout_details'),
        ], fn($v) => $v !== null);

        if (!empty($profileFields)) {
            $this->db->update('instructor_profiles', $profileFields, 'user_id = ?', [$user['id']]);
        }

        if ($bio = $req->input('bio')) {
            $this->db->update('users', ['bio' => $bio], 'id = ?', [$user['id']]);
        }

        Response::success(null, 'Instructor profile updated.');
    }

    // ── GET /api/instructor/earnings ──────────────────────────────────────────
    public function earnings(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_INSTRUCTOR);

        $profile = $this->db->fetchOne(
            "SELECT total_earnings, pending_payout FROM instructor_profiles WHERE user_id = ?",
            [$user['id']]
        );

        // Monthly breakdown (last 12 months)
        $monthly = $this->db->fetchAll(
            "SELECT DATE_FORMAT(p.paid_at, '%Y-%m') AS month,
                    SUM(p.instructor_amount) AS earnings,
                    COUNT(*) AS sales
             FROM payments p
             JOIN courses c ON c.id = p.course_id
             WHERE c.instructor_id = ? AND p.status = 'completed'
               AND p.paid_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
             GROUP BY month
             ORDER BY month ASC",
            [$user['id']]
        );

        // Per-course revenue
        $byCourse = $this->db->fetchAll(
            "SELECT c.id, c.title, c.slug, c.thumbnail,
                    COUNT(p.id) AS total_sales,
                    SUM(p.instructor_amount) AS total_revenue
             FROM courses c
             LEFT JOIN payments p ON p.course_id = c.id AND p.status = 'completed'
             WHERE c.instructor_id = ? AND c.deleted_at IS NULL
             GROUP BY c.id
             ORDER BY total_revenue DESC",
            [$user['id']]
        );

        Response::success([
            'total_earnings' => (float) $profile['total_earnings'],
            'pending_payout' => (float) $profile['pending_payout'],
            'monthly'        => $monthly,
            'by_course'      => $byCourse,
        ]);
    }

    // ── POST /api/instructor/payout-request ───────────────────────────────────
    public function requestPayout(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_INSTRUCTOR);

        $v = Validator::make($req->all(), [
            'amount' => 'required|numeric|min:10',
            'notes'  => 'nullable|string|max:500',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $profile = $this->db->fetchOne(
            "SELECT pending_payout, payout_method FROM instructor_profiles WHERE user_id = ?",
            [$user['id']]
        );
        if ((float) $profile['pending_payout'] < (float) $req->input('amount')) {
            Response::error('Requested amount exceeds your pending payout balance.', 400);
        }
        if (!$profile['payout_method']) {
            Response::error('Please configure your payout method before requesting a payout.', 400);
        }

        // Check no pending request exists
        if ($this->db->count('payout_requests', "instructor_id = ? AND status = 'pending'", [$user['id']]) > 0) {
            Response::error('You already have a pending payout request.', 409);
        }

        $this->db->insert('payout_requests', [
            'instructor_id' => $user['id'],
            'amount'        => (float) $req->input('amount'),
            'currency'      => 'USD',
            'status'        => 'pending',
            'notes'         => $req->input('notes'),
            'requested_at'  => date('Y-m-d H:i:s'),
        ]);

        Response::created(null, 'Payout request submitted. It will be processed within 5 business days.');
    }

    // ── GET /api/instructor/students ──────────────────────────────────────────
    public function students(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_INSTRUCTOR);

        [$page, $perPage, $offset] = $req->pagination();

        $courseId = $req->query('course_id');
        $where    = 'c.instructor_id = ?';
        $params   = [$user['id']];

        if ($courseId) {
            $where   .= ' AND e.course_id = ?';
            $params[] = (int) $courseId;
        }

        $total = (int) $this->db->fetchOne(
            "SELECT COUNT(DISTINCT e.user_id) AS c
             FROM enrollments e JOIN courses c ON c.id = e.course_id
             WHERE $where", $params
        )['c'];

        $students = $this->db->fetchAll(
            "SELECT DISTINCT u.id, u.first_name, u.last_name, u.email, u.avatar,
                    e.course_id, c.title AS course_title,
                    e.progress_pct, e.status, e.enrolled_at
             FROM enrollments e
             JOIN courses c ON c.id = e.course_id
             JOIN users u   ON u.id = e.user_id
             WHERE $where
             ORDER BY e.enrolled_at DESC
             LIMIT ? OFFSET ?",
            [...$params, $perPage, $offset]
        );

        Response::paginated($students, $total, $page, $perPage);
    }

    // ── GET /api/instructor/questions ─────────────────────────────────────────
    public function questions(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_INSTRUCTOR);

        [$page, $perPage, $offset] = $req->pagination();

        $total = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM questions q
             JOIN courses c ON c.id = q.course_id
             WHERE c.instructor_id = ?", [$user['id']]
        )['c'];

        $questions = $this->db->fetchAll(
            "SELECT q.id, q.title, q.body, q.is_answered, q.created_at,
                    u.first_name, u.last_name, u.avatar,
                    c.id AS course_id, c.title AS course_title,
                    l.title AS lesson_title
             FROM questions q
             JOIN courses c ON c.id = q.course_id
             JOIN users u   ON u.id = q.user_id
             LEFT JOIN lessons l ON l.id = q.lesson_id
             WHERE c.instructor_id = ?
             ORDER BY q.is_answered ASC, q.created_at DESC
             LIMIT ? OFFSET ?",
            [$user['id'], $perPage, $offset]
        );

        Response::paginated($questions, $total, $page, $perPage);
    }

    // ── POST /api/instructor/questions/{id}/answer ────────────────────────────
    public function answer(Request $req, int $questionId): never {
        $user = AuthMiddleware::requireRole(ROLE_INSTRUCTOR);

        $question = $this->db->fetchOne(
            "SELECT q.*, c.instructor_id FROM questions q JOIN courses c ON c.id = q.course_id WHERE q.id = ?",
            [$questionId]
        );
        if (!$question || (int) $question['instructor_id'] !== (int) $user['id']) {
            Response::forbidden('Question not found or not on your course.');
        }

        $v = \Core\Validator::make($req->all(), ['body' => 'required|string|max:5000']);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $this->db->insert('answers', [
            'question_id' => $questionId,
            'user_id'     => $user['id'],
            'body'        => $req->input('body'),
            'is_instructor'=> 1,
        ]);

        $this->db->update('questions', ['is_answered' => 1], 'id = ?', [$questionId]);

        Response::created(null, 'Answer posted.');
    }

    // ── GET /api/public/instructors/{id} ──────────────────────────────────────
    public function publicProfile(Request $req, int $id): never {
        $instructor = $this->db->fetchOne(
            "SELECT u.id, u.first_name, u.last_name, u.avatar, u.bio,
                    ip.headline, ip.expertise, ip.website_url,
                    ip.linkedin_url, ip.twitter_url, ip.youtube_url
             FROM users u
             JOIN instructor_profiles ip ON ip.user_id = u.id
             WHERE u.id = ? AND u.role = 'instructor'
               AND u.is_active = 1 AND u.deleted_at IS NULL
               AND ip.approval_status = 'approved'",
            [$id]
        );
        if (!$instructor) {
            Response::notFound('Instructor not found.');
        }

        $instructor['expertise'] = Helpers::jsonDecode($instructor['expertise'] ?? '[]');

        $instructor['courses'] = $this->db->fetchAll(
            "SELECT id, slug, title, thumbnail, avg_rating, total_enrolled, price, is_free
             FROM courses WHERE instructor_id = ? AND status = 'published' AND deleted_at IS NULL
             ORDER BY total_enrolled DESC LIMIT 10",
            [$id]
        );

        Response::success($instructor);
    }

    // ── POST /api/admin/instructors/{id}/approve ──────────────────────────────
    public function approve(Request $req, int $id): never {
        $admin  = AuthMiddleware::requireRole(ROLE_ADMIN);
        $action = $req->input('action', 'approve'); // approve | reject
        $note   = $req->input('note', '');

        $profile = $this->db->fetchOne("SELECT * FROM instructor_profiles WHERE user_id = ?", [$id]);
        if (!$profile) {
            Response::notFound('Instructor not found.');
        }

        $fields = [
            'approval_status' => $action === 'approve' ? 'approved' : 'rejected',
            'approval_note'   => $note,
        ];
        if ($action === 'approve') {
            $fields['approved_at'] = date('Y-m-d H:i:s');
        }

        $this->db->update('instructor_profiles', $fields, 'user_id = ?', [$id]);
        $this->logger->info("Instructor {$action}d", ['admin' => $admin['id'], 'instructor' => $id]);

        Response::success(null, "Instructor {$action}d successfully.");
    }
}