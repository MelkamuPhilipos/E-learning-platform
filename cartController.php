<?php

namespace Modules\Cart;

use Core\{Request, Response};
use Database;
use Middleware\AuthMiddleware;
use Utils\Logger;

/**
 * Cart Controller
 * Handles: add to cart, view cart, remove from cart, checkout redirect
 *
 * Routes:
 *   GET    /api/cart
 *   POST   /api/cart
 *   DELETE /api/cart/{courseId}
 *   POST   /api/cart/checkout
 */
class CartController {

    private Database $db;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
    }

    // ── GET /api/cart ─────────────────────────────────────────────────────────
    public function index(Request $req): never {
        $user = AuthMiddleware::requireAuth();

        $items = $this->db->fetchAll(
            "SELECT c.id, c.title, c.slug, c.thumbnail, c.price, c.discounted_price,
                    c.discount_expiry, c.currency, c.level,
                    u.first_name, u.last_name,
                    cat.name AS category_name
             FROM cart_items ci
             JOIN courses     c   ON c.id  = ci.course_id
             JOIN users       u   ON u.id  = c.instructor_id
             LEFT JOIN categories cat ON cat.id = c.category_id
             WHERE ci.user_id = ?
             ORDER BY ci.created_at DESC",
            [$user['id']]
        );

        // Resolve effective price per item
        $now = date('Y-m-d H:i:s');
        foreach ($items as &$item) {
            $item['effective_price'] = (
                $item['discounted_price'] !== null &&
                ($item['discount_expiry'] === null || $item['discount_expiry'] > $now)
            ) ? $item['discounted_price'] : $item['price'];
        }
        unset($item);

        Response::success($items);
    }

    // ── POST /api/cart ────────────────────────────────────────────────────────
    public function store(Request $req): never {
        $user     = AuthMiddleware::requireAuth();
        $courseId = (int) $req->input('courseId');

        if (!$courseId) {
            Response::error('courseId is required.', 422);
        }

        // Course must exist and be published
        $course = $this->db->fetchOne(
            "SELECT id, price, is_free FROM courses WHERE id = ? AND status = 'published' AND deleted_at IS NULL",
            [$courseId]
        );
        if (!$course) {
            Response::notFound('Course not found.');
        }

        // Free courses cannot be carted — enroll directly
        if ($course['is_free']) {
            Response::error('Free courses cannot be added to cart. Enroll directly.', 422);
        }

        // Already enrolled?
        $enrolled = $this->db->fetchOne(
            "SELECT id FROM enrollments WHERE user_id = ? AND course_id = ? AND status = 'active'",
            [$user['id'], $courseId]
        );
        if ($enrolled) {
            Response::error('You are already enrolled in this course.', 409);
        }

        // Already in cart?
        $existing = $this->db->fetchOne(
            "SELECT id FROM cart_items WHERE user_id = ? AND course_id = ?",
            [$user['id'], $courseId]
        );
        if ($existing) {
            Response::error('Course is already in your cart.', 409);
        }

        $this->db->insert('cart_items', [
            'user_id'   => $user['id'],
            'course_id' => $courseId,
        ]);

        Response::success(null, 'Course added to cart.', 201);
    }

    // ── DELETE /api/cart/{courseId} ───────────────────────────────────────────
    public function destroy(Request $req, int $courseId): never {
        $user = AuthMiddleware::requireAuth();

        $deleted = $this->db->delete(
            'cart_items',
            'user_id = ? AND course_id = ?',
            [$user['id'], $courseId]
        );

        if (!$deleted) {
            Response::notFound('Item not found in cart.');
        }

        Response::success(null, 'Item removed from cart.');
    }

    // ── POST /api/cart/checkout ───────────────────────────────────────────────
    // Returns the list of cart items ready for payment initiation.
    public function checkout(Request $req): never {
        $user = AuthMiddleware::requireAuth();

        $items = $this->db->fetchAll(
            "SELECT c.id AS course_id, c.title, c.price, c.discounted_price,
                    c.discount_expiry, c.currency, c.is_free
             FROM cart_items ci
             JOIN courses c ON c.id = ci.course_id
             WHERE ci.user_id = ?",
            [$user['id']]
        );

        if (empty($items)) {
            Response::error('Your cart is empty.', 422);
        }

        $now   = date('Y-m-d H:i:s');
        $total = 0.0;

        foreach ($items as &$item) {
            $item['effective_price'] = (
                $item['discounted_price'] !== null &&
                ($item['discount_expiry'] === null || $item['discount_expiry'] > $now)
            ) ? (float) $item['discounted_price'] : (float) $item['price'];
            $total += $item['effective_price'];
        }
        unset($item);

        Response::success([
            'items'    => $items,
            'total'    => round($total, 2),
            'currency' => $items[0]['currency'] ?? 'USD',
        ]);
    }
}
