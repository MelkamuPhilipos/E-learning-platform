<?php

namespace Modules\Search;

use Core\{Request, Response};
use Database;
use Middleware\AuthMiddleware;
use Utils\{Cache, Logger};

/**
 * Search & Discovery Controller
 * Handles: full-text course search, category browse, trending courses,
 *          recommended courses (personalised), related courses
 */
class SearchController {

    private Database $db;
    private Cache    $cache;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->cache  = new Cache();
        $this->logger = new Logger();
    }

    // ── GET /api/search?q=...  ────────────────────────────────────────────────
    public function search(Request $req): never {
        $q      = trim($req->query('q', ''));
        $page   = max(1, (int) $req->query('page', 1));
        $perPage= min(MAX_PAGE_SIZE, max(1, (int) $req->query('per_page', DEFAULT_PAGE_SIZE)));
        $offset = ($page - 1) * $perPage;

        $where  = ["c.status = 'published' AND c.deleted_at IS NULL"];
        $params = [];

        // Full-text search
        if ($q !== '') {
            $where[]  = "MATCH(c.title, c.subtitle, c.description) AGAINST (? IN BOOLEAN MODE)";
            $params[] = $q . '*';
        }

        // Filters
        if ($cat = $req->query('category')) {
            $where[]  = 'c.category_id = ?';
            $params[] = (int) $cat;
        }
        if ($level = $req->query('level')) {
            $where[]  = 'c.level = ?';
            $params[] = $level;
        }
        if ($lang = $req->query('language')) {
            $where[]  = 'c.language = ?';
            $params[] = $lang;
        }
        if ($req->query('free') === '1') {
            $where[] = 'c.is_free = 1';
        }
        if ($minRating = $req->query('min_rating')) {
            $where[]  = 'c.avg_rating >= ?';
            $params[] = (float) $minRating;
        }
        if ($maxPrice = $req->query('max_price')) {
            $where[]  = '(c.is_free = 1 OR c.price <= ?)';
            $params[] = (float) $maxPrice;
        }

        // Sort
        $sort = match ($req->query('sort')) {
            'newest'     => 'c.published_at DESC',
            'popular'    => 'c.total_enrolled DESC',
            'rating'     => 'c.avg_rating DESC',
            'price_asc'  => 'c.price ASC',
            'price_desc' => 'c.price DESC',
            default      => $q !== ''
                ? 'MATCH(c.title, c.subtitle, c.description) AGAINST (?) DESC, c.total_enrolled DESC'
                : 'c.is_featured DESC, c.total_enrolled DESC',
        };
        $sortParams = ($q !== '' && str_contains($sort, 'MATCH')) ? [$q] : [];

        $whereStr = implode(' AND ', $where);

        $total = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM courses c WHERE $whereStr", $params
        )['c'];

        $courses = $this->db->fetchAll(
            "SELECT c.id, c.uuid, c.slug, c.title, c.subtitle, c.thumbnail,
                    c.level, c.language, c.price, c.discounted_price, c.discount_expiry,
                    c.is_free, c.avg_rating, c.total_ratings, c.total_enrolled,
                    c.total_lessons, c.total_duration_sec, c.published_at,
                    u.first_name, u.last_name,
                    cat.name AS category_name
             FROM courses c
             JOIN users u ON u.id = c.instructor_id
             LEFT JOIN categories cat ON cat.id = c.category_id
             WHERE $whereStr
             ORDER BY $sort
             LIMIT ? OFFSET ?",
            [...$params, ...$sortParams, $perPage, $offset]
        );

        foreach ($courses as &$c) {
            $c['effective_price'] = $this->effectivePrice($c);
        }

        // Log search event (non-blocking)
        if ($q !== '') {
            $this->logSearchEvent($q, $total);
        }

        Response::paginated($courses, $total, $page, $perPage);
    }

    // ── GET /api/courses/trending ─────────────────────────────────────────────
    public function trending(Request $req): never {
        $limit = min(20, max(4, (int) $req->query('limit', 8)));

        $courses = $this->cache->remember("trending:$limit", function () use ($limit) {
            return $this->db->fetchAll(
                "SELECT c.id, c.slug, c.title, c.thumbnail, c.avg_rating,
                        c.total_enrolled, c.price, c.is_free, c.discounted_price, c.discount_expiry,
                        u.first_name, u.last_name,
                        cat.name AS category_name
                 FROM courses c
                 JOIN users u ON u.id = c.instructor_id
                 LEFT JOIN categories cat ON cat.id = c.category_id
                 WHERE c.status = 'published' AND c.deleted_at IS NULL
                 ORDER BY c.total_enrolled DESC, c.avg_rating DESC
                 LIMIT ?",
                [$limit]
            );
        }, CACHE_TTL_SHORT);

        foreach ($courses as &$c) {
            $c['effective_price'] = $this->effectivePrice($c);
        }

        Response::success($courses);
    }

    // ── GET /api/courses/featured ─────────────────────────────────────────────
    public function featured(Request $req): never {
        $limit = min(12, max(4, (int) $req->query('limit', 6)));

        $courses = $this->cache->remember("featured:$limit", function () use ($limit) {
            return $this->db->fetchAll(
                "SELECT c.id, c.slug, c.title, c.subtitle, c.thumbnail,
                        c.avg_rating, c.total_enrolled, c.price, c.is_free,
                        c.discounted_price, c.discount_expiry,
                        u.first_name, u.last_name,
                        cat.name AS category_name
                 FROM courses c
                 JOIN users u ON u.id = c.instructor_id
                 LEFT JOIN categories cat ON cat.id = c.category_id
                 WHERE c.status = 'published' AND c.is_featured = 1 AND c.deleted_at IS NULL
                 ORDER BY c.published_at DESC
                 LIMIT ?",
                [$limit]
            );
        }, CACHE_TTL_SHORT);

        foreach ($courses as &$c) {
            $c['effective_price'] = $this->effectivePrice($c);
        }

        Response::success($courses);
    }

    // ── GET /api/courses/recommended  (personalised) ──────────────────────────
    public function recommended(Request $req): never {
        $limit = min(12, max(4, (int) $req->query('limit', 8)));

        // Try to personalise for authenticated users
        $userId = null;
        try {
            $token = (new \Core\Request())->bearerToken();
            if ($token) {
                $payload = \Utils\JWT::decode($token);
                $userId  = (int) ($payload['sub'] ?? 0);
            }
        } catch (\Throwable) {}

        if ($userId) {
            $courses = $this->personalRecommendations($userId, $limit);
        } else {
            // Fallback: top-rated published courses
            $courses = $this->cache->remember("recommended:guest:$limit", function () use ($limit) {
                return $this->db->fetchAll(
                    "SELECT c.id, c.slug, c.title, c.thumbnail, c.avg_rating,
                            c.total_enrolled, c.price, c.is_free,
                            c.discounted_price, c.discount_expiry,
                            u.first_name, u.last_name,
                            cat.name AS category_name
                     FROM courses c
                     JOIN users u ON u.id = c.instructor_id
                     LEFT JOIN categories cat ON cat.id = c.category_id
                     WHERE c.status = 'published' AND c.deleted_at IS NULL
                     ORDER BY c.avg_rating DESC, c.total_enrolled DESC
                     LIMIT ?",
                    [$limit]
                );
            }, CACHE_TTL_SHORT);
        }

        foreach ($courses as &$c) {
            $c['effective_price'] = $this->effectivePrice($c);
        }

        Response::success($courses);
    }

    // ── GET /api/courses/{slug}/related ──────────────────────────────────────
    public function related(Request $req, string $slug): never {
        $limit  = min(8, max(3, (int) $req->query('limit', 4)));
        $course = $this->db->fetchOne(
            "SELECT id, category_id FROM courses WHERE slug = ? AND deleted_at IS NULL", [$slug]
        );
        if (!$course) {
            Response::notFound('Course not found.');
        }

        $related = $this->cache->remember("related:{$course['id']}:$limit", function () use ($course, $limit) {
            return $this->db->fetchAll(
                "SELECT c.id, c.slug, c.title, c.thumbnail, c.avg_rating,
                        c.total_enrolled, c.price, c.is_free,
                        c.discounted_price, c.discount_expiry,
                        u.first_name, u.last_name
                 FROM courses c
                 JOIN users u ON u.id = c.instructor_id
                 WHERE c.status = 'published' AND c.deleted_at IS NULL
                   AND c.category_id = ? AND c.id != ?
                 ORDER BY c.avg_rating DESC
                 LIMIT ?",
                [$course['category_id'], $course['id'], $limit]
            );
        }, CACHE_TTL_MEDIUM);

        foreach ($related as &$c) {
            $c['effective_price'] = $this->effectivePrice($c);
        }

        Response::success($related);
    }

    // ── GET /api/categories ───────────────────────────────────────────────────
    public function categories(Request $req): never {
        $cats = $this->cache->remember('categories:all', function () {
            return $this->db->fetchAll(
                "SELECT c.id, c.slug, c.name, c.description, c.icon, c.parent_id,
                        COUNT(co.id) AS course_count
                 FROM categories c
                 LEFT JOIN courses co ON co.category_id = c.id
                     AND co.status = 'published' AND co.deleted_at IS NULL
                 WHERE c.is_active = 1
                 GROUP BY c.id
                 ORDER BY c.sort_order, c.name"
            );
        }, CACHE_TTL_MEDIUM);

        Response::success($cats);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Internal helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function personalRecommendations(int $userId, int $limit): array {
        // Get categories of courses the user enrolled in
        $catIds = $this->db->fetchAll(
            "SELECT DISTINCT c.category_id FROM enrollments e
             JOIN courses c ON c.id = e.course_id
             WHERE e.user_id = ? AND c.category_id IS NOT NULL",
            [$userId]
        );
        $catIdList = array_column($catIds, 'category_id');

        if (empty($catIdList)) {
            // No history – return top rated
            return $this->db->fetchAll(
                "SELECT c.id, c.slug, c.title, c.thumbnail, c.avg_rating,
                        c.total_enrolled, c.price, c.is_free,
                        c.discounted_price, c.discount_expiry,
                        u.first_name, u.last_name, cat.name AS category_name
                 FROM courses c
                 JOIN users u ON u.id = c.instructor_id
                 LEFT JOIN categories cat ON cat.id = c.category_id
                 WHERE c.status = 'published' AND c.deleted_at IS NULL
                   AND c.id NOT IN (SELECT course_id FROM enrollments WHERE user_id = ?)
                 ORDER BY c.avg_rating DESC, c.total_enrolled DESC
                 LIMIT ?",
                [$userId, $limit]
            );
        }

        $placeholders = implode(',', array_fill(0, count($catIdList), '?'));
        return $this->db->fetchAll(
            "SELECT c.id, c.slug, c.title, c.thumbnail, c.avg_rating,
                    c.total_enrolled, c.price, c.is_free,
                    c.discounted_price, c.discount_expiry,
                    u.first_name, u.last_name, cat.name AS category_name
             FROM courses c
             JOIN users u ON u.id = c.instructor_id
             LEFT JOIN categories cat ON cat.id = c.category_id
             WHERE c.status = 'published' AND c.deleted_at IS NULL
               AND c.category_id IN ($placeholders)
               AND c.id NOT IN (SELECT course_id FROM enrollments WHERE user_id = ?)
             ORDER BY c.avg_rating DESC, c.total_enrolled DESC
             LIMIT ?",
            [...$catIdList, $userId, $limit]
        );
    }

    private function effectivePrice(array $course): float {
        if ($course['is_free']) return 0.0;
        if (!empty($course['discounted_price']) && !empty($course['discount_expiry'])
            && strtotime($course['discount_expiry']) > time()) {
            return (float) $course['discounted_price'];
        }
        return (float) $course['price'];
    }

    private function logSearchEvent(string $query, int $resultCount): void {
        try {
            $this->db->insert('analytics_events', [
                'event_type'  => 'search',
                'entity_type' => 'query',
                'entity_id'   => null,
                'user_id'     => null,
                'ip_address'  => $_SERVER['REMOTE_ADDR'] ?? null,
                'metadata'    => json_encode(['query' => $query, 'results' => $resultCount]),
            ]);
        } catch (\Throwable) {
            // Non-critical; swallow silently
        }
    }
}