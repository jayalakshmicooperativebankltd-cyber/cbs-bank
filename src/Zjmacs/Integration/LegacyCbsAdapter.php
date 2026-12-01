<?php
declare(strict_types=1);
/**
 * Real V7 binding for the ZJMACS virtual-account add-on.
 * Reads the EXISTING Jayalakshmi CBS schema (accounts / customers / journal_entries /
 * journal_lines). It NEVER writes to the CBS ledger and NEVER touches a bank mother account.
 *
 * Identity mapping:
 *  - cbs_account_id  = accounts.account_no (external string reference, UNIQUE)
 *  - customer_id     = the internal customers.id zero-padded to 9 digits (leading zeros kept),
 *                      matching the ZJMACS "9 numeric digits" rule.
 *  - holder_name     = customers.name (KYC owner), never the account title / mother label.
 */
namespace Jayalakshmi\Zjmacs\Integration;

use Jayalakshmi\Zjmacs\CbsAdapterInterface;
use Jayalakshmi\Core\Database;

final class LegacyCbsAdapter implements CbsAdapterInterface
{
    public function __construct(private Database $cbs) {}

    /** Zero-pad the internal numeric customer id to the canonical 9-digit CBS id. */
    public static function customerRef(int $customerId): string
    {
        return str_pad((string)$customerId, 9, '0', STR_PAD_LEFT);
    }

    public function getAccount(string $cbsAccountId): array
    {
        $row = $this->cbs->fetchOne(
            "SELECT a.id, a.account_no, a.customer_id, a.branch_id, a.status,
                    c.name AS holder_name
               FROM accounts a
               JOIN customers c ON c.id = a.customer_id
              WHERE a.account_no = ? LIMIT 1",
            [$cbsAccountId]
        );
        if (!$row) {
            throw new \RuntimeException('CBS account not found or not accessible.');
        }
        $status = strtoupper((string)($row['status'] ?? ''));
        if ($status === 'OPEN') $status = 'ACTIVE';
        return [
            'cbs_account_id' => (string)$row['account_no'],
            'customer_id'    => self::customerRef((int)$row['customer_id']),
            'holder_name'    => (string)$row['holder_name'],
            'branch_id'      => (string)(int)$row['branch_id'],
            'status'         => $status,
        ];
    }

    public function getPostedTransactions(string $cbsAccountId, string $from, string $to): array
    {
        $accountDbId = $this->accountDbId($cbsAccountId);
        $rows = $this->cbs->fetchAll(
            "SELECT e.business_date, e.description, e.reference, l.side, l.amount_paise
               FROM journal_lines l
               JOIN journal_entries e ON e.id = l.entry_id
              WHERE l.account_id = ?
                AND e.business_date >= ? AND e.business_date <= ?
              ORDER BY e.business_date ASC, l.id ASC",
            [$accountDbId, $from, $to]
        );
        $running = $this->openingPaise($accountDbId, $from);
        $out = [];
        foreach ($rows as $r) {
            $amt    = (int)$r['amount_paise'];
            $credit = strtoupper((string)$r['side']) === 'CR';
            $running += $credit ? $amt : -$amt;
            $out[] = [
                'date'      => (string)$r['business_date'],
                'details'   => (string)($r['description'] ?? ''),
                'reference' => (string)($r['reference'] ?? ''),
                'debit'     => $credit ? '' : $this->money($amt),
                'credit'    => $credit ? $this->money($amt) : '',
                'balance'   => $this->money($running),
                'status'    => 'POSTED',
            ];
        }
        return $out;
    }

    public function getOpeningBalance(string $cbsAccountId, string $from): string
    {
        return $this->money($this->openingPaise($this->accountDbId($cbsAccountId), $from));
    }

    public function getAvailableBalance(string $cbsAccountId): string
    {
        $row = $this->cbs->fetchOne('SELECT balance_paise FROM accounts WHERE account_no=? LIMIT 1', [$cbsAccountId]);
        if (!$row) throw new \RuntimeException('CBS account balance not found.');
        return $this->money((int)$row['balance_paise']);
    }

    /** Opening balance (in paise) strictly BEFORE $from: current balance minus everything posted on/after $from. */
    private function openingPaise(int $accountDbId, string $from): int
    {
        $acc = $this->cbs->fetchOne('SELECT balance_paise FROM accounts WHERE id=? LIMIT 1', [$accountDbId]);
        $current = (int)($acc['balance_paise'] ?? 0);
        $agg = $this->cbs->fetchOne(
            "SELECT COALESCE(SUM(CASE WHEN l.side='CR' THEN l.amount_paise ELSE -l.amount_paise END),0) AS delta
               FROM journal_lines l
               JOIN journal_entries e ON e.id = l.entry_id
              WHERE l.account_id = ? AND e.business_date >= ?",
            [$accountDbId, $from]
        );
        return $current - (int)($agg['delta'] ?? 0);
    }

    private function accountDbId(string $cbsAccountId): int
    {
        $row = $this->cbs->fetchOne('SELECT id FROM accounts WHERE account_no=? LIMIT 1', [$cbsAccountId]);
        if (!$row) throw new \RuntimeException('CBS account not found.');
        return (int)$row['id'];
    }

    /** Integer-paise -> plain decimal string "1234.56" (no float, no thousands separators). */
    private function money(int $paise): string
    {
        $sign = $paise < 0 ? '-' : '';
        $abs  = abs($paise);
        return $sign . intdiv($abs, 100) . '.' . str_pad((string)($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
