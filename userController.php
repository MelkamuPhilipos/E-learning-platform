<?php

namespace Modules\Users;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\{Helpers, Logger};

/**
 * User Management Controller (Admin)
 * Full CRUD, role management, suspension, activity logs
 */
class UserController {

    private Database $db;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
    }

    // ── GET /api/admin/users ──────────────────────────────────────────────────
    public function index(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        [$page, $perPage, $offset] = $req->pagination();

        $where  = ['u.deleted_at IS NULL'];
        $params = [];

        if ($search = $req->query('search')) {
            $where[]  = "(u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ?)";
            $like     = "%$search%";
            $params   = array_merge($params, [$like, $like, $like]);
        }

        if ($role = $req->query('role')) {
            $where[]  = "u.role = ?";
            $params[] = $role;
        }

        if ($status = $req->query('status')) {
            $where[]  = "u.is_active = ?";
            $params[] = ($status === 'active') ? 1 : 0;
        }

        if ($country = $req->query('country')) {
            $where[]  = "u.country = ?";
            $params[] = $country;
        }

        $whereStr = implode(' AND ', $where);

        $total = $this->db->fetchOne(
            "SELECT COUNT(*) as c FROM users u WHERE $whereStr", $params
        )['c'];

        $users = $this->db->fetchAll(
            "SELECT u.id, u.uuid, u.role, u.first_name, u.last_name, u.email,
                    u.avatar, u.country, u.is_verified, u.is_active, u.last_login_at, u.created_at,
                    (SELECT COUNT(*) FROM enrollments e WHERE e.user_id = u.id) AS enrollment_count
             FROM users u
             WHERE $whereStr
             ORDER BY u.created_at DESC
             LIMIT ? OFFSET ?",
            [...$params, $perPage, $offset]
        );

        Response::paginated($users, (int) $total, $page, $perPage);
    }

    // ── GET /api/admin/users/{id} ─────────────────────────────────────────────
    public function show(Request $req, int $id): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $user = $this->db->fetchOne(
            "SELECT u.*, ip.headline, ip.approval_status, ip.total_earnings, ip.pending_payout
             FROM users u
             LEFT JOIN instructor_profiles ip ON ip.user_id = u.id
             WHERE u.id = ? AND u.deleted_at IS NULL",
            [$id]
        );

        if (!$user) {
            Response::notFound('User not found.');
        }

        unset($user['password_hash'], $user['email_verify_token'],
              $user['password_reset_token'], $user['password_reset_expiry']);

        // Additional stats
        $user['enrollments'] = $this->db->fetchAll(
            "SELECT e.*, c.title, c.thumbnail FROM enrollments e
             JOIN courses c ON c.id = e.course_id
             WHERE e.user_id = ? ORDER BY e.enrolled_at DESC LIMIT 10",
            [$id]
        );

        $user['payments'] = $this->db->fetchAll(
            "SELECT p.*, c.title as course_title FROM payments p
             LEFT JOIN courses c ON c.id = p.course_id
             WHERE p.user_id = ? ORDER BY p.created_at DESC LIMIT 10",
            [$id]
        );

        Response::success($user);
    }

    // ── PUT /api/admin/users/{id} ─────────────────────────────────────────────
    public function update(Request $req, int $id): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $user = $this->db->fetchOne("SELECT * FROM users WHERE id = ? AND deleted_at IS NULL", [$id]);
        if (!$user) {
            Response::notFound('User not found.');
        }

        $v = Validator::make($req->all(), [
            'first_name' => 'nullable|string|max:80',
            'last_name'  => 'nullable|string|max:80',
            'email'      => 'nullable|email|max:191',
            'role'       => 'nullable|in:admin,instructor,student',
            'country'    => 'nullable|string|max:2',
            'bio'        => 'nullable|string|max:2000',
            'is_active'  => 'nullable|boolean',
            'is_verified'=> 'nullable|boolean',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        // Check email uniqueness if changing
        if ($email = $req->input('email')) {
            $email = strtolower(trim($email));
            if ($this->db->count('users', 'email = ? AND id != ?', [$email, $id]) > 0) {
                Response::error('Email already in use.', 409);
            }
        }

        $fields = array_filter([
            'first_name'  => $req->input('first_name'),
            'last_name'   => $req->input('last_name'),
            'email'       => isset($email) ? $email : null,
            'role'        => $req->input('role'),
            'country'     => $req->input('country'),
            'bio'         => $req->input('bio'),
            'is_active'   => $req->input('is_active') !== null ? (int) $req->input('is_active') : null,
            'is_verified' => $req->input('is_verified') !== null ? (int) $req->input('is_verified') : null,
        ], fn($v) => $v !== null);

        if (empty($fields)) {
            Response::error('No valid fields to update.');
        }

        $this->db->update('users', $fields, 'id = ?', [$id]);

        $this->logger->info('Admin updated user', [
            'admin_id' => AuthMiddleware::id(),
            'user_id'  => $id,
            'fields'   => array_keys($fields),
        ]);

        Response::success(null, 'User updated successfully.');
    }

    // ── DELETE /api/admin/users/{id} (soft delete) ────────────────────────────
    public function destroy(Request $req, int $id): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $admin = AuthMiddleware::user();
        if ($admin['id'] === $id) {
            Response::error('You cannot delete your own account.', 400);
        }

        $user = $this->db->fetchOne("SELECT id FROM users WHERE id = ? AND deleted_at IS NULL", [$id]);
        if (!$user) {
            Response::notFound('User not found.');
        }

        $this->db->update('users', [
            'deleted_at' => date('Y-m-d H:i:s'),
            'is_active'  => 0,
            'email'      => 'deleted_' . $id . '_' . time() . '@deleted.invalid',
        ], 'id = ?', [$id]);

        // Revoke all sessions
        $this->db->update('refresh_tokens', ['revoked' => 1], 'user_id = ?', [$id]);

        $this->logger->info('Admin soft-deleted user', ['admin' => $admin['id'], 'user' => $id]);

        Response::success(null, 'User deleted successfully.');
    }

    // ── POST /api/admin/users/{id}/suspend ────────────────────────────────────
    public function suspend(Request $req, int $id): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $user = $this->db->fetchOne("SELECT id, is_active FROM users WHERE id = ?", [$id]);
        if (!$user) {
            Response::notFound();
        }

        $newStatus = $user['is_active'] ? 0 : 1;
        $this->db->update('users', ['is_active' => $newStatus], 'id = ?', [$id]);

        if (!$newStatus) {
            $this->db->update('refresh_tokens', ['revoked' => 1], 'user_id = ?', [$id]);
        }

        $msg = $newStatus ? 'User account activated.' : 'User account suspended.';
        Response::success(['is_active' => (bool) $newStatus], $msg);
    }

    // ── GET /api/admin/users/{id}/activity ────────────────────────────────────
    public function activity(Request $req, int $id): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        [$page, $perPage, $offset] = $req->pagination();

        $events = $this->db->fetchAll(
            "SELECT event_type, entity_type, entity_id, ip_address, created_at
             FROM analytics_events
             WHERE user_id = ?
             ORDER BY created_at DESC
             LIMIT ? OFFSET ?",
            [$id, $perPage, $offset]
        );

        $total = $this->db->count('analytics_events', 'user_id = ?', [$id]);

        Response::paginated($events, $total, $page, $perPage);
    }

    // ── PUT /api/users/profile (any authenticated user updates own profile) ────
    public function updateProfile(Request $req): never {
        $user = AuthMiddleware::require();

        $v = Validator::make($req->all(), [
            'first_name' => 'nullable|string|max:80',
            'last_name'  => 'nullable|string|max:80',
            'bio'        => 'nullable|string|max:2000',
            'phone'      => 'nullable|string|max:30',
            'country'    => 'nullable|string|max:2',
            'timezone'   => 'nullable|string|max:60',
            'language'   => 'nullable|string|max:5',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $fields = array_filter([
            'first_name' => $req->input('first_name'),
            'last_name'  => $req->input('last_name'),
            'bio'        => $req->input('bio'),
            'phone'      => $req->input('phone'),
            'country'    => $req->input('country'),
            'timezone'   => $req->input('timezone'),
            'language'   => $req->input('language'),
        ], fn($v) => $v !== null);

        if (empty($fields)) {
            Response::error('No valid fields provided.');
        }

        $this->db->update('users', $fields, 'id = ?', [$user['id']]);

        Response::success(null, 'Profile updated successfully.');
    }

    // ── POST /api/users/avatar ────────────────────────────────────────────────
    public function uploadAvatar(Request $req): never {
        $user = AuthMiddleware::require();

        $file = $req->file('avatar');
        if (!$file) {
            Response::error('No avatar file provided.');
        }

        try {
            $result = \Utils\FileUploader::upload(
                $file,
                'images/avatars',
                ALLOWED_IMAGE_TYPES,
                MAX_IMAGE_SIZE
            );
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage());
        }

        // Delete old avatar
        $old = $this->db->fetchOne("SELECT avatar FROM users WHERE id = ?", [$user['id']]);
        if ($old['avatar']) {
            \Utils\FileUploader::delete($old['avatar']);
        }

        $this->db->update('users', ['avatar' => $result['path']], 'id = ?', [$user['id']]);

        Response::success(['avatar_url' => $result['url']], 'Avatar updated successfully.');
    }
}