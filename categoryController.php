<?php

namespace Modules\Categories;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\{Helpers, Cache};

/**
 * Category Controller
 * Handles: public category listing (with course counts),
 *          admin CRUD for categories (create, update, delete, reorder)
 */
class CategoryController {

    private Database $db;
    private Cache    $cache;

    public function __construct() {
        $this->db    = Database::getInstance();
        $this->cache = new Cache();
    }

    // ── GET /api/categories ───────────────────────────────────────────────────
    public function index(Request $req): never {
        $hierarchical = $req->query('tree') === '1';

        $cats = $this->cache->remember('categories:full', function () {
            return $this->db->fetchAll(
                "SELECT c.id, c.parent_id, c.slug, c.name, c.description, c.icon, c.sort_order,
                        COUNT(co.id) AS course_count
                 FROM categories c
                 LEFT JOIN courses co ON co.category_id = c.id
                     AND co.status = 'published' AND co.deleted_at IS NULL
                 WHERE c.is_active = 1
                 GROUP BY c.id
                 ORDER BY c.sort_order ASC, c.name ASC"
            );
        }, CACHE_TTL_MEDIUM);

        if ($hierarchical) {
            $cats = $this->buildTree($cats);
        }

        Response::success($cats);
    }

    // ── GET /api/categories/{slug} ────────────────────────────────────────────
    public function show(Request $req, string $slug): never {
        $cat = $this->db->fetchOne(
            "SELECT c.*, COUNT(co.id) AS course_count
             FROM categories c
             LEFT JOIN courses co ON co.category_id = c.id AND co.status = 'published'
             WHERE c.slug = ? AND c.is_active = 1
             GROUP BY c.id",
            [$slug]
        );

        if (!$cat) {
            Response::notFound('Category not found.');
        }

        // Subcategories
        $cat['children'] = $this->db->fetchAll(
            "SELECT id, slug, name, icon, sort_order FROM categories
             WHERE parent_id = ? AND is_active = 1 ORDER BY sort_order",
            [$cat['id']]
        );

        Response::success($cat);
    }

    // ── POST /api/admin/categories ────────────────────────────────────────────
    public function store(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $v = Validator::make($req->all(), [
            'name'        => 'required|string|max:100',
            'description' => 'nullable|string|max:1000',
            'parent_id'   => 'nullable|integer',
            'icon'        => 'nullable|string|max:200',
            'sort_order'  => 'nullable|integer',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $slug = Helpers::uniqueSlug($req->input('name'), 'categories');

        $id = $this->db->insert('categories', [
            'parent_id'   => $req->input('parent_id') ? (int) $req->input('parent_id') : null,
            'name'        => $req->input('name'),
            'slug'        => $slug,
            'description' => $req->input('description'),
            'icon'        => $req->input('icon'),
            'sort_order'  => (int) $req->input('sort_order', 0),
            'is_active'   => 1,
        ]);

        $this->cache->delete('categories:full');

        Response::created(['id' => $id, 'slug' => $slug], 'Category created.');
    }

    // ── PUT /api/admin/categories/{id} ────────────────────────────────────────
    public function update(Request $req, int $id): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $cat = $this->db->fetchOne("SELECT * FROM categories WHERE id = ?", [$id]);
        if (!$cat) {
            Response::notFound('Category not found.');
        }

        $v = Validator::make($req->all(), [
            'name'        => 'nullable|string|max:100',
            'description' => 'nullable|string|max:1000',
            'parent_id'   => 'nullable|integer',
            'icon'        => 'nullable|string|max:200',
            'sort_order'  => 'nullable|integer',
            'is_active'   => 'nullable|boolean',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $fields = array_filter([
            'parent_id'   => $req->input('parent_id') !== null ? (int) $req->input('parent_id') : null,
            'description' => $req->input('description'),
            'icon'        => $req->input('icon'),
            'sort_order'  => $req->input('sort_order') !== null ? (int) $req->input('sort_order') : null,
            'is_active'   => $req->input('is_active') !== null ? (int) $req->input('is_active') : null,
        ], fn($v) => $v !== null);

        if ($name = $req->input('name')) {
            $fields['name'] = $name;
            $fields['slug'] = Helpers::uniqueSlug($name, 'categories', 'slug', $id);
        }

        if (!empty($fields)) {
            $this->db->update('categories', $fields, 'id = ?', [$id]);
            $this->cache->delete('categories:full');
        }

        Response::success(null, 'Category updated.');
    }

    // ── DELETE /api/admin/categories/{id} ─────────────────────────────────────
    public function destroy(Request $req, int $id): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $cat = $this->db->fetchOne("SELECT * FROM categories WHERE id = ?", [$id]);
        if (!$cat) {
            Response::notFound('Category not found.');
        }

        $courseCount = $this->db->count('courses', 'category_id = ? AND deleted_at IS NULL', [$id]);
        if ($courseCount > 0) {
            Response::error("Cannot delete: $courseCount course(s) are assigned to this category. Reassign them first.", 409);
        }

        // Move child categories to parent
        $this->db->update('categories', ['parent_id' => $cat['parent_id']], 'parent_id = ?', [$id]);

        $this->db->delete('categories', 'id = ?', [$id]);
        $this->cache->delete('categories:full');

        Response::success(null, 'Category deleted.');
    }

    // ── POST /api/admin/categories/reorder ────────────────────────────────────
    public function reorder(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $order = (array) $req->input('order', []); // [{id: 1, sort_order: 0}, ...]
        foreach ($order as $item) {
            if (isset($item['id'], $item['sort_order'])) {
                $this->db->update('categories',
                    ['sort_order' => (int) $item['sort_order']],
                    'id = ?', [(int) $item['id']]
                );
            }
        }

        $this->cache->delete('categories:full');

        Response::success(null, 'Categories reordered.');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Internal helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function buildTree(array $flat, ?int $parentId = null): array {
        $tree = [];
        foreach ($flat as $item) {
            if ((int) ($item['parent_id'] ?? 0) === (int) ($parentId ?? 0)) {
                $item['children'] = $this->buildTree($flat, $item['id']);
                $tree[]           = $item;
            }
        }
        return $tree;
    }
}