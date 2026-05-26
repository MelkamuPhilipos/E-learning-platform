<?php

namespace Modules\Payments;

use Core\{Request, Response, Validator};
use Database;
use Middleware\AuthMiddleware;
use Utils\{Helpers, Logger, Mailer};

/**
 * Payment Controller
 * Handles: Stripe checkout, PayPal checkout, webhook events,
 *          coupon validation, refunds, payment history
 *
 * Note: Stripe PHP SDK and PayPal SDK are assumed composer-installed.
 * This controller uses raw HTTP calls as a zero-dependency fallback
 * so it works without composer in environments where that matters.
 */
class PaymentController {

    private Database $db;
    private Logger   $logger;
    private Mailer   $mailer;

    public function __construct() {
        $this->db     = Database::getInstance();
        $this->logger = new Logger();
        $this->mailer = new Mailer();
    }

    // ── POST /api/payments/initiate ───────────────────────────────────────────
    public function initiate(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $v = Validator::make($req->all(), [
            'course_id'   => 'required|integer',
            'gateway'     => 'required|in:stripe,paypal',
            'coupon_code' => 'nullable|string|max:50',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $courseId = (int) $req->input('course_id');
        $gateway  = $req->input('gateway');

        $course = $this->db->fetchOne(
            "SELECT * FROM courses WHERE id = ? AND status = 'published' AND deleted_at IS NULL",
            [$courseId]
        );
        if (!$course) {
            Response::notFound('Course not found.');
        }
        if ($course['is_free']) {
            Response::error('This course is free. Use the enroll endpoint.', 400);
        }

        // Already enrolled?
        if ($this->db->count('enrollments',
            "user_id = ? AND course_id = ? AND status = 'active'",
            [$user['id'], $courseId]) > 0) {
            Response::error('You are already enrolled in this course.', 409);
        }

        // Effective price (discount check)
        $amount = $this->effectivePrice($course);

        // Coupon
        $couponId = null;
        if ($couponCode = $req->input('coupon_code')) {
            [$amount, $couponId] = $this->applyCoupon($couponCode, $amount, $courseId, $user['id']);
        }

        // Revenue split
        $split = Helpers::splitRevenue($amount);

        // Create pending payment record
        $uuid      = Helpers::uuid();
        $paymentId = $this->db->insert('payments', [
            'uuid'               => $uuid,
            'user_id'            => $user['id'],
            'course_id'          => $courseId,
            'coupon_id'          => $couponId,
            'gateway'            => $gateway,
            'amount'             => $amount,
            'platform_fee'       => $split['platform_fee'],
            'instructor_amount'  => $split['instructor_amount'],
            'currency'           => $course['currency'] ?? 'USD',
            'status'             => PAYMENT_PENDING,
        ]);

        // Gateway-specific checkout session
        $checkout = match ($gateway) {
            'stripe' => $this->createStripeSession($user, $course, $amount, $paymentId, $uuid),
            'paypal' => $this->createPayPalOrder($user, $course, $amount, $paymentId, $uuid),
        };

        Response::success([
            'payment_id'   => $paymentId,
            'payment_uuid' => $uuid,
            'amount'       => $amount,
            'currency'     => $course['currency'] ?? 'USD',
            'gateway'      => $gateway,
            'checkout'     => $checkout,
        ], 'Checkout session created.');
    }

    // ── POST /api/payments/stripe/webhook ─────────────────────────────────────
    public function stripeWebhook(Request $req): never {
        $payload   = file_get_contents('php://input');
        $sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
        $secret    = STRIPE_WEBHOOK_SECRET;

        // Verify Stripe signature
        if (!$this->verifyStripeSignature($payload, $sigHeader, $secret)) {
            $this->logger->warning('Stripe webhook: invalid signature');
            Response::error('Invalid signature.', 400);
        }

        $event = json_decode($payload, true);
        $type  = $event['type'] ?? '';

        $this->logger->info('Stripe webhook received', ['type' => $type]);

        match ($type) {
            'checkout.session.completed'    => $this->handleStripeSuccess($event['data']['object']),
            'checkout.session.expired'      => $this->handleStripeExpired($event['data']['object']),
            'charge.refunded'               => $this->handleStripeRefund($event['data']['object']),
            default                         => null,
        };

        Response::success(null, 'Webhook received.');
    }

    // ── POST /api/payments/paypal/capture ─────────────────────────────────────
    public function paypalCapture(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        $v = Validator::make($req->all(), [
            'order_id'   => 'required|string',
            'payment_id' => 'required|integer',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $paymentRecord = $this->db->fetchOne(
            "SELECT * FROM payments WHERE id = ? AND user_id = ? AND gateway = 'paypal' AND status = 'pending'",
            [(int) $req->input('payment_id'), $user['id']]
        );
        if (!$paymentRecord) {
            Response::notFound('Payment record not found.');
        }

        $capture = $this->capturePayPalOrder($req->input('order_id'));

        if (($capture['status'] ?? '') !== 'COMPLETED') {
            $this->db->update('payments', ['status' => PAYMENT_FAILED], 'id = ?', [$paymentRecord['id']]);
            Response::error('PayPal capture failed. Please try again.', 402);
        }

        $txnId = $capture['purchase_units'][0]['payments']['captures'][0]['id'] ?? null;
        $this->fulfillPayment($paymentRecord, $txnId);

        Response::success(null, 'Payment completed. You are now enrolled!');
    }

    // ── POST /api/payments/{id}/refund  (admin only) ──────────────────────────
    public function refund(Request $req, int $id): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        $payment = $this->db->fetchOne("SELECT * FROM payments WHERE id = ?", [$id]);
        if (!$payment) {
            Response::notFound('Payment not found.');
        }
        if ($payment['status'] !== PAYMENT_COMPLETED) {
            Response::error('Only completed payments can be refunded.', 400);
        }

        $reason = $req->input('reason', 'Admin-initiated refund');

        // Attempt gateway refund
        $refunded = match ($payment['gateway']) {
            'stripe' => $this->issueStripeRefund($payment['gateway_txn_id'], (int) ($payment['amount'] * 100)),
            'paypal' => $this->issuePayPalRefund($payment['gateway_txn_id'], $payment['amount'], $payment['currency']),
            default  => true,
        };

        if (!$refunded) {
            Response::error('Gateway refund failed. Check logs for details.', 502);
        }

        $this->db->update('payments', [
            'status'       => PAYMENT_REFUNDED,
            'refund_reason'=> $reason,
            'refunded_at'  => date('Y-m-d H:i:s'),
        ], 'id = ?', [$id]);

        // Cancel enrollment
        $this->db->update('enrollments',
            ['status' => ENROLL_CANCELLED],
            'user_id = ? AND course_id = ?',
            [$payment['user_id'], $payment['course_id']]
        );

        $this->logger->info('Payment refunded', ['payment_id' => $id, 'reason' => $reason]);

        Response::success(null, 'Refund issued and enrollment cancelled.');
    }

    // ── POST /api/payments/validate-coupon ────────────────────────────────────
    public function validateCoupon(Request $req): never {
        AuthMiddleware::require();

        $v = Validator::make($req->all(), [
            'code'      => 'required|string|max:50',
            'course_id' => 'required|integer',
        ]);
        if ($v->fails()) {
            Response::validationError($v->errors());
        }

        $coupon = $this->db->fetchOne(
            "SELECT * FROM coupons
             WHERE code = ? AND is_active = 1
               AND (expires_at IS NULL OR expires_at > NOW())
               AND (max_uses IS NULL OR used_count < max_uses)",
            [strtoupper(trim($req->input('code')))]
        );

        if (!$coupon) {
            Response::error('Invalid or expired coupon code.', 404);
        }

        // Course restriction?
        if ($coupon['course_id'] && $coupon['course_id'] != (int) $req->input('course_id')) {
            Response::error('This coupon is not valid for this course.', 400);
        }

        $course  = $this->db->fetchOne("SELECT price, is_free FROM courses WHERE id = ?", [(int) $req->input('course_id')]);
        $base    = $this->effectivePrice($course);
        $savings = $coupon['type'] === 'percent'
            ? round($base * $coupon['value'] / 100, 2)
            : min((float) $coupon['value'], $base);
        $final   = max(0, round($base - $savings, 2));

        Response::success([
            'coupon_id'    => $coupon['id'],
            'discount_type'=> $coupon['type'],
            'discount_value'=> $coupon['value'],
            'original_price'=> $base,
            'savings'       => $savings,
            'final_price'   => $final,
        ], 'Coupon applied.');
    }

    // ── GET /api/student/payments  (payment history) ──────────────────────────
    public function myPayments(Request $req): never {
        $user = AuthMiddleware::requireRole(ROLE_STUDENT);

        [$page, $perPage, $offset] = $req->pagination();

        $total = $this->db->count('payments', 'user_id = ?', [$user['id']]);
        $rows  = $this->db->fetchAll(
            "SELECT p.id, p.uuid, p.gateway, p.amount, p.currency, p.status,
                    p.gateway_txn_id, p.paid_at, p.created_at,
                    c.title AS course_title, c.slug AS course_slug, c.thumbnail
             FROM payments p
             LEFT JOIN courses c ON c.id = p.course_id
             WHERE p.user_id = ?
             ORDER BY p.created_at DESC
             LIMIT ? OFFSET ?",
            [$user['id'], $perPage, $offset]
        );

        Response::paginated($rows, $total, $page, $perPage);
    }

    // ── GET /api/admin/payments  (admin: all payments) ────────────────────────
    public function adminIndex(Request $req): never {
        AuthMiddleware::requireRole(ROLE_ADMIN);

        [$page, $perPage, $offset] = $req->pagination();

        $where  = ['1'];
        $params = [];

        if ($status = $req->query('status')) {
            $where[]  = 'p.status = ?';
            $params[] = $status;
        }
        if ($gateway = $req->query('gateway')) {
            $where[]  = 'p.gateway = ?';
            $params[] = $gateway;
        }

        $whereStr = implode(' AND ', $where);
        $total    = (int) $this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM payments p WHERE $whereStr", $params
        )['c'];

        $rows = $this->db->fetchAll(
            "SELECT p.*, u.first_name, u.last_name, u.email,
                    c.title AS course_title
             FROM payments p
             JOIN users u   ON u.id = p.user_id
             LEFT JOIN courses c ON c.id = p.course_id
             WHERE $whereStr
             ORDER BY p.created_at DESC
             LIMIT ? OFFSET ?",
            [...$params, $perPage, $offset]
        );

        Response::paginated($rows, $total, $page, $perPage);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Internal helpers
    // ─────────────────────────────────────────────────────────────────────────

    /** Fulfill payment: mark complete, enroll student, notify */
    private function fulfillPayment(array $payment, ?string $txnId): void {
        $this->db->beginTransaction();
        try {
            $this->db->update('payments', [
                'status'         => PAYMENT_COMPLETED,
                'gateway_txn_id' => $txnId,
                'paid_at'        => date('Y-m-d H:i:s'),
            ], 'id = ?', [$payment['id']]);

            // Upsert enrollment
            $existing = $this->db->fetchOne(
                "SELECT id FROM enrollments WHERE user_id = ? AND course_id = ?",
                [$payment['user_id'], $payment['course_id']]
            );
            if ($existing) {
                $this->db->update('enrollments',
                    ['status' => ENROLL_ACTIVE, 'payment_id' => $payment['id']],
                    'id = ?', [$existing['id']]
                );
            } else {
                $this->db->insert('enrollments', [
                    'user_id'    => $payment['user_id'],
                    'course_id'  => $payment['course_id'],
                    'payment_id' => $payment['id'],
                    'status'     => ENROLL_ACTIVE,
                ]);
                $this->db->query(
                    "UPDATE courses SET total_enrolled = total_enrolled + 1 WHERE id = ?",
                    [$payment['course_id']]
                );
            }

            // Increment coupon usage
            if ($payment['coupon_id']) {
                $this->db->query(
                    "UPDATE coupons SET used_count = used_count + 1 WHERE id = ?",
                    [$payment['coupon_id']]
                );
            }

            // Instructor earnings
            $this->db->query(
                "UPDATE instructor_profiles ip
                 JOIN courses c ON c.instructor_id = ip.user_id
                 SET ip.total_earnings  = ip.total_earnings  + ?,
                     ip.pending_payout  = ip.pending_payout  + ?
                 WHERE c.id = ?",
                [$payment['instructor_amount'], $payment['instructor_amount'], $payment['course_id']]
            );

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            $this->logger->error('Payment fulfillment failed', ['error' => $e->getMessage()]);
            return;
        }

        // Send email receipt (outside transaction)
        $user   = $this->db->fetchOne("SELECT * FROM users WHERE id = ?", [$payment['user_id']]);
        $course = $this->db->fetchOne("SELECT * FROM courses WHERE id = ?", [$payment['course_id']]);
        if ($user && $course) {
            $this->mailer->sendEnrollmentConfirmation($user, $course);
            $this->mailer->sendPaymentReceipt($user, $payment, $course);
        }
    }

    /** Calculate effective price accounting for active discount */
    private function effectivePrice(array $course): float {
        if ($course['is_free']) return 0.0;
        if (!empty($course['discounted_price']) && !empty($course['discount_expiry'])
            && strtotime($course['discount_expiry']) > time()) {
            return (float) $course['discounted_price'];
        }
        return (float) $course['price'];
    }

    /** Apply coupon and return [finalAmount, couponId] */
    private function applyCoupon(string $code, float $amount, int $courseId, int $userId): array {
        $coupon = $this->db->fetchOne(
            "SELECT * FROM coupons
             WHERE code = ? AND is_active = 1
               AND (expires_at IS NULL OR expires_at > NOW())
               AND (max_uses IS NULL OR used_count < max_uses)",
            [strtoupper(trim($code))]
        );
        if (!$coupon) {
            Response::error('Invalid or expired coupon code.', 400);
        }
        if ($coupon['course_id'] && $coupon['course_id'] != $courseId) {
            Response::error('This coupon is not valid for the selected course.', 400);
        }

        $savings = $coupon['type'] === 'percent'
            ? round($amount * $coupon['value'] / 100, 2)
            : min((float) $coupon['value'], $amount);

        return [max(0, round($amount - $savings, 2)), $coupon['id']];
    }

    // ── Stripe helpers ────────────────────────────────────────────────────────

    private function createStripeSession(array $user, array $course, float $amount, int $paymentId, string $uuid): array {
        $response = $this->stripeRequest('POST', '/checkout/sessions', [
            'payment_method_types' => ['card'],
            'line_items'           => [[
                'price_data' => [
                    'currency'     => strtolower($course['currency'] ?? 'usd'),
                    'unit_amount'  => (int) round($amount * 100),
                    'product_data' => [
                        'name'        => $course['title'],
                        'description' => $course['subtitle'] ?? '',
                    ],
                ],
                'quantity' => 1,
            ]],
            'mode'          => 'payment',
            'customer_email'=> $user['email'],
            'metadata'      => ['payment_id' => $paymentId, 'payment_uuid' => $uuid],
            'success_url'   => APP_URL . '/payment/success?uuid=' . $uuid,
            'cancel_url'    => APP_URL . '/payment/cancel?uuid=' . $uuid,
        ]);

        return ['session_id' => $response['id'] ?? null, 'url' => $response['url'] ?? null];
    }

    private function handleStripeSuccess(array $session): void {
        $paymentId = (int) ($session['metadata']['payment_id'] ?? 0);
        $payment   = $this->db->fetchOne(
            "SELECT * FROM payments WHERE id = ? AND status = 'pending'", [$paymentId]
        );
        if ($payment) {
            $this->fulfillPayment($payment, $session['payment_intent'] ?? null);
        }
    }

    private function handleStripeExpired(array $session): void {
        $paymentId = (int) ($session['metadata']['payment_id'] ?? 0);
        if ($paymentId) {
            $this->db->update('payments', ['status' => PAYMENT_FAILED], 'id = ?', [$paymentId]);
        }
    }

    private function handleStripeRefund(array $charge): void {
        $txnId = $charge['payment_intent'] ?? null;
        if ($txnId) {
            $this->db->update('payments', [
                'status'      => PAYMENT_REFUNDED,
                'refunded_at' => date('Y-m-d H:i:s'),
            ], "gateway_txn_id = ? AND gateway = 'stripe'", [$txnId]);
        }
    }

    private function issueStripeRefund(string $paymentIntent, int $amountCents): bool {
        $result = $this->stripeRequest('POST', '/refunds', [
            'payment_intent' => $paymentIntent,
            'amount'         => $amountCents,
        ]);
        return ($result['status'] ?? '') === 'succeeded';
    }

    private function stripeRequest(string $method, string $path, array $data = []): array {
        $url = 'https://api.stripe.com/v1' . $path;
        $ch  = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD        => STRIPE_SECRET_KEY . ':',
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        }
        $response = curl_exec($ch);
        curl_close($ch);
        return (array) json_decode($response, true);
    }

    private function verifyStripeSignature(string $payload, string $sigHeader, string $secret): bool {
        if (!preg_match('/t=(\d+).*v1=([a-f0-9]+)/', $sigHeader, $m)) {
            return false;
        }
        $expected = hash_hmac('sha256', $m[1] . '.' . $payload, $secret);
        return hash_equals($expected, $m[2]);
    }

    // ── PayPal helpers ────────────────────────────────────────────────────────

    private function createPayPalOrder(array $user, array $course, float $amount, int $paymentId, string $uuid): array {
        $token  = $this->getPayPalAccessToken();
        $base   = PAYPAL_MODE === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';

        $ch = curl_init("$base/v2/checkout/orders");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                "Authorization: Bearer $token",
                "PayPal-Request-Id: $uuid",
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'intent'         => 'CAPTURE',
                'purchase_units' => [[
                    'reference_id' => (string) $paymentId,
                    'description'  => $course['title'],
                    'amount'       => [
                        'currency_code' => $course['currency'] ?? 'USD',
                        'value'         => number_format($amount, 2, '.', ''),
                    ],
                ]],
                'application_context' => [
                    'return_url' => APP_URL . '/payment/paypal/return?payment_id=' . $paymentId,
                    'cancel_url' => APP_URL . '/payment/cancel?uuid=' . $uuid,
                ],
            ]),
        ]);
        $result = (array) json_decode(curl_exec($ch), true);
        curl_close($ch);

        $approveUrl = collect($result['links'] ?? [])[1]['href'] ?? null;
        foreach ($result['links'] ?? [] as $link) {
            if (($link['rel'] ?? '') === 'approve') {
                $approveUrl = $link['href'];
                break;
            }
        }

        return ['order_id' => $result['id'] ?? null, 'approve_url' => $approveUrl];
    }

    private function capturePayPalOrder(string $orderId): array {
        $token = $this->getPayPalAccessToken();
        $base  = PAYPAL_MODE === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';

        $ch = curl_init("$base/v2/checkout/orders/$orderId/capture");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                "Authorization: Bearer $token",
            ],
        ]);
        $result = (array) json_decode(curl_exec($ch), true);
        curl_close($ch);
        return $result;
    }

    private function issuePayPalRefund(string $captureId, float $amount, string $currency): bool {
        $token = $this->getPayPalAccessToken();
        $base  = PAYPAL_MODE === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';

        $ch = curl_init("$base/v2/payments/captures/$captureId/refund");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                "Authorization: Bearer $token",
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'amount' => ['value' => number_format($amount, 2, '.', ''), 'currency_code' => $currency],
            ]),
        ]);
        $result = (array) json_decode(curl_exec($ch), true);
        curl_close($ch);
        return ($result['status'] ?? '') === 'COMPLETED';
    }

    private function getPayPalAccessToken(): string {
        $base = PAYPAL_MODE === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
        $ch   = curl_init("$base/v1/oauth2/token");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_USERPWD        => PAYPAL_CLIENT_ID . ':' . PAYPAL_SECRET,
            CURLOPT_POSTFIELDS     => 'grant_type=client_credentials',
        ]);
        $result = (array) json_decode(curl_exec($ch), true);
        curl_close($ch);
        return $result['access_token'] ?? '';
    }
}