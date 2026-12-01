<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
final class NullBankAdapter implements BankAdapterInterface {
    public function code(): string{return 'BANK_H2H';} public function ready(): bool{return false;}
    private function pending(): array{return ['status'=>'PENDING_CREDENTIALS','message'=>'Official bank credentials/UAT not installed'];}
    public function validateBeneficiary(array $beneficiary): array{return $this->pending();} public function submitTransfer(array $transfer): array{return $this->pending();} public function transferStatus(string $providerReference): array{return $this->pending();} public function balance(): array{return $this->pending();} public function statement(string $from,string $to): array{return $this->pending();} public function verifyWebhook(string $payload,string $signature,array $headers=[]): bool{return false;} public function createVirtualAccount(array $member): array{return $this->pending();} public function createDynamicQr(array $order): array{return $this->pending();}
}
