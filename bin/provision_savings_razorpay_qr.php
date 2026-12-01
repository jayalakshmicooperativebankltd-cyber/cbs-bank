<?php
declare(strict_types=1);
/**
 * Create a Razorpay UPI QR for every ACTIVE Savings account that does not have one.
 *   php bin/provision_savings_razorpay_qr.php            # dry run (lists accounts)
 *   php bin/provision_savings_razorpay_qr.php --go       # create (use --limit=N to test small)
 * Safe to re-run: accounts that already have an ACTIVE Razorpay QR are skipped.
 */
use Jayalakshmi\Core\Database;
use Jayalakshmi\Domain\BranchSavingsQrService;

require dirname(__DIR__) . '/src/bootstrap.php';

$go = in_array('--go', $argv, true);
$limit = 0;
foreach ($argv as $a) { if (preg_match('/^--limit=(\d+)$/', $a, $m)) $limit = (int)$m[1]; }

$db = Database::fromEnv();
$rows = $db->fetchAll(
    "SELECT a.id,a.account_no FROM accounts a
     WHERE UPPER(a.account_type) IN ('SAVING','SAVINGS') AND a.status='ACTIVE'
       AND NOT EXISTS (SELECT 1 FROM qr_profiles q WHERE q.target_type='SAVINGS' AND q.target_id=a.id AND q.bank_code='RAZORPAY' AND q.status='ACTIVE')
     ORDER BY a.id"
);
if ($limit > 0) $rows = array_slice($rows, 0, $limit);
echo count($rows) . " savings account(s) need a Razorpay QR" . ($go ? '' : " (dry run; add --go to create)") . "\n";
if (!$go) { foreach ($rows as $r) echo "  {$r['account_no']}\n"; exit(0); }

$svc = new BranchSavingsQrService($db);
$admin = ['role' => 'SUPER_ADMIN', 'id' => null];
$ok = 0; $fail = 0;
foreach ($rows as $r) {
    try { $svc->provisionRazorpayQr((int)$r['id'], $admin); $ok++; echo "OK   {$r['account_no']}\n"; }
    catch (Throwable $e) { $fail++; echo "FAIL {$r['account_no']}: {$e->getMessage()}\n"; if ($fail >= 3 && $ok === 0) { echo "Stopping: first attempts all failed (is QR Codes enabled on Razorpay?).\n"; exit(1); } }
    usleep(300000);
}
echo "Done. created=$ok failed=$fail\n";
