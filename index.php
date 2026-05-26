<?php

/**
 * =============================================================
 * E-Learning Platform — Front Controller / Router
 * =============================================================
 * All HTTP requests enter here.  Drop this file at the project
 * root (e.g. /public/index.php) or reference it from .htaccess.
 *
 * URL convention:  /api/{resource}/{...}
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/application.php';

use Core\{Request, Response};

// ── CORS ──────────────────────────────────────────────────────────────────────
$origin  = $_SERVER['HTTP_ORIGIN'] ?? '*';
$allowed = explode(',', getenv('ALLOWED_ORIGINS') ?: 'http://localhost:3000,http://localhost:8080');

if (in_array($origin, $allowed, true) || APP_ENV === 'development') {
    header("Access-Control-Allow-Origin: $origin");
} else {
    header('Access-Control-Allow-Origin: ' . ($allowed[0] ?? '*'));
}

header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Access-Control-Allow-Credentials: true');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ── Request + routing ─────────────────────────────────────────────────────────
$req    = new Request();
$method = $req->method();                    // GET | POST | PUT | DELETE …
$path   = trim(parse_url($req->path(), PHP_URL_PATH), '/');
// Strip a leading "api/" prefix if present
$path   = preg_replace('#^api/#', '', $path);
$parts  = explode('/', $path);

/**
 * route() — match a pattern like "courses/{id}/reviews"
 * Returns an array of captured segments, or null on mismatch.
 */
function route(string $method, string $pattern, string $reqMethod, array $parts): ?array {
    if (strtoupper($reqMethod) !== strtoupper($method)) return null;
    $patternParts = explode('/', trim($pattern, '/'));
    if (count($patternParts) !== count($parts)) return null;
    $params = [];
    foreach ($patternParts as $i => $seg) {
        if (str_starts_with($seg, '{') && str_ends_with($seg, '}')) {
            $params[trim($seg, '{}')] = $parts[$i];
        } elseif ($seg !== $parts[$i]) {
            return null;
        }
    }
    return $params;
}

// ── Helper: dispatch ─────────────────────────────────────────────────────────
function dispatch(callable $handler): never {
    try {
        $handler();
    } catch (\Throwable $e) {
        $body = ['success' => false, 'message' => 'Internal server error'];
        if (APP_DEBUG) {
            $body['debug'] = $e->getMessage();
            $body['file']  = $e->getFile() . ':' . $e->getLine();
        }
        http_response_code(500);
        echo json_encode($body);
        exit;
    }
    exit;
}

// =============================================================================
// ROUTE TABLE
// =============================================================================

// ── Auth ──────────────────────────────────────────────────────────────────────
if ($p = route('POST', 'auth/register',       $method, $parts)) dispatch(fn() => (new Modules\Auth\AuthController)->register($req));
if ($p = route('POST', 'auth/login',          $method, $parts)) dispatch(fn() => (new Modules\Auth\AuthController)->login($req));
if ($p = route('POST', 'auth/refresh',        $method, $parts)) dispatch(fn() => (new Modules\Auth\AuthController)->refresh($req));
if ($p = route('POST', 'auth/logout',         $method, $parts)) dispatch(fn() => (new Modules\Auth\AuthController)->logout($req));
if ($p = route('POST', 'auth/verify-email',   $method, $parts)) dispatch(fn() => (new Modules\Auth\AuthController)->verifyEmail($req));
if ($p = route('POST', 'auth/forgot-password',$method, $parts)) dispatch(fn() => (new Modules\Auth\AuthController)->forgotPassword($req));
if ($p = route('POST', 'auth/reset-password', $method, $parts)) dispatch(fn() => (new Modules\Auth\AuthController)->resetPassword($req));
if ($p = route('GET',  'auth/me',             $method, $parts)) dispatch(fn() => (new Modules\Auth\AuthController)->me());
if ($p = route('PUT',  'auth/change-password',$method, $parts)) dispatch(fn() => (new Modules\Auth\AuthController)->changePassword($req));

// ── 2FA ───────────────────────────────────────────────────────────────────────
if ($p = route('POST', 'auth/two-factor',         $method, $parts)) dispatch(fn() => (new Modules\Auth\TwoFactorController)->verify($req));
if ($p = route('POST', 'auth/two-factor/enable',  $method, $parts)) dispatch(fn() => (new Modules\Auth\TwoFactorController)->enable($req));
if ($p = route('POST', 'auth/two-factor/disable', $method, $parts)) dispatch(fn() => (new Modules\Auth\TwoFactorController)->disable($req));

// ── Social Login ──────────────────────────────────────────────────────────────
if ($p = route('GET', 'auth/social-login/{provider}',          $method, $parts)) dispatch(fn() => (new Modules\Auth\TwoFactorController)->redirectToProvider($req, $p['provider']));
if ($p = route('GET', 'auth/social-login/{provider}/callback', $method, $parts)) dispatch(fn() => (new Modules\Auth\TwoFactorController)->handleCallback($req, $p['provider']));

// ── Users (admin + self) ──────────────────────────────────────────────────────
if ($p = route('GET',    'admin/users',            $method, $parts)) dispatch(fn() => (new Modules\Users\UserController)->index($req));
if ($p = route('GET',    'admin/users/{id}',       $method, $parts)) dispatch(fn() => (new Modules\Users\UserController)->show($req, (int)$p['id']));
if ($p = route('PUT',    'admin/users/{id}',       $method, $parts)) dispatch(fn() => (new Modules\Users\UserController)->update($req, (int)$p['id']));
if ($p = route('DELETE', 'admin/users/{id}',       $method, $parts)) dispatch(fn() => (new Modules\Users\UserController)->destroy($req, (int)$p['id']));
if ($p = route('POST',   'admin/users/{id}/suspend',$method,$parts)) dispatch(fn() => (new Modules\Users\UserController)->suspend($req, (int)$p['id']));
if ($p = route('GET',    'admin/users/{id}/activity',$method,$parts))dispatch(fn() => (new Modules\Users\UserController)->activity($req, (int)$p['id']));
if ($p = route('PUT',    'users/profile',          $method, $parts)) dispatch(fn() => (new Modules\Users\UserController)->updateProfile($req));
if ($p = route('POST',   'users/avatar',           $method, $parts)) dispatch(fn() => (new Modules\Users\UserController)->uploadAvatar($req));
if ($p = route('GET',    'users/me',               $method, $parts)) dispatch(fn() => (new Modules\Auth\AuthController)->me());
if ($p = route('DELETE', 'users/delete-account',   $method, $parts)) dispatch(fn() => (new Modules\Users\UserController)->destroy($req, 0)); // 0 = self
if ($p = route('GET',    'users/activity',         $method, $parts)) dispatch(fn() => (new Modules\Student\StudentDashboardController)->activity($req));

// ── Categories ────────────────────────────────────────────────────────────────
if ($p = route('GET',    'categories',              $method, $parts)) dispatch(fn() => (new Modules\Categories\CategoryController)->index($req));
if ($p = route('GET',    'categories/{slug}',       $method, $parts)) dispatch(fn() => (new Modules\Categories\CategoryController)->show($req, $p['slug']));
if ($p = route('POST',   'admin/categories',        $method, $parts)) dispatch(fn() => (new Modules\Categories\CategoryController)->store($req));
if ($p = route('PUT',    'admin/categories/{id}',   $method, $parts)) dispatch(fn() => (new Modules\Categories\CategoryController)->update($req, (int)$p['id']));
if ($p = route('DELETE', 'admin/categories/{id}',   $method, $parts)) dispatch(fn() => (new Modules\Categories\CategoryController)->destroy($req, (int)$p['id']));
if ($p = route('POST',   'admin/categories/reorder',$method, $parts)) dispatch(fn() => (new Modules\Categories\CategoryController)->reorder($req));

// ── Courses ───────────────────────────────────────────────────────────────────
if ($p = route('GET',    'courses',                      $method, $parts)) dispatch(fn() => (new Modules\Courses\CourseController)->index($req));
if ($p = route('GET',    'courses/{slug}',               $method, $parts)) dispatch(fn() => (new Modules\Courses\CourseController)->show($req, $p['slug']));
if ($p = route('POST',   'instructor/courses',           $method, $parts)) dispatch(fn() => (new Modules\Courses\CourseController)->store($req));
if ($p = route('PUT',    'instructor/courses/{id}',      $method, $parts)) dispatch(fn() => (new Modules\Courses\CourseController)->update($req, (int)$p['id']));
if ($p = route('DELETE', 'instructor/courses/{id}',      $method, $parts)) dispatch(fn() => (new Modules\Courses\CourseController)->destroy($req, (int)$p['id']));
if ($p = route('POST',   'instructor/courses/{id}/submit',$method,$parts)) dispatch(fn() => (new Modules\Courses\CourseController)->submitForReview($req, (int)$p['id']));
if ($p = route('POST',   'admin/courses/{id}/approve',   $method, $parts)) dispatch(fn() => (new Modules\Courses\CourseController)->review($req, (int)$p['id']));
if ($p = route('DELETE', 'admin/courses/{id}',           $method, $parts)) dispatch(fn() => (new Modules\Courses\CourseController)->destroy($req, (int)$p['id']));
if ($p = route('GET',    'admin/courses',                $method, $parts)) dispatch(fn() => (new Modules\Courses\CourseController)->index($req));
if ($p = route('GET',    'instructor/courses',           $method, $parts)) dispatch(fn() => (new Modules\Courses\CourseController)->myCoues($req));

// ── Search & Discovery ────────────────────────────────────────────────────────
if ($p = route('GET', 'search',             $method, $parts)) dispatch(fn() => (new Modules\Search\SearchController)->search($req));
if ($p = route('GET', 'courses/trending',   $method, $parts)) dispatch(fn() => (new Modules\Search\SearchController)->trending($req));
if ($p = route('GET', 'courses/featured',   $method, $parts)) dispatch(fn() => (new Modules\Search\SearchController)->featured($req));
if ($p = route('GET', 'courses/recommended',$method, $parts)) dispatch(fn() => (new Modules\Search\SearchController)->recommended($req));
if ($p = route('GET', 'courses/{slug}/related',$method,$parts))dispatch(fn() => (new Modules\Search\SearchController)->related($req, $p['slug']));

// ── Sections & Lessons ────────────────────────────────────────────────────────
if ($p = route('GET',    'instructor/courses/{courseId}/sections',    $method, $parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->getSections($req, (int)$p['courseId']));
if ($p = route('POST',   'instructor/courses/{courseId}/sections',    $method, $parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->storeSection($req, (int)$p['courseId']));
if ($p = route('PUT',    'instructor/sections/{id}',                  $method, $parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->updateSection($req, (int)$p['id']));
if ($p = route('DELETE', 'instructor/sections/{id}',                  $method, $parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->destroySection($req, (int)$p['id']));
if ($p = route('POST',   'instructor/courses/{courseId}/sections/reorder',$method,$parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->reorderSections($req, (int)$p['courseId']));
if ($p = route('POST',   'instructor/sections/{sectionId}/lessons',   $method, $parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->storeLesson($req, (int)$p['sectionId']));
if ($p = route('PUT',    'instructor/lessons/{id}',                   $method, $parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->updateLesson($req, (int)$p['id']));
if ($p = route('DELETE', 'instructor/lessons/{id}',                   $method, $parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->destroyLesson($req, (int)$p['id']));
if ($p = route('POST',   'instructor/lessons/{id}/video',             $method, $parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->uploadVideo($req, (int)$p['id']));
if ($p = route('POST',   'instructor/lessons/{id}/resources',         $method, $parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->uploadResource($req, (int)$p['id']));
if ($p = route('GET',    'student/lessons/{id}',                      $method, $parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->showLesson($req, (int)$p['id']));
if ($p = route('GET',    'lessons/{id}',                              $method, $parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->showLesson($req, (int)$p['id']));
if ($p = route('POST',   'student/lessons/{id}/progress',             $method, $parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->updateProgress($req, (int)$p['id']));
if ($p = route('POST',   'lessons/{id}/progress',                     $method, $parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->updateProgress($req, (int)$p['id']));
if ($p = route('GET',    'student/courses/{courseId}/progress',        $method, $parts)) dispatch(fn() => (new Modules\Lessons\LessonController)->getCourseProgress($req, (int)$p['courseId']));

// ── Notes ─────────────────────────────────────────────────────────────────────
if ($p = route('GET',    'lessons/{lessonId}/notes', $method, $parts)) dispatch(fn() => (new Modules\Notes\NotesController)->show($req, (int)$p['lessonId']));
if ($p = route('POST',   'lessons/{lessonId}/notes', $method, $parts)) dispatch(fn() => (new Modules\Notes\NotesController)->upsert($req, (int)$p['lessonId']));
if ($p = route('DELETE', 'lessons/{lessonId}/notes', $method, $parts)) dispatch(fn() => (new Modules\Notes\NotesController)->destroy($req, (int)$p['lessonId']));

// ── Comments ──────────────────────────────────────────────────────────────────
if ($p = route('GET',    'lessons/{lessonId}/comments', $method, $parts)) dispatch(fn() => (new Modules\Comments\CommentsController)->index($req, (int)$p['lessonId']));
if ($p = route('POST',   'lessons/{lessonId}/comments', $method, $parts)) dispatch(fn() => (new Modules\Comments\CommentsController)->store($req, (int)$p['lessonId']));
if ($p = route('POST',   'comments/{id}/reply',         $method, $parts)) dispatch(fn() => (new Modules\Comments\CommentsController)->reply($req, (int)$p['id']));
if ($p = route('DELETE', 'comments/{id}',               $method, $parts)) dispatch(fn() => (new Modules\Comments\CommentsController)->destroy($req, (int)$p['id']));

// ── Quizzes ───────────────────────────────────────────────────────────────────
if ($p = route('POST',   'instructor/lessons/{lessonId}/quiz',    $method, $parts)) dispatch(fn() => (new Modules\Quizzes\QuizController)->store($req, (int)$p['lessonId']));
if ($p = route('PUT',    'instructor/quizzes/{id}',               $method, $parts)) dispatch(fn() => (new Modules\Quizzes\QuizController)->update($req, (int)$p['id']));
if ($p = route('DELETE', 'instructor/quizzes/{id}',               $method, $parts)) dispatch(fn() => (new Modules\Quizzes\QuizController)->destroy($req, (int)$p['id']));
if ($p = route('POST',   'instructor/quizzes/{quizId}/questions', $method, $parts)) dispatch(fn() => (new Modules\Quizzes\QuizController)->addQuestion($req, (int)$p['quizId']));
if ($p = route('DELETE', 'instructor/questions/{id}',             $method, $parts)) dispatch(fn() => (new Modules\Quizzes\QuizController)->deleteQuestion($req, (int)$p['id']));
if ($p = route('GET',    'quizzes/{quizId}',                      $method, $parts)) dispatch(fn() => (new Modules\Quizzes\QuizController)->show($req, (int)$p['quizId']));
if ($p = route('POST',   'quizzes/{quizId}/submit',               $method, $parts)) dispatch(fn() => (new Modules\Quizzes\QuizController)->submit($req, (int)$p['quizId']));
if ($p = route('GET',    'quizzes/{quizId}/stats',                $method, $parts)) dispatch(fn() => (new Modules\Quizzes\QuizController)->results($req, (int)$p['quizId']));

// ── Reviews ───────────────────────────────────────────────────────────────────
if ($p = route('GET',    'courses/{courseId}/reviews', $method, $parts)) dispatch(fn() => (new Modules\Reviews\ReviewController)->index($req, (int)$p['courseId']));
if ($p = route('POST',   'courses/{courseId}/reviews', $method, $parts)) dispatch(fn() => (new Modules\Reviews\ReviewController)->store($req, (int)$p['courseId']));
if ($p = route('PUT',    'courses/{courseId}/reviews/{id}', $method, $parts)) dispatch(fn() => (new Modules\Reviews\ReviewController)->update($req, (int)$p['courseId'], (int)$p['id']));
if ($p = route('DELETE', 'courses/{courseId}/reviews/{id}', $method, $parts)) dispatch(fn() => (new Modules\Reviews\ReviewController)->destroy($req, (int)$p['courseId'], (int)$p['id']));
if ($p = route('POST',   'reviews/{id}/reply',   $method, $parts)) dispatch(fn() => (new Modules\Reviews\ReviewController)->reply($req, (int)$p['id']));
if ($p = route('POST',   'reviews/{id}/approve', $method, $parts)) dispatch(fn() => (new Modules\Reviews\ReviewController)->approve($req, (int)$p['id']));
if ($p = route('GET',    'admin/reviews',        $method, $parts)) dispatch(fn() => (new Modules\Reviews\ReviewController)->adminIndex($req));

// ── Enrollments ───────────────────────────────────────────────────────────────
if ($p = route('POST',   'courses/{courseId}/enroll',      $method, $parts)) dispatch(fn() => (new Modules\Enrollments\EnrollmentController)->enroll($req, (int)$p['courseId']));
if ($p = route('GET',    'student/courses',                $method, $parts)) dispatch(fn() => (new Modules\Enrollments\EnrollmentController)->myCourses($req));
if ($p = route('GET',    'student/courses/{courseId}/access',$method,$parts))dispatch(fn() => (new Modules\Enrollments\EnrollmentController)->checkAccess($req, (int)$p['courseId']));
if ($p = route('DELETE', 'enrollments/{id}',               $method, $parts)) dispatch(fn() => (new Modules\Enrollments\EnrollmentController)->cancel($req, (int)$p['id']));
if ($p = route('GET',    'admin/enrollments',              $method, $parts)) dispatch(fn() => (new Modules\Enrollments\EnrollmentController)->adminIndex($req));

// ── Cart ──────────────────────────────────────────────────────────────────────
if ($p = route('GET',    'cart',             $method, $parts)) dispatch(fn() => (new Modules\Cart\CartController)->index($req));
if ($p = route('POST',   'cart',             $method, $parts)) dispatch(fn() => (new Modules\Cart\CartController)->store($req));
if ($p = route('DELETE', 'cart/{courseId}',  $method, $parts)) dispatch(fn() => (new Modules\Cart\CartController)->destroy($req, (int)$p['courseId']));
if ($p = route('POST',   'cart/checkout',    $method, $parts)) dispatch(fn() => (new Modules\Cart\CartController)->checkout($req));

// ── Wishlist / Bookmarks ──────────────────────────────────────────────────────
if ($p = route('GET',    'students/saved-courses',          $method, $parts)) dispatch(fn() => (new Modules\Wishlist\WishlistController)->index($req));
if ($p = route('POST',   'courses/{courseId}/bookmark',     $method, $parts)) dispatch(fn() => (new Modules\Wishlist\WishlistController)->store($req, (int)$p['courseId']));
if ($p = route('DELETE', 'courses/{courseId}/bookmark',     $method, $parts)) dispatch(fn() => (new Modules\Wishlist\WishlistController)->destroy($req, (int)$p['courseId']));

// ── Payments ──────────────────────────────────────────────────────────────────
if ($p = route('POST', 'payments/initiate',         $method, $parts)) dispatch(fn() => (new Modules\Payments\PaymentController)->initiate($req));
if ($p = route('POST', 'payments/stripe/webhook',   $method, $parts)) dispatch(fn() => (new Modules\Payments\PaymentController)->stripeWebhook($req));
if ($p = route('POST', 'payments/paypal/capture',   $method, $parts)) dispatch(fn() => (new Modules\Payments\PaymentController)->paypalCapture($req));
if ($p = route('POST', 'payments/{id}/refund',      $method, $parts)) dispatch(fn() => (new Modules\Payments\PaymentController)->refund($req, (int)$p['id']));
if ($p = route('POST', 'payments/validate-coupon',  $method, $parts)) dispatch(fn() => (new Modules\Payments\PaymentController)->validateCoupon($req));
if ($p = route('GET',  'payments',                  $method, $parts)) dispatch(fn() => (new Modules\Payments\PaymentController)->myPayments($req));
if ($p = route('GET',  'admin/payments',            $method, $parts)) dispatch(fn() => (new Modules\Payments\PaymentController)->adminIndex($req));

// ── Certificates ──────────────────────────────────────────────────────────────
if ($p = route('POST', 'courses/{courseId}/certificate',   $method, $parts)) dispatch(fn() => (new Modules\Certificates\CertificateController)->issue($req, (int)$p['courseId']));
if ($p = route('GET',  'student/certificates',             $method, $parts)) dispatch(fn() => (new Modules\Certificates\CertificateController)->myCertificates($req));
if ($p = route('GET',  'students/certificates',            $method, $parts)) dispatch(fn() => (new Modules\Student\StudentDashboardController)->certificates($req));
if ($p = route('GET',  'certificates/verify/{number}',    $method, $parts)) dispatch(fn() => (new Modules\Certificates\CertificateController)->verify($req, $p['number']));
if ($p = route('POST', 'admin/certificates/{id}/revoke',  $method, $parts)) dispatch(fn() => (new Modules\Certificates\CertificateController)->revoke($req, (int)$p['id']));
if ($p = route('GET',  'admin/certificates',              $method, $parts)) dispatch(fn() => (new Modules\Certificates\CertificateController)->adminIndex($req));

// ── Instructor ────────────────────────────────────────────────────────────────
if ($p = route('GET',  'instructor/profile',            $method, $parts)) dispatch(fn() => (new Modules\Instructors\InstructorController)->profile());
if ($p = route('PUT',  'instructor/profile',            $method, $parts)) dispatch(fn() => (new Modules\Instructors\InstructorController)->updateProfile($req));
if ($p = route('GET',  'instructor/earnings',           $method, $parts)) dispatch(fn() => (new Modules\Instructors\InstructorController)->earnings($req));
if ($p = route('POST', 'instructor/payout-request',     $method, $parts)) dispatch(fn() => (new Modules\Instructors\InstructorController)->requestPayout($req));
if ($p = route('GET',  'instructor/students',           $method, $parts)) dispatch(fn() => (new Modules\Instructors\InstructorController)->students($req));
if ($p = route('GET',  'instructor/questions',          $method, $parts)) dispatch(fn() => (new Modules\Instructors\InstructorController)->questions($req));
if ($p = route('POST', 'instructor/questions/{id}/answer',$method,$parts)) dispatch(fn() => (new Modules\Instructors\InstructorController)->answer($req, (int)$p['id']));
if ($p = route('GET',  'public/instructors/{id}',       $method, $parts)) dispatch(fn() => (new Modules\Instructors\InstructorController)->publicProfile($req, (int)$p['id']));
if ($p = route('POST', 'admin/instructors/{id}/approve',$method, $parts)) dispatch(fn() => (new Modules\Instructors\InstructorController)->approve($req, (int)$p['id']));
if ($p = route('GET',  'admin/instructors',             $method, $parts)) dispatch(fn() => (new Modules\Instructors\InstructorController)->index($req));

// ── Instructor Analytics ──────────────────────────────────────────────────────
if ($p = route('GET', 'instructor/analytics',              $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->instructorCourseAnalytics($req));
if ($p = route('GET', 'instructor/analytics/courses',      $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->instructorCourseAnalytics($req));
if ($p = route('GET', 'instructor/analytics/courses/{id}', $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->instructorCourseDetail($req, (int)$p['id']));
if ($p = route('GET', 'instructor/revenue',                $method, $parts)) dispatch(fn() => (new Modules\Instructors\InstructorController)->earnings($req));
if ($p = route('GET', 'instructor/progress',               $method, $parts)) dispatch(fn() => (new Modules\Instructors\InstructorController)->students($req));

// ── Admin Analytics ───────────────────────────────────────────────────────────
if ($p = route('GET', 'admin/analytics',              $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->adminOverview($req));
if ($p = route('GET', 'admin/analytics/users',        $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->userGrowth($req));
if ($p = route('GET', 'admin/analytics/revenue',      $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->revenueReport($req));
if ($p = route('GET', 'admin/analytics/traffic',      $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->platformTraffic($req));
if ($p = route('GET', 'admin/analytics/completion',   $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->completionRates($req));
if ($p = route('POST','analytics/event',              $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->trackEvent($req));

// ── Frontend-named analytics aliases ─────────────────────────────────────────
if ($p = route('GET', 'analytics/user-growth',       $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->userGrowth($req));
if ($p = route('GET', 'analytics/course-popularity', $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->instructorCourseAnalytics($req));
if ($p = route('GET', 'analytics/completion-rate',   $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->completionRates($req));
if ($p = route('GET', 'analytics/earnings',          $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->revenueReport($req));
if ($p = route('GET', 'analytics/engagement',        $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->completionRates($req));
if ($p = route('GET', 'analytics/traffic',           $method, $parts)) dispatch(fn() => (new Modules\Analytics\AnalyticsController)->platformTraffic($req));

// ── Notifications ─────────────────────────────────────────────────────────────
if ($p = route('GET',    'notifications',             $method, $parts)) dispatch(fn() => (new Modules\Notifications\NotificationController)->index($req));
if ($p = route('GET',    'notifications/unread-count',$method, $parts)) dispatch(fn() => (new Modules\Notifications\NotificationController)->unreadCount());
if ($p = route('PUT',    'notifications/{id}/read',   $method, $parts)) dispatch(fn() => (new Modules\Notifications\NotificationController)->markRead($req, (int)$p['id']));
if ($p = route('PUT',    'notifications/read-all',    $method, $parts)) dispatch(fn() => (new Modules\Notifications\NotificationController)->markAllRead());
if ($p = route('DELETE', 'notifications/{id}',        $method, $parts)) dispatch(fn() => (new Modules\Notifications\NotificationController)->destroy($req, (int)$p['id']));
if ($p = route('DELETE', 'notifications',             $method, $parts)) dispatch(fn() => (new Modules\Notifications\NotificationController)->destroyAll());

// ── Student Dashboard ─────────────────────────────────────────────────────────
if ($p = route('GET', 'students/progress',         $method, $parts)) dispatch(fn() => (new Modules\Student\StudentDashboardController)->progress($req));
if ($p = route('GET', 'students/statistics',       $method, $parts)) dispatch(fn() => (new Modules\Student\StudentDashboardController)->statistics($req));
if ($p = route('GET', 'students/badges',           $method, $parts)) dispatch(fn() => (new Modules\Student\StudentDashboardController)->badges($req));
if ($p = route('GET', 'students/recent-lessons',   $method, $parts)) dispatch(fn() => (new Modules\Student\StudentDashboardController)->recentLessons($req));
if ($p = route('GET', 'students/enrolled-courses', $method, $parts)) dispatch(fn() => (new Modules\Student\StudentDashboardController)->enrolledCourses($req));
if ($p = route('GET', 'students/notifications',    $method, $parts)) dispatch(fn() => (new Modules\Student\StudentDashboardController)->notifications($req));

// ── Reports ───────────────────────────────────────────────────────────────────
if ($p = route('GET',    'admin/reports',              $method, $parts)) dispatch(fn() => (new Modules\Admin\ReportsController)->index($req));
if ($p = route('POST',   'reports',                    $method, $parts)) dispatch(fn() => (new Modules\Admin\ReportsController)->store($req));
if ($p = route('POST',   'admin/reports/{id}/resolve', $method, $parts)) dispatch(fn() => (new Modules\Admin\ReportsController)->resolve($req, (int)$p['id']));
if ($p = route('DELETE', 'admin/reports/{id}',         $method, $parts)) dispatch(fn() => (new Modules\Admin\ReportsController)->destroy($req, (int)$p['id']));

// ── Settings ──────────────────────────────────────────────────────────────────
if ($p = route('GET',  'admin/settings',   $method, $parts)) dispatch(fn() => (new Modules\Admin\SettingsController)->index($req));
if ($p = route('POST', 'admin/settings',   $method, $parts)) dispatch(fn() => (new Modules\Admin\SettingsController)->update($req));
if ($p = route('GET',  'admin/dashboard',  $method, $parts)) dispatch(fn() => (new Modules\Admin\SettingsController)->dashboard($req));

// ── 404 Fallthrough ──────────────────────────────────────────────────────────
http_response_code(404);
echo json_encode([
    'success' => false,
    'message' => "Endpoint not found: {$method} /{$path}",
]);
exit;
