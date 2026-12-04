<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;

use Jayalakshmi\Core\{Database,HttpException};

/**
 * Smart Collect V2: provisions Razorpay bank-account Virtual Accounts for every eligible CBS collection target and
 * keeps the provider-issued VA id -> CBS target mapping. It NEVER posts money: posting stays in QrService.
 *
 * Target types
 *   ACCOUNT          Savings / Current  -> existing razorpay_virtual_accounts (via RazorpayVirtualAccountService)
 *   LOAN             Individual loan (incl. Daily Finance loans; group-member loans use the GROUP VA instead)
 *   GROUP            Group collection pool (credits the existing group pool; no automatic member split)
 *   PRODUCT_DEPOSIT  RD / FD ledger
 *
 * Provisioning is always non-blocking for CBS: failures are queued with back-off, never thrown into account opening.
 */
final class RazorpayVaProvisioner {
    public const TYPES = ['ACCOUNT', 'LOAN', 'GROUP', 'PRODUCT_DEPOSIT'];
    private const BACKOFF_MINUTES = [5, 15, 60, 240, 720]; // then every 24h
    private const MAX_ATTEMPTS = 8;

    /** TESTS ONLY: lets the staging integration test route QrService's post-commit hook to an in-memory provider. Never set in production code. */
    public static ?RazorpayLinkApi $testApi = null;

    private RazorpayLinkApi $api;
    public function __construct(private Database $db, ?RazorpayLinkApi $api = null) {
        $this->api = $api ?? self::$testApi ?? new RazorpayLinkApi();
    }

    /** Pure: provider payload for non-account targets. Provider notes are informational only; CBS never trusts them. */
    public static function buildPayload(string $type, array $target, bool $withVpa = false): array {
        return [
            'receivers'   => ['types' => SmartCollectReceivers::receiverTypes($withVpa)],
            'description' => 'CBS ' . $type . ' ' . (string) $target['target_ref'],
            'notes'       => [
                'cbs_target_type' => $type,
                'cbs_target_id'   => (string) (int) $target['target_id'],
                'cbs_ref'         => (string) $target['target_ref'],
                'branch_id'       => (string) (int) $target['branch_id'],
            ],
        ];
    }

    /** Pure: seconds-free backoff schedule (minutes) for the Nth failed attempt (1-based). */
    public static function backoffMinutes(int $attempt): int {
        return self::BACKOFF_MINUTES[$attempt - 1] ?? 1440;
    }

    /** Eligibility + identity of a target. Throws HttpException(409/404) when it cannot receive a VA. */
    public function target(string $type, int $id): array {
        if (!in_array($type, self::TYPES, true) || $id <= 0) {
            throw new HttpException(400, 'Invalid Smart Collect target');
        }
        if ($type === 'ACCOUNT') {
            $a = $this->db->fetchOne('SELECT id,account_no,account_type,status,customer_id,branch_id FROM accounts WHERE id=?', [$id]);
            if (!$a) throw new HttpException(404, 'Account not found');
            if (strtoupper((string) $a['status']) !== 'ACTIVE' ||
                !in_array(strtoupper((string) $a['account_type']), ['SAVING', 'SAVINGS', 'CURRENT', 'CD'], true)) {
                throw new HttpException(409, 'Active Savings or Current account required');
            }
            return ['target_type' => 'ACCOUNT', 'target_id' => $id, 'customer_id' => (int) $a['customer_id'],
                'branch_id' => (int) $a['branch_id'], 'target_ref' => (string) $a['account_no'], 'product_kind' => strtoupper((string) $a['account_type'])];
        }
        if ($type === 'LOAN') {
            $l = $this->db->fetchOne('SELECT l.id,l.loan_account_no,l.customer_id,l.branch_id,l.status,l.group_id,p.product_type FROM loans l LEFT JOIN loan_products p ON p.id=l.product_id WHERE l.id=?', [$id]);
            if (!$l) throw new HttpException(404, 'Loan not found');
            if (!in_array((string) $l['status'], ['ACTIVE', 'OVERDUE'], true)) throw new HttpException(409, 'Active or overdue loan required');
            if (!empty($l['group_id'])) throw new HttpException(409, 'Group member loans collect through the Group virtual account');
            $kind = strtoupper((string) ($l['product_type'] ?? 'LOAN')) ?: 'LOAN';
            return ['target_type' => 'LOAN', 'target_id' => $id, 'customer_id' => (int) $l['customer_id'],
                'branch_id' => (int) $l['branch_id'], 'target_ref' => (string) $l['loan_account_no'], 'product_kind' => $kind];
        }
        if ($type === 'GROUP') {
            $g = $this->db->fetchOne('SELECT id,group_code,branch_id,status FROM loan_groups WHERE id=?', [$id]);
            if (!$g) throw new HttpException(404, 'Loan group not found');
            if (in_array(strtoupper((string) $g['status']), ['CLOSED', 'INACTIVE', 'CANCELLED'], true)) throw new HttpException(409, 'Loan group inactive');
            $n = $this->db->fetchOne("SELECT COUNT(*) n FROM loans WHERE group_id=? AND status IN ('ACTIVE','OVERDUE')", [$id]);
            if ((int) ($n['n'] ?? 0) < 1) throw new HttpException(409, 'Group has no active loan to collect against');
            return ['target_type' => 'GROUP', 'target_id' => $id, 'customer_id' => null,
                'branch_id' => (int) $g['branch_id'], 'target_ref' => (string) $g['group_code'], 'product_kind' => 'GROUP'];
        }
        $s = $this->db->fetchOne("SELECT id,subaccount_no,product_kind,customer_id,branch_id,status,maturity_date FROM product_subaccounts WHERE id=? AND product_kind IN ('RD','FD')", [$id]);
        if (!$s) throw new HttpException(404, 'RD/FD ledger not found');
        if (!in_array((string) $s['status'], ['PENDING', 'ACTIVE'], true) || ($s['maturity_date'] !== null && (string) $s['maturity_date'] < gmdate('Y-m-d'))) {
            throw new HttpException(409, 'Deposit is not open for funding');
        }
        return ['target_type' => 'PRODUCT_DEPOSIT', 'target_id' => $id, 'customer_id' => (int) $s['customer_id'],
            'branch_id' => (int) $s['branch_id'], 'target_ref' => (string) $s['subaccount_no'], 'product_kind' => strtoupper((string) $s['product_kind'])];
    }

    /** Existing mapping (any status) or null. */
    public function mapping(string $type, int $id): ?array {
        if ($type === 'ACCOUNT') {
            return $this->db->fetchOne('SELECT * FROM razorpay_virtual_accounts WHERE account_id=?', [$id]) ?: null;
        }
        return $this->db->fetchOne('SELECT * FROM razorpay_product_virtual_accounts WHERE target_type=? AND target_id=?', [$type, $id]) ?: null;
    }

    /**
     * Idempotent provisioning. Returns the public mapping view. Throws on provider failure (callers that must not
     * fail use autoProvision()). A second call never creates a second VA for the same target.
     */
    public function provision(string $type, int $id, ?array $user = null): array {
        $t = $this->target($type, $id);
        $actor = $user ?? ['role' => 'SUPER_ADMIN', 'id' => null];
        if ($type === 'ACCOUNT') {
            $v = (new RazorpayVirtualAccountService($this->db, $this->api))->createForAccount($id, $actor);
            return $v + ['target_type' => 'ACCOUNT', 'target_id' => $id];
        }
        $existing = $this->mapping($type, $id);
        if ($existing && $existing['status'] === 'ACTIVE') return self::publicView($existing);
        if ($existing && $existing['status'] === 'CREATING') {
            throw new HttpException(409, 'Virtual account creation already in progress or needs manual review');
        }
        // Reserve first (UNIQUE target) so concurrent callers cannot create two provider VAs.
        if ($existing) {
            $claimed = $this->db->execute("UPDATE razorpay_product_virtual_accounts SET status='CREATING',error_code=NULL WHERE id=? AND status='FAILED'", [(int) $existing['id']]);
            if ($claimed !== 1) throw new HttpException(409, 'Virtual account creation already in progress');
            $rowId = (int) $existing['id'];
        } else {
            try {
                $rowId = $this->db->insert(
                    "INSERT INTO razorpay_product_virtual_accounts(target_type,target_id,customer_id,branch_id,target_ref,product_kind,status,created_by,created_at) VALUES(?,?,?,?,?,?,'CREATING',?,NOW())",
                    [$type, $id, $t['customer_id'], $t['branch_id'], $t['target_ref'], $t['product_kind'], ($actor['id'] ?? null) ? (int) $actor['id'] : null]
                );
            } catch (\Throwable) {
                throw new HttpException(409, 'Virtual account creation already in progress');
            }
        }
        try {
            $parsed = RazorpayVirtualAccountService::parseProviderResponse($this->api->createVirtualAccount(self::buildPayload($type, $t, RazorpaySettings::bool('RAZORPAY_VA_VPA_ENABLED', false))));
        } catch (\Throwable $e) {
            $this->db->execute("UPDATE razorpay_product_virtual_accounts SET status='FAILED',error_code=? WHERE id=?", [substr($e->getMessage(), 0, 200), $rowId]);
            throw $e instanceof HttpException ? $e : new HttpException(502, 'Provider virtual account call failed');
        }
        $this->db->execute("UPDATE razorpay_product_virtual_accounts SET status='ACTIVE',rzp_va_id=?,va_account_number=?,ifsc=?,error_code=NULL WHERE id=?",
            [$parsed['rzp_va_id'], $parsed['va_account_number'], $parsed['ifsc'], $rowId]);
        if ($parsed['vpa_address'] !== null) $this->db->execute('UPDATE razorpay_product_virtual_accounts SET vpa_address=? WHERE id=?', [$parsed['vpa_address'], $rowId]);
        (new AuditService($this->db))->add($actor['id'] ?? null, 'RAZORPAY_PRODUCT_VA_CREATED', $type, $id, ['rzp_va_id' => $parsed['rzp_va_id'], 'ref' => $t['target_ref']]);
        return self::publicView($this->db->fetchOne('SELECT * FROM razorpay_product_virtual_accounts WHERE id=?', [$rowId]));
    }

    /**
     * Called right after a CBS record is committed. NEVER throws and never blocks the caller:
     * - disabled flags            -> returns silently
     * - already mapped            -> returns silently
     * - provider/other failure    -> queued for retry with back-off
     */
    public function autoProvision(string $type, int $id): void {
        try {
            if (!RazorpaySettings::bool('RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED', false) ||
                !RazorpaySettings::bool('RAZORPAY_VA_AUTO_PROVISION', false)) return;
            $m = $this->mapping($type, $id);
            if ($m && $m['status'] === 'ACTIVE') return;
            try { $this->target($type, $id); } catch (HttpException) { return; } // not eligible (yet): the periodic scan picks it up later
            $this->enqueue($type, $id);
            $this->attempt($type, $id);
        } catch (\Throwable $e) {
            error_log('RZP_VA_AUTO_PROVISION ' . $type . '#' . $id . ': ' . $e->getMessage());
        }
    }

    /** Insert-or-keep a queue row (PENDING). */
    public function enqueue(string $type, int $id): void {
        $this->db->execute("INSERT INTO razorpay_va_provision_queue(target_type,target_id,status,next_attempt_at) VALUES(?,?, 'PENDING',NOW()) ON DUPLICATE KEY UPDATE target_id=target_id", [$type, $id]);
    }

    /** One attempt for a queued target; records success / back-off. Never throws. */
    private function attempt(string $type, int $id): string {
        $q = $this->db->fetchOne('SELECT * FROM razorpay_va_provision_queue WHERE target_type=? AND target_id=?', [$type, $id]);
        if (!$q || in_array($q['status'], ['DONE', 'SKIPPED'], true)) return (string) ($q['status'] ?? 'NONE');
        try {
            $this->provision($type, $id, null);
            $this->db->execute("UPDATE razorpay_va_provision_queue SET status='DONE',last_error=NULL,attempts=attempts+1 WHERE id=?", [(int) $q['id']]);
            return 'DONE';
        } catch (HttpException $e) {
            // 404 / 409 for ineligible (closed loan, matured FD...) is permanent: skip instead of retrying forever.
            if (in_array($e->status, [400, 404], true) || ($e->status === 409 && !str_contains($e->getMessage(), 'in progress'))) {
                $this->db->execute("UPDATE razorpay_va_provision_queue SET status='SKIPPED',last_error=?,attempts=attempts+1 WHERE id=?", [substr($e->getMessage(), 0, 200), (int) $q['id']]);
                return 'SKIPPED';
            }
            return $this->fail($q, $e->getMessage());
        } catch (\Throwable $e) {
            return $this->fail($q, $e->getMessage());
        }
    }

    private function fail(array $q, string $msg): string {
        $n = (int) $q['attempts'] + 1;
        $status = $n >= self::MAX_ATTEMPTS ? 'FAILED' : 'PENDING';
        $this->db->execute('UPDATE razorpay_va_provision_queue SET status=?,attempts=?,last_error=?,next_attempt_at=DATE_ADD(NOW(),INTERVAL ? MINUTE) WHERE id=?',
            [$status, $n, substr($msg, 0, 200), self::backoffMinutes($n), (int) $q['id']]);
        return $status;
    }

    /**
     * Detect eligible targets that have no ACTIVE mapping and queue them (idempotent). This is the safety net for
     * flows that have no post-commit hook (RD/FD) and for accounts opened while Smart Collect was off.
     */
    public function scanMissing(int $limit = 200): int {
        $limit = max(1, min(1000, $limit));
        $queued = 0;
        $sets = [
            'ACCOUNT' => "SELECT a.id FROM accounts a WHERE a.status='ACTIVE' AND UPPER(a.account_type) IN ('SAVING','SAVINGS','CURRENT','CD') AND NOT EXISTS (SELECT 1 FROM razorpay_virtual_accounts r WHERE r.account_id=a.id AND r.status='ACTIVE') ORDER BY a.id LIMIT $limit",
            'LOAN' => "SELECT l.id FROM loans l WHERE l.status IN ('ACTIVE','OVERDUE') AND l.group_id IS NULL AND NOT EXISTS (SELECT 1 FROM razorpay_product_virtual_accounts r WHERE r.target_type='LOAN' AND r.target_id=l.id AND r.status='ACTIVE') ORDER BY l.id LIMIT $limit",
            'GROUP' => "SELECT g.id FROM loan_groups g WHERE UPPER(g.status) NOT IN ('CLOSED','INACTIVE','CANCELLED') AND EXISTS (SELECT 1 FROM loans l WHERE l.group_id=g.id AND l.status IN ('ACTIVE','OVERDUE')) AND NOT EXISTS (SELECT 1 FROM razorpay_product_virtual_accounts r WHERE r.target_type='GROUP' AND r.target_id=g.id AND r.status='ACTIVE') ORDER BY g.id LIMIT $limit",
            'PRODUCT_DEPOSIT' => "SELECT s.id FROM product_subaccounts s WHERE s.product_kind IN ('RD','FD') AND s.status IN ('PENDING','ACTIVE') AND (s.maturity_date IS NULL OR s.maturity_date>=CURDATE()) AND NOT EXISTS (SELECT 1 FROM razorpay_product_virtual_accounts r WHERE r.target_type='PRODUCT_DEPOSIT' AND r.target_id=s.id AND r.status='ACTIVE') ORDER BY s.id LIMIT $limit",
        ];
        foreach ($sets as $type => $sql) {
            foreach ($this->db->fetchAll($sql) as $row) {
                // A SKIPPED row means "was ineligible at the time"; the scan query only returns targets that are eligible now.
                // MySQL evaluates the SET list left to right, so `status` is assigned last.
                $n = $this->db->execute("INSERT INTO razorpay_va_provision_queue(target_type,target_id,status,next_attempt_at) VALUES(?,?, 'PENDING',NOW()) ON DUPLICATE KEY UPDATE attempts=IF(status='SKIPPED',0,attempts),next_attempt_at=IF(status='SKIPPED',NOW(),next_attempt_at),status=IF(status='SKIPPED','PENDING',status)", [$type, (int) $row['id']]);
                if ($n > 0) $queued++;
            }
        }
        return $queued;
    }

    /** Work the retry queue (cron). Bounded by $limit provider calls per run; advisory lock prevents overlap. */
    public function runQueue(int $limit = 25): array {
        $limit = max(1, min(200, $limit));
        if (!RazorpaySettings::bool('RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED', false)) {
            throw new HttpException(503, 'Smart Collect is disabled in Super Admin');
        }
        $lock = $this->db->fetchOne("SELECT GET_LOCK('JLK_RZP_VA_PROVISION_V2',0) AS locked");
        if ((int) ($lock['locked'] ?? 0) !== 1) throw new \RuntimeException('Provisioning job is already running');
        try {
            $rows = $this->db->fetchAll("SELECT target_type,target_id FROM razorpay_va_provision_queue WHERE status='PENDING' AND next_attempt_at<=NOW() ORDER BY next_attempt_at,id LIMIT $limit");
            $out = ['tried' => 0, 'done' => 0, 'skipped' => 0, 'pending' => 0, 'failed' => 0];
            foreach ($rows as $r) {
                $out['tried']++;
                $res = $this->attempt((string) $r['target_type'], (int) $r['target_id']);
                $key = ['DONE' => 'done', 'SKIPPED' => 'skipped', 'PENDING' => 'pending', 'FAILED' => 'failed'][$res] ?? 'pending';
                $out[$key]++;
                usleep(250000); // be gentle with the provider rate limit
            }
            return $out;
        } finally {
            $this->db->fetchOne("SELECT RELEASE_LOCK('JLK_RZP_VA_PROVISION_V2') AS released");
        }
    }

    /** Super Admin overview: mappings across all products, queue state, last reconciliation. No secrets. */
    public function overview(int $limit = 500): array {
        $limit = max(1, min(2000, $limit));
        $acct = $this->db->fetchAll("SELECT 'ACCOUNT' target_type,r.account_id target_id,r.account_no target_ref,r.account_type product_kind,r.branch_id,r.va_account_number,r.ifsc,r.status,r.error_code,s.last_success_epoch,s.last_status FROM razorpay_virtual_accounts r LEFT JOIN razorpay_sc_reconcile_state s ON s.rzp_va_id=r.rzp_va_id ORDER BY r.id DESC LIMIT $limit");
        $prod = $this->db->fetchAll("SELECT r.target_type,r.target_id,r.target_ref,r.product_kind,r.branch_id,r.va_account_number,r.ifsc,r.status,r.error_code,s.last_success_epoch,s.last_status FROM razorpay_product_virtual_accounts r LEFT JOIN razorpay_sc_reconcile_state s ON s.rzp_va_id=r.rzp_va_id ORDER BY r.id DESC LIMIT $limit");
        $queue = $this->db->fetchAll("SELECT target_type,target_id,status,attempts,next_attempt_at,last_error FROM razorpay_va_provision_queue WHERE status IN ('PENDING','FAILED') ORDER BY updated_at DESC LIMIT 200");
        return ['mappings' => array_merge($prod, $acct), 'queue' => $queue,
            'counts' => ['mappings' => count($acct) + count($prod), 'queue_open' => count($queue)]];
    }

    private static function publicView(array $row): array {
        return [
            'target_type' => (string) $row['target_type'], 'target_id' => (int) $row['target_id'],
            'target_ref' => (string) $row['target_ref'], 'product_kind' => $row['product_kind'],
            'status' => (string) $row['status'], 'va_account_number' => $row['va_account_number'],
            'ifsc' => $row['ifsc'], 'provider_va_id' => $row['rzp_va_id'],
        ];
    }
}
