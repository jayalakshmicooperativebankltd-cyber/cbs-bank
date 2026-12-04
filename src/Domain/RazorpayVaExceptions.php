<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;

use Jayalakshmi\Core\{Database,HttpException};

/**
 * Operator review queue for Smart Collect payments that must NOT be auto-posted or auto-reversed
 * (refunds, refunded/invalid captured payments). It never touches a balance or ledger.
 * Maker-checker: one user proposes a resolution, a DIFFERENT user approves/closes it.
 *
 * Status mapping to the operational statuses used by the CBS:
 *   OPEN      -> REQUIRES_REVIEW
 *   PROPOSED  -> REQUIRES_REVIEW (awaiting checker)
 *   CLOSED    -> reviewed and closed (refund recorded / handled outside this queue)
 */
final class RazorpayVaExceptions {
    private const ROLES = ['SUPER_ADMIN', 'CHECKER'];

    public function __construct(private Database $db) {}

    /** Idempotently record a review item. Returns true when a NEW row was created. */
    public function record(string $kind, string $externalRef, ?string $paymentId, ?string $vaId, ?int $amountPaise, string $detail): bool {
        if (!in_array($kind, ['REFUND', 'REQUIRES_REVIEW', 'UNKNOWN_LINK'], true) || $externalRef === '') {
            throw new \InvalidArgumentException('Invalid exception record');
        }
        $n = $this->db->execute(
            'INSERT IGNORE INTO razorpay_va_exceptions(kind,external_ref,provider_payment_id,rzp_va_id,amount_paise,detail,status) VALUES(?,?,?,?,?,?,\'OPEN\')',
            [$kind, substr($externalRef, 0, 80), $paymentId !== null ? substr($paymentId, 0, 80) : null, $vaId !== null ? substr($vaId, 0, 96) : null, $amountPaise, substr($detail, 0, 500)]
        );
        return $n === 1;
    }

    /** From a verified webhook refund entity (HMAC already proven by the caller). */
    public function recordRefundEntity(array $refund, array $payment): bool {
        $rid = trim((string) ($refund['id'] ?? ''));
        if (!preg_match('/^rfnd_[A-Za-z0-9]{8,70}$/D', $rid)) return false;
        $amount = isset($refund['amount']) && is_int($refund['amount']) ? $refund['amount'] : null;
        $pid = trim((string) ($refund['payment_id'] ?? $payment['id'] ?? ''));
        $va = trim((string) ($payment['virtual_account_id'] ?? ''));
        return $this->record('REFUND', $rid, $pid !== '' ? $pid : null, $va !== '' ? $va : null, $amount,
            'Provider refund event. The CBS credit (if any) is NOT reversed automatically; review and handle through the approved reversal process.');
    }

    private static function actor(array $user): int {
        if (!in_array($user['role'] ?? '', self::ROLES, true) || empty($user['id'])) {
            throw new HttpException(403, 'Super Admin or Checker required');
        }
        return (int) $user['id'];
    }

    public function list(array $user, ?string $status = null): array {
        self::actor($user);
        $sql = 'SELECT id,kind,external_ref,provider_payment_id,rzp_va_id,amount_paise,detail,status,proposed_by,proposal_note,proposed_at,approved_by,approved_at,created_at FROM razorpay_va_exceptions';
        $args = [];
        if ($status !== null && in_array($status, ['OPEN', 'PROPOSED', 'CLOSED'], true)) { $sql .= ' WHERE status=?'; $args[] = $status; }
        return $this->db->fetchAll($sql . ' ORDER BY id DESC LIMIT 500', $args);
    }

    /** Maker: describe how the item will be handled. OPEN -> PROPOSED. */
    public function propose(int $id, string $note, array $user): array {
        $uid = self::actor($user);
        $note = trim($note);
        if (strlen($note) < 8) throw new HttpException(400, 'A resolution note of at least 8 characters is required');
        $n = $this->db->execute("UPDATE razorpay_va_exceptions SET status='PROPOSED',proposed_by=?,proposal_note=?,proposed_at=NOW() WHERE id=? AND status='OPEN'", [$uid, substr($note, 0, 500), $id]);
        if ($n !== 1) throw new HttpException(409, 'Item is not open for a proposal');
        (new AuditService($this->db))->add($uid, 'RZP_VA_EXCEPTION_PROPOSE', 'RZP_VA_EXCEPTION', $id, ['note' => substr($note, 0, 200)]);
        return ['id' => $id, 'status' => 'PROPOSED'];
    }

    /** Checker: a DIFFERENT user closes it. PROPOSED -> CLOSED. */
    public function approve(int $id, array $user): array {
        $uid = self::actor($user);
        $row = $this->db->fetchOne('SELECT status,proposed_by FROM razorpay_va_exceptions WHERE id=?', [$id]);
        if (!$row) throw new HttpException(404, 'Exception not found');
        if ($row['status'] !== 'PROPOSED') throw new HttpException(409, 'Item is not awaiting approval');
        if ((int) $row['proposed_by'] === $uid) throw new HttpException(409, 'MAKER_CHECKER_VIOLATION');
        $n = $this->db->execute("UPDATE razorpay_va_exceptions SET status='CLOSED',approved_by=?,approved_at=NOW() WHERE id=? AND status='PROPOSED' AND proposed_by<>?", [$uid, $id, $uid]);
        if ($n !== 1) throw new HttpException(409, 'Item is not awaiting approval');
        (new AuditService($this->db))->add($uid, 'RZP_VA_EXCEPTION_APPROVE', 'RZP_VA_EXCEPTION', $id, []);
        return ['id' => $id, 'status' => 'CLOSED'];
    }
}
