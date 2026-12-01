<?php
declare(strict_types=1);
/**
 * changes11: customer-facing Virtual Account payment status.
 * Offline test. No database, no network, no money. Run:  php tests/customer_va_payment_status_test.php
 */
require dirname(__DIR__) . '/src/bootstrap.php';

use Jayalakshmi\Domain\CustomerVaPaymentStatus;

$pass = 0; $fail = 0;
$check = function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name" . ($detail !== '' ? " -- $detail" : '') . "\n"; }
};

$cases = [
    ['POSTED', '', 'PAID'],
    ['RECEIVED', '', 'PENDING'],
    ['PENDING_VERIFICATION', 'BANK_STATUS_NOT_FINAL', 'PENDING'],
    ['SUSPENSE', 'QR_NOT_ACTIVE', 'ATTENTION'],
    ['SUSPENSE', 'OVERPAYMENT', 'ATTENTION'],
    ['EXCEPTION', 'UNKNOWN_QR', 'ATTENTION'],
    ['EXCEPTION', 'INVALID_AMOUNT', 'FAILED'],
    ['DUPLICATE', '', 'PAID'],
    ['SOMETHING_NEW', '', 'PENDING'],
];
foreach ($cases as [$status, $reason, $want]) {
    [$state, $title, $msg] = CustomerVaPaymentStatus::describe($status, $reason);
    $check("state $status/$reason = $want", $state === $want, "got $state");
    $check("wording $status/$reason is friendly", $title !== '' && strlen($msg) > 25
        && !preg_match('/[A-Z]{3,}_[A-Z]{3,}/', $title . ' ' . $msg), "leaked internal code: $msg");
}

[$s, , $m] = CustomerVaPaymentStatus::describeException('REFUND', 'OPEN');
$check('refund state', $s === 'REFUND');
$check('refund mentions bank timeline', str_contains($m, '5 to 7'));
[$s2, , ] = CustomerVaPaymentStatus::describeException('REQUIRES_REVIEW', 'OPEN');
$check('review state', $s2 === 'ATTENTION');

// Ownership: without a customer id nothing is returned.
$out = (new CustomerVaPaymentStatus())->forCustomer(['customer_id' => 0]);
$check('no customer id returns empty', $out['virtual_accounts'] === [] && $out['payments'] === []);

// No database / a missing changes10 table must degrade, never crash the dashboard.
$out2 = (new CustomerVaPaymentStatus())->forCustomer(['customer_id' => 7]);
$check('missing tables degrade safely', $out2['payments'] === [] && $out2['virtual_accounts'] === [] && $out2['note'] !== '');

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
