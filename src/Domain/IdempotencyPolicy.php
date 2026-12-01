<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
final class IdempotencyPolicy {
    public static function requireKey(?string $key): string {
        $key=trim((string)$key);
        if($key==='')throw new \InvalidArgumentException('Idempotency key required');
        if(strlen($key)>96)throw new \InvalidArgumentException('Idempotency key must not exceed 96 characters');
        return $key;
    }
}
