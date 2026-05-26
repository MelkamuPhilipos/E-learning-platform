<?php

namespace Modules\Notifications;

use Core\{Request, Response};
use Database;
use Middleware\AuthMiddleware;

/**
 * Notification Controller
 * Handles: list notifications, mark one/all as read,
 *          delete notification, unread count,
 *          internal helper to create notifications (used by other controllers)
 */
class NotificationController {

    private Database $db;

    public function __construct() {
        $this->db = Database::getInstance();
    }

    // ── GET /api/notifications ────────────────────────────────────────────────
    public function index(Request $req): never {
        $user = AuthMiddleware::require();

        [$page, $perPage, $offset] = $req->pagination();

        $onlyUnread = $req->query('unread') === '1';
        $where  = 'user_id = ?';
        $params = [$user['id']];

        if ($onlyUnread) {
            $where .= ' AND is_read = 0';
        }

        $total = $this->db->count('notifications', $where, $params);
        $rows  = $this->db->fetchAll(
            "SELECT id, type, title, body, data, is_read, read_at, created_at
             FROM notifications
             WHERE $where
             ORDER BY created_at DESC
             LIMIT ? OFFSET ?",
            [...$params, $perPage, $offset]
        );

        foreach ($rows as &$n) {
            $n['data'] = $n['data'] ? json_decode($n['data'], true) : null;
        }

        Response::paginated($rows, $total, $page, $perPage);
    }

    // ── GET /api/notifications/unread-count ───────────────────────────────────
    public function unreadCount(): never {
        $user  = AuthMiddleware::require();
        $count = $this->db->count('notifications', 'user_id = ? AND is_read = 0', [$user['id']]);
        Response::success(['unread_count' => $count]);
    }

    // ── PUT /api/notifications/{id}/read ─────────────────────────────────────
    public function markRead(Request $req, int $id): never {
        $user = AuthMiddleware::require();

        $notif = $this->db->fetchOne("SELECT id FROM notifications WHERE id = ? AND user_id = ?", [$id, $user['id']]);
        if (!$notif) {
            Response::notFound('Notification not found.');
        }

        $this->db->update('notifications', [
            'is_read' => 1,
            'read_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$id]);

        Response::success(null, 'Notification marked as read.');
    }

    // ── PUT /api/notifications/read-all ──────────────────────────────────────
    public function markAllRead(): never {
        $user = AuthMiddleware::require();

        $this->db->update('notifications', [
            'is_read' => 1,
            'read_at' => date('Y-m-d H:i:s'),
        ], 'user_id = ? AND is_read = 0', [$user['id']]);

        Response::success(null, 'All notifications marked as read.');
    }

    // ── DELETE /api/notifications/{id} ────────────────────────────────────────
    public function destroy(Request $req, int $id): never {
        $user = AuthMiddleware::require();

        $notif = $this->db->fetchOne("SELECT id FROM notifications WHERE id = ? AND user_id = ?", [$id, $user['id']]);
        if (!$notif) {
            Response::notFound('Notification not found.');
        }

        $this->db->delete('notifications', 'id = ?', [$id]);

        Response::success(null, 'Notification deleted.');
    }

    // ── DELETE /api/notifications ─────────────────────────────────────────────
    public function destroyAll(): never {
        $user = AuthMiddleware::require();
        $this->db->delete('notifications', 'user_id = ?', [$user['id']]);
        Response::success(null, 'All notifications cleared.');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Static helper: create a notification from any other controller
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @param int    $userId  Recipient user ID
     * @param string $type    Notification type slug (e.g. 'course_approved', 'new_review')
     * @param string $title   Short notification title
     * @param string $body    Longer notification body (optional)
     * @param array  $data    Arbitrary JSON data payload (optional)
     */
    public static function notify(int $userId, string $type, string $title, string $body = '', array $data = []): void {
        try {
            $db = Database::getInstance();
            $db->insert('notifications', [
                'user_id'    => $userId,
                'type'       => $type,
                'title'      => $title,
                'body'       => $body,
                'data'       => $data ? json_encode($data) : null,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // Non-critical; swallow silently
        }
    }
}