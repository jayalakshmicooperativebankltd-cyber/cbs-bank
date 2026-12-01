<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\Database;
use Jayalakshmi\Core\HttpException;
final class LoanService {
    private LedgerService $ledger; private AuditService $audit; private ReceiptService $receipts; private ProductSubaccounts $products;
    public function __construct(private Database $db){$this->ledger=new LedgerService($db);$this->audit=new AuditService($db);$this->receipts=new ReceiptService($db);$this->products=new ProductSubaccounts($db);}
    public function products(): array { $r=$this->db->fetchAll("SELECT * FROM loan_products WHERE active=1 ORDER BY id"); foreach($r as &$x){$x['default_amount']=Util::rupees($x['default_amount_paise']);$x['fees']=Util::rupees((int)$x['processing_fee_paise']+(int)$x['upfront_finance_charge_paise']);}return $r; }
    public function apply(array $x,array $u): array {
        Util::requireKeys($x,['customer_id','product_code']); $c=$this->db->fetchOne("SELECT * FROM customers WHERE id=?",[(int)$x['customer_id']]); $p=$this->db->fetchOne("SELECT * FROM loan_products WHERE code=? AND active=1",[$x['product_code']]); if(!$c||!$p) throw new HttpException(404,'Customer/product not found'); BranchPolicy::assertAccess($u,(int)$c['branch_id']);
        if(!empty($x['group_id'])){$g=$this->db->fetchOne('SELECT branch_id FROM loan_groups WHERE id=?',[(int)$x['group_id']]);if(!$g||(int)$g['branch_id']!==(int)$c['branch_id'])throw new HttpException(409,'Group not found in the customer branch');$dup=$this->db->fetchOne("SELECT loan_account_no FROM loans WHERE group_id=? AND customer_id=? AND status IN ('APPLIED','APPROVED','ACTIVE','OVERDUE') LIMIT 1",[(int)$x['group_id'],(int)$c['id']]);if($dup)throw new HttpException(409,'Customer already has an open loan in this group ('.$dup['loan_account_no'].')');}
        $amt=isset($x['amount'])?Util::paise($x['amount']):(int)$p['default_amount_paise']; if($amt<=0) throw new HttpException(400,'Loan amount must be positive');
        $isDaily = $p['product_type'] === 'DAILY';
        if ($isDaily) {
            if ($p['code'] !== 'DAILY_10000_100D' || $amt !== 1000000 || (int)$p['tenure_days'] !== 100 ||
                (int)$p['installment_count'] !== 100 || (int)$p['processing_fee_paise'] + (int)$p['upfront_finance_charge_paise'] !== 100000 ||
                !empty($x['upfront_percent'])) {
                throw new HttpException(400, 'Daily Finance requires Rs.10000, Rs.1000 deductions and 100 daily installments');
            }
            $p['annual_rate_bps'] = 0;
        } else {
            $p['annual_rate_bps'] = self::rateBps($x['proposed_rate_percent'] ?? null);
        }
        $cap = (int)($p['upfront_limit_bps'] ?? 0);
        $upfront = (int)$p['upfront_finance_charge_paise'];
        if (isset($x['upfront_percent']) && $x['upfront_percent'] !== '') {
            $percent = (string)$x['upfront_percent'];
            if (!preg_match('/^(?:0|[1-9][0-9]?)(?:[.][0-9]{1,2})?$/D', $percent)) {
                throw new HttpException(400, 'Enter an upfront percentage with at most two decimal places');
            }
            $parts = explode('.', $percent);
            $bps = (int)$parts[0] * 100 + (int)str_pad($parts[1] ?? '', 2, '0');
            if ($cap === 0 || $bps > $cap) {
                throw new HttpException(400, 'Upfront percentage exceeds the configured product limit or overrides are disabled');
            }
            $upfront = intdiv($amt, 10000) * $bps + intdiv(($amt % 10000) * $bps + 5000, 10000);
        }
        $processing = (int)$p['processing_fee_paise'];
        $tenure = null;
        if (!$isDaily && isset($x['tenure_days']) && $x['tenure_days'] !== '') {
            $t = (string)$x['tenure_days'];
            if (!preg_match('/^[1-9][0-9]{0,3}$/D', $t) || (int)$t > 3650) {
                throw new HttpException(400, 'Loan period must be between 1 day and 10 years');
            }
            $tenure = (int)$t;
        }
        if (!$isDaily) {
            if (array_key_exists('proposed_processing_percent', $x)) {
                if (array_key_exists('proposed_processing_fee', $x)) {
                    throw new HttpException(400, 'Send only one processing fee input');
                }
                $bps = self::rateBps($x['proposed_processing_percent'], 'Processing fee rate');
                $processing = intdiv($amt, 10000) * $bps
                    + intdiv(($amt % 10000) * $bps + 5000, 10000);
            } else {
                $processing = CmsAccounting::money($x['proposed_processing_fee'] ?? '0');
            }
        }
        if (!$isDaily && $processing<=0) throw new HttpException(400,'Enter a positive proposed processing fee');
        if ($processing < 0 || $upfront < 0 || $upfront >= $amt - $processing) {
            throw new HttpException(400, 'Loan deductions must leave a positive net disbursement');
        }
        return $this->db->transaction(function()use($x,$u,$c,$p,$amt,$processing,$upfront,$tenure){$id=$this->db->insert("INSERT INTO loans(loan_account_no,customer_id,branch_id,product_id,group_id,sanctioned_paise,net_disbursed_paise,outstanding_paise,status,created_at) VALUES('',?,?,?,?,?,0,?,'APPLIED',NOW())",[$c['id'],$c['branch_id'],$p['id'],$x['group_id']??null,$amt,$amt]); $no=sprintf('JLK-%03d-%s-%09d',(int)$c['branch_id'],substr($p['product_type'],0,4),$id); $this->db->execute("UPDATE loans SET loan_account_no=? WHERE id=?",[$no,$id]);$this->db->execute('INSERT INTO cbs_loan_fee_snapshots(loan_id,processing_paise,upfront_paise,tenure_days) VALUES(?,?,?,?)',[$id,$processing,$upfront,$tenure]);$productAccount=$this->products->createLoan($id,$p,(int)$c['id'],(int)$c['branch_id']);$this->audit->add($u['id'],'APPLY','LOAN',$id,['loan_account_no'=>$no,'proposed_processing_paise'=>$processing]);(new SmsAlertService($this->db))->queue((int)$c['id'],'LOAN_APPLIED:'.$id,'LOAN_APPLICATION_RECEIVED',['ref'=>$no,'amount_paise'=>$amt,'status'=>'Applied']);return ['loan_id'=>$id,'loan_account_no'=>$no,'product_subaccount'=>$productAccount['subaccount_no'],'rate_snapshot_bps'=>$productAccount['annual_rate_bps'],'net_disbursed_preview'=>Util::rupees($amt-$processing-$upfront),'processing_fee'=>Util::rupees($processing),'upfront_finance_charge'=>Util::rupees($upfront),'status'=>'APPLIED'];});
    }
    private static function rateBps(mixed $percent, string $label = 'Annual rate'): int {
        if (!is_scalar($percent) || !preg_match('/^(?:[0-9]{1,2}(?:[.][0-9]{1,2})?|100(?:[.]0{1,2})?)$/D', (string)$percent)) {
            throw new HttpException(400, $label.' must be between 0 and 100 percent with up to two decimals');
        }
        [$whole,$fraction] = array_pad(explode('.', (string)$percent, 2), 2, '');
        return (int)$whole * 100 + (int)str_pad($fraction, 2, '0');
    }
    public function approve(int $loanId,array $u,array $input=[]): array {
        if(($u['role']??'')!=='SUPER_ADMIN')throw new HttpException(403,'Super Admin approval required');
        return $this->db->transaction(function()use($loanId,$u,$input){ $l=$this->db->fetchOne("SELECT * FROM loans WHERE id=? FOR UPDATE",[$loanId]); if(!$l||$l['status']!=='APPLIED')throw new HttpException(400,'Loan not in APPLIED'); BranchPolicy::assertAccess($u,(int)$l['branch_id']);
        $sub=$this->products->loanBalance($loanId);
        if(!$sub || $sub['status']!=='PENDING')throw new HttpException(409,'Pending product ledger required');
        $product=$this->db->fetchOne('SELECT product_type,processing_fee_paise,upfront_finance_charge_paise FROM loan_products WHERE id=?',[$l['product_id']]);
        $before=(int)$sub['annual_rate_bps'];
        $rate=($product['product_type']??'')==='DAILY'?0:self::rateBps($input['final_rate_percent']??null);
        $reason=trim((string)($input['reason']??''));
        if(!$product)throw new HttpException(409,'Loan product missing');
        $fees=$this->db->fetchOne('SELECT processing_paise,upfront_paise FROM cbs_loan_fee_snapshots WHERE loan_id=?',[$loanId]);
        $proposed=(int)($fees['processing_paise']??$product['processing_fee_paise']);
        $upfront=(int)($fees['upfront_paise']??$product['upfront_finance_charge_paise']);
        $daily=$product['product_type']==='DAILY';
        $final=$daily?$proposed:CmsAccounting::money($input['final_processing_fee']??'0');
        if((!$daily&&$final<=0)||$final<0||$upfront<0||$upfront>=(int)$l['sanctioned_paise']-$final)throw new HttpException(400,'Processing fee and upfront charge must leave a positive disbursement');
        if(($before!==$rate||$proposed!==$final) && ($reason==='' || strlen($reason)>500))throw new HttpException(400,'Enter a reason for changing the rate or processing fee (up to 500 characters)');
        $this->db->execute('INSERT INTO cbs_loan_fee_snapshots(loan_id,processing_paise,upfront_paise) VALUES(?,?,?) ON DUPLICATE KEY UPDATE processing_paise=VALUES(processing_paise)',[$loanId,$final,$upfront]);
        $this->db->execute('UPDATE product_subaccounts SET annual_rate_bps=? WHERE id=?',[$rate,$sub['id']]);
        $this->audit->add((int)$u['id'],'FINALIZE_RATE','LOAN',$loanId,['proposed_rate_bps'=>$before,'final_rate_bps'=>$rate,'proposed_processing_paise'=>$proposed,'final_processing_paise'=>$final,'reason'=>$reason]);
        $this->db->execute("UPDATE loans SET status='APPROVED',approved_by=? WHERE id=?",[$u['id'],$loanId]);$this->audit->add($u['id'],'APPROVE','LOAN',$loanId,$l['loan_account_no']);(new SmsAlertService($this->db))->queue((int)$l['customer_id'],'LOAN_APPROVED:'.$loanId,'LOAN',['account'=>$l['loan_account_no'],'ref'=>$l['loan_account_no'],'amount_paise'=>(int)$l['sanctioned_paise']]);return ['status'=>'APPROVED']; }); }
    public function cancel(int $loanId,array $u): array { $l=$this->db->fetchOne("SELECT * FROM loans WHERE id=?",[$loanId]); if(!$l)throw new HttpException(404,'Loan not found'); if($l['status']!=='APPLIED')throw new HttpException(409,'Only an APPLIED loan (not yet approved) can be cancelled'); BranchPolicy::assertAccess($u,(int)$l['branch_id']);$this->db->execute("UPDATE loans SET status='CANCELLED' WHERE id=? AND status='APPLIED'",[$loanId]);$this->audit->add($u['id'],'CANCEL','LOAN',$loanId,$l['loan_account_no']);(new SmsAlertService($this->db))->queue((int)$l['customer_id'],'LOAN_REVIEW:'.$loanId.':CANCELLED','LOAN_REVIEW_STATUS',['ref'=>$l['loan_account_no'],'status'=>'Cancelled']);return ['status'=>'CANCELLED']; }
public function disburse(int $loanId,array $u): array {
        $res=$this->db->transaction(function()use($loanId,$u){
            $l=$this->db->fetchOne("SELECT * FROM loans WHERE id=? FOR UPDATE",[$loanId]); if(!$l||$l['status']!=='APPROVED')throw new HttpException(400,'Approved loan required'); BranchPolicy::assertAccess($u,(int)$l['branch_id']);
            $p=$this->db->fetchOne("SELECT * FROM loan_products WHERE id=?",[$l['product_id']]);$a=$this->db->fetchOne("SELECT * FROM accounts WHERE customer_id=? AND status='ACTIVE' AND branch_id=? AND account_type IN ('SAVINGS','SAVING') ORDER BY id LIMIT 1 FOR UPDATE",[$l['customer_id'],$l['branch_id']]);if(!$p||!$a)throw new HttpException(400,'An active savings account in the loan branch is required');
            $this->products->assertGoldVerified($loanId,$p);CmsAccounting::assertIncoming($this->db,$a);$snapshot=$this->db->fetchOne('SELECT processing_paise,upfront_paise,tenure_days FROM cbs_loan_fee_snapshots WHERE loan_id=?',[$loanId]);
            $processing=(int)($snapshot['processing_paise']??$p['processing_fee_paise']);
            $upfront=(int)($snapshot['upfront_paise']??$p['upfront_finance_charge_paise']);
            $fees=$processing+$upfront;
            $net=(int)$l['sanctioned_paise']-$fees;
            if($processing<0||$upfront<0||$net<=0)throw new HttpException(400,'Loan deductions must leave a positive net disbursement');$newBal=(int)$a['balance_paise']+$net;
            $this->db->execute("UPDATE accounts SET balance_paise=? WHERE id=?",[$newBal,$a['id']]);$this->db->execute("UPDATE loans SET net_disbursed_paise=?,status='ACTIVE' WHERE id=?",[$net,$loanId]);
            $lines=[['gl_code'=>'GL1200','side'=>'DR','amount_paise'=>(int)$l['sanctioned_paise']],['gl_code'=>'GL2000','side'=>'CR','amount_paise'=>$net,'account_id'=>(int)$a['id']]];
            if($processing>0)$lines[]=['gl_code'=>'GL4000','side'=>'CR','amount_paise'=>$processing];
            if($upfront>0)$lines[]=['gl_code'=>'GL4010','side'=>'CR','amount_paise'=>$upfront];
            $ref=Util::ref('LNDISB');$this->products->activateLoan($loanId,(int)$l['sanctioned_paise'],$ref,$u);$this->ledger->post('Loan disbursement',$lines,$ref,(int)$l['branch_id'],'LOANS','LOAN_DISBURSE:'.$loanId);
            $tenureDays=max(1,(int)(($snapshot['tenure_days']??null)?:$p['tenure_days']));$count=max(1,min((int)$p['installment_count'],$tenureDays));$base=intdiv((int)$l['outstanding_paise'],$count);$rem=(int)$l['outstanding_paise']-$base*$count;$step=max(1,intdiv($tenureDays,$count));
            for($i=1;$i<=$count;$i++){ $due=$base+($i===$count?$rem:0);$date=gmdate('Y-m-d',strtotime('+'.($step*$i).' days'));$this->db->execute("INSERT INTO loan_schedules(loan_id,installment_no,due_date,due_paise,paid_paise,status) VALUES(?,?,?,?,0,'DUE')",[$loanId,$i,$date,$due]); }
            $r=$this->receipts->create((int)$l['customer_id'],'LOAN_DISBURSEMENT',$net,$ref,'ADMIN',$fees,0);$this->audit->add($u['id'],'DISBURSE','LOAN',$loanId,$ref);(new SmsAlertService($this->db))->queue((int)$l['customer_id'],'LOAN_DISBURSED:'.$loanId,'LOAN_DISBURSED',['loan_account'=>$l['loan_account_no'],'amount_paise'=>$net,'account'=>$a['account_no'],'deductions_paise'=>$fees,'ref'=>$ref]);return ['status'=>'ACTIVE','loan_account_no'=>$l['loan_account_no'],'net_disbursed'=>Util::rupees($net),'deductions'=>Util::rupees($fees),'receipt'=>$r];
        });
        try{$g=$this->db->fetchOne('SELECT group_id FROM loans WHERE id=?',[$loanId]);$qr=new QrService($this->db);$qr->autoProvision('LOAN',$loanId,true);if(!empty($g['group_id']))$qr->autoProvision('GROUP',(int)$g['group_id'],true);}catch(\Throwable){}
        return $res;
    }
    private function repayCore(int $loanId,int $amountPaise,string $debitGl,array $u,?int $accountId=null,string $channel='BRANCH',?string $ledgerIdempotency=null): array {
        if($amountPaise<=0)throw new HttpException(400,'Positive amount required');
        $l=$this->db->fetchOne("SELECT * FROM loans WHERE id=? FOR UPDATE",[$loanId]);if(!$l||!in_array($l['status'],['ACTIVE','OVERDUE'],true))throw new HttpException(400,'Active loan required');BranchPolicy::assertAccess($u,(int)$l['branch_id']);
        if($ledgerIdempotency){$prior=$this->db->fetchOne('SELECT reference FROM journal_entries WHERE idempotency_key=? LIMIT 1',[$ledgerIdempotency]);if($prior)return ['paid'=>Util::rupees($amountPaise),'outstanding'=>Util::rupees((int)$l['outstanding_paise']),'reference'=>$prior['reference'],'idempotent_replay'=>true];}
        $sub=$this->products->accrueLoan($loanId,Util::date(),$u);$interestDue=(int)($sub['accrued_interest_paise']??0);
        $due=(int)$l['outstanding_paise']+$interestDue;if($amountPaise>$due)throw new HttpException(400,'Payment exceeds principal plus accrued interest; excess bank credit must go to suspense/manual review');$pay=$amountPaise;$acct=null;
        if($accountId){$acct=$this->db->fetchOne("SELECT * FROM accounts WHERE id=? FOR UPDATE",[$accountId]);if($acct&&(int)$acct['customer_id']!==(int)$l['customer_id'])throw new HttpException(403,'Loan repayment funding account belongs to another customer');if($acct)CmsAccounting::assertDebit($this->db,$acct,$pay);if(!$acct||(int)$acct['balance_paise']<$pay)throw new HttpException(400,'Insufficient account balance');$this->db->execute("UPDATE accounts SET balance_paise=balance_paise-? WHERE id=?",[$pay,$accountId]);}
        $ref=Util::ref('LNR');$allocation=$sub?$this->products->allocateLoanPayment($sub,$pay,$ref,$u):null;
        $principalPaid=$allocation?$allocation['principal']:$pay;$interestPaid=$allocation?$allocation['interest']:0;
        $newOut=(int)$l['outstanding_paise']-$principalPaid;$status=$newOut===0 && (!$allocation||$allocation['interest_left']===0)?'CLOSED':$l['status'];
        $this->db->execute("UPDATE loans SET outstanding_paise=?,status=? WHERE id=?",[$newOut,$status,$loanId]);if($status==='CLOSED'&&$l['status']!=='CLOSED')(new SmsAlertService($this->db))->queue((int)$l['customer_id'],'LOAN_CLOSED:'.$loanId,'LOAN_CLOSED',['loan_account'=>$l['loan_account_no'],'ref'=>$ref]);
        $lines=[['gl_code'=>$debitGl,'side'=>'DR','amount_paise'=>$pay,'account_id'=>$accountId]];
        if($principalPaid>0)$lines[]=['gl_code'=>'GL1200','side'=>'CR','amount_paise'=>$principalPaid];
        if($interestPaid>0)$lines[]=['gl_code'=>'GL1210','side'=>'CR','amount_paise'=>$interestPaid];
        if($debitGl==='GL1300')$this->ledger->ensureGl('GL1300','Bank Clearing','ASSET');elseif($debitGl==='GL2060')$this->ledger->ensureGl('GL2060','Group QR collections pending loan allocation','LIABILITY');
        $this->ledger->post('Loan repayment, interest then principal',$lines,$ref,(int)$l['branch_id'],'LOANS',$ledgerIdempotency??('LOAN_REPAY:'.$ref));
        $remaining=$principalPaid;$rows=$this->db->fetchAll("SELECT * FROM loan_schedules WHERE loan_id=? ORDER BY installment_no FOR UPDATE",[$loanId]);foreach($rows as $s){if($remaining<=0)break;$need=(int)$s['due_paise']-(int)$s['paid_paise'];$x=min($need,$remaining);$paid=(int)$s['paid_paise']+$x;$ss=$paid>=(int)$s['due_paise']?'PAID':($paid>0?'PARTIAL':'DUE');$this->db->execute("UPDATE loan_schedules SET paid_paise=?,status=? WHERE id=?",[$paid,$ss,$s['id']]);$remaining-=$x;}
        $r=$this->receipts->create((int)$l['customer_id'],'LOAN_REPAYMENT',$pay,$ref,$channel);if($ledgerIdempotency!==null&&str_starts_with($ledgerIdempotency,'LOAN_AUTO_RECOVERY:'))(new SmsAlertService($this->db))->queue((int)$l['customer_id'],'LOAN_RECOVERY:'.$ref,'LOAN_RECOVERY',['amount_paise'=>$pay,'account'=>(string)($acct['account_no']??''),'loan_account'=>$l['loan_account_no'],'ref'=>$ref]);else (new SmsAlertService($this->db))->queue((int)$l['customer_id'],'LOAN_REPAY:'.$ref,'LOAN_REPAYMENT',['amount_paise'=>$pay,'loan_account'=>$l['loan_account_no'],'due_paise'=>$newOut+(int)($allocation['interest_left']??0),'ref'=>$ref]);$actor=isset($u['id'])&&((int)$u['id'])>0?(int)$u['id']:null;$this->audit->add($actor,'REPAY','LOAN',$loanId,['reference'=>$ref,'channel'=>$channel]);return ['paid'=>Util::rupees($pay),'outstanding'=>Util::rupees($newOut),'interest_due'=>Util::rupees($allocation['interest_left']??0),'principal_paid'=>Util::rupees($principalPaid),'interest_paid'=>Util::rupees($interestPaid),'receipt'=>$r,'reference'=>$ref,'status'=>$status];
    }
    public function recoverSavingsInTransaction(int $id,int $amount,int $account,array $actor): array {
        if(!$this->db->pdo()->inTransaction())throw new HttpException(409,'Recovery transaction required');
        return $this->repayCore($id,$amount,'GL2000',$actor,$account,'SYSTEM','LOAN_AUTO_RECOVERY:'.$id);
    }

    public function interestQuote(int $id,array $actor): array {
        $loan=$this->db->fetchOne('SELECT * FROM loans WHERE id=?',[$id]);
        if(!$loan)throw new HttpException(404,'Loan not found');
        BranchPolicy::assertAccess($actor,(int)$loan['branch_id']);
        $s=$this->products->loanBalance($id);
        if(!$s)throw new HttpException(409,'Loan product ledger required');
        $today=Util::date();
        $from=$s['accrual_date'];
        $days=$from && $from<$today?(int)((strtotime($today.' UTC')-strtotime($from.' UTC'))/86400):0;
        $extra=0;
        if($days>0 && in_array($loan['status'],['ACTIVE','OVERDUE'],true)){
            $numerator=(int)$s['principal_paise']*(int)$s['annual_rate_bps']*$days+(int)$s['interest_carry'];
            if($days>3660||!is_int($numerator)||$numerator<0||$numerator>PHP_INT_MAX-3650000)throw new HttpException(409,'Interest range requires review');
            $extra=intdiv($numerator,3650000);
        }
        return ['as_of'=>$today,'rate_bps'=>(int)$s['annual_rate_bps'],'interest_due'=>Util::rupees((int)$s['accrued_interest_paise']+$extra)];
    }

    public function collectInterest(int $id,int $amount,array $actor): array {
        return $this->db->transaction(function()use($id,$amount,$actor){
            $l=$this->db->fetchOne('SELECT * FROM loans WHERE id=? FOR UPDATE',[$id]);
            if(!$l||!in_array($l['status'],['ACTIVE','OVERDUE'],true))throw new HttpException(409,'Active loan required');
            BranchPolicy::assertAccess($actor,(int)$l['branch_id']);
            $s=$this->products->accrueLoan($id,Util::date(),$actor);
            if($amount<=0||$amount>(int)($s['accrued_interest_paise']??0))throw new HttpException(409,'Amount exceeds accrued unpaid interest');
            return $this->repayCore($id,$amount,'GL1000',$actor,null,'BRANCH');
        });
    }

    public function repay(int $loanId,int $amountPaise,string $debitGl,array $u,?int $accountId=null,string $channel='BRANCH'): array {
        return $this->db->transaction(fn()=>$this->repayCore($loanId,$amountPaise,$debitGl,$u,$accountId,$channel));
    }
    public function repayExternalQr(int $loanId,int $amountPaise,string $eventKey,int $branchId): array {
        $u=['role'=>'SUPER_ADMIN','branch_id'=>$branchId,'id'=>null];
        return $this->db->transaction(fn()=>$this->repayCore($loanId,$amountPaise,'GL1300',$u,null,'QR','QR_LOAN:'.$eventKey));
    }
    /** Caller owns the transaction / row locks (Payment Link posting). */
    public function repayExternalPaymentLinkInTransaction(int $loanId,int $amountPaise,string $eventKey,int $branchId): array {
        if(!$this->db->pdo()->inTransaction()) throw new HttpException(500,'External payment link ledger transaction required');
        if(!preg_match('/^[A-Za-z0-9:_-]{8,100}$/D',$eventKey)) throw new HttpException(400,'Invalid external payment identifier');
        $u=['role'=>'SUPER_ADMIN','branch_id'=>$branchId,'id'=>null];
        return $this->repayCore($loanId,$amountPaise,'GL1300',$u,null,'RAZORPAY_LINK','RZPL_LOAN:'.$eventKey);
    }
    public function repayFromGroupQr(int $groupId,int $loanId,int $amountPaise,string $requestKey,array $u): array {
        if($amountPaise<=0)throw new HttpException(400,'Positive amount required');
        return $this->db->transaction(function()use($groupId,$loanId,$amountPaise,$requestKey,$u){
            $prior=$this->db->fetchOne('SELECT * FROM group_qr_allocations WHERE request_key=?',[$requestKey]);if($prior)return ['status'=>'POSTED','allocation_ref'=>$prior['allocation_ref'],'posting_reference'=>$prior['posting_reference'],'idempotent_replay'=>true];
            $loan=$this->db->fetchOne('SELECT * FROM loans WHERE id=? FOR UPDATE',[$loanId]);if(!$loan||(int)($loan['group_id']??0)!==$groupId)throw new HttpException(409,'Loan does not belong to this group');BranchPolicy::assertAccess($u,(int)$loan['branch_id']);
            $gl=$this->db->fetchOne('SELECT * FROM group_qr_ledger WHERE group_id=? FOR UPDATE',[$groupId]);if(!$gl||(int)$gl['balance_paise']<$amountPaise)throw new HttpException(409,'Insufficient group QR balance');
            $result=$this->repayCore($loanId,$amountPaise,'GL2060',$u,null,'GROUP_QR','QR_GROUP_ALLOC:'.$requestKey);
            $this->db->execute('UPDATE group_qr_ledger SET balance_paise=balance_paise-?,updated_at=NOW() WHERE group_id=?',[$amountPaise,$groupId]);
            $ref=Util::ref('GRA');$this->db->insert('INSERT INTO group_qr_allocations(allocation_ref,request_key,group_id,loan_id,amount_paise,posting_reference,created_by,created_at) VALUES(?,?,?,?,?,?,?,NOW())',[$ref,$requestKey,$groupId,$loanId,$amountPaise,$result['reference']??null,$u['id']??null]);
            return array_merge($result,['allocation_ref'=>$ref,'group_balance'=>Util::rupees((int)$gl['balance_paise']-$amountPaise)]);
        });
    }
    public function list(array $u,?int $customerId=null): array { $w=[];$p=[];if($u['role']!=='SUPER_ADMIN'&&$u['role']!=='CUSTOMER'){$w[]='branch_id=?';$p[]=$u['branch_id'];}if($customerId){$w[]='customer_id=?';$p[]=$customerId;} $rows=$this->db->fetchAll("SELECT loans.*,f.processing_paise AS processing_snapshot_paise,f.upfront_paise AS upfront_snapshot_paise FROM loans LEFT JOIN cbs_loan_fee_snapshots f ON f.loan_id=loans.id".($w?' WHERE '.implode(' AND ',$w):'')." ORDER BY loans.id DESC LIMIT 1000",$p);foreach($rows as &$r){$r['sanctioned']=Util::rupees($r['sanctioned_paise']);$r['outstanding']=Util::rupees($r['outstanding_paise']);if(in_array($r['status'],['APPLIED','APPROVED'],true)){$r['outstanding']=Util::rupees(max(0,(int)$r['sanctioned_paise']-(int)($r['processing_snapshot_paise']??0)-(int)($r['upfront_snapshot_paise']??0)));$r['outstanding_is_estimate']=true;}$sub=$this->products->loanBalance((int)$r['id']);$r['product_subaccount']=$sub['subaccount_no']??null;$r['product_subaccount_id']=$sub['id']??null;$r['product_code']=$sub['plan_code']??null;$r['rate_snapshot_bps']=$sub['annual_rate_bps']??null;$r['interest_due']=$sub?Util::rupees($sub['accrued_interest_paise']):null;}unset($r);
        $cids=array_values(array_unique(array_map(fn($r)=>(int)$r['customer_id'],$rows)));$gids=array_values(array_unique(array_filter(array_map(fn($r)=>(int)($r['group_id']??0),$rows))));$cn=[];$gc=[];
        if($cids){$in=implode(',',array_fill(0,count($cids),'?'));foreach($this->db->fetchAll("SELECT id,name,cif FROM customers WHERE id IN ($in)",$cids) as $c)$cn[(int)$c['id']]=$c;}
        if($gids){$in=implode(',',array_fill(0,count($gids),'?'));foreach($this->db->fetchAll("SELECT id,group_code FROM loan_groups WHERE id IN ($in)",$gids) as $g)$gc[(int)$g['id']]=$g['group_code'];}
        foreach($rows as &$r){$r['customer_name']=$cn[(int)$r['customer_id']]['name']??null;$r['customer_cif']=$cn[(int)$r['customer_id']]['cif']??null;$r['group_code']=!empty($r['group_id'])?($gc[(int)$r['group_id']]??null):null;}unset($r);
        return $rows; }
}
