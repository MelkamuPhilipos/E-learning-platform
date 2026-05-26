<?php

namespace Modules\Lessons;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\{FileUploader, Helpers, Logger};

/**
 * Lesson Management Controller
 * Handles: sections CRUD, lessons CRUD, video upload,
 *          resource attachment, progress tracking
 */
class LessonController {

    private Database $db;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
    }

    // ═══════════════ SECTIONS ═══════════════════════════════════════════════

    // ── GET /api/instructor/courses/{courseId}/sections ──────────────────────
    public function getSections(Request $req, int $courseId): never {
        AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);

        $sections = $this->db->fetchAll(
            "SELECT s.*, COUNT(l.id) AS lesson_count, COALESCE(SUM(l.duration_sec), 0) AS total_duration
             FROM sections s
             LEFT JOIN lessons l ON l.section_id = s.id
             WHERE s.course_id = ?
             GROUP BY s.id
             ORDER BY s.sort_order",
            [$courseId]
        );

        foreach ($sections as &$section) {
            $section['lessons'] = $this->db->fetchAll(
                "SELECT id, title, slug, type, duration_sec, sort_order, is_free, is_published
                 FROM lessons WHERE section_id = ? ORDER BY sort_order",
                [$section['id']]
            );
        }

        Response::success($sections);
    }

    // ── POST /api/instructor/courses/{courseId}/sections ─────────────────────
    public function storeSection(Request $req, int $courseId): never {
        $user = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $this->ensureCourseOwner($courseId, $user);

        $v = Validator::make($req->all(), [
            'title'      => 'required|string|max:200',
            'description'=> 'nullable|string',
            'is_free'    => 'nullable|boolean',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $maxOrder = $this->db->fetchOne(
            "SELECT COALESCE(MAX(sort_order), 0) + 1 AS next FROM sections WHERE course_id = ?",
            [$courseId]
        )['next'];

        $id = $this->db->insert('sections', [
            'course_id'   => $courseId,
            'title'       => $req->input('title'),
            'description' => $req->input('description'),
            'sort_order'  => $maxOrder,
            'is_free'     => (int) $req->input('is_free', 0),
        ]);

        Response::created(['id' => $id], 'Section created.');
    }

    // ── PUT /api/instructor/sections/{id} ─────────────────────────────────────
    public function updateSection(Request $req, int $id): never {
        $user    = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $section = $this->getSection($id);
        $this->ensureCourseOwner($section['course_id'], $user);

        $fields = array_filter([
            'title'       => $req->input('title'),
            'description' => $req->input('description'),
            'sort_order'  => $req->input('sort_order') !== null ? (int) $req->input('sort_order') : null,
            'is_free'     => $req->input('is_free') !== null ? (int) $req->input('is_free') : null,
        ], fn($v) => $v !== null);

        if (!empty($fields)) {
            $this->db->update('sections', $fields, 'id = ?', [$id]);
        }

        Response::success(null, 'Section updated.');
    }

    // ── DELETE /api/instructor/sections/{id} ──────────────────────────────────
    public function destroySection(Request $req, int $id): never {
        $user    = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $section = $this->getSection($id);
        $this->ensureCourseOwner($section['course_id'], $user);

        // All child lessons are cascade-deleted by FK
        $this->db->delete('sections', 'id = ?', [$id]);
        $this->recalcCourseMeta($section['course_id']);

        Response::success(null, 'Section and its lessons deleted.');
    }

    // ── POST /api/instructor/sections/reorder ─────────────────────────────────
    public function reorderSections(Request $req, int $courseId): never {
        $user = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $this->ensureCourseOwner($courseId, $user);

        $order = (array) $req->input('order', []);   // [{id: 1, sort_order: 0}, ...]
        foreach ($order as $item) {
            if (isset($item['id'], $item['sort_order'])) {
                $this->db->update('sections',
                    ['sort_order' => (int) $item['sort_order']],
                    'id = ? AND course_id = ?',
                    [(int) $item['id'], $courseId]
                );
            }
        }

        Response::success(null, 'Sections reordered.');
    }

    // ═══════════════ LESSONS ════════════════════════════════════════════════

    // ── POST /api/instructor/sections/{sectionId}/lessons ────────────────────
    public function storeLesson(Request $req, int $sectionId): never {
        $user    = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $section = $this->getSection($sectionId);
        $this->ensureCourseOwner($section['course_id'], $user);

        $v = Validator::make($req->all(), [
            'title'          => 'required|string|max:200',
            'type'           => 'required|in:video,article,quiz,assignment,live',
            'content'        => 'nullable|string',
            'video_url'      => 'nullable|url',
            'video_provider' => 'nullable|in:local,youtube,vimeo,bunny',
            'duration_sec'   => 'nullable|integer|min:0',
            'is_free'        => 'nullable|boolean',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $slug  = Helpers::uniqueSlug($req->input('title'), 'lessons');
        $order = $this->db->fetchOne(
            "SELECT COALESCE(MAX(sort_order), 0) + 1 AS next FROM lessons WHERE section_id = ?",
            [$sectionId]
        )['next'];

        $id = $this->db->insert('lessons', [
            'section_id'     => $sectionId,
            'course_id'      => $section['course_id'],
            'title'          => $req->input('title'),
            'slug'           => $slug,
            'type'           => $req->input('type'),
            'content'        => $req->input('content'),
            'video_url'      => $req->input('video_url'),
            'video_provider' => $req->input('video_provider'),
            'duration_sec'   => (int) $req->input('duration_sec', 0),
            'sort_order'     => $order,
            'is_free'        => (int) $req->input('is_free', 0),
        ]);

        $this->recalcCourseMeta($section['course_id']);

        Response::created(['id' => $id, 'slug' => $slug], 'Lesson created.');
    }

    // ── PUT /api/instructor/lessons/{id} ──────────────────────────────────────
    public function updateLesson(Request $req, int $id): never {
        $user   = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $lesson = $this->getLesson($id);
        $this->ensureCourseOwner($lesson['course_id'], $user);

        $fields = array_filter([
            'title'          => $req->input('title'),
            'content'        => $req->input('content'),
            'video_url'      => $req->input('video_url'),
            'video_provider' => $req->input('video_provider'),
            'video_key'      => $req->input('video_key'),
            'duration_sec'   => $req->input('duration_sec') !== null ? (int) $req->input('duration_sec') : null,
            'is_free'        => $req->input('is_free') !== null ? (int) $req->input('is_free') : null,
            'is_published'   => $req->input('is_published') !== null ? (int) $req->input('is_published') : null,
            'transcript'     => $req->input('transcript'),
        ], fn($v) => $v !== null);

        if (isset($fields['title'])) {
            $fields['slug'] = Helpers::uniqueSlug($fields['title'], 'lessons', 'slug', $id);
        }

        if (!empty($fields)) {
            $this->db->update('lessons', $fields, 'id = ?', [$id]);
            $this->recalcCourseMeta($lesson['course_id']);
        }

        Response::success(null, 'Lesson updated.');
    }

    // ── DELETE /api/instructor/lessons/{id} ───────────────────────────────────
    public function destroyLesson(Request $req, int $id): never {
        $user   = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $lesson = $this->getLesson($id);
        $this->ensureCourseOwner($lesson['course_id'], $user);

        if ($lesson['video_key']) {
            FileUploader::delete($lesson['video_key']);
        }

        $this->db->delete('lessons', 'id = ?', [$id]);
        $this->recalcCourseMeta($lesson['course_id']);

        Response::success(null, 'Lesson deleted.');
    }

    // ── POST /api/instructor/lessons/{id}/video ───────────────────────────────
    public function uploadVideo(Request $req, int $id): never {
        $user   = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $lesson = $this->getLesson($id);
        $this->ensureCourseOwner($lesson['course_id'], $user);

        $file = $req->file('video');
        if (!$file) {
            Response::error('No video file provided.');
        }

        try {
            $result = FileUploader::upload($file, 'videos', ALLOWED_VIDEO_TYPES, MAX_VIDEO_SIZE);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage());
        }

        // Delete old video
        if ($lesson['video_key']) {
            FileUploader::delete($lesson['video_key']);
        }

        $this->db->update('lessons', [
            'video_key'      => $result['path'],
            'video_url'      => $result['url'],
            'video_provider' => 'local',
        ], 'id = ?', [$id]);

        Response::success(['video_url' => $result['url']], 'Video uploaded.');
    }

    // ── POST /api/instructor/lessons/{id}/resources ───────────────────────────
    public function uploadResource(Request $req, int $id): never {
        $user   = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $lesson = $this->getLesson($id);
        $this->ensureCourseOwner($lesson['course_id'], $user);

        $file = $req->file('resource');
        if (!$file) {
            Response::error('No resource file provided.');
        }

        try {
            $result = FileUploader::upload(
                $file, 'documents',
                [...ALLOWED_DOC_TYPES, 'application/zip', 'text/plain'],
                MAX_DOC_SIZE
            );
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage());
        }

        $resources   = Helpers::jsonDecode($lesson['resources'] ?? '[]');
        $resources[] = [
            'name' => Helpers::sanitizeFilename($file['name']),
            'path' => $result['path'],
            'url'  => $result['url'],
            'size' => $file['size'],
        ];

        $this->db->update('lessons', ['resources' => json_encode($resources)], 'id = ?', [$id]);

        Response::success(['url' => $result['url']], 'Resource uploaded.');
    }

    // ═══════════════ PROGRESS TRACKING ══════════════════════════════════════

    // ── POST /api/student/lessons/{id}/progress ───────────────────────────────
    public function updateProgress(Request $req, int $lessonId): never {
        $user   = AuthMiddleware::requireRole(ROLE_STUDENT);
        $lesson = $this->getLesson($lessonId);

        // Verify enrollment
        $enrolled = $this->db->fetchOne(
            "SELECT id FROM enrollments WHERE user_id = ? AND course_id = ? AND status = 'active'",
            [$user['id'], $lesson['course_id']]
        );
        if (!$enrolled) {
            Response::forbidden('You are not enrolled in this course.');
        }

        $watchTime  = (int) $req->input('watch_time_sec', 0);
        $position   = (int) $req->input('last_position', 0);
        $completed  = (bool) $req->input('is_completed', false);

        $existing = $this->db->fetchOne(
            "SELECT * FROM lesson_progress WHERE user_id = ? AND lesson_id = ?",
            [$user['id'], $lessonId]
        );

        if ($existing) {
            $newWatchTime = $existing['watch_time_sec'] + $watchTime;
            $isCompleted  = $existing['is_completed'] || $completed;
            $this->db->update('lesson_progress', [
                'watch_time_sec' => $newWatchTime,
                'last_position'  => $position,
                'is_completed'   => (int) $isCompleted,
                'completed_at'   => (!$existing['is_completed'] && $isCompleted) ? date('Y-m-d H:i:s') : $existing['completed_at'],
            ], 'id = ?', [$existing['id']]);
        } else {
            $this->db->insert('lesson_progress', [
                'user_id'        => $user['id'],
                'lesson_id'      => $lessonId,
                'course_id'      => $lesson['course_id'],
                'watch_time_sec' => $watchTime,
                'last_position'  => $position,
                'is_completed'   => (int) $completed,
                'completed_at'   => $completed ? date('Y-m-d H:i:s') : null,
            ]);
        }

        // Recalculate overall course progress
        $this->recalcProgress($user['id'], $lesson['course_id']);

        Response::success(null, 'Progress updated.');
    }

    // ── GET /api/student/courses/{courseId}/progress ──────────────────────────
    public function getCourseProgress(Request $req, int $courseId): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $enrollment = $this->db->fetchOne(
            "SELECT e.*, c.title, c.total_lessons FROM enrollments e
             JOIN courses c ON c.id = e.course_id
             WHERE e.user_id = ? AND e.course_id = ?",
            [$user['id'], $courseId]
        );

        if (!$enrollment) {
            Response::notFound('Enrollment not found.');
        }

        $progress = $this->db->fetchAll(
            "SELECT lp.lesson_id, lp.is_completed, lp.watch_time_sec, lp.last_position
             FROM lesson_progress lp WHERE lp.user_id = ? AND lp.course_id = ?",
            [$user['id'], $courseId]
        );

        Response::success([
            'enrollment'   => $enrollment,
            'progress_pct' => $enrollment['progress_pct'],
            'lessons'      => $progress,
        ]);
    }

    // ── GET /api/student/lessons/{id} ─────────────────────────────────────────
    public function showLesson(Request $req, int $id): never {
        $user   = AuthMiddleware::require();
        $lesson = $this->getLesson($id);

        // Free lessons are accessible to all
        if (!$lesson['is_free']) {
            $enrolled = $this->db->fetchOne(
                "SELECT id FROM enrollments WHERE user_id = ? AND course_id = ? AND status = 'active'",
                [$user['id'], $lesson['course_id']]
            );
            if (!$enrolled) {
                Response::forbidden('Purchase or enroll to access this lesson.');
            }
        }

        // Attach student's progress
        $lesson['progress'] = $this->db->fetchOne(
            "SELECT * FROM lesson_progress WHERE user_id = ? AND lesson_id = ?",
            [$user['id'], $lesson['id']]
        );

        // Decode resources
        $lesson['resources'] = Helpers::jsonDecode($lesson['resources'] ?? '[]');

        Response::success($lesson);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function getSection(int $id): array {
        $s = $this->db->fetchOne("SELECT * FROM sections WHERE id = ?", [$id]);
        if (!$s) Response::notFound('Section not found.');
        return $s;
    }

    private function getLesson(int $id): array {
        $l = $this->db->fetchOne("SELECT * FROM lessons WHERE id = ?", [$id]);
        if (!$l) Response::notFound('Lesson not found.');
        return $l;
    }

    private function ensureCourseOwner(int $courseId, array $user): void {
        if ($user['role'] === ROLE_ADMIN) return;
        $course = $this->db->fetchOne("SELECT instructor_id FROM courses WHERE id = ?", [$courseId]);
        if (!$course || (int) $course['instructor_id'] !== (int) $user['id']) {
            Response::forbidden('You do not own this course.');
        }
    }

    private function recalcCourseMeta(int $courseId): void {
        $meta = $this->db->fetchOne(
            "SELECT COUNT(*) AS lessons, COALESCE(SUM(duration_sec), 0) AS duration
             FROM lessons WHERE course_id = ? AND is_published = 1",
            [$courseId]
        );
        $this->db->update('courses', [
            'total_lessons'      => $meta['lessons'],
            'total_duration_sec' => $meta['duration'],
        ], 'id = ?', [$courseId]);
    }

    private function recalcProgress(int $userId, int $courseId): void {
        $total     = $this->db->count('lessons', 'course_id = ? AND is_published = 1', [$courseId]);
        $completed = $this->db->count(
            'lesson_progress',
            'user_id = ? AND course_id = ? AND is_completed = 1',
            [$userId, $courseId]
        );

        $pct = $total > 0 ? round($completed / $total * 100, 2) : 0.0;

        $update = ['progress_pct' => $pct, 'last_accessed' => date('Y-m-d H:i:s')];
        if ($pct >= 100.0) {
            $update['status']       = ENROLL_COMPLETED;
            $update['completed_at'] = date('Y-m-d H:i:s');
        }

        $this->db->update('enrollments', $update, 'user_id = ? AND course_id = ?', [$userId, $courseId]);
    }
}