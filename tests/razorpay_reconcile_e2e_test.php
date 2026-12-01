<?php
declare(strict_types=1);
// Smart Collect Fetch-Payments reconciliation, end to end on the STAGING database.
// The Razorpay API is replaced by an in-memory transport: no network, no live keys used.
require dirname(__DIR__) . '/src/bootstrap.php';

use Jayalakshmi\Core\{Database, Env};
use Jayalakshmi\Domain\{RazorpayLinkApi, RazorpaySmartCollectReconciler};

$failures = 0; $passes = 0;
$check = function (string $name, bool $ok, string $detail = '') use (&$failures, &$passes): void {
    if ($ok) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n"; }
};

$dbName = (string) Env::get('DB_NAME', '');
$dbHost = (string) Env::get('DB_HOST', '');
if (!str_contains($dbName, 'staging') || !in_array($dbHost, ['127.0.0.1', 'localhost'], true)) {
    echo "SKIP: refusing to run against DB_NAME=$dbName DB_HOST=$dbHost\n";
    exit(0);
}
putenv('RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED=true'); // gate for the mocked transport only; process-only

$db = Database::fromEnv();
$mapping = $db->fetchOne("SELECT r.* FROM razorpay_virtual_accounts r JOIN accounts a ON a.id=r.account_id WHERE r.status='ACTIVE' AND r.rzp_va_id IS NOT NULL AND a.account_no='ZJMACS3009999493' LIMIT 1");
if (!$mapping) {
    echo "SKIP: no ACTIVE mapping for test account ZJMACS3009999493. Run tests/razorpay_virtual_account_test.php first.\n";
    exit(0);
}
$accountId = (int) $mapping['account_id'];
$balance = fn() => (int) $db->fetchOne('SELECT balance_paise FROM accounts WHERE id=?', [$accountId])['balance_paise'];
$vaId = (string) $mapping['rzp_va_id'];
$db->execute('DELETE FROM razorpay_sc_reconcile_state WHERE rzp_va_id=?', [$vaId]);

// Fixture: what Razorpay's payments endpoint returns for this VA.
$suffix = bin2hex(random_bytes(4));
$payCaptured = 'pay_RECON' . $suffix . 'A';
$payUncaptured = 'pay_RECON' . $suffix . 'B';
$items = [
    ['id' => $payCaptured, 'entity' => 'payment', 'status' => 'captured', 'captured' => true, 'amount' => 100,
     'currency' => 'INR', 'amount_refunded' => 0, 'created_at' => time() - 600,
     'acquirer_data' => ['rrn' => 'RRN' . $suffix], 'notes' => ['qr_ref' => 'SOMEONE_ELSE']],
    ['id' => $payUncaptured, 'entity' => 'payment', 'status' => 'authorized', 'captured' => false, 'amount' => 500,
     'currency' => 'INR', 'amount_refunded' => 0, 'created_at' => time() - 300],
];
$transport = function (string $method, string $uri, ?array $body) use (&$items) {
    return ['entity' => 'collection', 'count' => count($items), 'items' => $items];
};
$api = new RazorpayLinkApi($transport);
$rec = new RazorpaySmartCollectReconciler($db, $api);

// 1. Missed webhook: reconciler recovers the captured payment and posts it once.
$before = $balance();
$r1 = $rec->reconcileMapping($mapping, time() - 3600, time(), 5);
$check('recovered captured payment is posted', $r1['posted'] === 1, json_encode($r1));
$check('uncaptured payment is skipped, not posted', $r1['uncaptured'] === 1 && $balance() - $before === 100,
    'delta=' . ($balance() - $before));
$ev = $db->fetchOne("SELECT posting_status, amount_paise FROM qr_credit_events WHERE provider='RAZORPAY' AND event_id=?", [$payCaptured]);
$check('qr_credit_events records POSTED for the payment', ($ev['posting_status'] ?? '') === 'POSTED' && (int) ($ev['amount_paise'] ?? 0) === 100, json_encode($ev));

// 2. Reconciliation after webhook (or a second run): no second credit.
$r2 = $rec->reconcileMapping($mapping, time() - 3600, time(), 5);
$check('second run does not post the same payment again', $r2['posted'] === 0 && $balance() - $before === 100,
    'posted=' . $r2['posted'] . ' delta=' . ($balance() - $before));
$check('second run reports the payment as a duplicate', $r2['duplicates'] === 1, json_encode($r2));

// 3. Batch job path with the checkpoint, through the same code the cron runs.
$db->execute('DELETE FROM razorpay_sc_reconcile_state WHERE rzp_va_id=?', [$vaId]);
$batch = $rec->runBatch(10, 5, 1, $accountId, false);
$state = $db->fetchOne('SELECT last_status, last_error, last_success_epoch FROM razorpay_sc_reconcile_state WHERE rzp_va_id=?', [$vaId]);
$check('batch run completes OK and advances the checkpoint', ($state['last_status'] ?? '') === 'OK' && (int) ($state['last_success_epoch'] ?? 0) > 0,
    json_encode($state) . ' ' . json_encode($batch['details'] ?? []));
$check('batch run posts nothing new for an already-posted payment', $balance() - $before === 100,
    'delta=' . ($balance() - $before));

// 4. Preview posts nothing and makes no provider call.
$calls = 0;
$countingApi = new RazorpayLinkApi(function () use (&$calls) { $calls++; return ['entity' => 'collection', 'items' => []]; });
$preview = (new RazorpaySmartCollectReconciler($db, $countingApi))->runBatch(10, 5, 1, $accountId, true);
$check('preview makes no provider call and posts nothing', $calls === 0 && ($preview['preview'] ?? false) === true);

// 5. Refund-flagged payment is refused for manual review (no automatic credit).
$items = [['id' => 'pay_REFUND' . $suffix, 'entity' => 'payment', 'status' => 'captured', 'captured' => true, 'amount' => 700,
    'currency' => 'INR', 'amount_refunded' => 700, 'created_at' => time() - 60]];
$before2 = $balance();
$threw = false;
try { $rec->reconcileMapping($mapping, time() - 3600, time(), 5); } catch (\Throwable $e) { $threw = true; }
$check('refunded payment is refused, not credited', $threw && $balance() === $before2);

// Cleanup: leave no checkpoint row behind for the test VA.
$db->execute('DELETE FROM razorpay_sc_reconcile_state WHERE rzp_va_id=?', [$vaId]);

echo "Result: $passes passed, $failures failed\n";
exit($failures > 0 ? 1 : 0);
