<?php
declare(strict_types=1);
// Copy this file to a bank-specific file only after the bank supplies official API specifications, credentials and UAT access.
// Set BANK_ADAPTER_FILE and BANK_ADAPTER_CLASS in .env. Do not put secrets in this source file.
namespace Jayalakshmi\Integrations;
use Jayalakshmi\Domain\BankAdapterInterface;
final class RealBankAdapterTemplate implements BankAdapterInterface {
    public function code(): string { return 'REPLACE_WITH_BANK_CODE'; }
    public function ready(): bool { return false; }
    public function validateBeneficiary(array $beneficiary): array { throw new \RuntimeException('Bank implementation required'); }
    public function submitTransfer(array $transfer): array { throw new \RuntimeException('Bank implementation required'); }
    public function transferStatus(string $providerReference): array { throw new \RuntimeException('Bank implementation required'); }
    public function balance(): array { throw new \RuntimeException('Bank implementation required'); }
    public function statement(string $from,string $to): array { throw new \RuntimeException('Bank implementation required'); }
    public function verifyWebhook(string $payload,string $signature,array $headers=[]): bool { return false; }
    public function createVirtualAccount(array $member): array { throw new \RuntimeException('Bank implementation required'); }
    public function createDynamicQr(array $order): array { throw new \RuntimeException('Bank implementation required'); }
}
