<?php

namespace Modules\Certificates;

use Core\{Request, Response};
use Database;
use Middleware\AuthMiddleware;
use Utils\{Helpers, Logger, Mailer};

/**
 * Certificate Controller
 * Handles: auto-issue on course completion, download (PDF or JSON),
 *          public share link, public verification, student list, admin revoke.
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
        $certNumber  = Helpers::certificateNumber($user['id'], $courseId);
        $uuid        = Helpers::uuid();
        $shareToken  = bin2hex(random_bytes(16));
        $expiresAt   = CERT_VALIDITY_YEARS > 0
            ? date('Y-m-d H:i:s', strtotime('+' . CERT_VALIDITY_YEARS . ' years'))
            : null;

        $certId = $this->db->insert('certificates', [
            'uuid'               => $uuid,
            'user_id'            => $user['id'],
            'course_id'          => $courseId,
            'enrollment_id'      => $enrollment['id'],
            'certificate_number' => $certNumber,
            'share_token'        => $shareToken,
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
                    cert.share_token,
                    c.title AS course_title, c.slug AS course_slug, c.thumbnail,
                    u_inst.first_name AS instructor_first, u_inst.last_name AS instructor_last
             FROM certificates cert
             JOIN courses c  ON c.id  = cert.course_id
             JOIN users u_inst ON u_inst.id = c.instructor_id
             WHERE cert.user_id = ? AND cert.revoked = 0
             ORDER BY cert.issued_at DESC",
            [$user['id']]
        );

        foreach ($certs as &$c) {
            $c['verify_url']   = APP_URL . '/certificates/verify/' . $c['certificate_number'];
            $c['share_url']    = APP_URL . '/certificates/share/' . $c['share_token'];
            $c['download_url'] = APP_URL . '/api/certificates/' . $c['uuid'] . '/download';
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

    // ── GET /api/certificates/share/{token}  (public shareable page data) ─────
    public function shareView(Request $req, string $token): never {
        $cert = $this->db->fetchOne(
            "SELECT cert.certificate_number, cert.issued_at, cert.expires_at,
                    cert.revoked, cert.share_token,
                    c.title AS course_title, c.slug, c.thumbnail,
                    u.first_name, u.last_name,
                    inst.first_name AS instructor_first, inst.last_name AS instructor_last
             FROM certificates cert
             JOIN courses c ON c.id = cert.course_id
             JOIN users u   ON u.id = cert.user_id
             JOIN users inst ON inst.id = c.instructor_id
             WHERE cert.share_token = ?",
            [$token]
        );

        if (!$cert) {
            Response::notFound('Certificate not found.');
        }

        $valid = !$cert['revoked']
            && ($cert['expires_at'] === null || strtotime($cert['expires_at']) > time());

        Response::success([
            'valid'              => $valid,
            'certificate_number' => $cert['certificate_number'],
            'holder_name'        => $cert['first_name'] . ' ' . $cert['last_name'],
            'course_title'       => $cert['course_title'],
            'course_thumbnail'   => $cert['thumbnail'],
            'instructor_name'    => $cert['instructor_first'] . ' ' . $cert['instructor_last'],
            'issued_at'          => $cert['issued_at'],
            'expires_at'         => $cert['expires_at'],
            'verify_url'         => APP_URL . '/certificates/verify/' . $cert['certificate_number'],
            'platform_name'      => APP_NAME,
        ]);
    }

    // ── GET /api/certificates/{uuid}/download  (download as PDF or HTML) ──────
    public function download(Request $req, string $uuid): never {
        $user = AuthMiddleware::require();

        $cert = $this->db->fetchOne(
            "SELECT cert.*,
                    c.title AS course_title, c.slug, c.thumbnail,
                    u.first_name, u.last_name,
                    inst.first_name AS instructor_first, inst.last_name AS instructor_last
             FROM certificates cert
             JOIN courses c ON c.id = cert.course_id
             JOIN users u   ON u.id = cert.user_id
             JOIN users inst ON inst.id = c.instructor_id
             WHERE cert.uuid = ? AND cert.revoked = 0",
            [$uuid]
        );

        if (!$cert) {
            Response::notFound('Certificate not found.');
        }

        // Only the owner or admin may download
        if ($cert['user_id'] !== $user['id'] && $user['role'] !== ROLE_ADMIN) {
            Response::forbidden();
        }

        // If file was previously generated and exists on disk, serve it
        if ($cert['file_path'] && file_exists(UPLOAD_PATH . '/' . $cert['file_path'])) {
            $filename = 'certificate-' . $cert['certificate_number'] . '.pdf';
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            readfile(UPLOAD_PATH . '/' . $cert['file_path']);
            exit;
        }

        // Try to generate PDF with dompdf if available
        if (class_exists('Dompdf\Dompdf')) {
            $html    = $this->buildCertificateHtml($cert);
            $dompdf  = new \Dompdf\Dompdf();
            $dompdf->loadHtml($html);
            $dompdf->setPaper('A4', 'landscape');
            $dompdf->render();

            // Persist the generated file
            $relPath = 'certificates/' . $cert['certificate_number'] . '.pdf';
            $absPath = UPLOAD_PATH . '/' . $relPath;
            @mkdir(dirname($absPath), 0755, true);
            file_put_contents($absPath, $dompdf->output());
            $this->db->update('certificates', ['file_path' => $relPath], 'id = ?', [$cert['id']]);

            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="certificate-' . $cert['certificate_number'] . '.pdf"');
            echo $dompdf->output();
            exit;
        }

        // Fallback — return structured certificate data for client-side rendering
        $data = [
            'certificate_number' => $cert['certificate_number'],
            'holder_name'        => $cert['first_name'] . ' ' . $cert['last_name'],
            'course_title'       => $cert['course_title'],
            'instructor_name'    => $cert['instructor_first'] . ' ' . $cert['instructor_last'],
            'issued_at'          => $cert['issued_at'],
            'expires_at'         => $cert['expires_at'],
            'verify_url'         => APP_URL . '/certificates/verify/' . $cert['certificate_number'],
            'platform_name'      => APP_NAME,
            'share_url'          => APP_URL . '/certificates/share/' . $cert['share_token'],
        ];

        header('Content-Type: application/json');
        Response::success($data);
    }

    // ── POST /api/admin/certificates/{id}/revoke ──────────────────────────────
    public function revoke(Request $req, int $id): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $cert = $this->db->fetchOne("SELECT * FROM certificates WHERE id = ?", [$id]);
        if (!$cert) {
            Response::notFound('Certificate not found.');
        }

        $this->db->update('certificates', [
            'revoked'       => 1,
            'revoke_reason' => $req->input('reason', 'Admin revocation'),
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
            'share_url'          => APP_URL . '/certificates/share/' . ($cert['share_token'] ?? ''),
            'download_url'       => APP_URL . '/api/certificates/' . $cert['uuid'] . '/download',
        ];
    }

    private function buildCertificateHtml(array $cert): string {
        $holder      = Helpers::e($cert['first_name'] . ' ' . $cert['last_name']);
        $course      = Helpers::e($cert['course_title']);
        $instructor  = Helpers::e($cert['instructor_first'] . ' ' . $cert['instructor_last']);
        $issued      = date('F j, Y', strtotime($cert['issued_at']));
        $certNum     = Helpers::e($cert['certificate_number']);
        $platform    = Helpers::e(APP_NAME);
        $verifyUrl   = Helpers::e(APP_URL . '/certificates/verify/' . $cert['certificate_number']);

        return "<!DOCTYPE html>
<html><head><meta charset='utf-8'>
<style>
  body { margin: 0; background: #fff; font-family: Georgia, serif; color: #2c3e50; }
  .cert { width: 1123px; height: 794px; padding: 60px 80px; box-sizing: border-box;
          border: 8px solid #c8a96a; display: flex; flex-direction: column;
          justify-content: center; align-items: center; text-align: center; }
  .logo { font-size: 28px; font-weight: bold; letter-spacing: 2px; color: #c8a96a;
          margin-bottom: 10px; }
  h1 { font-size: 42px; margin: 0 0 10px; color: #1a252f; }
  .subtitle { font-size: 18px; color: #555; margin-bottom: 30px; }
  .holder { font-size: 52px; font-style: italic; color: #2c3e50; margin: 10px 0; }
  .course { font-size: 24px; font-weight: bold; margin: 10px 0 30px; }
  .meta { font-size: 13px; color: #777; margin-top: 20px; }
  .footer { display: flex; justify-content: space-between; width: 100%; margin-top: 40px;
            border-top: 1px solid #e0c88a; padding-top: 20px; font-size: 13px; }
</style>
</head>
<body>
<div class='cert'>
  <div class='logo'>$platform</div>
  <h1>Certificate of Completion</h1>
  <div class='subtitle'>This certifies that</div>
  <div class='holder'>$holder</div>
  <div class='subtitle'>has successfully completed</div>
  <div class='course'>$course</div>
  <div class='meta'>Instructed by $instructor &bull; Issued on $issued</div>
  <div class='footer'>
    <span>Certificate ID: $certNum</span>
    <span>Verify at: $verifyUrl</span>
  </div>
</div>
</body></html>";
    }
}