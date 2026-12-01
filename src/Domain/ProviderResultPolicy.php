<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
final class ProviderResultPolicy {
    public static function decide(string $providerStatus,string $currentStatus): array {
        if($currentStatus==='SUCCESS' || $currentStatus==='FAILED') return ['post_ledger'=>false,'terminal_status'=>$currentStatus,'idempotent_replay'=>true];
        if($currentStatus!=='APPROVED_WAITING_BANK') throw new \RuntimeException('Transfer must be approved and waiting for bank result');
        $status=strtoupper($providerStatus);
        if($status==='FAILED') return ['post_ledger'=>false,'terminal_status'=>'FAILED','idempotent_replay'=>false];
        if($status==='SUCCESS') return ['post_ledger'=>true,'terminal_status'=>'SUCCESS','idempotent_replay'=>false];
        throw new \RuntimeException('Provider status must be SUCCESS or FAILED');
    }
}
