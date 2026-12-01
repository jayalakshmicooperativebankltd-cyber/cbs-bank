<?php
declare(strict_types=1);
// Razorpay Smart Collect virtual account tests.
// Unit part: pure payload/response checks. Integration part: STAGING DATABASE ONLY, signed webhook POST,
// with the Razorpay API replaced by an in-memory transport (no network, no live keys used).
require dirname(__DIR__) . '/src/bootstrap.php';

use Jayalakshmi\Core\{Database, Env, HttpException};
use Jayalakshmi\Domain\{RazorpayLinkApi, RazorpayVirtualAccountService};

$failures = 0; $passes = 0;
$check = function (string $name, bool $ok, string $detail = '') use (&$failures, &$passes): void {
    if ($ok) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n"; }
};
$throws = function (callable $fn, int $status) use (&$check): bool {
    try { $fn(); return false; }
    catch (HttpException $e) { return $e->status === $status; }
};

// ---------- Unit: payload and response parsing (no DB, no network) ----------
$payload = RazorpayVirtualAccountService::buildPayload(['id' => 30, 'account_no' => 'ZJMACS3009999493'], 7);
$check('payload requests bank_account receiver', ($payload['receivers']['types'] ?? []) === ['bank_account']);
$check('payload notes carry CBS account and branch', ($payload['notes']['cbs_account_no'] ?? '') === 'ZJMACS3009999493' && ($payload['notes']['branch_id'] ?? '') === '7');

$good = RazorpayVirtualAccountService::parseProviderResponse([
    'id' => 'va_ABCDEFGH1234', 'receivers' => [['account_number' => '2223330012345678', 'ifsc' => 'razr0000001']],
]);
$check('parse accepts valid response and upper-cases IFSC', $good['rzp_va_id'] === 'va_ABCDEFGH1234' && $good['va_account_number'] === '2223330012345678' && $good['ifsc'] === 'RAZR0000001');
$check('parse rejects non va_ id', $throws(fn() => RazorpayVirtualAccountService::parseProviderResponse(['id' => 'order_123', 'receivers' => [['account_number' => '2223330012345678']]]), 502));
$check('parse rejects missing account number', $throws(fn() => RazorpayVirtualAccountService::parseProviderResponse(['id' => 'va_ABCDEFGH1234', 'receivers' => [[]]]), 502));

// ---------- Integration: staging DB only ----------
$dbName = (string) Env::get('DB_NAME', '');
$dbHost = (string) Env::get('DB_HOST', '');
if (!str_contains($dbName, 'staging') || !in_array($dbHost, ['127.0.0.1', 'localhost'], true)) {
    echo "SKIP integration: refusing to run against DB_NAME=$dbName DB_HOST=$dbHost (staging on localhost only)\n";
    echo "Result: $passes passed, $failures failed\n";
    exit($failures > 0 ? 1 : 0);
}

putenv('RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED=true'); // gate for the mocked transport; process-only, not written to .env
$db = Database::fromEnv();
$acct = $db->fetchOne("SELECT id,account_no,account_type,status,customer_id,branch_id,balance_paise FROM accounts WHERE account_no='ZJMACS3009999493'");
if (!$acct) {
    echo "SKIP integration: test account ZJMACS3009999493 not found in $dbName\n";
    exit($failures > 0 ? 1 : 0);
}
$accountId = (int) $acct['id'];
$admin = ['id' => 1, 'role' => 'SUPER_ADMIN'];
$calls = 0;
$transport = function (string $method, string $uri, ?array $body) use (&$calls) {
    $calls++;
    $n = str_pad((string) $calls, 4, '0', STR_PAD_LEFT);
    return ['id' => 'va_TESTVA' . $n . 'XY', 'entity' => 'virtual_account', 'status' => 'active',
        'receivers' => [['entity' => 'bank_account', 'account_number' => '9988' . $n . '7766', 'ifsc' => 'razr0000001']]];
};
$api = new RazorpayLinkApi($transport);
$svc = new RazorpayVirtualAccountService($db, $api);

// Start clean for this account (test DB only). Ledger rows from earlier runs are harmless: payment ids are unique per run.
$db->execute('DELETE FROM razorpay_virtual_accounts WHERE account_id=?', [$accountId]);

// Authority: only Super Admin may create.
$check('non-admin cannot create VA', $throws(fn() => $svc->createForAccount($accountId, ['id' => 99, 'role' => 'ADMIN']), 403));

// Create.
$va = $svc->createForAccount($accountId, $admin);
$check('create returns ACTIVE mapping', ($va['status'] ?? '') === 'ACTIVE' && ($va['va_account_number'] ?? '') !== '');
$check('create called provider once', $calls === 1, "calls=$calls");

// Idempotent: second call returns the same VA and makes no provider call.
$again = $svc->createForAccount($accountId, $admin);
$check('second create returns same VA without provider call', $again['va_account_number'] === $va['va_account_number'] && $calls === 1, "calls=$calls");

// Credit path: signed webhook with the VA id and receiver account number.
$secret = \Jayalakshmi\Domain\RazorpaySettings::secret('RAZORPAY_WEBHOOK_SECRET');
$check('webhook secret available for signing (value not printed)', $secret !== '');
$postWebhook = function (array $body) use ($secret): array {
    $raw = json_encode($body, JSON_UNESCAPED_SLASHES);
    $sig = hash_hmac('sha256', $raw, $secret);
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'timeout' => 10, 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nX-Razorpay-Signature: $sig\r\n",
        'content' => $raw,
    ]]);
    $resp = @file_get_contents('http://127.0.0.1:8086/webhook/razorpay.php', false, $ctx);
    return ['body' => json_decode((string) $resp, true) ?: [], 'raw' => (string) $resp];
};
$event = function (string $paymentId, string $vaId, string $vaNumber, int $paise) {
    return ['entity' => 'event', 'event' => 'virtual_account.credited', 'payload' => [
        'virtual_account' => ['entity' => ['id' => $vaId, 'receivers' => [['account_number' => $vaNumber, 'ifsc' => 'RAZR0000001']]]],
        'payment' => ['entity' => ['id' => $paymentId, 'amount' => $paise, 'status' => 'captured', 'acquirer_data' => ['rrn' => 'RRN' . substr($paymentId, 4)], 'notes' => []]],
    ]];
};

$balBefore = (int) $db->fetchOne('SELECT balance_paise FROM accounts WHERE id=?', [$accountId])['balance_paise'];
$payId = 'pay_T' . bin2hex(random_bytes(5));
$paise = 12345;

$res = $postWebhook($event($payId, $va['provider_va_id'], $va['va_account_number'], $paise));
$check('verified VA credit is POSTED', ($res['body']['status'] ?? '') === 'POSTED', $res['raw']);
$balAfter = (int) $db->fetchOne('SELECT balance_paise FROM accounts WHERE id=?', [$accountId])['balance_paise'];
$check('savings balance increased by exact amount', $balAfter - $balBefore === $paise, "delta=" . ($balAfter - $balBefore));

// Duplicate delivery of the same payment must not post twice.
$dup = $postWebhook($event($payId, $va['provider_va_id'], $va['va_account_number'], $paise));
$balDup = (int) $db->fetchOne('SELECT balance_paise FROM accounts WHERE id=?', [$accountId])['balance_paise'];
$check('duplicate delivery does not credit again', $balDup === $balAfter && (($dup['body']['idempotent_replay'] ?? false) === true), $dup['raw']);

// Unknown VA id is an exception, never a credit.
$unknown = $postWebhook($event('pay_T' . bin2hex(random_bytes(5)), 'va_UNKNOWN000000', $va['va_account_number'], 500));
$check('unknown VA id goes to EXCEPTION', ($unknown['body']['status'] ?? '') === 'EXCEPTION' && ($unknown['body']['reason'] ?? '') === 'UNKNOWN_QR', $unknown['raw']);

// Known VA id but wrong receiver number is an exception.
$mismatch = $postWebhook($event('pay_T' . bin2hex(random_bytes(5)), $va['provider_va_id'], '000000000000', 500));
$check('VA id with mismatched account number is EXCEPTION', ($mismatch['body']['status'] ?? '') === 'EXCEPTION', $mismatch['raw']);

$balFinal = (int) $db->fetchOne('SELECT balance_paise FROM accounts WHERE id=?', [$accountId])['balance_paise'];
$check('exceptions did not change balance', $balFinal === $balAfter);

echo "Result: $passes passed, $failures failed\n";
exit($failures > 0 ? 1 : 0);
