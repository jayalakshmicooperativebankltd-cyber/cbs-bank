<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\Env;
final class SandboxBankAdapter implements BankAdapterInterface {
    public function code(): string{return 'JLK_SANDBOX';} public function ready(): bool{return true;}
    public function validateBeneficiary(array $beneficiary): array{return ['status'=>'SUCCESS','verified'=>true,'test_mode'=>true];}
    public function submitTransfer(array $transfer): array{return ['status'=>'PENDING','provider_reference'=>Util::ref('TESTBANK'),'test_mode'=>true];}
    public function transferStatus(string $providerReference): array{return ['status'=>'PENDING','provider_reference'=>$providerReference,'test_mode'=>true];}
    public function balance(): array{return ['status'=>'SUCCESS','available_balance'=>0,'test_mode'=>true];}
    public function statement(string $from,string $to): array{return ['status'=>'SUCCESS','rows'=>[],'test_mode'=>true];}
    public function verifyWebhook(string $payload,string $signature,array $headers=[]): bool{$secret=Env::get('BANK_WEBHOOK_SECRET','sandbox-secret')??'sandbox-secret';$expected=hash_hmac('sha256',$payload,$secret);return hash_equals($expected,$signature);}
    public function createVirtualAccount(array $member): array{return ['status'=>'BANK_PENDING','message'=>'Sandbox does not fabricate an active bank VA. Connect the live bank adapter for confirmed allocation.','test_mode'=>true];}
    public function createDynamicQr(array $order): array{$tr=(string)($order['qr_ref']??$order['target_reference']??Util::ref('QR'));$tn=(string)($order['display_name']??'JAYALAKSHMI TEST');$payload='upi://pay?pa=test@upi&pn='.rawurlencode($tn).'&tr='.rawurlencode($tr).'&tn='.rawurlencode((string)($order['target_type']??'CBS QR'));$amt=(float)($order['amount']??0);if($amt>0)$payload.='&am='.rawurlencode(number_format($amt,2,'.',''));return ['status'=>'SUCCESS','qr_payload'=>$payload,'provider_reference'=>'SBX-'.$tr,'test_mode'=>true];}
}
