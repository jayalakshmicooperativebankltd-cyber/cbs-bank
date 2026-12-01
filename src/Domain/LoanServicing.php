<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;

use Jayalakshmi\Core\Database;
use Jayalakshmi\Core\HttpException;

final class LoanServicing {
    public function __construct(private Database $db) {}

    private function loan(int $id, array $actor): array {
        $loan=$this->db->fetchOne('SELECT * FROM loans WHERE id=? FOR UPDATE',[$id]);
        if(!$loan)throw new HttpException(404,'Loan not found');
        BranchPolicy::assertAccess($actor,(int)$loan['branch_id']);
        return $loan;
    }

    public function policy(array $input,array $actor): array {
        $code=trim((string)($input['code']??''));
        $product=$this->db->fetchOne('SELECT id FROM loan_products WHERE code=?',[$code]);
        $grace=filter_var($input['grace_days']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>365]]);
        $amount=CmsAccounting::money($input['penalty']??'0');
        if(!$product||$grace===false)throw new HttpException(400,'Select a product and enter valid grace days');
        $enabled=($input['enabled']??'')==='1'?1:0;
        $this->db->execute('INSERT INTO cbs_loan_recovery_policy(product_id,penalty_paise,grace_days,enabled) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE penalty_paise=VALUES(penalty_paise),grace_days=VALUES(grace_days),enabled=VALUES(enabled)',[$product['id'],$amount,$grace,$enabled]);
        (new AuditService($this->db))->add((int)$actor['id'],'SAVE','LOAN_RECOVERY_POLICY',(int)$product['id'],['penalty_paise'=>$amount,'grace_days'=>$grace,'enabled'=>$enabled]);
        return ['saved'=>true];
    }

    public function mandate(int $id,array $input,array $actor): array {
        return $this->db->transaction(function()use($id,$input,$actor){
            $loan=$this->loan($id,$actor);
            $account=(int)($input['account_id']??0);
            $enabled=($input['enabled']??'')==='1'?1:0;
            $ref=trim((string)($input['consent_ref']??''));
            if(!$enabled){
                $this->db->execute('UPDATE cbs_loan_mandates SET enabled=0 WHERE loan_id=?',[$id]);
            }else{
                $a=$this->db->fetchOne("SELECT id FROM accounts WHERE id=? AND customer_id=? AND branch_id=? AND account_type IN ('SAVINGS','SAVING') AND status='ACTIVE'",[$account,$loan['customer_id'],$loan['branch_id']]);
                if(!$a||strlen($ref)<4||strlen($ref)>160)throw new HttpException(400,'Active member savings account and consent reference required');
                $this->db->execute('INSERT INTO cbs_loan_mandates(loan_id,account_id,consent_ref,enabled) VALUES(?,?,?,1) ON DUPLICATE KEY UPDATE account_id=VALUES(account_id),consent_ref=VALUES(consent_ref),enabled=1',[$id,$account,$ref]);
            }
            (new AuditService($this->db))->add((int)$actor['id'],'SAVE','LOAN_MANDATE',$id,['enabled'=>$enabled,'account_id'=>$account]);
            return ['enabled'=>(bool)$enabled];
        });
    }

    public function recover(int $id): array {
        $actor=['role'=>'SUPER_ADMIN','id'=>null];
        return $this->db->transaction(function()use($id,$actor){
            $l=$this->loan($id,$actor);
            if(!in_array($l['status'],['ACTIVE','OVERDUE','CLOSED'],true))return ['eligible'=>false];
            $p=$this->db->fetchOne('SELECT * FROM cbs_loan_recovery_policy WHERE product_id=? AND enabled=1',[$l['product_id']]);
            // Accrued overdue-principal penalty (live mode only; shadow rows are never payable).
            $accrRows=LoanPenaltyAccrual::mode()==='live'?$this->db->fetchAll("SELECT id,penalty_paise FROM cbs_loan_penalty_accruals WHERE loan_id=? AND mode='live' AND paid_at IS NULL ORDER BY id FOR UPDATE",[$id]):[];
            $accr=(int)array_sum(array_map(fn($r)=>(int)$r['penalty_paise'],$accrRows));
            if(!$p&&$accr<=0)return ['eligible'=>false];
            if($p){
                $due=$this->db->fetchOne('SELECT MAX(due_date) AS last_due FROM loan_schedules WHERE loan_id=?',[$id]);
                if(empty($due['last_due'])||gmdate('Y-m-d',strtotime($due['last_due'].' UTC')+86400*(int)$p['grace_days'])>=Util::date())if($accr<=0)return ['eligible'=>false];
            }
            $penalty=$this->db->fetchOne('SELECT * FROM cbs_loan_penalties WHERE loan_id=?',[$id]);
            if($p && !$penalty && $l['status']!=='CLOSED' && (int)$l['outstanding_paise']>0 && (int)$p['penalty_paise']>0 && !empty($due['last_due']) && gmdate('Y-m-d',strtotime($due['last_due'].' UTC')+86400*(int)$p['grace_days'])<Util::date()){
                $this->db->execute('INSERT INTO cbs_loan_penalties(loan_id,amount_paise,assessed_at) VALUES(?,?,NOW())',[$id,$p['penalty_paise']]);
                (new SmsAlertService($this->db))->queue((int)$l['customer_id'],'LOAN_PENALTY:'.$id,'LOAN_PENALTY',['ref'=>$l['loan_account_no'],'amount_paise'=>(int)$p['penalty_paise']]);
                $penalty=['amount_paise'=>$p['penalty_paise'],'paid_at'=>null];
            }
            $fee=$penalty && !$penalty['paid_at']?(int)$penalty['amount_paise']:0;
            $mandate=$this->db->fetchOne('SELECT account_id FROM cbs_loan_mandates WHERE loan_id=? AND enabled=1',[$id]);
            if(!$mandate)return ['eligible'=>true,'debited'=>false];
            $sub=$l['status']==='CLOSED'?null:(new ProductSubaccounts($this->db))->accrueLoan($id,Util::date(),$actor);
            $principal=(int)$l['outstanding_paise'];
            $loanDue=$principal+(int)($sub['accrued_interest_paise']??0);
            $total=$loanDue+$fee+$accr;
            if($total<=0)return ['eligible'=>false];
            $a=$this->db->fetchOne("SELECT * FROM accounts WHERE id=? AND customer_id=? AND branch_id=? AND account_type IN ('SAVINGS','SAVING') AND status='ACTIVE' FOR UPDATE",[$mandate['account_id'],$l['customer_id'],$l['branch_id']]);
            if(!$a||(int)$a['balance_paise']<$total)return ['eligible'=>true,'debited'=>false];
            try{CmsAccounting::assertDebit($this->db,$a,$total);}catch(HttpException){return ['eligible'=>true,'debited'=>false];}
            if($loanDue>0){
                (new LoanService($this->db))->recoverSavingsInTransaction($id,$loanDue,(int)$a['id'],$actor);
            }
            if($fee>0){
                $ref=Util::ref('LNPEN');
                $ledger=new LedgerService($this->db);
                $ledger->ensureGl('GL4156','Loan Penalty Income','INCOME');
                $this->db->execute('UPDATE accounts SET balance_paise=balance_paise-? WHERE id=?',[$fee,$a['id']]);
                $ledger->post('Loan penalty recovered',[['gl_code'=>'GL2000','side'=>'DR','amount_paise'=>$fee,'account_id'=>(int)$a['id']],['gl_code'=>'GL4156','side'=>'CR','amount_paise'=>$fee]],$ref,(int)$l['branch_id'],'LOANS','LOAN_PENALTY_PAID:'.$id);
                $this->db->execute('UPDATE cbs_loan_penalties SET paid_at=NOW() WHERE loan_id=?',[$id]);
            }
            if($accr>0){
                $ref=Util::ref('LNPEN');$maxId=(int)end($accrRows)['id'];
                $ledger=new LedgerService($this->db);
                $ledger->ensureGl('GL4156','Loan Penalty Income','INCOME');
                $this->db->execute('UPDATE accounts SET balance_paise=balance_paise-? WHERE id=?',[$accr,$a['id']]);
                $ledger->post('Loan penalty (overdue principal) recovered',[['gl_code'=>'GL2000','side'=>'DR','amount_paise'=>$accr,'account_id'=>(int)$a['id']],['gl_code'=>'GL4156','side'=>'CR','amount_paise'=>$accr]],$ref,(int)$l['branch_id'],'LOANS','LOAN_PENALTY_ACCR_PAID:'.$id.':'.$maxId);
                $this->db->execute("UPDATE cbs_loan_penalty_accruals SET paid_at=NOW() WHERE loan_id=? AND mode='live' AND paid_at IS NULL AND id<=?",[$id,$maxId]);
            }
            return ['eligible'=>true,'debited'=>true,'amount_paise'=>$total];
        });
    }

    public function requestWaiver(int $id,array $input,array $actor): array {
        $amount=CmsAccounting::money($input['amount']??'0');
        $reason=trim((string)($input['reason']??''));
        if($amount<=0||$reason===''||strlen($reason)>500)throw new HttpException(400,'Enter a positive waiver and reason');
        return $this->db->transaction(function()use($id,$amount,$reason,$actor){
            $this->loan($id,$actor);
            $sub=(new ProductSubaccounts($this->db))->loanBalance($id);
            if(!$sub||$amount>(int)$sub['accrued_interest_paise'])throw new HttpException(409,'Waiver exceeds accrued unpaid interest');
            if($this->db->fetchOne("SELECT id FROM cbs_loan_waivers WHERE loan_id=? AND status='PENDING'",[$id]))throw new HttpException(409,'Pending waiver already exists');
            $request=$this->db->insert("INSERT INTO cbs_loan_waivers(loan_id,amount_paise,reason,maker,status,created_at) VALUES(?,?,?,?,'PENDING',NOW())",[$id,$amount,$reason,$actor['id']]);
            return ['id'=>$request];
        });
    }

    public function waivers(): array {
        return $this->db->fetchAll("SELECT w.*,l.loan_account_no FROM cbs_loan_waivers w JOIN loans l ON l.id=w.loan_id WHERE w.status='PENDING' ORDER BY w.id");
    }

    public function decideWaiver(int $request,array $input,array $actor): array {
        if(!in_array($input['decision']??null,['APPROVED','REJECTED'],true))throw new HttpException(400,'Invalid decision');
        return $this->db->transaction(function()use($request,$input,$actor){
            $w=$this->db->fetchOne('SELECT * FROM cbs_loan_waivers WHERE id=? FOR UPDATE',[$request]);
            if(!$w||$w['status']!=='PENDING'||(int)$w['maker']===(int)$actor['id'])throw new HttpException(409,'Independent pending decision required');
            $l=$this->loan((int)$w['loan_id'],$actor);
            if($input['decision']==='APPROVED'){
                $amount=(int)$w['amount_paise'];
                $sub=$this->db->fetchOne("SELECT * FROM product_subaccounts WHERE entity_id=? AND product_kind IN ('LOAN','GOLD_LOAN') FOR UPDATE",[$l['id']]);
                if(!$sub||$amount>(int)$sub['accrued_interest_paise'])throw new HttpException(409,'Unpaid interest changed');
                $ref=Util::ref('LNWAIVE');
                $ledger=new LedgerService($this->db);
                $ledger->ensureGl('GL5056','Loan Interest Waivers','EXPENSE');
                $ledger->post('Approved loan interest waiver',[['gl_code'=>'GL5056','side'=>'DR','amount_paise'=>$amount],['gl_code'=>'GL1210','side'=>'CR','amount_paise'=>$amount]],$ref,(int)$l['branch_id'],'LOANS','LOAN_WAIVER:'.$request);
                $this->db->execute('UPDATE product_subaccounts SET accrued_interest_paise=accrued_interest_paise-? WHERE id=?',[$amount,$sub['id']]);
                if((int)$sub['principal_paise']===0 && (int)$sub['accrued_interest_paise']===$amount){
                    $this->db->execute("UPDATE product_subaccounts SET status='CLOSED',closed_at=NOW() WHERE id=?",[$sub['id']]);
                    $this->db->execute("UPDATE loans SET status='CLOSED' WHERE id=?",[$l['id']]);(new SmsAlertService($this->db))->queue((int)$l['customer_id'],'LOAN_CLOSED:'.$l['id'],'LOAN_CLOSED',['loan_account'=>$l['loan_account_no'],'ref'=>$ref]);
                }
            }
            $this->db->execute('UPDATE cbs_loan_waivers SET checker=?,status=? WHERE id=?',[$actor['id'],$input['decision'],$request]);
            (new SmsAlertService($this->db))->queue((int)$l['customer_id'],'LOAN_WAIVER:'.$request,'LOAN_WAIVER',['ref'=>$l['loan_account_no'],'status'=>$input['decision'],'amount_paise'=>(int)$w['amount_paise']]);
            return ['status'=>$input['decision']];
        });
    }
}
