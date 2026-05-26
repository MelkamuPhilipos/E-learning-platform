<?php

namespace Modules\QA;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\Logger;

/**
 * Q&A and Notes Controller
 *
 * Q&A (course discussion):
 *   Students ask questions per course/lesson.
 *   Instructors answer (via InstructorController::answer).
 *   Anyone enrolled can view questions and answers.
 *
 * Notes:
 *   Students save private timestamped notes while watching a lesson.
 *
 * Routes:
 *   POST   /api/courses/{courseId}/questions           — ask a question
 *   GET    /api/courses/{courseId}/questions           — list questions for a course
 *   GET    /api/lessons/{lessonId}/questions           — list questions for a lesson
 *   GET    /api/questions/{id}                         — single question with answers
 *   DELETE /api/questions/{id}                         — delete own question
 *   POST   /api/questions/{id}/vote                    — upvote a question
 *   GET    /api/lessons/{lessonId}/notes               — get own notes for a lesson
 *   POST   /api/lessons/{lessonId}/notes               — save / upsert a note
 *   PUT    /api/notes/{id}                             — update a note
 *   DELETE /api/notes/{id}                             — delete a note
 */
class QAController {

    private Database $db;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Q&A
    // ─────────────────────────────────────────────────────────────────────────

    // ── POST /api/courses/{courseId}/questions ────────────────────────────────
    public function storeQuestion(Request $req, int $courseId): never {
        $user = AuthMiddleware::require();

        $course = $this->db->fetchOne(
            "SELECT id, instructor_id, status FROM courses WHERE id = ? AND deleted_at IS NULL",
            [$courseId]
        );
        if (!$course) {
            Response::notFound('Course not found.');
        }

        // Must be enrolled or be the instructor / admin
        if (!in_array($user['role'], [ROLE_ADMIN, ROLE_INSTRUCTOR])) {
            $enrolled = $this->db->count(
                'enrollments',
                "user_id = ? AND course_id = ? AND status = 'active'",
                [$user['id'], $courseId]
            );
            if (!$enrolled) {
                Response::forbidden('You must be enrolled in this course to ask questions.');
            }
        }

        $v = Validator::make($req->all(), [
            'title'     => 'required|string|max:300',
            'body'      => 'required|string|max:5000',
            'lesson_id' => 'nullable|integer',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $lessonId = $req->input('lesson_id') ? (int) $req->input('lesson_id') : null;

        // Validate lesson belongs to this course
        if ($lessonId) {
            $lesson = $this->db->fetchOne(
                "SELECT l.id FROM lessons l
                 JOIN sections s ON s.id = l.section_id
                 WHERE l.id = ? AND s.course_id = ?",
                [$lessonId, $courseId]
            );
            if (!$lesson) {
                Response::error('Lesson not found in this course.', 400);
            }
        }

        $questionId = $this->db->insert('questions', [
            'course_id' => $courseId,
            'lesson_id' => $lessonId,
            'user_id'   => $user['id'],
            'title'     => trim($req->input('title')),
            'body'      => trim($req->input('body')),
        ]);

        $this->logger->info('Question posted', ['user' => $user['id'], 'course' => $courseId, 'q' => $questionId]);

        $question = $this->db->fetchOne("SELECT * FROM questions WHERE id = ?", [$questionId]);

        Response::created($question, 'Question posted successfully.');
    }

    // ── GET /api/courses/{courseId}/questions ─────────────────────────────────
    public function indexByCourse(Request $req, int $courseId): never {
        AuthMiddleware::require();

        [$page, $perPage, $offset] = $req->pagination();

        $where  = 'q.course_id = ?';
        $params = [$courseId];

        if ($lessonId = $req->query('lesson_id')) {
            $where   .= ' AND q.lesson_id = ?';
            $params[] = (int) $lessonId;
        }

        if ($filter = $req->query('filter')) {
            if ($filter === 'unanswered') {
                $where .= ' AND q.is_answered = 0';
            } elseif ($filter === 'answered') {
                $where .= ' AND q.is_answered = 1';
            }
        }

        $total = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM questions q WHERE $where", $params
        )['c'];

        $questions = $this->db->fetchAll(
            "SELECT q.id, q.title, q.body, q.is_answered, q.vote_count, q.view_count,
                    q.created_at, q.lesson_id,
                    u.id AS user_id, u.first_name, u.last_name, u.avatar, u.role,
                    l.title AS lesson_title,
                    (SELECT COUNT(*) FROM answers a WHERE a.question_id = q.id) AS answer_count
             FROM questions q
             JOIN users u ON u.id = q.user_id
             LEFT JOIN lessons l ON l.id = q.lesson_id
             WHERE $where
             ORDER BY q.is_answered ASC, q.vote_count DESC, q.created_at DESC
             LIMIT ? OFFSET ?",
            [...$params, $perPage, $offset]
        );

        Response::paginated($questions, $total, $page, $perPage);
    }

    // ── GET /api/lessons/{lessonId}/questions ─────────────────────────────────
    public function indexByLesson(Request $req, int $lessonId): never {
        AuthMiddleware::require();

        [$page, $perPage, $offset] = $req->pagination();

        $total = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM questions WHERE lesson_id = ?", [$lessonId]
        )['c'];

        $questions = $this->db->fetchAll(
            "SELECT q.id, q.title, q.body, q.is_answered, q.vote_count, q.created_at,
                    u.id AS user_id, u.first_name, u.last_name, u.avatar, u.role,
                    (SELECT COUNT(*) FROM answers a WHERE a.question_id = q.id) AS answer_count
             FROM questions q
             JOIN users u ON u.id = q.user_id
             WHERE q.lesson_id = ?
             ORDER BY q.is_answered ASC, q.vote_count DESC, q.created_at DESC
             LIMIT ? OFFSET ?",
            [$lessonId, $perPage, $offset]
        );

        Response::paginated($questions, $total, $page, $perPage);
    }

    // ── GET /api/questions/{id}  (single question + all answers) ─────────────
    public function showQuestion(Request $req, int $id): never {
        AuthMiddleware::require();

        $question = $this->db->fetchOne(
            "SELECT q.*, u.first_name, u.last_name, u.avatar, u.role
             FROM questions q
             JOIN users u ON u.id = q.user_id
             WHERE q.id = ?",
            [$id]
        );
        if (!$question) {
            Response::notFound('Question not found.');
        }

        // Increment view count
        $this->db->query("UPDATE questions SET view_count = view_count + 1 WHERE id = ?", [$id]);

        $question['answers'] = $this->db->fetchAll(
            "SELECT a.id, a.body, a.is_accepted, a.vote_count, a.created_at,
                    u.id AS user_id, u.first_name, u.last_name, u.avatar, u.role
             FROM answers a
             JOIN users u ON u.id = a.user_id
             WHERE a.question_id = ?
             ORDER BY a.is_accepted DESC, a.vote_count DESC, a.created_at ASC",
            [$id]
        );

        Response::success($question);
    }

    // ── DELETE /api/questions/{id} ────────────────────────────────────────────
    public function destroyQuestion(Request $req, int $id): never {
        $user = AuthMiddleware::require();

        $question = $this->db->fetchOne("SELECT * FROM questions WHERE id = ?", [$id]);
        if (!$question) {
            Response::notFound('Question not found.');
        }

        // Own question or admin
        if ($question['user_id'] !== $user['id'] && $user['role'] !== ROLE_ADMIN) {
            Response::forbidden('You can only delete your own questions.');
        }

        $this->db->query("DELETE FROM answers WHERE question_id = ?", [$id]);
        $this->db->query("DELETE FROM questions WHERE id = ?", [$id]);

        Response::success(null, 'Question deleted.');
    }

    // ── POST /api/questions/{id}/vote ─────────────────────────────────────────
    public function voteQuestion(Request $req, int $id): never {
        $user = AuthMiddleware::require();

        $question = $this->db->fetchOne("SELECT id, user_id FROM questions WHERE id = ?", [$id]);
        if (!$question) {
            Response::notFound('Question not found.');
        }
        if ($question['user_id'] === $user['id']) {
            Response::error('You cannot vote on your own question.', 400);
        }

        $direction = $req->input('direction', 'up');
        $increment = ($direction === 'down') ? -1 : 1;
        $this->db->query(
            "UPDATE questions SET vote_count = vote_count + ? WHERE id = ?",
            [$increment, $id]
        );

        $updated = $this->db->fetchOne("SELECT vote_count FROM questions WHERE id = ?", [$id]);
        Response::success(['vote_count' => (int) $updated['vote_count']]);
    }

    // ── POST /api/answers/{id}/vote ───────────────────────────────────────────
    public function voteAnswer(Request $req, int $id): never {
        $user = AuthMiddleware::require();

        $answer = $this->db->fetchOne("SELECT id, user_id FROM answers WHERE id = ?", [$id]);
        if (!$answer) {
            Response::notFound('Answer not found.');
        }
        if ($answer['user_id'] === $user['id']) {
            Response::error('You cannot vote on your own answer.', 400);
        }

        $direction = $req->input('direction', 'up');
        $increment = ($direction === 'down') ? -1 : 1;
        $this->db->query(
            "UPDATE answers SET vote_count = vote_count + ? WHERE id = ?",
            [$increment, $id]
        );

        $updated = $this->db->fetchOne("SELECT vote_count FROM answers WHERE id = ?", [$id]);
        Response::success(['vote_count' => (int) $updated['vote_count']]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // NOTES
    // ─────────────────────────────────────────────────────────────────────────

    // ── GET /api/lessons/{lessonId}/notes  (own notes for a lesson) ───────────
    public function getNotes(Request $req, int $lessonId): never {
        $user = AuthMiddleware::require();

        $notes = $this->db->fetchAll(
            "SELECT id, content, timestamp_sec, created_at, updated_at
             FROM notes
             WHERE user_id = ? AND lesson_id = ?
             ORDER BY timestamp_sec ASC, created_at ASC",
            [$user['id'], $lessonId]
        );

        Response::success($notes);
    }

    // ── GET /api/courses/{courseId}/notes  (all notes for a course, grouped by lesson) ──
    public function getNotesByCourse(Request $req, int $courseId): never {
        $user = AuthMiddleware::require();

        $notes = $this->db->fetchAll(
            "SELECT n.id, n.lesson_id, n.content, n.timestamp_sec, n.created_at, n.updated_at,
                    l.title AS lesson_title
             FROM notes n
             JOIN lessons l ON l.id = n.lesson_id
             WHERE n.user_id = ? AND n.course_id = ?
             ORDER BY l.sort_order ASC, n.timestamp_sec ASC",
            [$user['id'], $courseId]
        );

        Response::success($notes);
    }

    // ── POST /api/lessons/{lessonId}/notes ────────────────────────────────────
    public function storeNote(Request $req, int $lessonId): never {
        $user = AuthMiddleware::require();

        $v = Validator::make($req->all(), [
            'content'       => 'required|string|max:5000',
            'timestamp_sec' => 'nullable|integer|min:0',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        // Resolve the course_id from the lesson
        $lesson = $this->db->fetchOne(
            "SELECT l.id, s.course_id FROM lessons l
             JOIN sections s ON s.id = l.section_id
             WHERE l.id = ?",
            [$lessonId]
        );
        if (!$lesson) {
            Response::notFound('Lesson not found.');
        }

        // Must be enrolled in the course
        $enrolled = $this->db->count(
            'enrollments',
            "user_id = ? AND course_id = ? AND status = 'active'",
            [$user['id'], $lesson['course_id']]
        );
        if (!$enrolled && !in_array($user['role'], [ROLE_ADMIN, ROLE_INSTRUCTOR])) {
            Response::forbidden('You must be enrolled to save notes.');
        }

        $noteId = $this->db->insert('notes', [
            'user_id'       => $user['id'],
            'lesson_id'     => $lessonId,
            'course_id'     => $lesson['course_id'],
            'content'       => trim($req->input('content')),
            'timestamp_sec' => $req->input('timestamp_sec') !== null
                ? (int) $req->input('timestamp_sec')
                : null,
        ]);

        $note = $this->db->fetchOne("SELECT * FROM notes WHERE id = ?", [$noteId]);

        Response::created($note, 'Note saved.');
    }

    // ── PUT /api/notes/{id} ───────────────────────────────────────────────────
    public function updateNote(Request $req, int $id): never {
        $user = AuthMiddleware::require();

        $note = $this->db->fetchOne(
            "SELECT * FROM notes WHERE id = ? AND user_id = ?",
            [$id, $user['id']]
        );
        if (!$note) {
            Response::notFound('Note not found.');
        }

        $v = Validator::make($req->all(), [
            'content'       => 'required|string|max:5000',
            'timestamp_sec' => 'nullable|integer|min:0',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $fields = ['content' => trim($req->input('content'))];
        if ($req->input('timestamp_sec') !== null) {
            $fields['timestamp_sec'] = (int) $req->input('timestamp_sec');
        }

        $this->db->update('notes', $fields, 'id = ?', [$id]);

        $updated = $this->db->fetchOne("SELECT * FROM notes WHERE id = ?", [$id]);

        Response::success($updated, 'Note updated.');
    }

    // ── DELETE /api/notes/{id} ────────────────────────────────────────────────
    public function destroyNote(Request $req, int $id): never {
        $user = AuthMiddleware::require();

        $note = $this->db->fetchOne(
            "SELECT id FROM notes WHERE id = ? AND user_id = ?",
            [$id, $user['id']]
        );
        if (!$note) {
            Response::notFound('Note not found.');
        }

        $this->db->query("DELETE FROM notes WHERE id = ?", [$id]);

        Response::success(null, 'Note deleted.');
    }
}