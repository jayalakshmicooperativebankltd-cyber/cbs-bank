<?php
declare(strict_types=1);

namespace Jayalakshmi\Domain;

use Jayalakshmi\Core\Database;

/**
 * Read-only customer view of Razorpay Virtual Account ("Smart Collect") payments.
 *
 * Shows the customer their own collection accounts (VA id + account number) and every
 * payment outcome recorded against them, translated into plain, friendly language.
 *
 * Authority: this class NEVER writes. It only reads what the verified posting pipeline
 * (QrService::ingestVerified via HMAC webhook / authenticated reconcile) already decided.
 * Ownership: every row is filtered by the logged-in customer's own customer_id, so one
 * customer can never see another member's payment. Unmatched payments that belong to no
 * customer stay invisible here (staff-only suspense), by design.
 *
 * Tolerant of a partial install: if a changes10 table is missing it is skipped, not fatal.
 */
final class CustomerVaPaymentStatus
{
    private const MAX_ROWS = 60;

    public function __construct(private ?Database $db = null) {}

    /** @return array{virtual_accounts:list<array<string,mixed>>,payments:list<array<string,mixed>>,note:string} */
    public function forCustomer(array $u): array
    {
        $cid = (int) ($u['customer_id'] ?? 0);
        if ($cid <= 0) return ['virtual_accounts' => [], 'payments' => [], 'note' => ''];

        $vas = $this->virtualAccounts($cid);
        $payments = $this->payments($cid, array_column($vas, 'va_id'));

        return [
            'virtual_accounts' => $vas,
            'payments' => $payments,
            'note' => 'Money is credited only after the bank/Razorpay confirms the payment. Nothing here is a manual entry.',
        ];
    }

    /** Collection accounts issued to this customer (savings/current VAs + loan/RD/FD VAs). */
    private function virtualAccounts(int $cid): array
    {
        $out = [];
        foreach ($this->rows(
            "SELECT rzp_va_id, va_account_number, ifsc, status, account_type AS kind, account_no AS target_ref
               FROM razorpay_virtual_accounts WHERE customer_id=? ORDER BY id DESC", [$cid]
        ) as $r) $out[] = $this->va($r);

        // changes10 (multi-product) table: absent on an older install -> skipped.
        foreach ($this->rows(
            "SELECT rzp_va_id, va_account_number, ifsc, status, COALESCE(product_kind,target_type) AS kind, target_ref
               FROM razorpay_product_virtual_accounts WHERE customer_id=? ORDER BY id DESC", [$cid]
        ) as $r) $out[] = $this->va($r);

        return $out;
    }

    private function va(array $r): array
    {
        $num = (string) ($r['va_account_number'] ?? '');
        return [
            'va_id' => (string) ($r['rzp_va_id'] ?? ''),
            'account_number' => $num,
            'account_number_masked' => $this->mask($num),
            'ifsc' => (string) ($r['ifsc'] ?? ''),
            'kind' => (string) ($r['kind'] ?? ''),
            'target_ref' => (string) ($r['target_ref'] ?? ''),
            'status' => (string) ($r['status'] ?? ''),
            'ready' => ((string) ($r['status'] ?? '')) === 'ACTIVE',
            'message' => ((string) ($r['status'] ?? '')) === 'ACTIVE'
                ? 'Ready to receive payments. Pay to this account number and IFSC from any UPI or bank app.'
                : 'Not ready yet. The bank is still opening this collection account. Please use another payment option for now.',
        ];
    }

    /** Payment outcomes for this customer: credit events + parked refunds/reviews on their VAs. */
    private function payments(int $cid, array $vaIds): array
    {
        $rows = [];
        $profiles = $this->rows(
            'SELECT id, target_type, bank_virtual_account_number FROM qr_profiles WHERE customer_id=?', [$cid]
        );
        if ($profiles) {
            $ids = array_map(static fn(array $p): int => (int) $p['id'], $profiles);
            $byId = [];
            foreach ($profiles as $p) $byId[(int) $p['id']] = $p;
            $in = implode(',', array_fill(0, count($ids), '?'));
            foreach ($this->rows(
                "SELECT id, qr_profile_id, utr_rrn, amount_paise, external_status, posting_status,
                        posting_reference, exception_reason, created_at, posted_at
                   FROM qr_credit_events WHERE qr_profile_id IN ($in)
                  ORDER BY id DESC LIMIT " . self::MAX_ROWS, $ids
            ) as $e) {
                $p = $byId[(int) $e['qr_profile_id']] ?? [];
                $m = self::describe((string) $e['posting_status'], (string) ($e['exception_reason'] ?? ''));
                $rows[] = [
                    'at' => (string) ($e['posted_at'] ?: $e['created_at']),
                    'amount' => $this->rupees((int) $e['amount_paise']),
                    'utr' => (string) ($e['utr_rrn'] ?? ''),
                    'paid_into' => $this->mask((string) ($p['bank_virtual_account_number'] ?? '')),
                    'product' => (string) ($p['target_type'] ?? ''),
                    'reference' => (string) ($e['posting_reference'] ?? ''),
                    'state' => $m[0], 'title' => $m[1], 'message' => $m[2],
                ];
            }
        }

        $vaIds = array_values(array_unique(array_filter($vaIds, static fn($v): bool => is_string($v) && $v !== '')));
        if ($vaIds) {
            $in = implode(',', array_fill(0, count($vaIds), '?'));
            foreach ($this->rows(
                "SELECT amount_paise, kind, status, rzp_va_id, created_at
                   FROM razorpay_va_exceptions WHERE rzp_va_id IN ($in)
                  ORDER BY id DESC LIMIT " . self::MAX_ROWS, $vaIds
            ) as $x) {
                $m = self::describeException((string) $x['kind'], (string) $x['status']);
                $rows[] = [
                    'at' => (string) $x['created_at'],
                    'amount' => $x['amount_paise'] === null ? null : $this->rupees((int) $x['amount_paise']),
                    'utr' => '', 'paid_into' => $this->mask(''), 'product' => '', 'reference' => '',
                    'state' => $m[0], 'title' => $m[1], 'message' => $m[2],
                ];
            }
        }

        usort($rows, static fn(array $a, array $b): int => strcmp((string) $b['at'], (string) $a['at']));
        return array_slice($rows, 0, self::MAX_ROWS);
    }

    /**
     * Posting status -> customer-facing wording. Internal codes are never shown raw.
     * @return array{0:string,1:string,2:string}
     */
    public static function describe(string $postingStatus, string $reason): array
    {
        $reason = strtoupper($reason);
        if ($postingStatus === 'POSTED') {
            return ['PAID', 'Payment received',
                'Credited to your account. Your balance and receipt are updated.'];
        }
        if ($postingStatus === 'PENDING_VERIFICATION' || $reason === 'BANK_STATUS_NOT_FINAL') {
            return ['PENDING', 'Payment in progress',
                'The bank has not confirmed this payment yet. It usually finishes within a few minutes. No action needed.'];
        }
        if ($postingStatus === 'RECEIVED') {
            return ['PENDING', 'Payment received, being credited',
                'We have the payment and it is being credited now. Please refresh in a minute.'];
        }
        if ($postingStatus === 'SUSPENSE') {
            if ($reason === 'QR_NOT_ACTIVE') {
                return ['ATTENTION', 'Paid to a closed collection account',
                    'Your money is safe and held by the society, but this collection account is no longer active, so it was not credited automatically. Our staff will contact you within 1 working day.'];
            }
            return ['ATTENTION', 'Payment held for checking',
                'Your money is safe and held by the society. It could not be credited automatically, so our staff are checking it and will contact you within 1 working day.'];
        }
        if ($postingStatus === 'EXCEPTION') {
            if ($reason === 'INVALID_AMOUNT') {
                return ['FAILED', 'Payment not completed',
                    'This payment did not go through and no amount was credited. Please try again.'];
            }
            if ($reason === 'UNKNOWN_QR') {
                return ['ATTENTION', 'Payment could not be matched',
                    'The payment reached the bank but we could not match it to your account automatically. Our staff are checking it and will contact you within 1 working day.'];
            }
            return ['ATTENTION', 'Payment needs checking',
                'The bank confirmed this payment but we could not credit it automatically. Our staff are checking it and will contact you within 1 working day.'];
        }
        if ($postingStatus === 'DUPLICATE') {
            return ['PAID', 'Already credited',
                'This payment was already credited earlier. You have not been charged twice.'];
        }
        return ['PENDING', 'Payment being processed',
            'We are still processing this payment. Please check again shortly.'];
    }

    /** @return array{0:string,1:string,2:string} */
    public static function describeException(string $kind, string $status): array
    {
        if (strtoupper($kind) === 'REFUND') {
            return ['REFUND', $status === 'CLOSED' ? 'Refund completed' : 'Refund in progress',
                $status === 'CLOSED'
                    ? 'This payment was refunded and the adjustment has been completed by our staff.'
                    : 'This payment is being refunded to the bank account you paid from. Banks usually take 5 to 7 working days.'];
        }
        return ['ATTENTION', 'Payment under review',
            $status === 'CLOSED'
                ? 'This payment was reviewed and settled by our staff.'
                : 'This payment needs a manual check before it can be credited. Your money is safe and our staff will contact you within 1 working day.'];
    }

    private function mask(string $accountNumber): string
    {
        $a = preg_replace('/\s+/', '', $accountNumber) ?? '';
        if ($a === '') return '';
        return strlen($a) <= 4 ? $a : str_repeat('x', max(2, strlen($a) - 4)) . substr($a, -4);
    }

    private function rupees(int $paise): string
    {
        return number_format($paise / 100, 2, '.', '');
    }

    /** Query that tolerates a table the current install does not have yet. */
    private function rows(string $sql, array $params): array
    {
        if ($this->db === null) return [];
        try { return $this->db->fetchAll($sql, $params); }
        catch (\Throwable $e) { return []; }
    }
}
