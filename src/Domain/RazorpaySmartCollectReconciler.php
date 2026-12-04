<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;

use Jayalakshmi\Core\{Database,HttpException};

/**
 * Recovers missed Razorpay Smart Collect VA credits using the documented
 * GET /v1/virtual_accounts/{id}/payments API. No browser/client-provided
 * amount, member ID, account number, or target is trusted.
 *
 * The existing QR ingestion pipeline owns double-entry posting, receipts,
 * idempotency and suspense. The poller must never modify account balances.
 */
final class RazorpaySmartCollectReconciler {
    public function __construct(private Database $db, private ?RazorpayLinkApi $api = null) {
        $this->api ??= new RazorpayLinkApi();
    }

    /** Pure, unit-testable validation. Returns null for payments not yet captured. */
    public static function canonicalFromPayment(array $payment, array $mapping): ?array {
        $id = trim((string) ($payment['id'] ?? ''));
        if (!preg_match('/^pay_[A-Za-z0-9]{8,70}$/D', $id)) {
            throw new \UnexpectedValueException('Provider payment ID is missing/invalid');
        }
        if (isset($payment['entity']) && $payment['entity'] !== 'payment') {
            throw new \UnexpectedValueException('Unexpected provider entity type');
        }
        if (strtolower((string)($payment['status'] ?? '')) !== 'captured' ||
            (array_key_exists('captured', $payment) && $payment['captured'] !== true)) {
            return null;
        }
        if (($payment['currency'] ?? '') !== 'INR') {
            throw new \UnexpectedValueException('Payment currency is not INR');
        }
        if (!SmartCollectReceivers::methodAllowed($payment['method'] ?? null)) {
            throw new \UnexpectedValueException('Payment method is not UPI or bank transfer');
        }
        $amount = $payment['amount'] ?? null;
        if (!is_int($amount) || $amount <= 0 || $amount > 1000000000000) {
            throw new \UnexpectedValueException('Payment amount in paise is invalid');
        }
        if (isset($payment['amount_refunded']) && (!is_int($payment['amount_refunded']) || $payment['amount_refunded'] > 0)) {
            throw new \UnexpectedValueException('Refunded payment requires manual reconciliation');
        }
        $vaId = trim((string) ($mapping['rzp_va_id'] ?? ''));
        $vaNumber = trim((string) ($mapping['va_account_number'] ?? ''));
        if (!preg_match('/^va_[A-Za-z0-9]{8,70}$/D', $vaId) ||
            !preg_match('/^[0-9]{6,40}$/D', $vaNumber)) {
            throw new \UnexpectedValueException('Trusted mapped virtual account is invalid');
        }
        // Some Razorpay response variants expose the VA id on the payment itself.
        // Treat any conflicting provider-supplied association as a hard error.
        if (isset($payment['virtual_account_id']) && $payment['virtual_account_id'] !== $vaId) {
            throw new \UnexpectedValueException('Provider payment VA does not match fetched VA');
        }
        $acquirer = is_array($payment['acquirer_data'] ?? null) ? $payment['acquirer_data'] : [];
        $ref = SmartCollectReceivers::reference($payment);
        $utr = $ref['reference'];
        // This is the ONLY target identifier: the CBS-controlled, provider-issued VA mapping.
        // Never import QR notes, customer id, amount or account numbers from a payer.
        return [
            'bank_transaction_id' => $id,
            'event_id' => $id,
            'amount' => $amount / 100,
            'credit_status' => 'CREDITED',
            'utr' => substr($utr, 0, 100),
            'rrn' => substr($utr, 0, 100),
            'virtual_account' => $vaNumber,
            'razorpay_virtual_account_id' => $vaId,
            'method' => $ref['method'], 'payer_vpa' => $ref['payer_vpa'],
        ];
    }

    /**
     * Process a single ACTIVE mapping within a fixed API window. Fetch all pages
     * or fail without advancing checkpoint. Results are persisted by QR service.
     */
    public function reconcileMapping(array $mapping, int $from, int $to, int $maxPages = 10): array {
        if (($mapping['status'] ?? '') !== 'ACTIVE' || !isset($mapping['rzp_va_id'])) {
            throw new HttpException(409, 'An ACTIVE Smart Collect mapping is required');
        }
        if ($from < 0 || $to < $from || $maxPages < 1 || $maxPages > 50) {
            throw new \InvalidArgumentException('Invalid reconciliation window');
        }
        $summary = ['va_id' => (string)$mapping['rzp_va_id'], 'account_id' => (int)$mapping['account_id'],
            'seen' => 0, 'posted' => 0, 'duplicates' => 0, 'uncaptured' => 0, 'attention' => 0];
        for ($page = 0; $page < $maxPages; $page++) {
            $resp = $this->api->fetchVirtualAccountPayments((string)$mapping['rzp_va_id'],
                ['from' => $from, 'to' => $to, 'count' => 100, 'skip' => $page * 100]);
            if (($resp['entity'] ?? '') !== 'collection' || !is_array($resp['items'] ?? null)) {
                throw new \UnexpectedValueException('Invalid Smart Collect collection response');
            }
            $items = $resp['items'];
            if (count($items) > 100) throw new \UnexpectedValueException('Unexpected page size');
            // Post oldest first, even when provider returns descending chronological order.
            usort($items, static fn($a, $b) =>
                ((int)($a['created_at'] ?? 0) <=> (int)($b['created_at'] ?? 0)));
            foreach ($items as $payment) {
                if (!is_array($payment)) throw new \UnexpectedValueException('Invalid payment entry');
                $summary['seen']++;
                try {
                    $canonical = self::canonicalFromPayment($payment, $mapping);
                } catch (\UnexpectedValueException $bad) {
                    // A refunded / non-INR / malformed captured payment must NEVER be credited, but it must not
                    // block every later payment on this VA either: park it for maker-checker review and continue.
                    $pid = trim((string) ($payment['id'] ?? ''));
                    if (!preg_match('/^pay_[A-Za-z0-9]{8,70}$/D', $pid)) throw $bad; // no identity => cannot park, fail the window
                    try {
                        (new RazorpayVaExceptions($this->db))->record('REQUIRES_REVIEW', $pid, $pid, (string) $mapping['rzp_va_id'],
                            is_int($payment['amount'] ?? null) ? $payment['amount'] : null, substr($bad->getMessage(), 0, 300));
                    } catch (\Throwable $t) { throw $bad; } // exceptions table unavailable (migration pending): keep old fail-closed behaviour
                    $summary['attention']++;
                    continue;
                }
                if ($canonical === null) { $summary['uncaptured']++; continue; }
                // Reconcile-only; the QR posting pipeline remains the single ledger authority.
                $raw = json_encode(['source' => 'razorpay_smart_collect_reconcile',
                    'va_id' => $mapping['rzp_va_id'], 'payment' => $payment], JSON_THROW_ON_ERROR);
                $posted = (new QrService($this->db))->ingestVerified('RAZORPAY', $canonical, $raw);
                if (!empty($posted['idempotent_replay'])) { $summary['duplicates']++; continue; }
                if (($posted['status'] ?? '') === 'POSTED') $summary['posted']++;
                else $summary['attention']++; // SUSPENSE / EXCEPTION / other: operator review
            }
            if (count($items) < 100) return $summary;
        }
        // Never advance last_success_epoch on a truncated window.
        throw new \RuntimeException('PAGE_LIMIT_REACHED: increase --max-pages; review high-volume VA');
    }

    /** Fairly rotate between VAs using persistent last_run_epoch, with one DB lock per cron invocation. */
    public function runBatch(int $limit = 100, int $maxPages = 10, int $backfillDays = 7,
                             ?int $accountId = null, bool $preview = false): array {
        if ($limit < 1 || $limit > 500 || $maxPages < 1 || $maxPages > 50 ||
            $backfillDays < 1 || $backfillDays > 180 || ($accountId !== null && $accountId <= 0)) {
            throw new \InvalidArgumentException('Invalid job options');
        }
        if (!RazorpaySettings::bool('RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED', false) && !$preview) {
            throw new HttpException(503, 'Smart Collect is disabled in Super Admin');
        }
        $lock = $this->db->fetchOne("SELECT GET_LOCK('JLK_RZP_SC_RECONCILE_V1',0) AS locked");
        if ((int)($lock['locked'] ?? 0) !== 1) throw new \RuntimeException('Reconciliation job is already running');
        try {
            $where = "r.status='ACTIVE' AND r.rzp_va_id IS NOT NULL";
            $params = [];
            if ($accountId !== null) { $where .= " AND r.target_type='ACCOUNT' AND r.account_id=?"; $params[] = $accountId; }
            $params[] = $limit;
            // Smart Collect V2: loan / group / RD-FD VAs are polled by the same fair rotation as Savings/Current VAs.
            // `account_id` of a product row carries its target id (used only for reporting; the VA id is the identity).
            $hasProducts = (bool) $this->db->fetchOne("SHOW TABLES LIKE 'razorpay_product_virtual_accounts'");
            $src = "SELECT id,'ACCOUNT' AS target_type,account_id,rzp_va_id,va_account_number,status FROM razorpay_virtual_accounts"
                . ($hasProducts ? " UNION ALL SELECT id+1000000000,target_type,target_id,rzp_va_id,va_account_number,status FROM razorpay_product_virtual_accounts" : '');
            $sql = 'SELECT r.*,s.last_success_epoch FROM (' . $src . ') r '
                . 'LEFT JOIN razorpay_sc_reconcile_state s ON s.rzp_va_id=r.rzp_va_id '
                . 'WHERE ' . $where . ' ORDER BY COALESCE(s.last_run_epoch,0),r.id LIMIT ?';
            $rows = $this->db->fetchAll($sql, $params);
            $now = time();
            $out = ['checked' => 0, 'posted' => 0, 'duplicates' => 0, 'attention' => 0,
                'errors' => 0, 'available_mappings' => count($rows), 'preview' => $preview, 'details' => []];
            foreach ($rows as $m) {
                $vaId = (string)$m['rzp_va_id'];
                $last = isset($m['last_success_epoch']) ? (int)$m['last_success_epoch'] : 0;
                $from = $last > 0 ? max(0, $last - 86400) : $now - $backfillDays * 86400;
                $out['checked']++;
                if ($preview) {
                    $out['details'][] = ['account_id' => (int)$m['account_id'],
                        'va_id' => $vaId, 'from_epoch' => $from, 'to_epoch' => $now];
                    continue;
                }
                try {
                    $r = $this->reconcileMapping($m, $from, $now, $maxPages);
                    $out['posted'] += $r['posted'];
                    $out['duplicates'] += $r['duplicates'];
                    $out['attention'] += $r['attention'];
                    $this->db->execute(
                        "INSERT INTO razorpay_sc_reconcile_state(rzp_va_id,last_success_epoch,last_run_epoch,last_status,last_error,payments_seen,payments_posted) "
                        . "VALUES(?,?,?,'OK',NULL,?,?) ON DUPLICATE KEY UPDATE last_success_epoch=VALUES(last_success_epoch),"
                        . "last_run_epoch=VALUES(last_run_epoch),last_status=VALUES(last_status),last_error=NULL,"
                        . "payments_seen=VALUES(payments_seen),payments_posted=VALUES(payments_posted)",
                        [$vaId,$now,$now,$r['seen'],$r['posted']]);
                    if ($r['attention'] > 0) {
                        $this->db->execute("UPDATE razorpay_sc_reconcile_state SET last_status='REVIEW' WHERE rzp_va_id=?",[$vaId]);
                    }
                    $out['details'][] = $r;
                } catch (\Throwable $e) {
                    $out['errors']++;
                    $reason = substr($e->getMessage(), 0, 220);
                    error_log('RZP_SC_RECONCILE account_id=' . (int)$m['account_id'] . ' ERROR: ' . $reason);
                    // A failure NEVER advances the success checkpoint.
                    $this->db->execute(
                        "INSERT INTO razorpay_sc_reconcile_state(rzp_va_id,last_run_epoch,last_status,last_error) "
                        . "VALUES(?,?,'ERROR',?) ON DUPLICATE KEY UPDATE last_run_epoch=VALUES(last_run_epoch),"
                        . "last_status='ERROR',last_error=VALUES(last_error)", [$vaId,$now,$reason]);
                    $out['details'][] = ['account_id' => (int)$m['account_id'], 'va_id' => $vaId, 'error' => $reason];
                }
            }
            return $out;
        } finally {
            $this->db->fetchOne("SELECT RELEASE_LOCK('JLK_RZP_SC_RECONCILE_V1') AS released");
        }
    }
}
