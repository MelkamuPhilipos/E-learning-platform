<?php

namespace Modules\Courses;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\{FileUploader, Helpers, Logger, Cache};

/**
 * Course Management Controller
 * Handles: CRUD for courses, thumbnails, promo video,
 *          listing (public + admin), approval workflow
 */
class CourseController {

    private Database $db;
    private Logger   $logger;
    private Cache    $cache;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
        $this->cache  = new Cache();
    }

    // ── GET /api/courses (public listing) ────────────────────────────────────
    public function index(Request $req): never {
        [$page, $perPage, $offset] = $req->pagination();

        $where  = ["c.status = 'published' AND c.deleted_at IS NULL"];
        $params = [];

        if ($search = $req->query('search')) {
            $where[]  = "MATCH(c.title, c.subtitle, c.description) AGAINST (? IN BOOLEAN MODE)";
            $params[] = $search . '*';
        }

        if ($category = $req->query('category')) {
            $where[]  = "c.category_id = ?";
            $params[] = (int) $category;
        }

        if ($level = $req->query('level')) {
            $where[]  = "c.level = ?";
            $params[] = $level;
        }

        if ($lang = $req->query('language')) {
            $where[]  = "c.language = ?";
            $params[] = $lang;
        }

        if ($req->query('free') === '1') {
            $where[] = "c.is_free = 1";
        }

        if ($minRating = $req->query('min_rating')) {
            $where[]  = "c.avg_rating >= ?";
            $params[] = (float) $minRating;
        }

        $sort = match($req->query('sort')) {
            'newest'    => 'c.published_at DESC',
            'popular'   => 'c.total_enrolled DESC',
            'rating'    => 'c.avg_rating DESC',
            'price_asc' => 'c.price ASC',
            'price_desc'=> 'c.price DESC',
            default     => 'c.is_featured DESC, c.total_enrolled DESC',
        };

        $whereStr = implode(' AND ', $where);

        $total = (int) $this->db->fetchOne(
            "SELECT COUNT(*) as c FROM courses c WHERE $whereStr",
            $params
        )['c'];

        $courses = $this->db->fetchAll(
            "SELECT c.id, c.uuid, c.slug, c.title, c.subtitle, c.thumbnail, c.level,
                    c.price, c.discounted_price, c.discount_expiry, c.currency, c.is_free,
                    c.avg_rating, c.total_ratings, c.total_enrolled, c.total_duration_sec,
                    c.total_lessons, c.language, c.published_at,
                    u.first_name, u.last_name, u.avatar AS instructor_avatar,
                    cat.name AS category_name, cat.slug AS category_slug
             FROM courses c
             JOIN users u ON u.id = c.instructor_id
             LEFT JOIN categories cat ON cat.id = c.category_id
             WHERE $whereStr
             ORDER BY $sort
             LIMIT ? OFFSET ?",
            [...$params, $perPage, $offset]
        );

        foreach ($courses as &$c) {
            $c['effective_price'] = $this->effectivePrice($c);
        }

        Response::paginated($courses, $total, $page, $perPage);
    }

    // ── GET /api/courses/{slug} (public detail) ───────────────────────────────
    public function show(Request $req, string $slug): never {
        $course = $this->db->fetchOne(
            "SELECT c.*,
                    u.id AS instructor_user_id, u.first_name, u.last_name,
                    u.avatar AS instructor_avatar, u.bio AS instructor_bio,
                    ip.headline AS instructor_headline, ip.expertise,
                    cat.name AS category_name
             FROM courses c
             JOIN users u ON u.id = c.instructor_id
             LEFT JOIN instructor_profiles ip ON ip.user_id = u.id
             LEFT JOIN categories cat ON cat.id = c.category_id
             WHERE c.slug = ? AND c.deleted_at IS NULL",
            [$slug]
        );

        if (!$course || $course['status'] !== COURSE_PUBLISHED) {
            Response::notFound('Course not found.');
        }

        // Decode JSON fields
        $course['outcomes']     = Helpers::jsonDecode($course['outcomes'] ?? '[]');
        $course['requirements'] = Helpers::jsonDecode($course['requirements'] ?? '[]');

        // Sections and lessons (public preview)
        $sections = $this->db->fetchAll(
            "SELECT s.id, s.title, s.description, s.sort_order, s.is_free FROM sections s
             WHERE s.course_id = ? ORDER BY s.sort_order",
            [$course['id']]
        );

        foreach ($sections as &$section) {
            $section['lessons'] = $this->db->fetchAll(
                "SELECT l.id, l.title, l.slug, l.type, l.duration_sec, l.sort_order, l.is_free
                 FROM lessons l WHERE l.section_id = ? AND l.is_published = 1
                 ORDER BY l.sort_order",
                [$section['id']]
            );
        }

        $course['sections']      = $sections;
        $course['effective_price'] = $this->effectivePrice($course);

        // Tags
        $course['tags'] = $this->db->fetchAll(
            "SELECT t.name, t.slug FROM course_tags ct JOIN tags t ON t.id = ct.tag_id WHERE ct.course_id = ?",
            [$course['id']]
        );

        // Recent reviews
        $course['reviews'] = $this->db->fetchAll(
            "SELECT r.rating, r.title, r.body, r.created_at, r.instructor_reply,
                    u.first_name, u.last_name, u.avatar
             FROM reviews r JOIN users u ON u.id = r.user_id
             WHERE r.course_id = ? AND r.is_approved = 1
             ORDER BY r.created_at DESC LIMIT 10",
            [$course['id']]
        );

        // Check enrollment if authenticated
        $course['is_enrolled'] = false;
        $token = (new Request())->bearerToken();
        if ($token) {
            try {
                $payload = \Utils\JWT::decode($token);
                $userId  = (int) ($payload['sub'] ?? 0);
                $course['is_enrolled'] = $this->db->count(
                    'enrollments',
                    "user_id = ? AND course_id = ? AND status != 'cancelled'",
                    [$userId, $course['id']]
                ) > 0;
            } catch (\Throwable) {}
        }

        Response::success($course);
    }

    // ── POST /api/instructor/courses ──────────────────────────────────────────
    public function store(Request $req): never {
        $user = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);

        $v = Validator::make($req->all(), [
            'title'       => 'required|string|max:200',
            'subtitle'    => 'nullable|string|max:300',
            'description' => 'nullable|string',
            'category_id' => 'nullable|integer',
            'level'       => 'nullable|in:beginner,intermediate,advanced,all',
            'language'    => 'nullable|string|max:5',
            'price'       => 'nullable|numeric|min:0',
            'is_free'     => 'nullable|boolean',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $slug  = Helpers::uniqueSlug($req->input('title'), 'courses');
        $uuid  = Helpers::uuid();
        $price = (float) ($req->input('price', 0));

        $id = $this->db->insert('courses', [
            'uuid'          => $uuid,
            'instructor_id' => $user['id'],
            'category_id'   => $req->input('category_id'),
            'title'         => $req->input('title'),
            'slug'          => $slug,
            'subtitle'      => $req->input('subtitle'),
            'description'   => $req->input('description'),
            'level'         => $req->input('level', 'all'),
            'language'      => $req->input('language', 'en'),
            'price'         => $price,
            'is_free'       => $req->input('is_free', $price === 0.0 ? 1 : 0),
            'status'        => COURSE_DRAFT,
        ]);

        Response::created(['id' => $id, 'uuid' => $uuid, 'slug' => $slug], 'Course created.');
    }

    // ── PUT /api/instructor/courses/{id} ──────────────────────────────────────
    public function update(Request $req, int $id): never {
        $user   = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $course = $this->ownOrAdmin($id, $user);

        $v = Validator::make($req->all(), [
            'title'           => 'nullable|string|max:200',
            'subtitle'        => 'nullable|string|max:300',
            'description'     => 'nullable|string',
            'outcomes'        => 'nullable|array',
            'requirements'    => 'nullable|array',
            'target_audience' => 'nullable|string',
            'category_id'     => 'nullable|integer',
            'level'           => 'nullable|in:beginner,intermediate,advanced,all',
            'language'        => 'nullable|string|max:5',
            'price'           => 'nullable|numeric|min:0',
            'discounted_price'=> 'nullable|numeric|min:0',
            'discount_expiry' => 'nullable|date',
            'is_free'         => 'nullable|boolean',
            'certificate_enabled' => 'nullable|boolean',
            'passing_score'   => 'nullable|integer|min:0|max:100',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $fields = [];
        $map = [
            'title', 'subtitle', 'description', 'category_id', 'level', 'language',
            'price', 'discounted_price', 'discount_expiry', 'is_free',
            'target_audience', 'certificate_enabled', 'passing_score',
        ];
        foreach ($map as $f) {
            if ($req->input($f) !== null) {
                $fields[$f] = $req->input($f);
            }
        }

        if ($req->input('outcomes') !== null) {
            $fields['outcomes'] = json_encode($req->input('outcomes'));
        }
        if ($req->input('requirements') !== null) {
            $fields['requirements'] = json_encode($req->input('requirements'));
        }

        // Re-slug only if title changes
        if (!empty($fields['title'])) {
            $fields['slug'] = Helpers::uniqueSlug($fields['title'], 'courses', 'slug', $id);
        }

        // Revert to draft if content changed (requires re-review)
        if (!empty($fields) && $course['status'] === COURSE_PUBLISHED) {
            $contentFields = ['title', 'description', 'outcomes', 'requirements'];
            if (array_intersect(array_keys($fields), $contentFields)) {
                $fields['status'] = COURSE_DRAFT;
            }
        }

        if (empty($fields)) {
            Response::error('No valid fields to update.');
        }

        $this->db->update('courses', $fields, 'id = ?', [$id]);
        $this->cache->delete("course:$id");

        Response::success(['slug' => $fields['slug'] ?? $course['slug']], 'Course updated.');
    }

    // ── POST /api/instructor/courses/{id}/submit ──────────────────────────────
    public function submitForReview(Request $req, int $id): never {
        $user   = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $course = $this->ownOrAdmin($id, $user);

        if (!in_array($course['status'], [COURSE_DRAFT, 'rejected'])) {
            Response::error('Course is not in a submittable state.');
        }

        if ($course['total_lessons'] < 1) {
            Response::error('Please add at least one lesson before submitting.');
        }

        $this->db->update('courses', ['status' => COURSE_PENDING], 'id = ?', [$id]);

        Response::success(null, 'Course submitted for review.');
    }

    // ── POST /api/admin/courses/{id}/review ───────────────────────────────────
    public function review(Request $req, int $id): never {
        $admin = AuthMiddleware::requireRole(ROLE_ADMIN);

        $v = Validator::make($req->all(), [
            'action' => 'required|in:approve,reject',
            'note'   => 'nullable|string|max:2000',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $course = $this->db->fetchOne("SELECT * FROM courses WHERE id = ?", [$id]);
        if (!$course) {
            Response::notFound();
        }

        $action = $req->input('action');
        $fields = [
            'reviewed_by'  => $admin['id'],
            'reviewed_at'  => date('Y-m-d H:i:s'),
            'review_note'  => $req->input('note'),
        ];

        if ($action === 'approve') {
            $fields['status']       = COURSE_PUBLISHED;
            $fields['published_at'] = date('Y-m-d H:i:s');
        } else {
            $fields['status'] = 'rejected';
        }

        $this->db->update('courses', $fields, 'id = ?', [$id]);

        Response::success(null, "Course {$action}d successfully.");
    }

    // ── DELETE /api/instructor/courses/{id} ───────────────────────────────────
    public function destroy(Request $req, int $id): never {
        $user = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $this->ownOrAdmin($id, $user);

        $this->db->update('courses', ['deleted_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);

        Response::success(null, 'Course deleted.');
    }

    // ── POST /api/instructor/courses/{id}/thumbnail ───────────────────────────
    public function uploadThumbnail(Request $req, int $id): never {
        $user   = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $course = $this->ownOrAdmin($id, $user);

        $file = $req->file('thumbnail');
        if (!$file) {
            Response::error('No thumbnail file provided.');
        }

        try {
            $result = FileUploader::upload($file, 'images/thumbnails', ALLOWED_IMAGE_TYPES, MAX_IMAGE_SIZE);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage());
        }

        if ($course['thumbnail']) {
            FileUploader::delete($course['thumbnail']);
        }

        $this->db->update('courses', ['thumbnail' => $result['path']], 'id = ?', [$id]);

        Response::success(['thumbnail_url' => $result['url']], 'Thumbnail uploaded.');
    }

    // ── POST /api/instructor/courses/{id}/tags ────────────────────────────────
    public function syncTags(Request $req, int $id): never {
        $user = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $this->ownOrAdmin($id, $user);

        $tagNames = (array) $req->input('tags', []);
        $tagIds   = [];

        foreach ($tagNames as $name) {
            $name = trim(substr($name, 0, 60));
            if ($name === '') continue;
            $slug = Helpers::slug($name);
            $existing = $this->db->fetchOne("SELECT id FROM tags WHERE slug = ?", [$slug]);
            if ($existing) {
                $tagIds[] = $existing['id'];
            } else {
                $tagIds[] = $this->db->insert('tags', ['name' => $name, 'slug' => $slug]);
            }
        }

        $this->db->delete('course_tags', 'course_id = ?', [$id]);
        foreach ($tagIds as $tid) {
            $this->db->insert('course_tags', ['course_id' => $id, 'tag_id' => $tid]);
        }

        Response::success(null, 'Tags updated.');
    }

    // ── GET /api/instructor/courses (own courses) ─────────────────────────────
    public function myCoues(Request $req): never {
        $user = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);

        [$page, $perPage, $offset] = $req->pagination();

        $where  = 'c.instructor_id = ? AND c.deleted_at IS NULL';
        $params = [$user['id']];

        if ($status = $req->query('status')) {
            $where   .= ' AND c.status = ?';
            $params[] = $status;
        }

        $total   = $this->db->count('courses c', $where, $params);
        $courses = $this->db->fetchAll(
            "SELECT c.id, c.uuid, c.slug, c.title, c.status, c.price, c.is_free,
                    c.avg_rating, c.total_enrolled, c.total_lessons, c.total_duration_sec,
                    c.thumbnail, c.created_at, c.published_at,
                    (SELECT SUM(p.instructor_amount) FROM payments p WHERE p.course_id = c.id AND p.status = 'completed') AS total_revenue
             FROM courses c
             WHERE $where
             ORDER BY c.created_at DESC
             LIMIT ? OFFSET ?",
            [...$params, $perPage, $offset]
        );

        Response::paginated($courses, $total, $page, $perPage);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function ownOrAdmin(int $courseId, array $user): array {
        $course = $this->db->fetchOne(
            "SELECT * FROM courses WHERE id = ? AND deleted_at IS NULL", [$courseId]
        );
        if (!$course) {
            Response::notFound('Course not found.');
        }
        if ($user['role'] !== ROLE_ADMIN && (int) $course['instructor_id'] !== (int) $user['id']) {
            Response::forbidden('You do not own this course.');
        }
        return $course;
    }

    private function effectivePrice(array $course): float {
        if ($course['is_free']) return 0.0;
        if ($course['discounted_price'] && $course['discount_expiry'] && strtotime($course['discount_expiry']) > time()) {
            return (float) $course['discounted_price'];
        }
        return (float) $course['price'];
    }
}