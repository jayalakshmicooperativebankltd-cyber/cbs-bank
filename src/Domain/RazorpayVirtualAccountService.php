<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\{Database,HttpException};

/**
 * Razorpay Smart Collect virtual accounts: one VA per CBS Savings/Current account.
 *
 * Creation is server-side only (Super Admin). Matching is done by QrService::postCredit()
 * from the verified webhook's virtual account ID, so posting authority stays in one place.
 * A VA that is not in razorpay_virtual_accounts with status ACTIVE credits nothing.
 */
final class RazorpayVirtualAccountService {
    private const ACCOUNT_TYPES = ['SAVING', 'SAVINGS', 'CURRENT', 'CD'];

    private RazorpayLinkApi $api;
    public function __construct(private Database $db, ?RazorpayLinkApi $api = null) {
        $this->api = $api ?? new RazorpayLinkApi();
    }

    /** Provider payload sent to POST /v1/virtual_accounts. Pure function: no I/O. */
    public static function buildPayload(array $account, int $branchId, bool $withVpa = false): array {
        $accountNo = (string) $account['account_no'];
        return [
            'receivers'   => ['types' => SmartCollectReceivers::receiverTypes($withVpa)],
            'description' => 'CBS ' . $accountNo,
            'notes'       => [
                'cbs_account_no' => $accountNo,
                'cbs_account_id' => (string) (int) $account['id'],
                'branch_id'      => (string) $branchId,
            ],
        ];
    }

    /**
     * Validate the provider response and return the fields CBS stores.
     * Throws if the response is not a usable active bank-account virtual account.
     */
    public static function parseProviderResponse(array $resp): array {
        $id = trim((string) ($resp['id'] ?? ''));
        if (!preg_match('/^va_[A-Za-z0-9]{8,70}$/D', $id)) {
            throw new HttpException(502, 'Provider virtual account ID missing');
        }
        $rc = SmartCollectReceivers::fromVa($resp);
        $receiver = ['account_number' => $rc['account_numbers'][0] ?? '', 'ifsc' => $rc['ifsc'] ?? ''];
        $number = trim((string) ($receiver['account_number'] ?? ''));
        if (!preg_match('/^[0-9]{6,40}$/D', $number)) {
            throw new HttpException(502, 'Provider virtual account number missing');
        }
        $ifsc = strtoupper(trim((string) ($receiver['ifsc'] ?? '')));
        return ['rzp_va_id' => $id, 'va_account_number' => $number, 'ifsc' => $ifsc !== '' ? $ifsc : null, 'vpa_address' => $rc['vpa']];
    }

    /** Create (or return the existing) virtual account for a CBS Savings/Current account. Super Admin only. */
    public function createForAccount(int $accountId, array $user): array {
        if (($user['role'] ?? '') !== 'SUPER_ADMIN') {
            throw new HttpException(403, 'Super Admin only');
        }
        $a = $this->db->fetchOne(
            'SELECT id,account_no,account_type,status,customer_id,branch_id FROM accounts WHERE id=?',
            [$accountId]
        );
        if (!$a) {
            throw new HttpException(404, 'Account not found');
        }
        if (strtoupper((string) $a['status']) !== 'ACTIVE' || !in_array(strtoupper((string) $a['account_type']), self::ACCOUNT_TYPES, true)) {
            throw new HttpException(409, 'Active Savings or Current account required');
        }

        $existing = $this->mappingForAccount($accountId);
        if ($existing && $existing['status'] === 'ACTIVE') {
            return self::publicView($existing);
        }
        if ($existing && $existing['status'] === 'CREATING') {
            // Another request is creating it, or a previous attempt died mid-call. Do not create a second VA.
            throw new HttpException(409, 'Virtual account creation already in progress for this account');
        }

        // Reserve the row first (UNIQUE account_id) so two concurrent clicks cannot create two VAs.
        if ($existing) {
            $this->db->execute("UPDATE razorpay_virtual_accounts SET status='CREATING',error_code=NULL WHERE id=? AND status<>'ACTIVE'", [(int) $existing['id']]);
            $rowId = (int) $existing['id'];
        } else {
            try {
                $rowId = $this->db->insert(
                    "INSERT INTO razorpay_virtual_accounts(account_id,customer_id,branch_id,account_no,account_type,status,created_by,created_at) VALUES(?,?,?,?,?,'CREATING',?,NOW())",
                    [$accountId, (int) $a['customer_id'], (int) $a['branch_id'], (string) $a['account_no'], strtoupper((string) $a['account_type']), (int) ($user['id'] ?? 0) ?: null]
                );
            } catch (\Throwable $e) {
                throw new HttpException(409, 'Virtual account creation already in progress for this account');
            }
        }

        try {
            $resp = $this->api->createVirtualAccount(self::buildPayload($a, (int) $a['branch_id'], RazorpaySettings::bool('RAZORPAY_VA_VPA_ENABLED', false)));
            $parsed = self::parseProviderResponse($resp);
        } catch (HttpException $e) {
            // Provider call failed: release the reservation so an operator can retry.
            $this->db->execute("UPDATE razorpay_virtual_accounts SET status='FAILED',error_code=? WHERE id=?", [substr($e->getMessage(), 0, 200), $rowId]);
            throw $e;
        }

        $this->db->execute(
            "UPDATE razorpay_virtual_accounts SET status='ACTIVE',rzp_va_id=?,va_account_number=?,ifsc=?,error_code=NULL WHERE id=?",
            [$parsed['rzp_va_id'], $parsed['va_account_number'], $parsed['ifsc'], $rowId]
        );
        // Needs database/smart_collect_vpa_v1.sql; only written when the provider returned a VPA (flag on).
        if ($parsed['vpa_address'] !== null) $this->db->execute('UPDATE razorpay_virtual_accounts SET vpa_address=? WHERE id=?', [$parsed['vpa_address'], $rowId]);
        return self::publicView($this->db->fetchOne('SELECT * FROM razorpay_virtual_accounts WHERE id=?', [$rowId]));
    }

    /** Super Admin view of a CBS account's virtual account (null if never created). */
    public function detailForAccount(int $accountId, array $user): ?array {
        if (($user['role'] ?? '') !== 'SUPER_ADMIN') {
            throw new HttpException(403, 'Super Admin only');
        }
        $row = $this->mappingForAccount($accountId);
        return $row ? self::publicView($row) : null;
    }

    /**
     * Matching: resolve a verified webhook's Razorpay VA ID to an ACTIVE mapping.
     * Returns null for unknown or non-active VAs; QrService turns null into EXCEPTION.
     */
    public function resolveVerified(string $rzpVaId, string $vaAccountNumber = ''): ?array {
        if ($rzpVaId === '') {
            return null;
        }
        $row = $this->db->fetchOne(
            "SELECT * FROM razorpay_virtual_accounts WHERE rzp_va_id=? AND status='ACTIVE' LIMIT 1",
            [$rzpVaId]
        );
        if (!$row) {
            return null;
        }
        // If the webhook also carries the receiver account number, it must match what we issued.
        if ($vaAccountNumber !== '' && (string) $row['va_account_number'] !== $vaAccountNumber) {
            return null;
        }
        return $row;
    }

    /** Owner-only data for the shop poster. vpa is null until Smart Collect issues one (poster then shows "activation pending"). */
    public function posterInfo(int $accountId, array $user): array {
        if (($user['role'] ?? '') !== 'CUSTOMER') throw new HttpException(403, 'Customer login required');
        $a = $this->db->fetchOne("SELECT a.account_no,c.name FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE a.id=? AND a.customer_id=? AND a.status='ACTIVE' AND UPPER(a.account_type) IN ('SAVING','SAVINGS')", [$accountId, (int) ($user['customer_id'] ?? 0)]);
        if (!$a) throw new HttpException(404, 'Active Savings account not found');
        try { $v = $this->db->fetchOne("SELECT vpa_address FROM razorpay_virtual_accounts WHERE account_id=? AND status='ACTIVE'", [$accountId]); } catch (\Throwable) { $v = null; } // column missing before migration
        return ['name' => (string) $a['name'], 'account_masked' => 'XXXX' . substr((string) $a['account_no'], -4), 'vpa' => $v['vpa_address'] ?? null];
    }

    /** Printable VPA QR for the customer's OWN Savings/Current VA. Credit still happens only via verified webhook/reconcile. */
    public function vpaQrSvg(int $accountId, array $user): string {
        if (($user['role'] ?? '') !== 'CUSTOMER') throw new HttpException(403, 'Customer login required');
        $m = $this->db->fetchOne("SELECT r.vpa_address,c.name FROM razorpay_virtual_accounts r JOIN accounts a ON a.id=r.account_id JOIN customers c ON c.id=a.customer_id WHERE r.account_id=? AND a.customer_id=? AND r.status='ACTIVE'", [$accountId, (int) ($user['customer_id'] ?? 0)]);
        if (!$m || empty($m['vpa_address'])) throw new HttpException(404, 'UPI ID not issued for this account');
        return \Jayalakshmi\Core\QrSvg::svg(SmartCollectReceivers::vpaQrPayload((string) $m['vpa_address'], (string) $m['name']));
    }

    private function mappingForAccount(int $accountId): ?array {
        return $this->db->fetchOne('SELECT * FROM razorpay_virtual_accounts WHERE account_id=? LIMIT 1', [$accountId]) ?: null;
    }

    private static function publicView(array $row): array {
        return [
            'account_id'        => (int) $row['account_id'],
            'account_no'        => (string) $row['account_no'],
            'account_type'      => (string) $row['account_type'],
            'status'            => (string) $row['status'],
            'va_account_number' => $row['va_account_number'],
            'ifsc'              => $row['ifsc'],
            'provider_va_id'    => $row['rzp_va_id'],
        ];
    }
}
