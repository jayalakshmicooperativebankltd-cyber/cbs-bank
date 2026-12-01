<?php
declare(strict_types=1);
namespace Jayalakshmi\Zjmacs;

final class CyberHoldService
{
    private Audit $audit;
    public function __construct(private \PDO $db)
    {
        $this->audit = new Audit($db);
    }
    /** Local hold ONLY on mapped CBS customer account. Authority and reference mandatory. */
    public function place(string $cbsAccountId, string $caseRef, string $authority,
                          string $documentRef, string $directionDate, string $kind,
                          ?string $amount, array $actor): int
    {
        AccessControl::requireRole($actor,['COMPLIANCE','SUPER_ADMIN']);
        Validation::accountId($cbsAccountId);
        Validation::date($directionDate);
        if (!in_array($kind,['AMOUNT','FULL_DEBIT'],true)) throw new \InvalidArgumentException('Hold kind must be AMOUNT or FULL_DEBIT.');
        foreach ([$caseRef,$authority,$documentRef] as $v) if (trim($v)==='') throw new \InvalidArgumentException('Case, authority and document proof required.');
        if ($kind==='AMOUNT') Validation::amount((string)$amount);
        if ($kind==='FULL_DEBIT' && $amount!==null) throw new \InvalidArgumentException('Full debit hold does not accept amount.');
        $this->db->beginTransaction();
        try {
            $va=$this->lockVa($cbsAccountId);
            $s=$this->db->prepare('INSERT INTO zjmacs_cyber_holds (va_id,case_reference,issuing_authority,document_reference,direction_date,hold_kind,amount,created_by) VALUES (?,?,?,?,?,?,?,?)');
            $s->execute([$va['id'],$caseRef,$authority,$documentRef,$directionDate,$kind,$amount,(string)$actor['id']]);
            $id=(int)$this->db->lastInsertId();
            $this->audit->log('CYBER_HOLD_PLACED',$cbsAccountId,$actor,['hold_id'=>$id,'case_reference'=>$caseRef,'kind'=>$kind,'amount'=>$amount]);
            $this->db->commit(); return $id;
        } catch (\Throwable $e) {$this->db->rollBack(); throw $e;}
    }

    public function requestRelease(int $holdId, string $releaseDocument, array $actor): void
    {
        AccessControl::requireRole($actor,['COMPLIANCE','SUPER_ADMIN']);
        if (trim($releaseDocument)==='') throw new \InvalidArgumentException('Release authority document required.');
        $this->db->beginTransaction();
        try {
            $vaId=$this->getHoldVaId($holdId);
            $this->lockVaById($vaId);
            $hold=$this->holdLocked($holdId);
            if ($hold['status']!=='ACTIVE') throw new \RuntimeException('Hold not active.');
            $s=$this->db->prepare("UPDATE zjmacs_cyber_holds SET status='RELEASE_PENDING',release_requested_by=?,release_document_reference=? WHERE id=?");
            $s->execute([(string)$actor['id'],$releaseDocument,$holdId]);
            $this->audit->log('HOLD_RELEASE_REQUESTED',$hold['cbs_account_id'],$actor,['hold_id'=>$holdId]);
            $this->db->commit();
        } catch (\Throwable $e) {$this->db->rollBack(); throw $e;}
    }

    public function approveRelease(int $holdId, array $actor): void
    {
        AccessControl::requireRole($actor,['SUPER_ADMIN']);
        $this->db->beginTransaction();
        try {
            $vaId=$this->getHoldVaId($holdId);
            $this->lockVaById($vaId);
            $hold=$this->holdLocked($holdId);
            if ($hold['status']!=='RELEASE_PENDING') throw new \RuntimeException('Release is not pending.');
            if (hash_equals((string)$hold['release_requested_by'],(string)$actor['id'])) throw new \RuntimeException('Maker-checker separation required.');
            $s=$this->db->prepare("UPDATE zjmacs_cyber_holds SET status='RELEASED',released_by=?,released_at=UTC_TIMESTAMP() WHERE id=?");
            $s->execute([(string)$actor['id'],$holdId]);
            $this->audit->log('CYBER_HOLD_RELEASED',$hold['cbs_account_id'],$actor,['hold_id'=>$holdId]);
            $this->db->commit();
        } catch (\Throwable $e) {$this->db->rollBack(); throw $e;}
    }

    /** MUST call from existing debit posting transaction, before ledger posting.
     * Caller must use the same PDO connection and transaction; existing ledger must
     * lock the mapped account for all debit and hold operations to avoid race.
     */
    public function assertDebitAllowedInsideTransaction(string $cbsAccountId, string $debitAmount,
                                                         string $cbsAvailableBalance): void
    {
        if (!$this->db->inTransaction()) throw new \LogicException('Debit guard requires active ledger posting transaction.');
        Validation::amount($debitAmount);
        $va=$this->lockVa($cbsAccountId); // serializes all VA hold changes with debit preflight
        $s=$this->db->prepare("SELECT hold_kind, amount FROM zjmacs_cyber_holds WHERE va_id=? AND status IN ('ACTIVE','RELEASE_PENDING') FOR UPDATE");
        $s->execute([$va['id']]);
        $held=0;
        foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            if ($r['hold_kind']==='FULL_DEBIT') throw new \DomainException('Cyber hold: debit blocked on this account.');
            $held += Validation::paise((string)$r['amount']);
        }
        $available=Validation::paise($cbsAvailableBalance);
        $needed=Validation::paise($debitAmount);
        if ($available - $held < $needed) throw new \DomainException('Insufficient unheld balance for this account.');
    }

    private function lockVa(string $accountId): array
    {
        $s=$this->db->prepare('SELECT * FROM zjmacs_virtual_accounts WHERE cbs_account_id=? FOR UPDATE');
        $s->execute([$accountId]); $va=$s->fetch(\PDO::FETCH_ASSOC);
        if (!$va) throw new \RuntimeException('Account is not VA mapped. Fail closed until mapping verified.');
        return $va;
    }
    private function lockVaById(int $vaId): void
    {
        $s=$this->db->prepare('SELECT id FROM zjmacs_virtual_accounts WHERE id=? FOR UPDATE');
        $s->execute([$vaId]);
        if (!$s->fetchColumn()) throw new \RuntimeException('VA not found.');
    }
    private function getHoldVaId(int $id): int
    {
        $s=$this->db->prepare('SELECT va_id FROM zjmacs_cyber_holds WHERE id=?');
        $s->execute([$id]); $vaId=$s->fetchColumn();
        if (!$vaId) throw new \RuntimeException('Hold not found.');
        return (int)$vaId;
    }
    private function holdLocked(int $id): array
    {
        $s=$this->db->prepare('SELECT h.*,v.cbs_account_id FROM zjmacs_cyber_holds h JOIN zjmacs_virtual_accounts v ON v.id=h.va_id WHERE h.id=? FOR UPDATE');
        $s->execute([$id]); $row=$s->fetch(\PDO::FETCH_ASSOC);
        if (!$row) throw new \RuntimeException('Hold not found.');
        return $row;
    }
}
