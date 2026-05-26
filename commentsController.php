<?php

namespace Modules\Comments;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\Logger;

/**
 * Lesson Comments Controller
 * Students and instructors can post/reply to comments on lessons.
 *
 * Routes:
 *   GET    /api/lessons/{lessonId}/comments              – list comments
 *   POST   /api/lessons/{lessonId}/comments              – post a comment
 *   POST   /api/comments/{id}/reply                      – reply to comment
 *   DELETE /api/comments/{id}                            – delete own comment (or admin)
 */
class CommentsController {

    private Database $db;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
    }

    // ── GET /api/lessons/{lessonId}/comments ─────────────────────────────────
    public function index(Request $req, int $lessonId): never {
        $user = AuthMiddleware::requireAuth();

        $lesson = $this->getLessonOrFail($lessonId);
        $this->verifyAccess($user, $lesson);

        [$page, $perPage, $offset] = $req->pagination();

        $total = $this->db->fetchOne(
            "SELECT COUNT(*) as c FROM questions WHERE lesson_id = ? AND parent_id IS NULL",
            [$lessonId]
        )['c'];

        // Top-level questions with author info
        $comments = $this->db->fetchAll(
            "SELECT q.id, q.content, q.created_at, q.updated_at,
                    u.id AS user_id, u.first_name, u.last_name, u.avatar, u.role
             FROM questions q
             JOIN users u ON u.id = q.user_id
             WHERE q.lesson_id = ? AND q.parent_id IS NULL
             ORDER BY q.created_at DESC
             LIMIT ? OFFSET ?",
            [$lessonId, $perPage, $offset]
        );

        // Attach replies for each comment
        foreach ($comments as &$comment) {
            $comment['replies'] = $this->db->fetchAll(
                "SELECT q.id, q.content, q.created_at,
                        u.id AS user_id, u.first_name, u.last_name, u.avatar, u.role
                 FROM questions q
                 JOIN users u ON u.id = q.user_id
                 WHERE q.parent_id = ?
                 ORDER BY q.created_at ASC",
                [$comment['id']]
            );
        }
        unset($comment);

        Response::success([
            'data'        => $comments,
            'total'       => (int) $total,
            'page'        => $page,
            'per_page'    => $perPage,
        ]);
    }

    // ── POST /api/lessons/{lessonId}/comments ────────────────────────────────
    public function store(Request $req, int $lessonId): never {
        $user = AuthMiddleware::requireAuth();

        $v = Validator::make($req->all(), [
            'content' => 'required|string|min:2|max:5000',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $lesson = $this->getLessonOrFail($lessonId);
        $this->verifyAccess($user, $lesson);

        $id = $this->db->insert('questions', [
            'user_id'   => $user['id'],
            'lesson_id' => $lessonId,
            'course_id' => $lesson['course_id'],
            'content'   => trim($req->input('content')),
        ]);

        $comment = $this->db->fetchOne(
            "SELECT q.id, q.content, q.created_at,
                    u.first_name, u.last_name, u.avatar, u.role
             FROM questions q JOIN users u ON u.id = q.user_id
             WHERE q.id = ?",
            [$id]
        );

        Response::success($comment, 'Comment posted.', 201);
    }

    // ── POST /api/comments/{id}/reply ─────────────────────────────────────────
    public function reply(Request $req, int $parentId): never {
        $user = AuthMiddleware::requireAuth();

        $v = Validator::make($req->all(), [
            'content' => 'required|string|min:2|max:5000',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $parent = $this->db->fetchOne("SELECT * FROM questions WHERE id = ?", [$parentId]);
        if (!$parent || $parent['parent_id'] !== null) {
            Response::notFound('Parent comment not found or already a reply.');
        }

        $lesson = $this->getLessonOrFail($parent['lesson_id']);
        $this->verifyAccess($user, $lesson);

        $id = $this->db->insert('questions', [
            'user_id'   => $user['id'],
            'lesson_id' => $parent['lesson_id'],
            'course_id' => $parent['course_id'],
            'parent_id' => $parentId,
            'content'   => trim($req->input('content')),
        ]);

        $reply = $this->db->fetchOne(
            "SELECT q.id, q.content, q.created_at,
                    u.first_name, u.last_name, u.avatar, u.role
             FROM questions q JOIN users u ON u.id = q.user_id
             WHERE q.id = ?",
            [$id]
        );

        Response::success($reply, 'Reply posted.', 201);
    }

    // ── DELETE /api/comments/{id} ─────────────────────────────────────────────
    public function destroy(Request $req, int $id): never {
        $user = AuthMiddleware::requireAuth();

        $comment = $this->db->fetchOne("SELECT * FROM questions WHERE id = ?", [$id]);
        if (!$comment) {
            Response::notFound('Comment not found.');
        }

        // Only the author or an admin may delete
        if ($comment['user_id'] !== $user['id'] && $user['role'] !== ROLE_ADMIN) {
            Response::forbidden('You cannot delete this comment.');
        }

        // Cascade delete replies
        $this->db->delete('questions', 'parent_id = ?', [$id]);
        $this->db->delete('questions', 'id = ?',        [$id]);

        Response::success(null, 'Comment deleted.');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────
    private function getLessonOrFail(int $lessonId): array {
        $lesson = $this->db->fetchOne(
            "SELECT l.id, l.course_id, l.is_free FROM lessons l WHERE l.id = ?",
            [$lessonId]
        );
        if (!$lesson) {
            Response::notFound('Lesson not found.');
        }
        return $lesson;
    }

    private function verifyAccess(array $user, array $lesson): void {
        if ($user['role'] === ROLE_ADMIN) return;
        if ($lesson['is_free']) return; // Free preview — anyone can comment

        $hasAccess = $this->db->fetchOne(
            "SELECT id FROM enrollments WHERE user_id = ? AND course_id = ? AND status = 'active'",
            [$user['id'], $lesson['course_id']]
        );
        if (!$hasAccess) {
            // Instructors of this course also get access
            $isCourseInstructor = $this->db->fetchOne(
                "SELECT id FROM courses WHERE id = ? AND instructor_id = ?",
                [$lesson['course_id'], $user['id']]
            );
            if (!$isCourseInstructor) {
                Response::forbidden('You do not have access to this lesson.');
            }
        }
    }
}
