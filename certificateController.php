<?php

namespace Modules\Certificates;

use Core\{Request, Response};
use Database;
use Middleware\AuthMiddleware;
use Utils\{Helpers, Logger, Mailer};

/**
 * Certificate Controller
 * Handles: auto-issue on course completion, download, public verification,
 *          student certificate list, admin revoke
 */
class CertificateController {

    private Database $db;
    private Logger   $logger;
    private Mailer   $mailer;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
        $this->mailer = new Mailer();
    }

    // ── POST /api/student/courses/{courseId}/certificate  (issue or fetch) ────
    public function issue(Request $req, int $courseId): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $course = $this->db->fetchOne(
            "SELECT * FROM courses WHERE id = ? AND deleted_at IS NULL", [$courseId]
        );
        if (!$course) {
            Response::notFound('Course not found.');
        }
        if (!$course['certificate_enabled']) {
            Response::error('This course does not issue certificates.', 400);
        }

        $enrollment = $this->db->fetchOne(
            "SELECT * FROM enrollments WHERE user_id = ? AND course_id = ?",
            [$user['id'], $courseId]
        );
        if (!$enrollment) {
            Response::forbidden('You are not enrolled in this course.');
        }
        if ($enrollment['status'] !== ENROLL_COMPLETED) {
            Response::error(
                sprintf('You must complete the course to receive a certificate. Current progress: %s%%.',
                    $enrollment['progress_pct']
                ), 400
            );
        }

        // Already issued?
        $existing = $this->db->fetchOne(
            "SELECT * FROM certificates WHERE user_id = ? AND course_id = ? AND revoked = 0",
            [$user['id'], $courseId]
        );
        if ($existing) {
            Response::success($this->publicFields($existing), 'Certificate already issued.');
        }

        // Issue new certificate
        $certNumber = Helpers::certificateNumber($user['id'], $courseId);
        $uuid       = Helpers::uuid();
        $expiresAt  = CERT_VALIDITY_YEARS > 0
            ? date('Y-m-d H:i:s', strtotime('+' . CERT_VALIDITY_YEARS . ' years'))
            : null;

        $certId = $this->db->insert('certificates', [
            'uuid'               => $uuid,
            'user_id'            => $user['id'],
            'course_id'          => $courseId,
            'enrollment_id'      => $enrollment['id'],
            'certificate_number' => $certNumber,
            'issued_at'          => date('Y-m-d H:i:s'),
            'expires_at'         => $expiresAt,
        ]);

        $certUrl = APP_URL . '/certificates/verify/' . $certNumber;

        $this->logger->info('Certificate issued', [
            'user_id'   => $user['id'],
            'course_id' => $courseId,
            'cert'      => $certNumber,
        ]);

        $cert = $this->db->fetchOne("SELECT * FROM certificates WHERE id = ?", [$certId]);
        $this->mailer->sendCertificate($user, $course, $certUrl);

        Response::created($this->publicFields($cert), 'Certificate issued successfully!');
    }

    // ── GET /api/student/certificates  (my certificates) ─────────────────────
    public function myCertificates(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $certs = $this->db->fetchAll(
            "SELECT cert.uuid, cert.certificate_number, cert.issued_at, cert.expires_at,
                    c.title AS course_title, c.slug AS course_slug, c.thumbnail,
                    u_inst.first_name AS instructor_first, u_inst.last_name AS instructor_last
             FROM certificates cert
             JOIN courses c  ON c.id  = cert.course_id
             JOIN users u_inst ON u_inst.id = c.instructor_id
             WHERE cert.user_id = ? AND cert.revoked = 0
             ORDER BY cert.issued_at DESC",
            [$user['id']]
        );

        // Attach verify URLs
        foreach ($certs as &$c) {
            $c['verify_url'] = APP_URL . '/certificates/verify/' . $c['certificate_number'];
        }

        Response::success($certs);
    }

    // ── GET /api/certificates/verify/{number}  (public verification) ──────────
    public function verify(Request $req, string $number): never {
        $cert = $this->db->fetchOne(
            "SELECT cert.certificate_number, cert.issued_at, cert.expires_at, cert.revoked,
                    c.title AS course_title, c.slug,
                    u.first_name, u.last_name
             FROM certificates cert
             JOIN courses c ON c.id = cert.course_id
             JOIN users u   ON u.id = cert.user_id
             WHERE cert.certificate_number = ?",
            [strtoupper(trim($number))]
        );

        if (!$cert) {
            Response::notFound('Certificate not found. It may be invalid or does not exist.');
        }

        $valid = !$cert['revoked']
            && ($cert['expires_at'] === null || strtotime($cert['expires_at']) > time());

        Response::success([
            'valid'              => $valid,
            'revoked'            => (bool) $cert['revoked'],
            'certificate_number' => $cert['certificate_number'],
            'holder_name'        => $cert['first_name'] . ' ' . $cert['last_name'],
            'course_title'       => $cert['course_title'],
            'issued_at'          => $cert['issued_at'],
            'expires_at'         => $cert['expires_at'],
        ]);
    }

    // ── POST /api/admin/certificates/{id}/revoke ──────────────────────────────
    public function revoke(Request $req, int $id): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $cert = $this->db->fetchOne("SELECT * FROM certificates WHERE id = ?", [$id]);
        if (!$cert) {
            Response::notFound('Certificate not found.');
        }

        $this->db->update('certificates', [
            'revoked'      => 1,
            'revoke_reason'=> $req->input('reason', 'Admin revocation'),
        ], 'id = ?', [$id]);

        $this->logger->info('Certificate revoked', ['cert_id' => $id]);

        Response::success(null, 'Certificate revoked.');
    }

    // ── GET /api/admin/certificates ───────────────────────────────────────────
    public function adminIndex(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        [$page, $perPage, $offset] = $req->pagination();

        $total = $this->db->count('certificates');
        $rows  = $this->db->fetchAll(
            "SELECT cert.id, cert.certificate_number, cert.issued_at, cert.revoked,
                    u.first_name, u.last_name, u.email,
                    c.title AS course_title
             FROM certificates cert
             JOIN users u   ON u.id = cert.user_id
             JOIN courses c ON c.id = cert.course_id
             ORDER BY cert.issued_at DESC
             LIMIT ? OFFSET ?",
            [$perPage, $offset]
        );

        Response::paginated($rows, $total, $page, $perPage);
    }

    // ─────────────────────────────────────────────────────────────────────────
    private function publicFields(array $cert): array {
        return [
            'uuid'               => $cert['uuid'],
            'certificate_number' => $cert['certificate_number'],
            'issued_at'          => $cert['issued_at'],
            'expires_at'         => $cert['expires_at'],
            'verify_url'         => APP_URL . '/certificates/verify/' . $cert['certificate_number'],
        ];
    }
}