<?php
declare(strict_types=1);
/**
 * Smart Collect V2 (multi-product) - REAL MySQL integration test on a STAGING database.
 * Razorpay is replaced by an in-memory transport: no network, no live keys, no real money.
 *
 *   DB_NAME=jlkc_cbs_staging_v2test php tests/razorpay_smart_collect_v2_integration_test.php
 *
 * Refuses to run unless DB_NAME contains "staging" and DB_HOST is local. Needs database/seed.sql data (loaded here).
 */
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/bin/sql_runner.php';

use Jayalakshmi\Core\{Database, Env, HttpException};
use Jayalakshmi\Domain\{QrService, RazorpayLinkApi, RazorpaySettings, RazorpaySmartCollectReconciler, RazorpayVaExceptions, RazorpayVaProvisioner};

$fails = 0; $passes = 0;
$check = function (string $name, bool $ok, string $detail = '') use (&$fails, &$passes): void {
    if ($ok) { $passes++; echo "PASS $name\n"; } else { $fails++; echo "FAIL $name" . ($detail !== '' ? " -- $detail" : '') . "\n"; }
};

// .env values beat process env vars in Env::get(), so the staging target and test flags are injected into Env's own
// value table (test process only; nothing is written to .env or any database setting).
$setEnv = function (array $o): void {
    $r = new ReflectionProperty(Env::class, 'values');
    $r->setValue(null, array_merge($r->getValue(), $o));
    RazorpaySettings::forget();
};
$setEnv(['DB_NAME' => (string) (getenv('STAGING_DB') ?: 'jlkc_cbs_staging_v2test')]);
$dbName = (string) Env::get('DB_NAME', ''); $dbHost = (string) Env::get('DB_HOST', '');
if (!str_contains($dbName, 'staging') || !in_array($dbHost, ['127.0.0.1', 'localhost'], true)) {
    echo "SKIP: refusing to run against DB_NAME=$dbName DB_HOST=$dbHost (needs a local *staging* database)\n"; exit(0);
}
$setEnv(['RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED' => 'true', 'RAZORPAY_VA_AUTO_PROVISION' => 'true',
    'RAZORPAY_KEY_ID' => 'rzp_test_STAGINGONLY1234', 'RAZORPAY_KEY_SECRET' => 'staging_only_secret_value_000', 'SMS_ALERTS_ENABLED' => '1']);

$db = Database::fromEnv();
runSqlFile($db, dirname(__DIR__) . '/database/seed.sql');

// ---------- in-memory Razorpay ----------
$fake = new class {
    public int $created = 0; public bool $failCreate = false; public ?int $failAtSkip = null;
    public array $payments = []; public array $createdByRef = []; public array $calls = [];
};
$transport = function (string $method, string $uri, ?array $body) use ($fake) {
    $fake->calls[] = "$method $uri";
    if ($method === 'POST' && str_ends_with($uri, '/virtual_accounts')) {
        if ($fake->failCreate) throw new HttpException(502, 'Razorpay API request failed (HTTP 500)');
        $fake->created++;
        $ref = (string) ($body['notes']['cbs_ref'] ?? $body['notes']['cbs_account_no'] ?? '?');
        $fake->createdByRef[$ref] = ($fake->createdByRef[$ref] ?? 0) + 1;
        $n = $fake->created . random_int(1000, 9999);
        return ['id' => 'va_STG' . bin2hex(random_bytes(5)), 'entity' => 'virtual_account',
            'receivers' => [['account_number' => '99' . str_pad($n, 10, '0', STR_PAD_LEFT), 'ifsc' => 'RAZR0000001']]];
    }
    if ($method === 'GET' && preg_match('~/virtual_accounts/(va_[A-Za-z0-9]+)/payments\?(.*)$~', $uri, $m)) {
        parse_str($m[2], $q); $skip = (int) ($q['skip'] ?? 0); $count = (int) ($q['count'] ?? 100);
        if ($fake->failAtSkip !== null && $skip >= $fake->failAtSkip) throw new HttpException(502, 'Razorpay API request failed (HTTP 500)');
        $slice = array_slice($fake->payments[$m[1]] ?? [], $skip, $count);
        return ['entity' => 'collection', 'count' => count($slice), 'items' => $slice];
    }
    throw new RuntimeException("unexpected provider call $method $uri");
};
$api = new RazorpayLinkApi($transport);
RazorpayVaProvisioner::$testApi = $api;       // so QrService's post-commit hook also uses the fake
$prov = new RazorpayVaProvisioner($db, $api);
$rec = new RazorpaySmartCollectReconciler($db, $api);
$qr = new QrService($db);

// ---------- fixtures ----------
$sfx = strtoupper(bin2hex(random_bytes(3)));
$pid = fn() => 'pay_T' . strtoupper(bin2hex(random_bytes(6)));
$payment = fn(int $amt, array $o = []) => array_merge(['id' => $pid(), 'entity' => 'payment', 'status' => 'captured', 'captured' => true,
    'amount' => $amt, 'currency' => 'INR', 'amount_refunded' => 0, 'created_at' => time() - 300], $o) + ['acquirer_data' => ['rrn' => 'RRN' . bin2hex(random_bytes(4))]];
$b1 = (int) $db->fetchOne("SELECT id FROM branches WHERE code='HO001'")['id'];
$db->execute("INSERT INTO branches(code,name,address,active,created_at) VALUES(?,?,'staging',1,NOW())", ['S' . substr($sfx, 0, 5), 'Staging Branch 2 ' . $sfx]);
$b2 = (int) $db->pdo()->lastInsertId();
$cust = function (int $branch, string $n) use ($db, $sfx): int {
    return $db->insert("INSERT INTO customers(branch_id,name,mobile,cif,created_at) VALUES(?,?,?,?,NOW())", [$branch, $n . ' ' . $sfx, '9' . str_pad((string) random_int(0, 999999999), 9, '0'), 'STG' . $sfx . random_int(100, 999)]);
};
$c1 = $cust($b1, 'Savings Holder'); $c2 = $cust($b1, 'Loan Holder'); $c3 = $cust($b1, 'Daily Holder'); $c4 = $cust($b1, 'Group Member A');
$c5 = $cust($b1, 'Group Member B'); $c6 = $cust($b1, 'RD Holder'); $c7 = $cust($b1, 'FD Holder'); $c8 = $cust($b2, 'Branch2 Holder');
$acct = fn(int $c, int $b, string $type, string $status = 'ACTIVE') => $db->insert("INSERT INTO accounts(account_no,customer_id,branch_id,account_type,balance_paise,minimum_balance_paise,status,created_at) VALUES(?,?,?,?,0,0,?,NOW())",
    ['STG' . $sfx . random_int(1000, 9999), $c, $b, $type, $status]);
$sav = $acct($c1, $b1, 'SAVINGS'); $cur = $acct($c1, $b1, 'CURRENT'); $savInactive = $acct($c1, $b1, 'SAVINGS', 'CLOSED'); $sav2 = $acct($c8, $b2, 'SAVINGS');
$pStd = (int) $db->fetchOne("SELECT id FROM loan_products WHERE product_type<>'DAILY' LIMIT 1")['id'];
$pDaily = (int) $db->fetchOne("SELECT id FROM loan_products WHERE product_type='DAILY' LIMIT 1")['id'];
$loan = fn(int $c, int $b, int $p, int $out, ?int $g = null, string $st = 'ACTIVE') => $db->insert("INSERT INTO loans(loan_account_no,customer_id,branch_id,product_id,group_id,sanctioned_paise,outstanding_paise,status,created_at) VALUES(?,?,?,?,?,?,?,?,NOW())",
    ['LN' . $sfx . random_int(1000, 9999), $c, $b, $p, $g, $out, $out, $st]);
$ln = $loan($c2, $b1, $pStd, 500000); $lnDaily = $loan($c3, $b1, $pDaily, 1000000); $lnClosed = $loan($c2, $b1, $pStd, 100000, null, 'CLOSED');
$db->execute("INSERT INTO loan_groups(group_code,branch_id,status,created_at) VALUES(?,?, 'ACTIVE',NOW())", ['G' . $sfx, $b1]); $grp = (int) $db->pdo()->lastInsertId();
$db->execute("INSERT INTO loan_groups(group_code,branch_id,status,created_at) VALUES(?,?, 'ACTIVE',NOW())", ['E' . $sfx, $b1]); $grpEmpty = (int) $db->pdo()->lastInsertId();
$gl1 = $loan($c4, $b1, $pStd, 300000, $grp); $gl2 = $loan($c5, $b1, $pStd, 300000, $grp);
$db->execute("INSERT IGNORE INTO product_deposit_plans(code,name,kind,annual_rate_bps,tenure_days,minimum_contribution_paise) VALUES('RD_STG','RD staging','RD',700,365,10000),('FD_STG','FD staging','FD',800,365,100000)");
$sub = fn(int $c, string $kind, string $plan, string $st = 'PENDING', ?string $mat = null) => $db->insert("INSERT INTO product_subaccounts(subaccount_no,product_kind,entity_id,customer_id,branch_id,plan_code,annual_rate_bps,opened_at,status,maturity_date) VALUES(?,?,?,?,?,?,700,NOW(),?,?)",
    [$kind . $sfx . random_int(1000, 9999), $kind, random_int(10000000, 99999999), $c, $b1, $plan, $st, $mat]);
$rd = $sub($c6, 'RD', 'RD_STG'); $fd = $sub($c7, 'FD', 'FD_STG'); $fdMatured = $sub($c7, 'FD', 'FD_STG', 'ACTIVE', '2020-01-01');
$bal = fn(int $a) => (int) $db->fetchOne('SELECT balance_paise FROM accounts WHERE id=?', [$a])['balance_paise'];
$loanOut = fn(int $l) => (int) $db->fetchOne('SELECT outstanding_paise FROM loans WHERE id=?', [$l])['outstanding_paise'];
$rcpt = fn(int $c) => (int) $db->fetchOne('SELECT COUNT(*) n FROM receipts WHERE customer_id=?', [$c])['n'];
$sms = fn(int $c) => (int) $db->fetchOne('SELECT COUNT(*) n FROM notification_queue WHERE customer_id=?', [$c])['n'];
$mapOf = fn(string $t, int $id) => $prov->mapping($t, $id);

// ================= 1. eligibility =================
foreach ([['ACCOUNT', $savInactive, 'inactive account'], ['LOAN', $lnClosed, 'closed loan'], ['LOAN', $gl1, 'group-member loan'],
          ['GROUP', $grpEmpty, 'group without active loan'], ['PRODUCT_DEPOSIT', $fdMatured, 'matured FD']] as [$t, $i, $label]) {
    try { $prov->provision($t, $i); $check("ineligible rejected: $label", false, 'was provisioned'); }
    catch (HttpException $e) { $check("ineligible rejected: $label", in_array($e->status, [404, 409], true) && $mapOf($t, $i) === null, 'status ' . $e->status); }
}
$check('no provider VA created for ineligible targets', $fake->created === 0, (string) $fake->created);

// ================= 2. provisioning for every product =================
$targets = ['ACCOUNT' => [$sav, $cur, $sav2], 'LOAN' => [$ln, $lnDaily], 'GROUP' => [$grp], 'PRODUCT_DEPOSIT' => [$rd, $fd]];
foreach ($targets as $t => $ids) foreach ($ids as $i) {
    $v = $prov->provision($t, $i);
    $check("VA provisioned $t#$i", ($v['status'] ?? '') === 'ACTIVE' && preg_match('/^[0-9]{6,40}$/', (string) ($v['va_account_number'] ?? '')) === 1, json_encode($v));
}
$total = array_sum(array_map('count', $targets));
$check('exactly one provider VA per target', $fake->created === $total && max($fake->createdByRef) === 1, "created={$fake->created} total=$total");
$before = $fake->created;
foreach ($targets as $t => $ids) foreach ($ids as $i) $prov->provision($t, $i);
$check('re-provisioning is idempotent (no duplicate VAs)', $fake->created === $before, (string) $fake->created);
$vaIds = array_filter([...array_map(fn($i) => $mapOf('ACCOUNT', $i)['rzp_va_id'] ?? null, $targets['ACCOUNT']),
    ...array_map(fn($i) => $mapOf('LOAN', $i)['rzp_va_id'] ?? null, $targets['LOAN']), $mapOf('GROUP', $grp)['rzp_va_id'] ?? null,
    ...array_map(fn($i) => $mapOf('PRODUCT_DEPOSIT', $i)['rzp_va_id'] ?? null, $targets['PRODUCT_DEPOSIT'])]);
$check('every mapping has a distinct provider VA id', count($vaIds) === $total && count(array_unique($vaIds)) === $total);
$vaOf = fn(string $t, int $i) => (string) $mapOf($t, $i)['rzp_va_id'];

// ================= 3. failure + retry never duplicates =================
$extra = $acct($c1, $b1, 'SAVINGS');
$fake->failCreate = true;
try { $prov->provision('ACCOUNT', $extra); $check('provider failure surfaces on explicit provision', false); }
catch (HttpException $e) { $check('provider failure surfaces on explicit provision', $e->status === 502); }
$check('failed provision leaves mapping FAILED (not ACTIVE)', ($mapOf('ACCOUNT', $extra)['status'] ?? '') === 'FAILED');
$threw = false; try { $prov->autoProvision('ACCOUNT', $extra); } catch (\Throwable) { $threw = true; }
$check('autoProvision never throws on provider failure', !$threw);
$q = $db->fetchOne("SELECT status,attempts,next_attempt_at FROM razorpay_va_provision_queue WHERE target_type='ACCOUNT' AND target_id=?", [$extra]);
$check('failure is queued with back-off', ($q['status'] ?? '') === 'PENDING' && (int) ($q['attempts'] ?? 0) >= 1 && strtotime((string) $q['next_attempt_at']) > time(), json_encode($q));
$check('back-off grows and is bounded', RazorpayVaProvisioner::backoffMinutes(1) === 5 && RazorpayVaProvisioner::backoffMinutes(3) === 60 && RazorpayVaProvisioner::backoffMinutes(99) === 1440);
$fake->failCreate = false;
$db->execute("UPDATE razorpay_va_provision_queue SET next_attempt_at=NOW() WHERE target_type='ACCOUNT' AND target_id=?", [$extra]);
$run = $prov->runQueue(25);
$check('retry queue recovers after provider is back', ($mapOf('ACCOUNT', $extra)['status'] ?? '') === 'ACTIVE' && $run['done'] >= 1, json_encode($run));
$check('retry created exactly one VA for that account', ($fake->createdByRef[(string) $db->fetchOne('SELECT account_no FROM accounts WHERE id=?', [$extra])['account_no']] ?? 0) === 1);

// ================= 4. auto-provision hook + flag gating + scan =================
$sav3 = $acct($c1, $b1, 'SAVINGS');
$setEnv(['RAZORPAY_VA_AUTO_PROVISION' => 'false']);
$n0 = $fake->created; $qr->autoProvision('SAVINGS', $sav3);
$check('auto flag OFF: nothing is created', $fake->created === $n0 && $mapOf('ACCOUNT', $sav3) === null);
$setEnv(['RAZORPAY_VA_AUTO_PROVISION' => 'true']);
$qr->autoProvision('SAVINGS', $sav3);
$check('auto flag ON: QrService hook provisions the new account', ($mapOf('ACCOUNT', $sav3)['status'] ?? '') === 'ACTIVE');
$ln3 = $loan($c2, $b1, $pStd, 200000); $qr->autoProvision('LOAN', $ln3);
$check('hook provisions a newly active loan', ($mapOf('LOAN', $ln3)['status'] ?? '') === 'ACTIVE');
$grp3 = (int) ($db->execute("INSERT INTO loan_groups(group_code,branch_id,status,created_at) VALUES(?,?, 'ACTIVE',NOW())", ['H' . $sfx, $b1]) ? $db->pdo()->lastInsertId() : 0);
$qr->autoProvision('GROUP', $grp3);
$check('group with no active loan yet is not queued as a permanent skip', $mapOf('GROUP', $grp3) === null);
$loan($c4, $b1, $pStd, 100000, $grp3);
$prov->scanMissing(500);
$q = $db->fetchOne("SELECT status FROM razorpay_va_provision_queue WHERE target_type='GROUP' AND target_id=?", [$grp3]);
$check('scan detects the now-eligible group', ($q['status'] ?? '') === 'PENDING', json_encode($q));
$prov->runQueue(50);
$check('scan+queue provisions the group', ($mapOf('GROUP', $grp3)['status'] ?? '') === 'ACTIVE');
$rd2 = $sub($c6, 'RD', 'RD_STG'); $prov->scanMissing(500); $prov->runQueue(50);
$check('scan covers RD/FD (no post-commit hook exists for them)', ($mapOf('PRODUCT_DEPOSIT', $rd2)['status'] ?? '') === 'ACTIVE');
$check('scan never queues closed loan / inactive account / matured FD',
    $db->fetchOne("SELECT COUNT(*) n FROM razorpay_va_provision_queue WHERE (target_type='LOAN' AND target_id=?) OR (target_type='ACCOUNT' AND target_id=?) OR (target_type='PRODUCT_DEPOSIT' AND target_id=?)", [$lnClosed, $savInactive, $fdMatured])['n'] == 0);

// ================= 5. webhook-style posting (QrService::ingestVerified) for every product =================
$canon = fn(string $va, int $amt, ?string $id = null) => ['bank_transaction_id' => $id ?? $pid(), 'amount' => $amt / 100, 'credit_status' => 'CREDITED',
    'utr' => 'UTR' . bin2hex(random_bytes(4)), 'razorpay_virtual_account_id' => $va];
$st = fn(array $r) => (string) ($r['status'] ?? '');
$b = $bal($sav); $r1 = $rcpt($c1);
$res = $qr->ingestVerified('RAZORPAY', $canon($vaOf('ACCOUNT', $sav), 12345), '{}');
$check('Savings VA credit posted', $st($res) === 'POSTED' && $bal($sav) - $b === 12345, json_encode($res));
$check('Savings credit generated a receipt', $rcpt($c1) === $r1 + 1);
$b = $bal($cur); $res = $qr->ingestVerified('RAZORPAY', $canon($vaOf('ACCOUNT', $cur), 5000), '{}');
$check('Current VA credit posted', $st($res) === 'POSTED' && $bal($cur) - $b === 5000);
$lo = $loanOut($ln); $r2 = $rcpt($c2); $s2 = $sms($c2);
$res = $qr->ingestVerified('RAZORPAY', $canon($vaOf('LOAN', $ln), 100000), '{}');
$check('Individual loan VA repays through LoanService', $st($res) === 'POSTED' && $lo - $loanOut($ln) === 100000, json_encode($res));
$check('loan payment issued a receipt and queued an SMS', $rcpt($c2) === $r2 + 1 && $sms($c2) === $s2 + 1);
$lo = $loanOut($lnDaily); $res = $qr->ingestVerified('RAZORPAY', $canon($vaOf('LOAN', $lnDaily), 10000), '{}');
$check('Daily Finance loan VA repays through LoanService', $st($res) === 'POSTED' && $lo - $loanOut($lnDaily) === 10000, json_encode($res));
$gb = fn() => (int) ($db->fetchOne('SELECT balance_paise FROM group_qr_ledger WHERE group_id=?', [$grp])['balance_paise'] ?? 0);
$g0 = $gb(); $l1 = $loanOut($gl1); $l2 = $loanOut($gl2);
$res = $qr->ingestVerified('RAZORPAY', $canon($vaOf('GROUP', $grp), 50000), '{}');
$check('Group VA credits the existing group pool', $st($res) === 'POSTED' && $gb() - $g0 === 50000, json_encode($res));
$check('Group payment is NOT auto-distributed to member loans', $loanOut($gl1) === $l1 && $loanOut($gl2) === $l2);
$s = $db->fetchOne('SELECT principal_paise,status FROM product_subaccounts WHERE id=?', [$rd]);
$res = $qr->ingestVerified('RAZORPAY', $canon($vaOf('PRODUCT_DEPOSIT', $rd), 20000), '{}');
$s2r = $db->fetchOne('SELECT principal_paise,status FROM product_subaccounts WHERE id=?', [$rd]);
$check('RD VA funds the RD ledger and activates it', $st($res) === 'POSTED' && (int) $s2r['principal_paise'] - (int) $s['principal_paise'] === 20000 && $s2r['status'] === 'ACTIVE', json_encode($res));
$res = $qr->ingestVerified('RAZORPAY', $canon($vaOf('PRODUCT_DEPOSIT', $fd), 150000), '{}');
$f = $db->fetchOne('SELECT principal_paise,status FROM product_subaccounts WHERE id=?', [$fd]);
$check('FD VA funds the FD ledger', $st($res) === 'POSTED' && (int) $f['principal_paise'] === 150000 && $f['status'] === 'ACTIVE', json_encode($res));

// ================= 6. idempotency / duplicates / replay =================
$dupId = $pid(); $b = $bal($sav);
$qr->ingestVerified('RAZORPAY', $canon($vaOf('ACCOUNT', $sav), 700, $dupId), '{}');
$again = $qr->ingestVerified('RAZORPAY', $canon($vaOf('ACCOUNT', $sav), 700, $dupId), '{}');
$check('duplicate payment id credits once (repeated webhook)', $bal($sav) - $b === 700 && !empty($again['idempotent_replay']));
$loWh = $loanOut($ln); $payX = $payment(30000);
$fake->payments[$vaOf('LOAN', $ln)] = [$payX];
$qr->ingestVerified('RAZORPAY', $canon($vaOf('LOAN', $ln), 30000, $payX['id']), '{}');
$out = $rec->runBatch(100, 5, 7, null, false);
$check('webhook then reconcile of the SAME payment id posts once', $loWh - $loanOut($ln) === 30000 && $out['errors'] === 0, json_encode($out));

// ================= 7. missing-webhook recovery for each product (Fetch Payments) =================
$fake->payments = [];
$recov = [
    'savings' => [$vaOf('ACCOUNT', $sav), 2500, fn() => $bal($sav), 1], 'current' => [$vaOf('ACCOUNT', $cur), 3500, fn() => $bal($cur), 1],
    'loan' => [$vaOf('LOAN', $ln), 4500, fn() => -$loanOut($ln), 1], 'daily' => [$vaOf('LOAN', $lnDaily), 5500, fn() => -$loanOut($lnDaily), 1],
    'group' => [$vaOf('GROUP', $grp), 6500, $gb, 1], 'rd' => [$vaOf('PRODUCT_DEPOSIT', $rd), 12000, fn() => (int) $db->fetchOne('SELECT principal_paise p FROM product_subaccounts WHERE id=?', [$rd])['p'], 1],
];
$snap = [];
foreach ($recov as $k => [$va, $amt, $get]) { $snap[$k] = $get(); $fake->payments[$va] = [$payment($amt)]; }
$out = $rec->runBatch(100, 5, 7, null, false);
foreach ($recov as $k => [$va, $amt, $get]) $check("missed-webhook recovery credits $k", $get() - $snap[$k] === $amt, 'delta=' . ($get() - $snap[$k]));
$check('reconcile reports no errors', $out['errors'] === 0, json_encode($out));
$snap2 = []; foreach ($recov as $k => [, , $get]) $snap2[$k] = $get();
$out2 = $rec->runBatch(100, 5, 7, null, false);
$same = true; foreach ($recov as $k => [, , $get]) $same = $same && $get() === $snap2[$k];
$check('second reconcile run posts nothing (checkpoint + idempotency)', $same && $out2['posted'] === 0, json_encode($out2));

// ================= 8. validation: refund / non-INR / uncaptured / overpay =================
$vaSav = $vaOf('ACCOUNT', $sav); $b = $bal($sav);
$refunded = $payment(9000, ['amount_refunded' => 9000]); $usd = $payment(9100, ['currency' => 'USD']); $auth = $payment(9200, ['status' => 'authorized', 'captured' => false]);
$good = $payment(9300);
$fake->payments = [$vaSav => [$refunded, $usd, $auth, $good]];
$out = $rec->runBatch(100, 5, 7, null, false);
$check('refunded / non-INR / uncaptured are NOT credited, valid one is', $bal($sav) - $b === 9300, 'delta=' . ($bal($sav) - $b));
$check('bad payments do not block the VA (no ERROR state)', $out['errors'] === 0, json_encode($out));
$ex = $db->fetchAll("SELECT external_ref FROM razorpay_va_exceptions WHERE kind='REQUIRES_REVIEW' AND external_ref IN (?,?)", [$refunded['id'], $usd['id']]);
$check('refunded and non-INR payments parked for review', count($ex) === 2);
$loBefore = $loanOut($ln); $over = $loanOut($ln) + 99999999;
$overCanon = $canon($vaOf('LOAN', $ln), $over);
$res = $qr->ingestVerified('RAZORPAY', $overCanon, '{}');
$check('loan overpayment goes to SUSPENSE, loan untouched', in_array($st($res), ['SUSPENSE'], true) && $loanOut($ln) === $loBefore, json_encode($res));
$susp = $db->fetchOne("SELECT COUNT(*) n FROM suspense_items WHERE status='OPEN' AND external_reference=? AND amount_paise=?", [$overCanon['utr'], $over]);
$check('suspense item recorded for review', (int) $susp['n'] === 1);
$res = $qr->ingestVerified('RAZORPAY', $canon($vaOf('LOAN', $ln), 1000), '{}'); // still works afterwards
$check('loan VA still posts normally after a suspense', $st($res) === 'POSTED');
$res = $qr->ingestVerified('RAZORPAY', $canon('va_DOESNOTEXIST123', 5000), '{}');
$check('unknown virtual account is never credited (EXCEPTION)', $st($res) === 'EXCEPTION' && ($res['reason'] ?? '') === 'UNKNOWN_QR', json_encode($res));

// ================= 9. mapping integrity (fail closed) + closed target =================
$mp = $mapOf('LOAN', $lnDaily); $lo = $loanOut($lnDaily);
$db->execute('UPDATE razorpay_product_virtual_accounts SET customer_id=? WHERE id=?', [$c1, $mp['id']]);   // corrupt: wrong owner
$res = $qr->ingestVerified('RAZORPAY', $canon((string) $mp['rzp_va_id'], 7000), '{}');
$check('tampered mapping owner fails closed (no credit)', $st($res) === 'EXCEPTION' && $loanOut($lnDaily) === $lo, json_encode($res));
$db->execute('UPDATE razorpay_product_virtual_accounts SET customer_id=? WHERE id=?', [$c3, $mp['id']]);
$mpg = $mapOf('GROUP', $grp); $db->execute('UPDATE razorpay_product_virtual_accounts SET branch_id=? WHERE id=?', [$b2, $mpg['id']]);
$g0 = $gb(); $res = $qr->ingestVerified('RAZORPAY', $canon((string) $mpg['rzp_va_id'], 7000), '{}');
$check('tampered branch fails closed (branch isolation)', $st($res) === 'EXCEPTION' && $gb() === $g0);
$db->execute('UPDATE razorpay_product_virtual_accounts SET branch_id=? WHERE id=?', [$b1, $mpg['id']]);
$db->execute("UPDATE loans SET status='CLOSED' WHERE id=?", [$ln3]);
$mp3 = $mapOf('LOAN', $ln3); $res = $qr->ingestVerified('RAZORPAY', $canon((string) $mp3['rzp_va_id'], 3000), '{}');
$check('payment to a closed loan VA is held in SUSPENSE, not lost', $st($res) === 'SUSPENSE', json_encode($res));
$jb = $db->fetchOne("SELECT branch_id FROM journal_entries WHERE source_module='LOANS' ORDER BY id DESC LIMIT 1");
$check('loan journal is booked on the loan\'s own branch', (int) $jb['branch_id'] === $b1);
$sv2 = $bal($sav2); $qr->ingestVerified('RAZORPAY', $canon($vaOf('ACCOUNT', $sav2), 1500), '{}');
$check('Branch 2 customer credit stays on Branch 2 books', $bal($sav2) - $sv2 === 1500 && (int) $db->fetchOne("SELECT branch_id FROM journal_entries WHERE source_module='QR_SAVINGS' ORDER BY id DESC LIMIT 1")['branch_id'] === $b2);

// ================= 10. pagination + partial failure =================
$vaSav2 = $vaOf('ACCOUNT', $cur); $b = $bal($cur);
$many = []; for ($i = 0; $i < 230; $i++) $many[] = $payment(100, ['created_at' => time() - 3000 + $i]);
$fake->payments = [$vaSav2 => $many]; $fake->failAtSkip = 200; // page 3 fails
$out = $rec->runBatch(100, 10, 7, null, false);
$state = $db->fetchOne('SELECT last_status FROM razorpay_sc_reconcile_state WHERE rzp_va_id=?', [$vaSav2]);
$check('partial pagination failure is reported and checkpoint not advanced', $out['errors'] === 1 && ($state['last_status'] ?? '') === 'ERROR', json_encode($out));
$partial = ($bal($cur) - $b) / 100;
$fake->failAtSkip = null;
$out = $rec->runBatch(100, 10, 7, null, false);
$check('after recovery all 230 payments are credited exactly once', ($bal($cur) - $b) === 23000 && $partial >= 100, 'delta=' . ($bal($cur) - $b));
$state = $db->fetchOne('SELECT last_status FROM razorpay_sc_reconcile_state WHERE rzp_va_id=?', [$vaSav2]);
$check('checkpoint advances only after a complete fetch', ($state['last_status'] ?? '') === 'OK');

// ================= 11. maker-checker =================
$mk = $db->insert("INSERT INTO users(username,password_hash,role,active,created_at) VALUES(?,?,'SUPER_ADMIN',1,NOW())", ['maker' . $sfx, 'x']);
$ck = $db->insert("INSERT INTO users(username,password_hash,role,active,created_at) VALUES(?,?,'CHECKER',1,NOW())", ['checker' . $sfx, 'x']);
$ex = new RazorpayVaExceptions($db);
$ex->recordRefundEntity(['id' => 'rfnd_TEST' . $sfx . 'ABCD', 'payment_id' => $pid(), 'amount' => 500], []);
$eid = (int) $db->fetchOne("SELECT id FROM razorpay_va_exceptions WHERE kind='REFUND' ORDER BY id DESC LIMIT 1")['id'];
$check('refund event recorded once (idempotent)', !$ex->recordRefundEntity(['id' => 'rfnd_TEST' . $sfx . 'ABCD', 'payment_id' => $pid(), 'amount' => 500], []));
$expect = function (callable $fn, int $status, string $label) use ($check) {
    try { $fn(); $check($label, false, 'no exception'); } catch (HttpException $e) { $check($label, $e->status === $status, 'status ' . $e->status . ' ' . $e->getMessage()); }
};
$expect(fn() => $ex->approve($eid, ['id' => $ck, 'role' => 'CHECKER']), 409, 'cannot approve an item nobody proposed');
$expect(fn() => $ex->propose($eid, 'short', ['id' => $mk, 'role' => 'SUPER_ADMIN']), 400, 'proposal needs a real note');
$expect(fn() => $ex->propose($eid, 'Refund handled via approved reversal', ['id' => 5, 'role' => 'AUDITOR']), 403, 'non-checker roles are refused');
$ex->propose($eid, 'Refund handled via approved reversal', ['id' => $mk, 'role' => 'SUPER_ADMIN']);
$expect(fn() => $ex->approve($eid, ['id' => $mk, 'role' => 'SUPER_ADMIN']), 409, 'maker cannot approve their own proposal');
$ex->approve($eid, ['id' => $ck, 'role' => 'CHECKER']);
$check('a different checker closes the item', $db->fetchOne('SELECT status FROM razorpay_va_exceptions WHERE id=?', [$eid])['status'] === 'CLOSED');

// ================= 12. double-entry integrity + no secret leakage =================
$bad = $db->fetchAll("SELECT e.id FROM journal_entries e JOIN journal_lines l ON l.entry_id=e.id GROUP BY e.id HAVING SUM(CASE WHEN l.side='DR' THEN l.amount_paise ELSE 0 END)<>SUM(CASE WHEN l.side='CR' THEN l.amount_paise ELSE 0 END)");
$check('every journal entry is balanced (double-entry)', count($bad) === 0, json_encode($bad));
$ov = json_encode($prov->overview());
$check('overview exposes mappings but no key/secret material', str_contains($ov, '"mappings"') && !str_contains($ov, 'staging_only_secret') && !str_contains($ov, 'rzp_test_'));
$check('no calls other than VA create/fetch hit the provider', count(array_filter($fake->calls, fn($c) => !str_contains($c, '/virtual_accounts'))) === 0);

echo "\nRESULT: $passes passed, $fails failed\n";
exit($fails === 0 ? 0 : 1);
