<?php
declare(strict_types=1);
namespace Jayalakshmi\Zjmacs;

final class VirtualAccountService
{
    private Audit $audit;
    public function __construct(private \PDO $db, private CbsAdapterInterface $cbs)
    {
        $this->audit = new Audit($db);
    }

    /** Favorite number is RESERVED locally; actual bank VA activation is separate. */
    public function reserve(string $customerId, string $cbsAccountId, string $tenDigits, array $actor,
                            bool $allowLegacyIds = false): array
    {
        AccessControl::requireRole($actor, ['STAFF','BRANCH_ADMIN','SUPER_ADMIN']);
        Validation::customerId($customerId, $allowLegacyIds);
        Validation::accountId($cbsAccountId);
        $vaNumber = Validation::virtualNumber(Validation::PREFIX . Validation::suffix($tenDigits));
        $account = $this->cbs->getAccount($cbsAccountId);
        if (!hash_equals((string)$account['customer_id'], $customerId)) throw new \RuntimeException('Customer/account mismatch.');
        if (($account['status'] ?? '') !== 'ACTIVE') throw new \RuntimeException('CBS account not active.');
        AccessControl::branch($actor, (string)$account['branch_id']);
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("INSERT INTO zjmacs_virtual_accounts
             (va_number,va_suffix,customer_id,cbs_account_id,branch_id,state,requested_by)
             VALUES (?,?,?,?,?,'RESERVED',?)");
            $stmt->execute([$vaNumber,$tenDigits,$customerId,$cbsAccountId,(string)$account['branch_id'],(string)$actor['id']]);
            $id = (int)$this->db->lastInsertId();
            $this->audit->log('VA_RESERVED',$cbsAccountId,$actor,['va_number'=>$vaNumber]);
            $this->db->commit();
            return ['id'=>$id,'va_number'=>$vaNumber,'bank_state'=>'RESERVED',
                    'notice'=>'Not payable externally until bank confirmation.'];
        } catch (\PDOException $e) {
            $this->db->rollBack();
            if ($e->getCode() === '23000') throw new \DomainException('Favorite digits or CBS account already allocated.', 0, $e);
            throw $e;
        } catch (\Throwable $e) {
            $this->db->rollBack(); throw $e;
        }
    }

    public function requestBankProvision(int $vaId, string $provider, string $requestReference, array $actor): void
    {
        AccessControl::requireRole($actor, ['BRANCH_ADMIN','SUPER_ADMIN']);
        if (trim($provider)==='' || trim($requestReference)==='') throw new \InvalidArgumentException('Bank provider and request reference required.');
        $this->db->beginTransaction();
        try {
            $va=$this->findLocked($vaId);
            AccessControl::branch($actor,(string)$va['branch_id']);
            if ($va['state']!=='RESERVED' && $va['state']!=='REJECTED') throw new \RuntimeException('VA cannot be submitted in current state.');
            $s=$this->db->prepare("UPDATE zjmacs_virtual_accounts SET state='PENDING_BANK',bank_provider=?,bank_reference=?,bank_requested_by=? WHERE id=?");
            $s->execute([$provider,$requestReference,(string)$actor['id'],$vaId]);
            $this->audit->log('VA_BANK_REQUEST',$va['cbs_account_id'],$actor,['va_id'=>$vaId,'request_ref'=>$requestReference]);
            $this->db->commit();
        } catch (\Throwable $e) {$this->db->rollBack(); throw $e;}
    }

    /** Only after real bank CMS confirmation, with distinct checker. */
    public function confirmBankProvision(int $vaId, string $bankConfirmationRef, array $actor): void
    {
        AccessControl::requireRole($actor, ['CHECKER','SUPER_ADMIN']);
        if (trim($bankConfirmationRef)==='') throw new \InvalidArgumentException('Real bank confirmation reference required.');
        $this->db->beginTransaction();
        try {
            $va=$this->findLocked($vaId);
            AccessControl::branch($actor,(string)$va['branch_id']);
            if ($va['state']!=='PENDING_BANK') throw new \RuntimeException('Must be bank pending.');
            if (hash_equals((string)$va['requested_by'], (string)$actor['id']) ||
                hash_equals((string)$va['bank_requested_by'], (string)$actor['id'])) {
                throw new \RuntimeException('Maker/requester cannot confirm own VA.');
            }
            $s=$this->db->prepare("UPDATE zjmacs_virtual_accounts SET state='ACTIVE',bank_reference=?,confirmed_by=?,confirmed_at=UTC_TIMESTAMP() WHERE id=?");
            $s->execute([$bankConfirmationRef,(string)$actor['id'],$vaId]);
            $this->audit->log('VA_BANK_CONFIRMED',$va['cbs_account_id'],$actor,['va_id'=>$vaId,'bank_ref'=>$bankConfirmationRef]);
            $this->db->commit();
        } catch (\Throwable $e) {$this->db->rollBack(); throw $e;}
    }

    public function findByAccount(string $cbsAccountId): ?array
    {
        Validation::accountId($cbsAccountId);
        $s=$this->db->prepare('SELECT * FROM zjmacs_virtual_accounts WHERE cbs_account_id=? LIMIT 1');
        $s->execute([$cbsAccountId]); return $s->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    private function findLocked(int $id): array
    {
        $s=$this->db->prepare('SELECT * FROM zjmacs_virtual_accounts WHERE id=? FOR UPDATE');
        $s->execute([$id]); $row=$s->fetch(\PDO::FETCH_ASSOC);
        if (!$row) throw new \RuntimeException('VA not found.');
        return $row;
    }
}
