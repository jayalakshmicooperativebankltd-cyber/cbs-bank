<?php
declare(strict_types=1);
namespace Jayalakshmi\Zjmacs;

/** Bridge into the EXISTING V7 customer/account/ledger services (no new ledger). */
interface CbsAdapterInterface
{
    /** Return owner name from KYC master, NEVER from bank mother-account label.
     * Keys: cbs_account_id, customer_id, holder_name, branch_id, status.
     * Throw on missing or unauthorized account. */
    public function getAccount(string $cbsAccountId): array;

    /** List POSTED ledger items for one CBS account (all others must be excluded).
     * Each row: date, details, reference, debit, credit, balance, status='POSTED'.
     * Values monetary strings, ascending (posting time, voucher sequence). */
    public function getPostedTransactions(string $cbsAccountId, string $from, string $to): array;

    /** Opening balance immediately before requested start date. String decimal. */
    public function getOpeningBalance(string $cbsAccountId, string $from): string;

    /** Existing CBS cleared/available balance, before local hold deduction. */
    public function getAvailableBalance(string $cbsAccountId): string;
}
