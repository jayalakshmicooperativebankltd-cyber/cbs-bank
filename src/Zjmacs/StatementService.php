<?php
declare(strict_types=1);
namespace Jayalakshmi\Zjmacs;

final class StatementService
{
    private Audit $audit;
    public function __construct(private \PDO $db,private CbsAdapterInterface $cbs)
    {
        $this->audit=new Audit($db);
    }

    public function customerStatement(string $accountId,string $from,string $to,array $actor): array
    {
        Validation::accountId($accountId); Validation::dateRange($from,$to);
        $account=$this->cbs->getAccount($accountId);
        AccessControl::ownerOrStaff($actor,$account);
        $result=$this->assemble($account,$from,$to,null);
        $this->audit->log('STATEMENT_VIEW',$accountId,$actor,['from'=>$from,'to'=>$to]);
        return $result;
    }

    /** Legal response uses an APPROVED request fixed to one va_id, date range.
     * No generic police search, no mother-account data exposure. */
    public function authorizedCaseStatement(int $disclosureId,array $actor): array
    {
        AccessControl::requireRole($actor,['COMPLIANCE','SUPER_ADMIN']);
        $s=$this->db->prepare('SELECT d.*,v.cbs_account_id,v.va_number FROM zjmacs_legal_disclosures d JOIN zjmacs_virtual_accounts v ON v.id=d.va_id WHERE d.id=? AND d.status=? LIMIT 1');
        $s->execute([$disclosureId,'AUTHORIZED']); $d=$s->fetch(\PDO::FETCH_ASSOC);
        if (!$d || !$d['approved_by']) throw new \RuntimeException('Legal disclosure not authorized.');
        $account=$this->cbs->getAccount((string)$d['cbs_account_id']);
        $out=$this->assemble($account,(string)$d['range_from'],(string)$d['range_to'],[
            'case_reference'=>$d['case_reference'],'request_reference'=>$d['request_reference'],
            'issuing_authority'=>$d['issuing_authority'],'legal_basis'=>$d['legal_basis'],
            'va_number'=>$d['va_number']]);
        $this->audit->log('LEGAL_STATEMENT_EXPORT',(string)$d['cbs_account_id'],$actor,['disclosure_id'=>$disclosureId]);
        return $out;
    }

    public function draftLegalDisclosure(string $accountId,string $caseRef,string $requestRef,
       string $authority,string $legalBasis,string $from,string $to,array $actor): int
    {
        AccessControl::requireRole($actor,['COMPLIANCE','SUPER_ADMIN']);
        Validation::accountId($accountId); Validation::dateRange($from,$to);
        foreach ([$caseRef,$requestRef,$authority,$legalBasis] as $v) if (trim($v)==='') throw new \InvalidArgumentException('Authority, case, order and basis required.');
        $s=$this->db->prepare('SELECT id FROM zjmacs_virtual_accounts WHERE cbs_account_id=? LIMIT 1');
        $s->execute([$accountId]); $id=$s->fetchColumn();
        if (!$id) throw new \RuntimeException('VA account not found.');
        $s=$this->db->prepare('INSERT INTO zjmacs_legal_disclosures (va_id,case_reference,request_reference,issuing_authority,legal_basis,range_from,range_to,requested_by) VALUES (?,?,?,?,?,?,?,?)');
        $s->execute([$id,$caseRef,$requestRef,$authority,$legalBasis,$from,$to,(string)$actor['id']]);
        $created=(int)$this->db->lastInsertId();
        $this->audit->log('LEGAL_DISCLOSURE_DRAFT',$accountId,$actor,['disclosure_id'=>$created,'case_reference'=>$caseRef]);
        return $created;
    }

    public function approveLegalDisclosure(int $id,array $actor): void
    {
        AccessControl::requireRole($actor,['SUPER_ADMIN']);
        $this->db->beginTransaction();
        try {
            $s=$this->db->prepare('SELECT d.*,v.cbs_account_id FROM zjmacs_legal_disclosures d JOIN zjmacs_virtual_accounts v ON v.id=d.va_id WHERE d.id=? FOR UPDATE');
            $s->execute([$id]); $d=$s->fetch(\PDO::FETCH_ASSOC);
            if (!$d || $d['status']!=='DRAFT') throw new \RuntimeException('Disclosure not in DRAFT.');
            if (hash_equals((string)$d['requested_by'],(string)$actor['id'])) throw new \RuntimeException('Same user cannot request and approve.');
            $s=$this->db->prepare("UPDATE zjmacs_legal_disclosures SET status='AUTHORIZED',approved_by=?,approved_at=UTC_TIMESTAMP() WHERE id=?");
            $s->execute([(string)$actor['id'],$id]);
            $this->audit->log('LEGAL_DISCLOSURE_APPROVED',$d['cbs_account_id'],$actor,['disclosure_id'=>$id]);
            $this->db->commit();
        } catch (\Throwable $e) {$this->db->rollBack(); throw $e;}
    }

    private function assemble(array $account,string $from,string $to,?array $legal): array
    {
        $id=(string)$account['cbs_account_id'];
        if (empty($account['holder_name']) || empty($account['customer_id']) || empty($account['branch_id'])) {
            throw new \RuntimeException('CBS KYC account data incomplete; cannot issue statement.');
        }
        $s=$this->db->prepare('SELECT va_number FROM zjmacs_virtual_accounts WHERE cbs_account_id=? LIMIT 1');
        $s->execute([$id]); $va=$s->fetchColumn();
        $rows=$this->cbs->getPostedTransactions($id,$from,$to);
        if (count($rows)>10000) throw new \RuntimeException('Too many transactions; narrow the date range.');
        $clean=[];
        foreach ($rows as $r) {
            if (($r['status'] ?? null)!=='POSTED') throw new \RuntimeException('Adapter returned non-posted transaction.');
            foreach (['date','details','reference','debit','credit','balance'] as $k) {
                if (!array_key_exists($k,$r)) throw new \RuntimeException('Ledger row missing '.$k);
            }
            $postedOn=substr((string)$r['date'],0,10);
            Validation::date($postedOn);
            if ($postedOn<$from || $postedOn>$to) throw new \RuntimeException('Adapter returned transaction outside requested range.');
            $clean[]=$r;
        }
        return ['society'=>'JAYALAKSHMI MUTUALLY AIDED CO-OPERATIVE THRIFT & CREDIT SOCIETY LTD.',
          'account_id'=>$id,'customer_id'=>(string)$account['customer_id'],
          'holder_name'=>(string)$account['holder_name'],'branch_id'=>(string)$account['branch_id'],
          'virtual_account'=>$va?:'', 'from'=>$from,'to'=>$to,
          'opening_balance'=>$this->cbs->getOpeningBalance($id,$from),
          'entries'=>$clean,'legal'=>$legal,'generated_at'=>gmdate('Y-m-d H:i:s').' UTC'];
    }
}
