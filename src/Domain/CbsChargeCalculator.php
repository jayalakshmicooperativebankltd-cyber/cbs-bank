<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;

use InvalidArgumentException;
use OverflowException;

final class CbsChargeCalculator
{
    public static function minimumBalanceFee(int $requiredPaise, array $verifiedDailyClosePaise, ?int $capPaise = null): int
    {
        if ($requiredPaise < 0 || !$verifiedDailyClosePaise || ($capPaise !== null && $capPaise < 0)) {
            throw new InvalidArgumentException('Invalid balance policy or missing daily balances');
        }
        foreach ($verifiedDailyClosePaise as $balance) {
            if (!is_int($balance) || abs($balance) > 1000000000000) {
                throw new InvalidArgumentException('Each verified closing balance must be integer paise');
            }
        }
        $days = count($verifiedDailyClosePaise);
        if ($days > 31 || $requiredPaise > 1000000000000) {
            throw new InvalidArgumentException('Monthly balance inputs out of range');
        }
        $shortfallTotal = max(0, $requiredPaise * $days - array_sum($verifiedDailyClosePaise));
        $divisor = $days * 10000;
        $fee = intdiv($shortfallTotal * 660 + intdiv($divisor, 2), $divisor);
        return $capPaise === null ? $fee : min($fee, $capPaise);
    }

    /** Verified provider charge + markup (default 1000 bps = 10%), rounded half-up to paise. 0 when the provider charged nothing. */
    public static function onlinePlatformCharge(int $providerChargePaise, int $markupBps = 1000): int
    {
        if ($providerChargePaise < 0 || $providerChargePaise > 1000000000000 || $markupBps < 0 || $markupBps > 10000) {
            throw new InvalidArgumentException('Invalid provider charge or markup');
        }
        return intdiv($providerChargePaise * (10000 + $markupBps) + 5000, 10000);
    }

    public static function penaltyForPeriods(array $periods, int $contractRateBps, bool $dailyFinance = false): int
    {
        if ($contractRateBps < 0 || $contractRateBps > 10000) {
            throw new InvalidArgumentException('Invalid annual contract rate');
        }
        // A 24% contract uses 2400/10 bps. Daily Finance uses 292 bps.
        $penaltyTenthsBps = $dailyFinance ? 2920 : $contractRateBps;
        $numerator = 0;
        foreach ($periods as $period) {
            $principal = $period['overdue_principal_paise'];
            $days = $period['eligible_days'];
            if (!is_int($principal) || !is_int($days) || $principal < 0 || $principal > 1000000000000 || $days < 0 || $days > 3660) {
                throw new InvalidArgumentException('Invalid overdue principal or eligible days');
            }
            $segment = $principal * $days * $penaltyTenthsBps;
            if (!is_int($segment) || $segment > PHP_INT_MAX - $numerator - 18250000) {
                throw new OverflowException('Penalty exceeds supported range');
            }
            $numerator += $segment;
        }
        return intdiv($numerator + 18250000, 36500000);
    }
}
