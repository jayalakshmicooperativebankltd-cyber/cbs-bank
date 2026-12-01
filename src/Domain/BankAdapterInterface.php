<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
interface BankAdapterInterface {
    public function code(): string;
    public function ready(): bool;
    public function validateBeneficiary(array $beneficiary): array;
    public function submitTransfer(array $transfer): array;
    public function transferStatus(string $providerReference): array;
    public function balance(): array;
    public function statement(string $from,string $to): array;
    public function verifyWebhook(string $payload,string $signature,array $headers=[]): bool;
    public function createVirtualAccount(array $member): array;
    public function createDynamicQr(array $order): array;
}
