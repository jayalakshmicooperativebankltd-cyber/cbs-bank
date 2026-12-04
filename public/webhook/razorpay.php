<?php
declare(strict_types=1);
/**
 * Razorpay webhook receiver — https://collections.jlkcbank.in/webhook/razorpay.php
 *
 * Responsibility of THIS file: authenticate the Razorpay transport (HMAC-SHA256 over the
 * raw body against RAZORPAY_WEBHOOK_SECRET), normalise the event into the CBS canonical QR
 * credit shape, and hand it to QrService::ingestVerified('RAZORPAY', ...).
 *
 * Posting authority stays with QrService: it owns idempotency (qr_credit_events), the
 * double-entry ledger, the suspense fallback for unmatched/inactive QR, and the audit log.
 * A real bank/UPI credit is posted only after this verified provider result — failed or
 * non-credit events never debit or credit a customer ledger.
 *
 * Signature docs: Razorpay sends header `X-Razorpay-Signature` = HMAC-SHA256(rawBody, secret).
 */

use Jayalakshmi\Core\{Database, Env, HttpException};
use Jayalakshmi\Domain\{QrService,RazorpayPaymentLinkService,RazorpayLinkPolicy,CollectionApiService,RazorpayCheckoutService,RazorpayWebhookConfig,SharedLinkPaymentStatement};

$root = dirname(__DIR__, 2);
require $root . '/src/bootstrap.php';

header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');

/** Emit a JSON response and stop. */
$respond = static function (int $http, array $body): void {
    http_response_code($http);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
};

// Only POST is a webhook delivery.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $respond(405, ['error' => 'METHOD_NOT_ALLOWED']);
}

// Secret must be configured before we accept anything (.env: RAZORPAY_WEBHOOK_SECRET + RAZORPAY_WEBHOOK_URL[_ALT]).
$secret = RazorpayWebhookConfig::secret();
if ($secret === '') {
    error_log('RAZORPAY_WEBHOOK: RAZORPAY_WEBHOOK_SECRET is not configured');
    $respond(503, ['error' => 'RAZORPAY_WEBHOOK_NOT_CONFIGURED'] + RazorpayWebhookConfig::info());
}
if (!RazorpayWebhookConfig::matchesCurrentRequest()) {
    error_log('RAZORPAY_WEBHOOK: request host/path does not match RAZORPAY_WEBHOOK_URL or RAZORPAY_WEBHOOK_URL_ALT');
}

// Read raw body (bounded) and verify the Razorpay signature.
$max = Env::int('MAX_JSON_BODY_BYTES', 1048576);
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $max) {
    $respond(413, ['error' => 'BODY_TOO_LARGE']);
}
$raw = file_get_contents('php://input') ?: '';
$sig = (string) ($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '');
$expected = hash_hmac('sha256', $raw, $secret);
if ($sig === '' || !hash_equals($expected, $sig)) {
    error_log('RAZORPAY_WEBHOOK: signature verification failed');
    $respond(401, ['error' => 'RAZORPAY_SIGNATURE_INVALID']);
}

// Parse JSON only after the signature is proven.
try {
    $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
} catch (\JsonException) {
    $respond(400, ['error' => 'INVALID_JSON']);
}
if (!is_array($body)) {
    $respond(400, ['error' => 'INVALID_JSON']);
}

$event = strtolower(trim((string) ($body['event'] ?? '')));
$payload = is_array($body['payload'] ?? null) ? $body['payload'] : [];
$entity = static function (string $name) use ($payload): array {
    $e = $payload[$name]['entity'] ?? null;
    return is_array($e) ? $e : [];
};
$payment = $entity('payment');
$qrCode  = $entity('qr_code');
$order   = $entity('order');
$va      = $entity('virtual_account');
$link    = $entity('payment_link');

// Payment Links are NOT QR profiles. Use their immutable CBS reference mapping.
// Never send payment_link.paid through QrService's QR matching pipeline.
if ($event === 'payment_link.paid') {
    try {
        $paid = RazorpayLinkPolicy::paidEvent($body);
        $db = Database::fromEnv();
        $result = (new RazorpayPaymentLinkService($db))->receiveVerifiedPaid($paid);
        // Best-effort: if this link was created by a Collection API client, notify their webhook.
        if (($result['status'] ?? '') === 'POSTED') {
            try { (new CollectionApiService($db))->notifyForReference((string) ($paid['reference_id'] ?? ''), $result); }
            catch (\Throwable $e) { error_log('COLLECTION_API_NOTIFY: ' . $e->getMessage()); }
        }
        $respond(200, $result);
    } catch (HttpException $e) {
        error_log('RAZORPAY_LINK_WEBHOOK: HTTP '.$e->status.' '.$e->getMessage());
        $respond($e->status >= 500 ? 503 : 422, ['error' => 'PAYMENT_LINK_PROCESSING_FAILED']);
    } catch (\Throwable $e) {
        $id = bin2hex(random_bytes(6));
        error_log('RAZORPAY_LINK_WEBHOOK_ERROR['.$id.'] '.$e);
        $respond(503, ['error'=>'TEMPORARY_FAILURE','error_id'=>$id]);
    }
}


// Refunds are never auto-reversed in the CBS ledger. Park them in the maker-checker review queue (Smart Collect V2).
if ($event === 'refund.created' || $event === 'refund.processed') {
    try {
        (new \Jayalakshmi\Domain\RazorpayVaExceptions(Database::fromEnv()))->recordRefundEntity($entity('refund'), $payment);
    } catch (\Throwable $e) {
        error_log('RAZORPAY_REFUND_RECORD: ' . $e->getMessage());
    }
    $respond(200, ['status' => 'REFUND_RECORDED_FOR_REVIEW', 'event' => $event]);
}

// Failed attempt on a customer's shared link: record it on the account holder's statement only (never the ledger).
if ($event === 'payment.failed') {
    try {
        SharedLinkPaymentStatement::safeRecord(Database::fromEnv(), $payment, 'FAILED');
    } catch (\Throwable $e) {
        error_log('RAZORPAY_FAILED_STATEMENT: ' . $e->getMessage());
    }
    $respond(200, ['status' => 'FAILED_RECORDED', 'event' => $event]);
}

// Only successful credit-bearing events post to a ledger. Everything else is acknowledged
// (HTTP 200) so Razorpay stops retrying, but is treated as a no-op.
$creditEvents = ['qr_code.credited', 'payment.captured', 'order.paid', 'virtual_account.credited'];
if (!in_array($event, $creditEvents, true)) {
    $respond(200, ['status' => 'IGNORED', 'event' => $event]);
}
// payment.captured only credits when actually captured.
if ($event === 'payment.captured' && strtolower((string) ($payment['status'] ?? '')) !== 'captured') {
    $respond(200, ['status' => 'IGNORED', 'event' => $event, 'reason' => 'NOT_CAPTURED']);
}

// Smart Collect VA credits must contain an individual payment record. A VA's
// `amount_paid` is cumulative in some provider responses and must NEVER be booked
// as the amount of an individual deposit. If a webhook omits payment details,
// the scheduled Fetch Payments reconciler safely recovers it later.
if ($event === 'virtual_account.credited') {
    $validVa = preg_match('/^va_[A-Za-z0-9]{8,70}$/D', trim((string)($va['id'] ?? '')));
    $validPayment = preg_match('/^pay_[A-Za-z0-9]{8,70}$/D', trim((string)($payment['id'] ?? '')));
    $amountPaise = $payment['amount'] ?? null;
    if (!$validVa || !$validPayment || !is_int($amountPaise) || $amountPaise <= 0 ||
        (isset($payment['currency']) && $payment['currency'] !== 'INR')) {
        error_log('RAZORPAY_VA_WEBHOOK: incomplete payment; defer to Fetch Payments reconciliation');
        $respond(200, ['status' => 'PENDING_RECONCILIATION', 'event' => $event]);
    }
    if (isset($payment['status']) && strtolower((string)$payment['status']) !== 'captured') {
        $respond(200, ['status' => 'PENDING_RECONCILIATION', 'event' => $event, 'reason' => 'NOT_CAPTURED']);
    }
    if (!\Jayalakshmi\Domain\SmartCollectReceivers::methodAllowed($payment['method'] ?? null)) {
        $respond(200, ['status' => 'PENDING_RECONCILIATION', 'event' => $event, 'reason' => 'METHOD_NOT_SUPPORTED']);
    }
}

// Razorpay Standard Checkout orders (CBS-hosted /pay) settle into a current account by their order id.
// If the order id belongs to CBS, credit it here; otherwise fall through to the QR pipeline.
$checkoutOrderId = trim((string) ($payment['order_id'] ?? $order['id'] ?? ''));
if ($checkoutOrderId !== '') {
    try {
        $db = Database::fromEnv();
        $amt = (int) ($payment['amount'] ?? $order['amount_paid'] ?? $order['amount'] ?? 0);
        $res = (new RazorpayCheckoutService($db))->receiveVerifiedOrderPaid($checkoutOrderId, $amt, trim((string) ($payment['id'] ?? '')), $payment ?: null);
        if ($res !== null) {
            $respond(200, ['event' => $event] + $res);
        }
    } catch (HttpException $e) {
        error_log('RAZORPAY_ORDER_WEBHOOK: ' . $e->status . ' ' . $e->getMessage());
        $respond($e->status >= 500 ? 503 : 422, ['error' => 'ORDER_PROCESSING_FAILED']);
    } catch (\Throwable $e) {
        $gid = bin2hex(random_bytes(6));
        error_log('RAZORPAY_ORDER_WEBHOOK_ERROR[' . $gid . '] ' . $e);
        $respond(503, ['error' => 'TEMPORARY_FAILURE', 'error_id' => $gid]);
    }
}

// ---- Normalise to the CBS canonical QR credit payload ----
// Stable, unique transaction identity for idempotency: prefer the Razorpay payment id,
// then entity ids, then the delivery-level event id header.
$eventId = trim((string) (
    ($payment['id'] ?? '')
    ?: ($link['id'] ?? '')
    ?: ($va['id'] ?? '')
    ?: ($qrCode['id'] ?? '')
    ?: ($order['id'] ?? '')
    ?: ($_SERVER['HTTP_X_RAZORPAY_EVENT_ID'] ?? '')
));
if ($eventId === '') {
    error_log('RAZORPAY_WEBHOOK: no usable transaction identity for event ' . $event);
    $respond(422, ['error' => 'NO_TRANSACTION_IDENTITY', 'event' => $event]);
}

// Amount is in paise on Razorpay; the canonical `amount` is in rupees (QrService re-derives paise).
$amountPaise = (int) (
    $payment['amount']
    ?? $link['amount_paid']
    ?? $order['amount_paid']
    ?? $order['amount']
    ?? $va['amount_paid']
    ?? 0
);
$amountRupees = $amountPaise / 100;

// Bank reference (UTR/RRN) for receipts/reconciliation.
$acq = is_array($payment['acquirer_data'] ?? null) ? $payment['acquirer_data'] : [];
$scRef = \Jayalakshmi\Domain\SmartCollectReceivers::reference($payment);
$utr = trim((string) ($scRef['reference'] ?: $eventId));

// Collect note bags that may carry our qr_ref (set when the QR/VA/order was created).
$notes = [];
foreach ([$payment['notes'] ?? null, $qrCode['notes'] ?? null, $va['notes'] ?? null, $order['notes'] ?? null, $link['notes'] ?? null] as $n) {
    if (is_array($n)) {
        $notes += $n;
    }
}
$qrRef = trim((string) ($notes['qr_ref'] ?? $notes['qrRef'] ?? $notes['reference'] ?? $notes['qr_profile'] ?? ''));

// provider_reference: the Razorpay QR id we stored on the profile at activation time.
$providerReference = trim((string) (($qrCode['id'] ?? '') ?: ($order['id'] ?? '')));

// Virtual account identity (for VA-backed QR profiles).
$scReceivers = \Jayalakshmi\Domain\SmartCollectReceivers::fromVa($va);
$virtualAccount = trim((string) (
    ($scReceivers['account_numbers'][0] ?? '')
    ?: ($va['id'] ?? '')
));

// A QR payment fires BOTH payment.captured and qr_code.credited with the same payment id.
// payment.captured carries no QR identity, so processing it first would record an UNKNOWN_QR
// exception under that payment id and make the real qr_code.credited a silent idempotent replay.
// Ignore identity-less generic events; qr_code.credited / virtual_account.credited do the posting.
if (in_array($event, ['payment.captured', 'order.paid'], true) && $qrRef === '' && $providerReference === '' && $virtualAccount === '') {
    $respond(200, ['status' => 'IGNORED', 'event' => $event, 'reason' => 'AWAITING_QR_CODE_CREDITED']);
}

$canonical = [
    'bank_transaction_id' => $eventId,
    'event_id'            => $eventId,
    'amount'              => $amountRupees,
    'credit_status'       => 'CREDITED',
    'utr'                 => $utr,
    'rrn'                 => $utr,
    'qr_ref'              => $qrRef,
    'provider_reference'  => $providerReference,
    'virtual_account'     => $virtualAccount,
    // Smart Collect VA id (va_...): QrService matches it only against razorpay_virtual_accounts (ACTIVE).
    'razorpay_virtual_account_id' => trim((string) ($va['id'] ?? '')),
    // Smart Collect 2.0 fallback identity: receivers of the signed VA entity (never payer notes).
    'receiver_account_numbers' => $scReceivers['account_numbers'],
    'receiver_vpa' => (string) ($scReceivers['vpa'] ?? ''),
    'method' => $scRef['method'], 'payer_vpa' => $scRef['payer_vpa'],
];

// ---- Hand off to the authoritative QR posting pipeline ----
try {
    $db = Database::fromEnv();
    $result = (new QrService($db))->ingestVerified('RAZORPAY', $canonical, $raw);
    // POSTED / SUSPENSE / EXCEPTION / PENDING_VERIFICATION are all recorded idempotently;
    // acknowledge so Razorpay does not retry a credit we have already accounted for.
    $respond(200, ['status' => $result['status'] ?? 'ACCEPTED', 'event_id' => $eventId] + $result);
} catch (HttpException $e) {
    // Bad/unprocessable canonical payload (e.g. missing identity): surface so Razorpay retries.
    error_log('RAZORPAY_WEBHOOK[' . $eventId . '] ' . $e->status . ' ' . $e->getMessage());
    $respond($e->status >= 500 ? $e->status : 422, ['error' => $e->getMessage(), 'event_id' => $eventId]);
} catch (\Throwable $e) {
    $id = bin2hex(random_bytes(6));
    error_log('RAZORPAY_WEBHOOK_ERROR[' . $id . '] ' . $e);
    $respond(500, ['error' => 'INTERNAL', 'error_id' => $id]);
}
