<?php

namespace Modules\Admin;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\Logger;

/**
 * Admin Reports Controller
 * Manages user-submitted abuse/content reports.
 *
 * Routes:
 *   GET    /api/admin/reports                    – list all reports (admin)
 *   POST   /api/reports                          – submit a report (any user)
 *   POST   /api/admin/reports/{id}/resolve       – mark report resolved
 *   DELETE /api/admin/reports/{id}               – delete report
 */
class ReportsController {

    private Database $db;
    private Logger   $logger;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
    }

    // ── GET /api/admin/reports ────────────────────────────────────────────────
    public function index(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        [$page, $perPage, $offset] = $req->pagination();

        $where  = ['1=1'];
        $params = [];

        if ($status = $req->query('status')) {
            $where[]  = 'r.status = ?';
            $params[] = $status;
        }

        if ($type = $req->query('type')) {
            $where[]  = 'r.reportable_type = ?';
            $params[] = $type;
        }

        $whereStr = implode(' AND ', $where);

        $total = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM reports r WHERE $whereStr", $params
        )['c'];

        $reports = $this->db->fetchAll(
            "SELECT r.id, r.reportable_type, r.reportable_id, r.reason, r.message,
                    r.status, r.resolved_at, r.created_at,
                    u.id AS reporter_id, u.first_name AS reporter_first, u.last_name AS reporter_last,
                    ru.id AS resolver_id, ru.first_name AS resolver_first
             FROM reports r
             JOIN users u  ON u.id  = r.reporter_id
             LEFT JOIN users ru ON ru.id = r.resolved_by
             WHERE $whereStr
             ORDER BY r.created_at DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$perPage, $offset])
        );

        Response::success([
            'data'     => $reports,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ]);
    }

    // ── POST /api/reports ─────────────────────────────────────────────────────
    public function store(Request $req): never {
        $user = AuthMiddleware::requireAuth();

        $v = Validator::make($req->all(), [
            'reportable_type' => 'required|in:course,lesson,review,user,comment',
            'reportable_id'   => 'required|integer',
            'reason'          => 'required|in:spam,abuse,copyright,inappropriate,other',
            'message'         => 'nullable|string|max:2000',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        // Prevent duplicate pending report from the same user
        $existing = $this->db->fetchOne(
            "SELECT id FROM reports
             WHERE reporter_id = ? AND reportable_type = ? AND reportable_id = ? AND status = 'pending'",
            [$user['id'], $req->input('reportable_type'), (int)$req->input('reportable_id')]
        );
        if ($existing) {
            Response::error('You have already reported this item.', 409);
        }

        $this->db->insert('reports', [
            'reporter_id'     => $user['id'],
            'reportable_type' => $req->input('reportable_type'),
            'reportable_id'   => (int) $req->input('reportable_id'),
            'reason'          => $req->input('reason'),
            'message'         => $req->input('message'),
            'status'          => 'pending',
        ]);

        Response::success(null, 'Report submitted. Our team will review it.', 201);
    }

    // ── POST /api/admin/reports/{id}/resolve ──────────────────────────────────
    public function resolve(Request $req, int $id): never {
        $admin = AuthMiddleware::requireRole(ROLE_ADMIN);

        $report = $this->db->fetchOne("SELECT * FROM reports WHERE id = ?", [$id]);
        if (!$report) {
            Response::notFound('Report not found.');
        }
        if ($report['status'] === 'resolved') {
            Response::error('Report is already resolved.', 409);
        }

        $this->db->update('reports', [
            'status'      => 'resolved',
            'resolved_by' => $admin['id'],
            'resolved_at' => date('Y-m-d H:i:s'),
            'admin_note'  => $req->input('note'),
        ], 'id = ?', [$id]);

        $this->logger->info('Report resolved', ['report_id' => $id, 'admin' => $admin['id']]);

        Response::success(null, 'Report resolved.');
    }

    // ── DELETE /api/admin/reports/{id} ────────────────────────────────────────
    public function destroy(Request $req, int $id): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $deleted = $this->db->delete('reports', 'id = ?', [$id]);
        if (!$deleted) {
            Response::notFound('Report not found.');
        }

        Response::success(null, 'Report deleted.');
    }
}
