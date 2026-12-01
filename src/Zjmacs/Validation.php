<?php
declare(strict_types=1);
namespace Jayalakshmi\Zjmacs;

final class Validation
{
    public const PREFIX = 'ZJMACS';
    public static function suffix(string $suffix): string
    {
        if (!preg_match('/^[0-9]{10}$/D', $suffix)) {
            throw new \InvalidArgumentException('Favorite number must be EXACTLY 10 digits.');
        }
        return $suffix; // Keep leading zeros; never cast to int.
    }
    public static function virtualNumber(string $value): string
    {
        if (!preg_match('/^ZJMACS[0-9]{10}$/D', $value) || strlen($value) !== 16) {
            throw new \InvalidArgumentException('VA must be ZJMACS plus exactly 10 digits (16 characters).');
        }
        return $value;
    }
    public static function customerId(string $id, bool $legacyAllow9To16 = false): string
    {
        $regex = $legacyAllow9To16 ? '/^[0-9]{9,16}$/D' : '/^[0-9]{9}$/D';
        if (!preg_match($regex, $id)) {
            throw new \InvalidArgumentException('Customer ID must be 9 digits (legacy exception at most 16).');
        }
        return $id;
    }
    public static function accountId(string $id): string
    {
        if (!preg_match('/^[A-Za-z0-9._\-]{1,64}$/D', $id)) {
            throw new \InvalidArgumentException('Invalid CBS account reference.');
        }
        return $id;
    }
    public static function date(string $date): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException('Date must be YYYY-MM-DD.');
        }
        return $date;
    }
    public static function dateRange(string $from, string $to): void
    {
        self::date($from); self::date($to);
        if ($from > $to) throw new \InvalidArgumentException('Invalid date range.');
        // Guard against accidental unlimited data disclosures.
        if ((new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > 366) {
            throw new \InvalidArgumentException('Maximum one year per statement request.');
        }
    }
    public static function amount(string $amount): string
    {
        if (!preg_match('/^(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/D', $amount) || (float)$amount <= 0) {
            throw new \InvalidArgumentException('Invalid positive amount.');
        }
        return $amount;
    }
    public static function paise(string $amount): int
    {
        if (!preg_match('/^(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/D', $amount)) {
            throw new \InvalidArgumentException('Amount exceeds secure parser limits.');
        }
        [$rupees, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        return (int)$rupees * 100 + (int)str_pad($fraction, 2, '0');
    }
}
