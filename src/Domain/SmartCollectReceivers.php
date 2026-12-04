<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;

/** Smart Collect 2.0 pure helpers: receiver extraction from a VERIFIED provider VA entity, never from payer notes. */
final class SmartCollectReceivers {
    public const METHODS = ['upi', 'bank_transfer'];

    /** Bank account is mandatory: a VPA receiver cannot be requested alone. */
    public static function receiverTypes(bool $withVpa): array { return $withVpa ? ['bank_account', 'vpa'] : ['bank_account']; }

    public static function methodAllowed(mixed $method): bool {
        return $method === null || $method === '' || in_array(strtolower((string) $method), self::METHODS, true);
    }

    /** @return array{account_numbers:string[],ifsc:?string,vpa:?string} from va.receivers[] */
    public static function fromVa(array $va): array {
        $nums = []; $ifsc = null; $vpa = null;
        foreach (is_array($va['receivers'] ?? null) ? $va['receivers'] : [] as $r) {
            if (!is_array($r)) continue;
            $n = trim((string) ($r['account_number'] ?? ''));
            if (preg_match('/^[0-9]{6,40}$/D', $n)) { $nums[] = $n; $ifsc ??= strtoupper(trim((string) ($r['ifsc'] ?? ''))) ?: null; }
            $a = strtolower(trim((string) ($r['address'] ?? '')));
            if ($vpa === null && ($r['entity'] ?? '') !== 'bank_account' && BranchSavingsQrPolicy::validVpa($a)) $vpa = $a;
        }
        return ['account_numbers' => array_values(array_unique($nums)), 'ifsc' => $ifsc, 'vpa' => $vpa];
    }

    /** Reference per method: upi -> acquirer rrn (payer VPA kept separately); bank_transfer -> bank UTR. @return array{method:string,reference:string,payer_vpa:?string} */
    public static function reference(array $payment): array {
        $a = is_array($payment['acquirer_data'] ?? null) ? $payment['acquirer_data'] : [];
        $m = strtolower(trim((string) ($payment['method'] ?? '')));
        $bt = is_array($payment['bank_transfer'] ?? null) ? (string) ($payment['bank_transfer']['utr'] ?? '') : '';
        $ref = $m === 'bank_transfer'
            ? (($a['bank_transaction_id'] ?? '') ?: $bt ?: ($a['rrn'] ?? ''))
            : (($a['rrn'] ?? '') ?: ($a['upi_transaction_id'] ?? '') ?: ($a['bank_transaction_id'] ?? ''));
        $vpa = is_array($payment['upi'] ?? null) ? trim((string) ($payment['upi']['vpa'] ?? '')) : '';
        return ['method' => $m, 'reference' => trim((string) $ref) ?: (string) ($payment['id'] ?? ''), 'payer_vpa' => $m === 'upi' && $vpa !== '' ? substr($vpa, 0, 100) : null];
    }

    public static function vpaQrPayload(string $vpa, string $name): string {
        if (!BranchSavingsQrPolicy::validVpa($vpa)) throw new \InvalidArgumentException('Invalid VPA');
        return 'upi://pay?' . http_build_query(['pa' => $vpa, 'pn' => substr(trim($name) ?: 'Jayalakshmi Society', 0, 40)], '', '&', PHP_QUERY_RFC3986);
    }
}
