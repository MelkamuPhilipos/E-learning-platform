<?php

namespace Modules\Quizzes;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\{Helpers, Logger};

/**
 * Quiz Controller
 * Handles: quiz CRUD (instructor), question CRUD,
 *          student: start attempt, submit answers, view results, retake
 */
class QuizController {

    private Database $db;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
    }

    // ═════════════ INSTRUCTOR: QUIZ MANAGEMENT ════════════════════════════════

    // ── POST /api/instructor/lessons/{lessonId}/quiz ──────────────────────────
    public function store(Request $req, int $lessonId): never {
        $user   = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $lesson = $this->getLesson($lessonId);
        $this->ensureCourseOwner($lesson['course_id'], $user);

        if ($this->db->count('quizzes', 'lesson_id = ?', [$lessonId]) > 0) {
            Response::error('A quiz already exists for this lesson. Update it instead.', 409);
        }

        $v = Validator::make($req->all(), [
            'title'            => 'required|string|max:200',
            'description'      => 'nullable|string',
            'time_limit_min'   => 'nullable|integer|min:1',
            'passing_score'    => 'nullable|integer|min:1|max:100',
            'max_attempts'     => 'nullable|integer|min:1',
            'shuffle_questions'=> 'nullable|boolean',
            'show_answers'     => 'nullable|boolean',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $id = $this->db->insert('quizzes', [
            'lesson_id'         => $lessonId,
            'course_id'         => $lesson['course_id'],
            'title'             => $req->input('title'),
            'description'       => $req->input('description'),
            'time_limit_min'    => $req->input('time_limit_min'),
            'passing_score'     => (int) $req->input('passing_score', 70),
            'max_attempts'      => (int) $req->input('max_attempts', 3),
            'shuffle_questions' => (int) $req->input('shuffle_questions', 1),
            'show_answers'      => (int) $req->input('show_answers', 1),
        ]);

        Response::created(['quiz_id' => $id], 'Quiz created.');
    }

    // ── PUT /api/instructor/quizzes/{id} ──────────────────────────────────────
    public function update(Request $req, int $id): never {
        $user = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $quiz = $this->getQuiz($id);
        $this->ensureCourseOwner($quiz['course_id'], $user);

        $fields = array_filter([
            'title'             => $req->input('title'),
            'description'       => $req->input('description'),
            'time_limit_min'    => $req->input('time_limit_min') !== null ? (int) $req->input('time_limit_min') : null,
            'passing_score'     => $req->input('passing_score') !== null ? (int) $req->input('passing_score') : null,
            'max_attempts'      => $req->input('max_attempts') !== null ? (int) $req->input('max_attempts') : null,
            'shuffle_questions' => $req->input('shuffle_questions') !== null ? (int) $req->input('shuffle_questions') : null,
            'show_answers'      => $req->input('show_answers') !== null ? (int) $req->input('show_answers') : null,
        ], fn($v) => $v !== null);

        if (!empty($fields)) {
            $this->db->update('quizzes', $fields, 'id = ?', [$id]);
        }

        Response::success(null, 'Quiz updated.');
    }

    // ── DELETE /api/instructor/quizzes/{id} ───────────────────────────────────
    public function destroy(Request $req, int $id): never {
        $user = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $quiz = $this->getQuiz($id);
        $this->ensureCourseOwner($quiz['course_id'], $user);

        $this->db->delete('quizzes', 'id = ?', [$id]);

        Response::success(null, 'Quiz deleted.');
    }

    // ═════════════ INSTRUCTOR: QUESTIONS ═════════════════════════════════════

    // ── POST /api/instructor/quizzes/{quizId}/questions ───────────────────────
    public function addQuestion(Request $req, int $quizId): never {
        $user = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $quiz = $this->getQuiz($quizId);
        $this->ensureCourseOwner($quiz['course_id'], $user);

        $v = Validator::make($req->all(), [
            'question'      => 'required|string',
            'type'          => 'required|in:single,multiple,true_false',
            'options'       => 'required|array',
            'correct_answer'=> 'required|string',
            'explanation'   => 'nullable|string',
            'points'        => 'nullable|integer|min:1',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $order = $this->db->fetchOne(
            "SELECT COALESCE(MAX(sort_order),0)+1 AS next FROM quiz_questions WHERE quiz_id = ?",
            [$quizId]
        )['next'];

        $id = $this->db->insert('quiz_questions', [
            'quiz_id'        => $quizId,
            'question'       => $req->input('question'),
            'type'           => $req->input('type'),
            'options'        => json_encode($req->input('options')),
            'correct_answer' => json_encode($req->input('correct_answer')),
            'explanation'    => $req->input('explanation'),
            'points'         => (int) $req->input('points', 1),
            'sort_order'     => $order,
        ]);

        Response::created(['question_id' => $id], 'Question added.');
    }

    // ── DELETE /api/instructor/quiz-questions/{id} ────────────────────────────
    public function deleteQuestion(Request $req, int $id): never {
        $user     = AuthMiddleware::requireRole([ROLE_INSTRUCTOR, ROLE_ADMIN]);
        $question = $this->db->fetchOne(
            "SELECT qq.*, qz.course_id FROM quiz_questions qq JOIN quizzes qz ON qz.id = qq.quiz_id WHERE qq.id = ?",
            [$id]
        );
        if (!$question) {
            Response::notFound('Question not found.');
        }
        $this->ensureCourseOwner($question['course_id'], $user);

        $this->db->delete('quiz_questions', 'id = ?', [$id]);

        Response::success(null, 'Question deleted.');
    }

    // ═════════════ STUDENT: TAKE QUIZ ════════════════════════════════════════

    // ── GET /api/student/lessons/{lessonId}/quiz ──────────────────────────────
    public function show(Request $req, int $lessonId): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $quiz = $this->db->fetchOne(
            "SELECT * FROM quizzes WHERE lesson_id = ?", [$lessonId]
        );
        if (!$quiz) {
            Response::notFound('No quiz found for this lesson.');
        }

        // Check enrollment
        $this->requireEnrollment($user['id'], $quiz['course_id']);

        // Count previous attempts
        $attempts = $this->db->count('quiz_attempts', 'user_id = ? AND quiz_id = ?', [$user['id'], $quiz['id']]);
        if ($attempts >= $quiz['max_attempts']) {
            Response::error("You have reached the maximum of {$quiz['max_attempts']} attempt(s).", 403);
        }

        // Load questions (hide correct answers)
        $questions = $this->db->fetchAll(
            "SELECT id, question, type, options, points, sort_order
             FROM quiz_questions WHERE quiz_id = ? ORDER BY " .
            ($quiz['shuffle_questions'] ? 'RAND()' : 'sort_order'),
            [$quiz['id']]
        );

        foreach ($questions as &$q) {
            $q['options'] = Helpers::jsonDecode($q['options'] ?? '[]');
        }

        Response::success([
            'quiz'      => [
                'id'             => $quiz['id'],
                'title'          => $quiz['title'],
                'description'    => $quiz['description'],
                'time_limit_min' => $quiz['time_limit_min'],
                'passing_score'  => $quiz['passing_score'],
                'max_attempts'   => $quiz['max_attempts'],
                'attempts_used'  => $attempts,
            ],
            'questions' => $questions,
        ]);
    }

    // ── POST /api/student/quizzes/{quizId}/submit ─────────────────────────────
    public function submit(Request $req, int $quizId): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);
        $quiz = $this->getQuiz($quizId);

        $this->requireEnrollment($user['id'], $quiz['course_id']);

        $attempts = $this->db->count('quiz_attempts', 'user_id = ? AND quiz_id = ?', [$user['id'], $quizId]);
        if ($attempts >= $quiz['max_attempts']) {
            Response::error("Maximum attempts ({$quiz['max_attempts']}) reached.", 403);
        }

        $answers = (array) $req->input('answers', []); // [question_id => answer_value]

        $questions    = $this->db->fetchAll(
            "SELECT id, correct_answer, points FROM quiz_questions WHERE quiz_id = ?", [$quizId]
        );
        $totalPoints  = array_sum(array_column($questions, 'points'));
        $earnedPoints = 0;
        $details      = [];

        foreach ($questions as $q) {
            $given   = $answers[$q['id']] ?? null;
            $correct = json_decode($q['correct_answer'], true);
            $isRight = $this->checkAnswer($given, $correct);
            if ($isRight) {
                $earnedPoints += $q['points'];
            }
            $details[$q['id']] = ['correct' => $isRight, 'points_earned' => $isRight ? $q['points'] : 0];
        }

        $score   = $totalPoints > 0 ? round($earnedPoints / $totalPoints * 100, 2) : 0;
        $passed  = $score >= $quiz['passing_score'];

        $attemptId = $this->db->insert('quiz_attempts', [
            'user_id'      => $user['id'],
            'quiz_id'      => $quizId,
            'course_id'    => $quiz['course_id'],
            'answers'      => json_encode($answers),
            'score'        => $score,
            'passed'       => (int) $passed,
            'time_taken_sec'=> (int) $req->input('time_taken_sec', 0),
            'submitted_at' => date('Y-m-d H:i:s'),
        ]);

        $result = [
            'attempt_id'   => $attemptId,
            'score'        => $score,
            'passing_score'=> $quiz['passing_score'],
            'passed'        => $passed,
            'earned_points' => $earnedPoints,
            'total_points'  => $totalPoints,
        ];

        // Include correct answers if quiz allows it
        if ($quiz['show_answers']) {
            foreach ($questions as &$q) {
                $details[$q['id']]['correct_answer'] = json_decode($q['correct_answer'], true);
                $details[$q['id']]['explanation']    = $q['explanation'] ?? null;
            }
            $result['details'] = $details;
        }

        Response::success($result, $passed ? 'Congratulations, you passed!' : 'Quiz submitted. Keep practicing!');
    }

    // ── GET /api/student/quizzes/{quizId}/results ─────────────────────────────
    public function results(Request $req, int $quizId): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $attempts = $this->db->fetchAll(
            "SELECT id, score, passed, time_taken_sec, submitted_at
             FROM quiz_attempts WHERE user_id = ? AND quiz_id = ?
             ORDER BY submitted_at DESC",
            [$user['id'], $quizId]
        );

        Response::success($attempts);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function getQuiz(int $id): array {
        $q = $this->db->fetchOne("SELECT * FROM quizzes WHERE id = ?", [$id]);
        if (!$q) Response::notFound('Quiz not found.');
        return $q;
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

    private function requireEnrollment(int $userId, int $courseId): void {
        $enrolled = $this->db->fetchOne(
            "SELECT id FROM enrollments WHERE user_id = ? AND course_id = ? AND status = 'active'",
            [$userId, $courseId]
        );
        if (!$enrolled) {
            Response::forbidden('You must be enrolled in this course to take quizzes.');
        }
    }

    private function checkAnswer(mixed $given, mixed $correct): bool {
        if (is_array($correct)) {
            $given = is_array($given) ? $given : [$given];
            sort($given);
            sort($correct);
            return $given === $correct;
        }
        return strtolower(trim((string) $given)) === strtolower(trim((string) $correct));
    }
}