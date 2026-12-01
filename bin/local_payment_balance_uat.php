<?php
declare(strict_types=1);
/**
 * Local UAT: customer total balance before/after Razorpay checkout credit.
 *
 * Prerequisites: MySQL up, migrations applied, `php -S` on changes5/public (see LOCAL_PAYMENT_BALANCE_TEST.md).
 *
 * Usage:
 *   php bin/local_payment_balance_uat.php balance --account JMACC99999999990
 *   php bin/local_payment_balance_uat.php balance --cif <customer_cif>
 *   php bin/local_payment_balance_uat.php reconcile --order order_XXXXX
 *   php bin/local_payment_balance_uat.php webhook --order order_XXXXX [--base http://127.0.0.1:8086]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require dirname(__DIR__).'/src/bootstrap.php';

use Jayalakshmi\Core\{Database,Env};
use Jayalakshmi\Domain\{RazorpayCheckoutService,RazorpayWebhookConfig};

function usage(): void {
    fwrite(STDERR, <<<'TXT'
local_payment_balance_uat.php — local customer balance / payment credit check

  php bin/local_payment_balance_uat.php balance --account <account_no>
  php bin/local_payment_balance_uat.php balance --cif <cif>
  php bin/local_payment_balance_uat.php reconcile --order <order_id>
  php bin/local_payment_balance_uat.php webhook --order <order_id> [--base http://127.0.0.1:8086]

TXT);
    exit(1);
}

function moneyPaise(int $paise): string {
    return '₹'.number_format($paise / 100, 2, '.', '');
}

function customerTotals(Database $db, ?string $accountNo, ?string $cif): array {
    if ($accountNo !== null && $accountNo !== '') {
        $row = $db->fetchOne(
            'SELECT a.*, c.cif, c.name FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE a.account_no=?',
            [$accountNo]
        );
        if (!$row) {
            throw new RuntimeException('Account not found: '.$accountNo);
        }
        $cid = (int) $row['customer_id'];
    } elseif ($cif !== null && $cif !== '') {
        $cust = $db->fetchOne('SELECT id, cif, name FROM customers WHERE cif=?', [$cif]);
        if (!$cust) {
            throw new RuntimeException('Customer CIF not found: '.$cif);
        }
        $cid = (int) $cust['id'];
        $row = null;
    } else {
        usage();
    }
    $accounts = $db->fetchAll(
        'SELECT id, account_no, account_type, status, balance_paise FROM accounts WHERE customer_id=? ORDER BY id',
        [$cid]
    );
    $total = 0;
    foreach ($accounts as $a) {
        $total += (int) $a['balance_paise'];
    }
    return ['customer_id' => $cid, 'accounts' => $accounts, 'total_paise' => $total, 'focus' => $row];
}

function printBalances(array $snap, string $label): void {
    echo "=== $label ===\n";
    if (!empty($snap['focus']['account_no'])) {
        echo 'Focus account: '.(string) $snap['focus']['account_no']."\n";
    }
    echo 'Customer total (sum of posted balances): '.moneyPaise((int) $snap['total_paise'])."\n";
    foreach ($snap['accounts'] as $a) {
        echo '  - '.(string) $a['account_no'].' ('.(string) $a['account_type'].'): '.moneyPaise((int) $a['balance_paise'])."\n";
    }
    echo "\n";
}

$argv = $_SERVER['argv'] ?? [];
$cmd = $argv[1] ?? '';
if ($cmd === '' || $cmd === '--help' || $cmd === '-h') {
    usage();
}

$db = Database::fromEnv();
$accountNo = null;
$cif = null;
$orderId = null;
$base = 'http://127.0.0.1:8086';
for ($i = 2, $n = count($argv); $i < $n; $i++) {
    if ($argv[$i] === '--account' && isset($argv[$i + 1])) {
        $accountNo = $argv[++$i];
    } elseif ($argv[$i] === '--cif' && isset($argv[$i + 1])) {
        $cif = $argv[++$i];
    } elseif ($argv[$i] === '--order' && isset($argv[$i + 1])) {
        $orderId = trim($argv[++$i]);
    } elseif ($argv[$i] === '--base' && isset($argv[$i + 1])) {
        $base = rtrim($argv[++$i], '/');
    }
}

try {
    if ($cmd === 'balance') {
        $snap = customerTotals($db, $accountNo, $cif);
        printBalances($snap, 'Current balances');
        exit(0);
    }

    if ($orderId === null || !preg_match('/^order_[A-Za-z0-9]{8,70}$/D', $orderId)) {
        fwrite(STDERR, "Missing or invalid --order\n");
        usage();
    }

    $local = $db->fetchOne('SELECT o.*, a.account_no FROM razorpay_orders o JOIN accounts a ON a.id=o.account_id WHERE o.provider_order_id=?', [$orderId]);
    if (!$local) {
        throw new RuntimeException('Order not in local razorpay_orders — create checkout on this DB first or import row from production.');
    }
    $snapBefore = customerTotals($db, (string) $local['account_no'], null);
    printBalances($snapBefore, 'Before credit');

    if ($cmd === 'reconcile') {
        $out = (new RazorpayCheckoutService($db))->reconcileOrderFromProvider($orderId);
        echo 'Reconcile result: '.json_encode($out, JSON_UNESCAPED_SLASHES)."\n\n";
    } elseif ($cmd === 'webhook') {
        $secret = RazorpayWebhookConfig::secret();
        if ($secret === '') {
            throw new RuntimeException('RAZORPAY_WEBHOOK_SECRET is empty');
        }
        $payId = 'pay_localtest_'.bin2hex(random_bytes(8));
        $amount = (int) $local['amount_paise'];
        $payload = [
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => $payId,
                        'status' => 'captured',
                        'amount' => $amount,
                        'currency' => 'INR',
                        'order_id' => $orderId,
                    ],
                ],
            ],
        ];
        $raw = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $sig = hash_hmac('sha256', $raw, $secret);
        $url = $base.'/webhook/razorpay.php';
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nX-Razorpay-Signature: $sig\r\n",
                'content' => $raw,
                'ignore_errors' => true,
                'timeout' => 30,
            ],
        ]);
        $resp = @file_get_contents($url, false, $ctx);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
        echo "Webhook POST $url → HTTP $code\n";
        echo ($resp !== false ? $resp : '(no body)')."\n\n";
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException('Webhook call failed — is php -S running on '.$base.'?');
        }
    } else {
        usage();
    }

    $snapAfter = customerTotals($db, (string) $local['account_no'], null);
    printBalances($snapAfter, 'After credit');
    $delta = (int) $snapAfter['total_paise'] - (int) $snapBefore['total_paise'];
    echo 'Total balance change: '.moneyPaise($delta).($delta > 0 ? " (credited)\n" : " (no change — already paid or failed)\n");
    exit($delta > 0 || ($local['status'] ?? '') === 'PAID' ? 0 : 2);
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: '.$e->getMessage()."\n");
    if (str_contains($e->getMessage(), 'actively refused') || str_contains($e->getMessage(), 'Connection refused')) {
        fwrite(STDERR, "Hint: start MySQL, then run from changes5:\n  php -S 127.0.0.1:8086 -t public public/router.php\n");
    }
    exit(1);
}