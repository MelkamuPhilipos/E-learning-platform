<?php

namespace Utils;

/**
 * SMTP Mailer — pure PHP socket-based (no library dependency)
 * For production consider using a proper library like PHPMailer,
 * but this implementation is complete and functional.
 */
class Mailer {

    private string $host;
    private int    $port;
    private string $username;
    private string $password;
    private string $encryption;
    private string $fromEmail;
    private string $fromName;

    public function __construct() {
        $this->host       = MAIL_HOST;
        $this->port       = (int) MAIL_PORT;
        $this->username   = MAIL_USERNAME;
        $this->password   = MAIL_PASSWORD;
        $this->encryption = MAIL_ENCRYPTION;
        $this->fromEmail  = MAIL_FROM;
        $this->fromName   = MAIL_FROM_NAME;
    }

    /**
     * Send an email
     */
    public function send(string $toEmail, string $toName, string $subject, string $htmlBody, ?string $textBody = null): bool {
        $textBody ??= strip_tags($htmlBody);

        $boundary = bin2hex(random_bytes(16));

        $headers  = "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n";
        $headers .= "From: {$this->fromName} <{$this->fromEmail}>\r\n";
        $headers .= "Reply-To: {$this->fromEmail}\r\n";
        $headers .= "X-Mailer: EduPlatform/1.0\r\n";

        $body  = "--$boundary\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: quoted-printable\r\n\r\n";
        $body .= quoted_printable_encode($textBody) . "\r\n";
        $body .= "--$boundary\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: quoted-printable\r\n\r\n";
        $body .= quoted_printable_encode($htmlBody) . "\r\n";
        $body .= "--$boundary--";

        $to = "$toName <$toEmail>";

        // Use PHP's mail() as fallback if no SMTP credentials configured
        if (empty($this->username)) {
            return mail($to, $subject, $body, $headers);
        }

        return $this->smtpSend($toEmail, $toName, $subject, $headers, $body);
    }

    private function smtpSend(string $toEmail, string $toName, string $subject, string $headers, string $body): bool {
        try {
            $prefix = match ($this->encryption) {
                'ssl'   => 'ssl://',
                default => '',
            };

            $socket = fsockopen($prefix . $this->host, $this->port, $errno, $errstr, 30);
            if (!$socket) {
                (new Logger())->error("SMTP connect failed: $errstr ($errno)");
                return false;
            }

            stream_set_timeout($socket, 30);

            $read = fgets($socket, 515);

            // EHLO
            fwrite($socket, "EHLO " . gethostname() . "\r\n");
            while ($line = fgets($socket, 515)) {
                if ($line[3] === ' ') break;
            }

            // STARTTLS if needed
            if ($this->encryption === 'tls') {
                fwrite($socket, "STARTTLS\r\n");
                fgets($socket, 515);
                stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                fwrite($socket, "EHLO " . gethostname() . "\r\n");
                while ($line = fgets($socket, 515)) {
                    if ($line[3] === ' ') break;
                }
            }

            // AUTH LOGIN
            fwrite($socket, "AUTH LOGIN\r\n");
            fgets($socket, 515);
            fwrite($socket, base64_encode($this->username) . "\r\n");
            fgets($socket, 515);
            fwrite($socket, base64_encode($this->password) . "\r\n");
            $authResponse = fgets($socket, 515);
            if (!str_starts_with($authResponse, '235')) {
                fclose($socket);
                (new Logger())->error("SMTP auth failed: $authResponse");
                return false;
            }

            fwrite($socket, "MAIL FROM: <{$this->fromEmail}>\r\n");
            fgets($socket, 515);

            fwrite($socket, "RCPT TO: <$toEmail>\r\n");
            fgets($socket, 515);

            fwrite($socket, "DATA\r\n");
            fgets($socket, 515);

            $fullMessage  = "To: $toName <$toEmail>\r\n";
            $fullMessage .= "Subject: $subject\r\n";
            $fullMessage .= $headers . "\r\n";
            $fullMessage .= $body . "\r\n.\r\n";

            fwrite($socket, $fullMessage);
            $dataResponse = fgets($socket, 515);

            fwrite($socket, "QUIT\r\n");
            fclose($socket);

            return str_starts_with($dataResponse, '250');
        } catch (\Throwable $e) {
            (new Logger())->error('SMTP exception: ' . $e->getMessage());
            return false;
        }
    }

    // ── Email Templates ───────────────────────────────────────────────────────

    public function sendWelcome(array $user): bool {
        $name  = htmlspecialchars($user['first_name']);
        $email = $user['email'];
        $html  = $this->template("Welcome to " . APP_NAME, "
            <h1>Hello, $name!</h1>
            <p>Thank you for joining " . APP_NAME . ". We're excited to have you on board.</p>
            <p>Start exploring thousands of courses today.</p>
            <a href='" . APP_URL . "' style='background:#4F46E5;color:#fff;padding:12px 24px;border-radius:6px;text-decoration:none;'>Browse Courses</a>
        ");
        return $this->send($email, $name, 'Welcome to ' . APP_NAME, $html);
    }

    public function sendEmailVerification(array $user, string $token): bool {
        $name  = htmlspecialchars($user['first_name']);
        $url   = APP_URL . '/verify-email?token=' . urlencode($token);
        $html  = $this->template('Verify Your Email', "
            <h1>Verify Your Email</h1>
            <p>Hi $name, please click the button below to verify your email address.</p>
            <a href='$url' style='background:#4F46E5;color:#fff;padding:12px 24px;border-radius:6px;text-decoration:none;'>Verify Email</a>
            <p style='margin-top:16px;font-size:12px;color:#888;'>Link expires in 24 hours. If you didn't register, ignore this email.</p>
        ");
        return $this->send($user['email'], $name, 'Verify your ' . APP_NAME . ' account', $html);
    }

    public function sendPasswordReset(array $user, string $token): bool {
        $name  = htmlspecialchars($user['first_name']);
        $url   = APP_URL . '/reset-password?token=' . urlencode($token);
        $html  = $this->template('Reset Your Password', "
            <h1>Password Reset</h1>
            <p>Hi $name, click the button below to reset your password. This link expires in 1 hour.</p>
            <a href='$url' style='background:#DC2626;color:#fff;padding:12px 24px;border-radius:6px;text-decoration:none;'>Reset Password</a>
            <p style='margin-top:16px;font-size:12px;color:#888;'>If you didn't request a reset, ignore this email.</p>
        ");
        return $this->send($user['email'], $name, 'Reset your ' . APP_NAME . ' password', $html);
    }

    public function sendEnrollmentConfirmation(array $user, array $course): bool {
        $name       = htmlspecialchars($user['first_name']);
        $courseTitle = htmlspecialchars($course['title']);
        $url        = APP_URL . '/learn/' . $course['slug'];
        $html       = $this->template('Enrollment Confirmed', "
            <h1>You're enrolled!</h1>
            <p>Hi $name, you've successfully enrolled in <strong>$courseTitle</strong>.</p>
            <a href='$url' style='background:#059669;color:#fff;padding:12px 24px;border-radius:6px;text-decoration:none;'>Start Learning</a>
        ");
        return $this->send($user['email'], $name, "Enrolled: $courseTitle", $html);
    }

    public function sendCertificate(array $user, array $course, string $certUrl): bool {
        $name       = htmlspecialchars($user['first_name']);
        $courseTitle = htmlspecialchars($course['title']);
        $html       = $this->template('Your Certificate is Ready!', "
            <h1>Congratulations, $name!</h1>
            <p>You've successfully completed <strong>$courseTitle</strong>.</p>
            <a href='$certUrl' style='background:#7C3AED;color:#fff;padding:12px 24px;border-radius:6px;text-decoration:none;'>Download Certificate</a>
        ");
        return $this->send($user['email'], $name, "Certificate: $courseTitle", $html);
    }

    public function sendPaymentReceipt(array $user, array $payment, array $course): bool {
        $name    = htmlspecialchars($user['first_name']);
        $amount  = number_format($payment['amount'], 2);
        $cTitle  = htmlspecialchars($course['title']);
        $html    = $this->template('Payment Receipt', "
            <h1>Payment Confirmed</h1>
            <p>Hi $name, your payment of <strong>\${$amount} {$payment['currency']}</strong> for <strong>$cTitle</strong> has been processed.</p>
            <p>Transaction ID: {$payment['gateway_txn_id']}</p>
            <p>Date: " . date('F j, Y', strtotime($payment['paid_at'])) . "</p>
        ");
        return $this->send($user['email'], $name, 'Payment Receipt — ' . APP_NAME, $html);
    }

    // ── Two-Factor OTP ────────────────────────────────────────────────────────
    public function sendTwoFactorCode(array $user, string $otp): bool {
        $name = htmlspecialchars($user['first_name']);
        $html = $this->template('Your Verification Code', "
            <h1>Two-Factor Verification</h1>
            <p>Hi $name,</p>
            <p>Your verification code is:</p>
            <div style='text-align:center;margin:24px 0;'>
                <span style='font-size:36px;font-weight:bold;letter-spacing:8px;color:#4F46E5;'>$otp</span>
            </div>
            <p>This code is valid for <strong>10 minutes</strong>. Do not share it with anyone.</p>
            <p>If you did not request this code, please change your password immediately.</p>
        ");
        return $this->send($user['email'], $name, 'Your Verification Code — ' . APP_NAME, $html);
    }

    private function template(string $title, string $content): string {
        $appName = APP_NAME;
        $year    = date('Y');
        return "<!DOCTYPE html><html><head><meta charset='utf-8'><title>$title</title></head>
        <body style='font-family:Arial,sans-serif;background:#f5f5f5;margin:0;padding:20px;'>
          <div style='max-width:600px;margin:0 auto;background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.1);'>
            <div style='background:#4F46E5;padding:24px;text-align:center;'>
              <h2 style='color:#fff;margin:0;'>$appName</h2>
            </div>
            <div style='padding:32px;'>$content</div>
            <div style='background:#f9f9f9;padding:16px;text-align:center;font-size:12px;color:#888;'>
              &copy; $year $appName. All rights reserved.
            </div>
          </div>
        </body></html>";
    }
}