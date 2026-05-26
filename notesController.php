<?php

namespace Modules\Notes;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\Logger;

/**
 * Notes Controller
 * Students can take private notes per lesson.
 *
 * Routes:
 *   GET    /api/lessons/{lessonId}/notes   – get own note for a lesson
 *   POST   /api/lessons/{lessonId}/notes   – create or update note
 *   DELETE /api/lessons/{lessonId}/notes   – delete own note
 */
class NotesController {

    private Database $db;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
    }

    // ── GET /api/lessons/{lessonId}/notes ────────────────────────────────────
    public function show(Request $req, int $lessonId): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $this->verifyEnrollment($user['id'], $lessonId);

        $note = $this->db->fetchOne(
            "SELECT id, content, updated_at FROM notes WHERE user_id = ? AND lesson_id = ?",
            [$user['id'], $lessonId]
        );

        Response::success($note ?? ['content' => '']);
    }

    // ── POST /api/lessons/{lessonId}/notes ───────────────────────────────────
    public function upsert(Request $req, int $lessonId): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $v = Validator::make($req->all(), [
            'content' => 'required|string|max:20000',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $this->verifyEnrollment($user['id'], $lessonId);

        $content = trim($req->input('content'));

        $existing = $this->db->fetchOne(
            "SELECT id FROM notes WHERE user_id = ? AND lesson_id = ?",
            [$user['id'], $lessonId]
        );

        if ($existing) {
            $this->db->update('notes', [
                'content'    => $content,
                'updated_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$existing['id']]);
            $message = 'Note updated.';
        } else {
            $lesson = $this->db->fetchOne("SELECT course_id FROM lessons WHERE id = ?", [$lessonId]);
            $this->db->insert('notes', [
                'user_id'   => $user['id'],
                'lesson_id' => $lessonId,
                'course_id' => $lesson['course_id'],
                'content'   => $content,
            ]);
            $message = 'Note saved.';
        }

        Response::success(null, $message);
    }

    // ── DELETE /api/lessons/{lessonId}/notes ─────────────────────────────────
    public function destroy(Request $req, int $lessonId): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $deleted = $this->db->delete(
            'notes',
            'user_id = ? AND lesson_id = ?',
            [$user['id'], $lessonId]
        );

        if (!$deleted) {
            Response::notFound('Note not found.');
        }

        Response::success(null, 'Note deleted.');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────
    private function verifyEnrollment(int $userId, int $lessonId): void {
        $lesson = $this->db->fetchOne("SELECT course_id FROM lessons WHERE id = ?", [$lessonId]);
        if (!$lesson) {
            Response::notFound('Lesson not found.');
        }
        $enrollment = $this->db->fetchOne(
            "SELECT id FROM enrollments WHERE user_id = ? AND course_id = ? AND status = 'active'",
            [$userId, $lesson['course_id']]
        );
        if (!$enrollment) {
            Response::forbidden('You are not enrolled in this course.');
        }
    }
}
