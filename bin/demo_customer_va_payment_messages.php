<?php
declare(strict_types=1);
/**
 * changes11 demo. Prints the customer-facing message for every payment outcome.
 * Read-only: no database, no network, no money, no live data.
 *   php bin/demo_customer_va_payment_messages.php
 */
require dirname(__DIR__) . '/src/bootstrap.php';

use Jayalakshmi\Domain\CustomerVaPaymentStatus;

$rows = [
    ['Paid and credited',            'POSTED', ''],
    ['Just received, crediting',     'RECEIVED', ''],
    ['Bank not confirmed yet',       'PENDING_VERIFICATION', 'BANK_STATUS_NOT_FINAL'],
    ['Paid to a closed account',     'SUSPENSE', 'QR_NOT_ACTIVE'],
    ['Under / over payment, held',   'SUSPENSE', 'OVERPAYMENT'],
    ['Could not be matched',         'EXCEPTION', 'UNKNOWN_QR'],
    ['Zero / bad amount (failed)',   'EXCEPTION', 'INVALID_AMOUNT'],
    ['Duplicate payment id',         'DUPLICATE', ''],
];
echo str_repeat('=', 78), "\nCUSTOMER DASHBOARD MESSAGES: VIRTUAL ACCOUNT PAYMENTS\n", str_repeat('=', 78), "\n";
foreach ($rows as [$label, $status, $reason]) {
    [$state, $title, $message] = CustomerVaPaymentStatus::describe($status, $reason);
    printf("\n%-28s [%s]\n  %s\n  %s\n", $label, $state, $title, wordwrap($message, 72, "\n  "));
}
foreach ([['Refund started', 'REFUND', 'OPEN'], ['Refund settled', 'REFUND', 'CLOSED'],
          ['Needs manual review', 'REQUIRES_REVIEW', 'OPEN']] as [$label, $kind, $st]) {
    [$state, $title, $message] = CustomerVaPaymentStatus::describeException($kind, $st);
    printf("\n%-28s [%s]\n  %s\n  %s\n", $label, $state, $title, wordwrap($message, 72, "\n  "));
}
echo "\nDone. Nothing was written.\n";
