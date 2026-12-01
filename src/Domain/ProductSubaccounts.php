<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\{Database,HttpException};
/** Internal product sub-ledgers. NEVER represents a bank-issued Virtual Account. */
final class ProductSubaccounts {
    private LedgerService $ledger;
    private AuditService $audit;
    public function __construct(private Database $db){$this->ledger=new LedgerService($db);$this->audit=new AuditService($db);}
    private static function super(array $u): void {if(($u['role']??'')!=='SUPER_ADMIN')throw new HttpException(403,'Super Admin only');}
    private static function day(string $s): string {$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$s,new \DateTimeZone('UTC'));if(!$d||$d->format('Y-m-d')!==$s)throw new HttpException(400,'Invalid date');return $s;}
    private static function bps(mixed $x): int {if(!is_scalar($x)||!preg_match('/^\d{1,5}$/D',(string)$x)||(int)$x>10000)throw new HttpException(400,'Rate must be 0..10000 basis points');return (int)$x;}
    private function customer(int $id,array $u): array {$c=$this->db->fetchOne('SELECT * FROM customers WHERE id=?',[$id]);if(!$c)throw new HttpException(404,'Customer not found');BranchPolicy::assertAccess($u,(int)$c['branch_id']);return $c;}
    /** Call INSIDE same transaction as loan application, under original product snapshot. */
    public function createLoan(int $loanId,array $loanProduct,int $customerId,int $branchId): array {
        $kind=strtoupper((string)$loanProduct['product_type'])==='GOLD'?'GOLD_LOAN':'LOAN';
        $rate=self::bps($loanProduct['annual_rate_bps']??0);
        $ref=sprintf('JLV-%03d-%s-%010d',$branchId,$kind,$loanId);
        $id=$this->db->insert("INSERT INTO product_subaccounts(subaccount_no,product_kind,entity_id,customer_id,branch_id,plan_code,annual_rate_bps,opened_at,status) VALUES(?,?,?,?,?,?,?,NOW(),'PENDING')",[$ref,$kind,$loanId,$customerId,$branchId,$loanProduct['code'],$rate]);
        $this->event($id,'LOAN_OPEN:'.$loanId,'OPEN',0,0,0,null,'Rate snapshot at application');
        return ['id'=>$id,'subaccount_no'=>$ref,'annual_rate_bps'=>$rate];
    }
    private function event(int $id,string $key,string $type,int $principal,int $interest,int $paid,?string $journal,string $memo,?int $actor=null): void {
        $this->db->execute('INSERT INTO product_subaccount_events(subaccount_id,event_key,event_type,principal_delta_paise,interest_delta_paise,paid_paise,journal_reference,memo,created_by) VALUES(?,?,?,?,?,?,?,?,?)',[$id,$key,$type,$principal,$interest,$paid,$journal,$memo,$actor]);
    }
    private function loanSub(int $id,bool $lock=true): ?array {return $this->db->fetchOne("SELECT * FROM product_subaccounts WHERE product_kind IN ('LOAN','GOLD_LOAN') AND entity_id=?".($lock?' FOR UPDATE':''),[$id]);}
    public function activateLoan(int $loanId,int $sanctioned,string $ref,array $u): void {
        $s=$this->loanSub($loanId);if(!$s)return; // Legacy V7 loan: retain original terms and cash flow; no automatic backdated migration.
        if($s['status']!=='PENDING')throw new HttpException(409,'Loan ledger already active');
        $this->db->execute("UPDATE product_subaccounts SET principal_paise=?,status='ACTIVE',activated_at=NOW(),accrual_date=UTC_DATE() WHERE id=?",[$sanctioned,$s['id']]);
        $this->event((int)$s['id'],'LOAN_DISBURSE:'.$loanId,'DISBURSE',$sanctioned,0,0,$ref,'Loan principal disbursed',(int)$u['id']);
    }
    /** Caller holds row lock on underlying loan; lock internal account after it. */
    public function accrueLoan(int $loanId,string $date,array $u): ?array {
        $s=$this->loanSub($loanId);if(!$s)return null; // Pre-migration loans retain their original interest terms.
        if($s['status']!=='ACTIVE')return $s;
        return $this->accrue($s,$date,$u);
    }
    private function accrue(array $s,string $date,array $u): array {
        self::day($date);
        if($date>Util::date())throw new HttpException(400,'Future interest accrual prohibited');
        if(!$s['accrual_date'])return $s;
        $through=$date;
        if($s['maturity_date']!==null && in_array($s['product_kind'],['FD','RD'],true))$through=min($through,(string)$s['maturity_date']);
        $from=(string)$s['accrual_date'];
        if($through<=$from)return $s;
        $days=(int)((strtotime($through.' UTC')-strtotime($from.' UTC'))/86400);
        if($days<1||$days>3660)throw new HttpException(409,'Accrual date range requires review');
        // Daily simple interest; retain sub-paise fractions between batch runs.
        $numerator=(int)$s['principal_paise']*(int)$s['annual_rate_bps']*$days+(int)$s['interest_carry'];
        if($numerator<0||$numerator>PHP_INT_MAX-3650000)throw new HttpException(409,'Interest overflow');
        $interest=intdiv($numerator,3650000);$carry=$numerator%3650000;
        $reference=null;
        if($interest>0){
            $isLoan=in_array($s['product_kind'],['LOAN','GOLD_LOAN'],true);
            $reference=Util::ref('INT');
            $this->ledger->post('Product simple interest through '.$through,[
                ['gl_code'=>$isLoan?'GL1210':'GL5000','side'=>'DR','amount_paise'=>$interest],
                ['gl_code'=>$isLoan?'GL4010':'GL2150','side'=>'CR','amount_paise'=>$interest]
            ],$reference,(int)$s['branch_id'],'PRODUCT_INTEREST','PROD_INT:'.$s['id'].':'.$from.':'.$through);
        }
        $this->db->execute('UPDATE product_subaccounts SET accrued_interest_paise=accrued_interest_paise+?,interest_carry=?,accrual_date=? WHERE id=?',[$interest,$carry,$through,$s['id']]);
        $this->event((int)$s['id'],'ACCRUE:'.$s['id'].':'.$through,'INTEREST',0,$interest,0,$reference,$from.' to '.$through,isset($u['id'])&&((int)$u['id'])>0?(int)$u['id']:null);
        $s['accrued_interest_paise']+=(int)$interest;$s['interest_carry']=$carry;$s['accrual_date']=$through;return $s;
    }
    /** Allocates repayment; caller is responsible for debiting source and posting matching GL. */
    public function allocateLoanPayment(array $s,int $paid,string $reference,array $u): array {
        $interest=min($paid,(int)$s['accrued_interest_paise']);$principal=$paid-$interest;
        if($principal>(int)$s['principal_paise'])throw new HttpException(400,'Loan payment exceeds outstanding');
        $remaining=(int)$s['principal_paise']-$principal;
        $newInterest=(int)$s['accrued_interest_paise']-$interest;
        $status=$remaining===0 && $newInterest===0?'CLOSED':'ACTIVE';
        $this->db->execute('UPDATE product_subaccounts SET principal_paise=?,accrued_interest_paise=?,status=?,closed_at=IF(?=\'CLOSED\',NOW(),NULL) WHERE id=?',[$remaining,$newInterest,$status,$status,$s['id']]);
        $this->event((int)$s['id'],'LOAN_PAYMENT:'.$reference,'REPAY',-$principal,-$interest,$paid,$reference,'Interest first, principal second, external QR supported',isset($u['id'])&&((int)$u['id'])>0?(int)$u['id']:null);
        return ['principal'=>$principal,'interest'=>$interest,'principal_left'=>$remaining,'interest_left'=>$newInterest,'status'=>$status];
    }
    /** Requires physical gold verification by an authorized operator, not merely selecting GOLD in the form. */
    public function verifyGold(int $loanId,array $x,array $u): array {
        self::super($u);
        $loan=$this->db->fetchOne('SELECT l.*,p.product_type FROM loans l JOIN loan_products p ON p.id=l.product_id WHERE l.id=?',[$loanId]);
        if(!$loan||strtoupper((string)$loan['product_type'])!=='GOLD'||$loan['status']!=='APPROVED')throw new HttpException(409,'Approved GOLD loan required');
        $gross=(string)($x['gross_grams']??'');$net=(string)($x['net_grams']??'');$purity=$x['purity_bps']??null;
        if(!preg_match('/^\d{1,8}(?:\.\d{1,3})?$/D',$gross)||!preg_match('/^\d{1,8}(?:\.\d{1,3})?$/D',$net)||(float)$net<=0||(float)$net>(float)$gross||!is_numeric($purity)||(int)$purity<1||(int)$purity>10000)throw new HttpException(400,'Invalid gold weights/purity');
        $appraisal=CmsAccounting::money((string)($x['appraised_value']??'0'));$packet=trim((string)($x['packet_no']??''));$ref=trim((string)($x['appraisal_reference']??''));$vault=trim((string)($x['vault_reference']??''));
        if($appraisal<(int)$loan['sanctioned_paise']||strlen($packet)<4||strlen($ref)<8||strlen($vault)<4)throw new HttpException(400,'Insufficient appraisal value or missing evidence');
        return $this->db->transaction(function()use($loanId,$gross,$net,$purity,$appraisal,$packet,$ref,$vault,$u){
          $l=$this->db->fetchOne('SELECT status FROM loans WHERE id=? FOR UPDATE',[$loanId]);if(!$l||$l['status']!=='APPROVED')throw new HttpException(409,'Loan status changed');
          $this->db->execute('INSERT INTO product_gold_verifications(loan_id,packet_no,gross_grams,net_grams,purity_bps,appraised_value_paise,appraisal_reference,vault_reference,verified_by) VALUES(?,?,?,?,?,?,?,?,?)',[$loanId,$packet,$gross,$net,(int)$purity,$appraisal,$ref,$vault,(int)$u['id']]);
          $ltv=(int)round(10000*(int)$this->db->fetchOne('SELECT sanctioned_paise FROM loans WHERE id=?',[$loanId])['sanctioned_paise']/$appraisal);
          $this->db->execute('INSERT INTO gold_collateral(loan_id,packet_no,gross_weight,net_weight,purity,valuation_paise,ltv_bps,vault_location) VALUES(?,?,?,?,?,?,?,?)',[$loanId,$packet,(float)$gross,(float)$net,((int)$purity)/100,$appraisal,$ltv,substr($vault,0,64)]);
          $this->audit->add((int)$u['id'],'VERIFY_COLLATERAL','GOLD_LOAN',$loanId,['packet_no'=>$packet,'appraisal_reference'=>$ref,'vault_reference'=>$vault]);
          return ['loan_id'=>$loanId,'gold_verification'=>'RECORDED','manual_appraisal_required'=>true];
        });
    }
    public function assertGoldVerified(int $loanId,array $loanProduct): void {
        if(strtoupper((string)($loanProduct['product_type']??''))!=='GOLD')return;
        if(!$this->loanSub($loanId,false))return; // Preserve pre-upgrade legacy gold-loan disbursement path.
        $v=$this->db->fetchOne('SELECT loan_id FROM product_gold_verifications WHERE loan_id=?',[$loanId]);
        if(!$v)throw new HttpException(409,'Gold collateral appraisal and Super Admin verification required before disbursement');
    }
    public function loanBalance(int $loanId): ?array {return $this->loanSub($loanId,false);}
    public function createLoanProduct(array $input,array $actor): array {
        self::super($actor);
        $code=strtoupper(trim((string)($input['code']??'')));
        $name=trim((string)($input['name']??''));
        $type=strtoupper(trim((string)($input['type']??'')));
        $days=filter_var($input['days']??null,FILTER_VALIDATE_INT);
        $count=filter_var($input['count']??null,FILTER_VALIDATE_INT);
        $amount=CmsAccounting::money((string)($input['amount']??'0'));
        if(!preg_match('/^[A-Z][A-Z0-9_]{1,47}$/D',$code) || $name==='' || strlen($name)>120 ||
            !in_array($type,['GROUP','PROPERTY','PERSONAL','OTHER'],true) || $days<1 || $days>3650 ||
            $count<1 || $count>$days || $amount<$count)throw new HttpException(400,'Invalid loan product terms');
        return $this->db->transaction(function()use($code,$name,$type,$days,$count,$amount,$actor){
            if($this->db->fetchOne('SELECT id FROM loan_products WHERE code=?',[$code]))throw new HttpException(409,'Product code already exists');
            $id=$this->db->insert('INSERT INTO loan_products(code,name,product_type,default_amount_paise,tenure_days,installment_count,processing_fee_paise,upfront_finance_charge_paise,annual_rate_bps,active) VALUES(?,?,?,?,?,?,0,0,0,1)',[$code,$name,$type,$amount,$days,$count]);
            $this->audit->add((int)$actor['id'],'CREATE','LOAN_PRODUCT',$id,['code'=>$code]);
            return ['id'=>$id,'code'=>$code];
        });
    }
    public function changeLoanRate(array $x,array $u): array {
        self::super($u);$code=trim((string)($x['product_code']??''));$rate=self::bps($x['annual_rate_bps']??'');
        $p=$this->db->fetchOne('SELECT * FROM loan_products WHERE code=?',[$code]);if(!$p)throw new HttpException(404,'Loan product not found');
        $limit=self::bps($x['upfront_limit_bps']??(string)($p['upfront_limit_bps']??0));
        if($limit>=10000)throw new HttpException(400,'Upfront limit must be below 100 percent');
        if($p['code']==='DAILY_10000_100D' && $rate!==0)throw new HttpException(400,'Daily 100-day product uses upfront charges only');
        $this->db->execute('UPDATE loan_products SET annual_rate_bps=?, upfront_limit_bps=? WHERE id=?',[$rate,$limit,$p['id']]);
        $this->audit->add((int)$u['id'],'SET_FUTURE_RATE','LOAN_PRODUCT',(int)$p['id'],['prior_rate_bps'=>(int)$p['annual_rate_bps'],'new_rate_bps'=>$rate,'upfront_limit_bps'=>$limit]);
        return ['product_code'=>$code,'future_rate_bps'=>$rate,'existing_loans_unchanged'=>true];
    }
    public function loanRates(array $u): array {self::super($u);return $this->db->fetchAll('SELECT code,name,product_type,annual_rate_bps,upfront_limit_bps,tenure_days,active FROM loan_products WHERE active=1 ORDER BY id');}
    public function saveDepositPlan(array $x,array $u): array {
        self::super($u);$code=strtoupper(trim((string)($x['code']??'')));$kind=strtoupper(trim((string)($x['kind']??'')));
        if(!preg_match('/^[A-Z0-9_]{2,48}$/D',$code)||!in_array($kind,['RD','FD'],true))throw new HttpException(400,'Invalid deposit plan');
        $days=filter_var($x['tenure_days']??null,FILTER_VALIDATE_INT);if($days===false||$days<1||$days>3650)throw new HttpException(400,'Tenure 1..3650 days');
        $rate=self::bps($x['annual_rate_bps']??'');$min=CmsAccounting::money((string)($x['minimum_contribution']??'0'));
        if($min<=0)throw new HttpException(400,'Minimum contribution required');
        $name=substr(trim((string)($x['name']??$code)),0,120);$enabled=!empty($x['enabled'])?1:0;
        $this->db->execute('INSERT INTO product_deposit_plans(code,name,kind,annual_rate_bps,tenure_days,minimum_contribution_paise,enabled,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE name=VALUES(name),kind=VALUES(kind),annual_rate_bps=VALUES(annual_rate_bps),tenure_days=VALUES(tenure_days),minimum_contribution_paise=VALUES(minimum_contribution_paise),enabled=VALUES(enabled),updated_by=VALUES(updated_by),updated_at=NOW()',[$code,$name,$kind,$rate,$days,$min,$enabled,$u['id']]);
        $this->audit->add((int)$u['id'],'SET_DEPOSIT_PLAN','PRODUCT_PLAN',0,['code'=>$code,'annual_rate_bps'=>$rate]);
        return ['code'=>$code,'future_rate_bps'=>$rate,'existing_deposits_unchanged'=>true];
    }
    public function plans(array $u): array {
        if(!in_array($u['role']??'',['SUPER_ADMIN','ADMIN','STAFF','CHECKER','AUDITOR','CUSTOMER'],true))throw new HttpException(403,'Unauthorized');
        return $this->db->fetchAll('SELECT code,name,kind,annual_rate_bps,tenure_days,minimum_contribution_paise,enabled FROM product_deposit_plans ORDER BY code');
    }
    public function openDeposit(array $x,array $u): array {
        if(!in_array($u['role']??'',['SUPER_ADMIN','ADMIN','STAFF'],true))throw new HttpException(403,'Branch or Super Admin only');
        $c=$this->customer((int)($x['customer_id']??0),$u);if(!CustomerAccountAdminService::kycFinal($c))throw new HttpException(403,'Final customer KYC approval required');$code=strtoupper(trim((string)($x['plan_code']??'')));
        return $this->db->transaction(function()use($u,$x,$c,$code){
            $p=$this->db->fetchOne('SELECT * FROM product_deposit_plans WHERE code=? AND enabled=1',[$code]);if(!$p)throw new HttpException(400,'Deposit plan disabled or not found');
            $a=$this->db->fetchOne("SELECT * FROM accounts WHERE id=? AND customer_id=? AND branch_id=? AND status='ACTIVE' FOR UPDATE",[(int)($x['source_account_id']??0),$c['id'],$c['branch_id']]);
            if(!$a||!in_array(strtoupper((string)$a['account_type']),['SAVINGS','SAVING','CURRENT','CD'],true))throw new HttpException(400,'Active customer savings/current funding account required');
            $id=$this->db->insert('INSERT INTO product_deposits(customer_id,branch_id,plan_code,source_account_id) VALUES(?,?,?,?)',[$c['id'],$c['branch_id'],$code,$a['id']]);
            $ref=sprintf('JLV-%03d-%s-%010d',(int)$c['branch_id'],$p['kind'],$id);
            $maturity=gmdate('Y-m-d',strtotime('+'.(int)$p['tenure_days'].' days'));
            $s=$this->db->insert("INSERT INTO product_subaccounts(subaccount_no,product_kind,entity_id,customer_id,branch_id,plan_code,annual_rate_bps,opened_at,maturity_date,status) VALUES(?,?,?,?,?,?,?,NOW(),?,'PENDING')",[$ref,$p['kind'],$id,$c['id'],$c['branch_id'],$code,$p['annual_rate_bps'],$maturity]);
            $this->event($s,'DEPOSIT_OPEN:'.$id,'OPEN',0,0,0,null,'Internal ledger; bank VA pending',(int)$u['id']);
            $this->audit->add((int)$u['id'],'OPEN','PRODUCT_SUBACCOUNT',$s,$ref);
            (new SmsAlertService($this->db))->queue((int)$c['id'],'DEPOSIT_OPENED:'.$s,$p['kind']==='FD'?'FD_OPENED':'RD_OPENED',['ref'=>$ref,'status'=>'Awaiting Funding']);
            return ['subaccount_id'=>$s,'subaccount_no'=>$ref,'kind'=>$p['kind'],'annual_rate_bps'=>(int)$p['annual_rate_bps'],'maturity_date'=>$maturity,'status'=>'PENDING_FUNDING','bank_va_status'=>'NOT_ALLOCATED'];
        });
    }
    public function fundDeposit(int $subId,array $x,array $u): array {
        if(!in_array($u['role']??'',['SUPER_ADMIN','ADMIN','STAFF'],true))throw new HttpException(403,'Branch or Super Admin only');
        $amount=CmsAccounting::money((string)($x['amount']??'0'));if($amount<=0)throw new HttpException(400,'Positive amount required');
        $key=trim((string)($x['request_key']??''));if(!preg_match('/^[A-Za-z0-9:_-]{8,100}$/D',$key))throw new HttpException(400,'Unique request_key required');
        return $this->db->transaction(function()use($subId,$x,$u,$amount,$key){
            $s=$this->db->fetchOne("SELECT * FROM product_subaccounts WHERE id=? AND product_kind IN ('RD','FD') FOR UPDATE",[$subId]);if(!$s)throw new HttpException(404,'Deposit ledger missing');BranchPolicy::assertAccess($u,(int)$s['branch_id']);
            $prior=$this->db->fetchOne('SELECT id FROM product_subaccount_events WHERE event_key=?',['DEPOSIT_FUND:'.$key]);if($prior)throw new HttpException(409,'Duplicate funding reference');
            if(!in_array($s['status'],['PENDING','ACTIVE'],true)||$s['maturity_date']<Util::date())throw new HttpException(409,'Deposit not open for funding');
            $plan=$this->db->fetchOne('SELECT * FROM product_deposit_plans WHERE code=?',[$s['plan_code']]);
            if($amount<(int)$plan['minimum_contribution_paise'])throw new HttpException(400,'Below minimum contribution');
            if($s['product_kind']==='FD' && (int)$s['principal_paise']>0)throw new HttpException(409,'FD additional funding blocked');
            $dep=$this->db->fetchOne('SELECT * FROM product_deposits WHERE id=?',[$s['entity_id']]);
            $a=$this->db->fetchOne('SELECT * FROM accounts WHERE id=? FOR UPDATE',[$dep['source_account_id']]);
            CmsAccounting::assertDebit($this->db,$a,$amount);
            if((int)$a['balance_paise']<$amount)throw new HttpException(400,'Insufficient available funds');
            $s=$this->accrue($s,Util::date(),$u);
            $ref=Util::ref('DEPFUND');
            $this->ledger->post('Transfer from savings/current to '.$s['product_kind'].' internal ledger',[
                ['gl_code'=>'GL2000','side'=>'DR','amount_paise'=>$amount,'account_id'=>(int)$a['id']],
                ['gl_code'=>'GL2050','side'=>'CR','amount_paise'=>$amount]
            ],$ref,(int)$s['branch_id'],'PRODUCT_DEPOSIT','DEPOSIT_FUND:'.$key);
            $this->db->execute('UPDATE accounts SET balance_paise=balance_paise-? WHERE id=?',[$amount,$a['id']]);
            if($s['status']==='PENDING')$this->db->execute('UPDATE product_subaccounts SET maturity_date=DATE_ADD(UTC_DATE(),INTERVAL ? DAY) WHERE id=?',[(int)$plan['tenure_days'],$subId]);
            $this->db->execute("UPDATE product_subaccounts SET principal_paise=principal_paise+?,status='ACTIVE',activated_at=COALESCE(activated_at,NOW()),accrual_date=COALESCE(accrual_date,UTC_DATE()) WHERE id=?",[$amount,$subId]);
            $this->event($subId,'DEPOSIT_FUND:'.$key,'FUND',$amount,0,0,$ref,'Funded from account '.$a['account_no'],(int)$u['id']);
            $this->audit->add((int)$u['id'],'FUND','PRODUCT_SUBACCOUNT',$subId,['reference'=>$ref,'amount_paise'=>$amount]);
            (new SmsAlertService($this->db))->queue((int)$s['customer_id'],'PRODUCT_FUND:'.$ref,'PRODUCT',['ref'=>$s['subaccount_no'],'receipt'=>$ref,'service'=>$s['product_kind'],'amount_paise'=>$amount]);
            return ['reference'=>$ref,'subaccount_no'=>$s['subaccount_no'],'credited'=>Util::rupees($amount),'bank_va_status'=>'NOT_ALLOCATED'];
        });
    }
    /** Verified external bank/QR credit into an RD/FD ledger. No savings account is debited. */
    public function fundExternalBank(int $subId,int $amount,string $eventKey): array {
        if($amount<=0)throw new HttpException(400,'Positive amount required');
        return $this->db->transaction(function()use($subId,$amount,$eventKey){
            $s=$this->db->fetchOne("SELECT * FROM product_subaccounts WHERE id=? AND product_kind IN ('RD','FD') FOR UPDATE",[$subId]);if(!$s)throw new HttpException(404,'Deposit ledger missing');
            $prior=$this->db->fetchOne('SELECT journal_reference FROM product_subaccount_events WHERE event_key=?',['DEPOSIT_QR:'.$eventKey]);if($prior)return ['reference'=>$prior['journal_reference'],'subaccount_no'=>$s['subaccount_no'],'idempotent_replay'=>true];
            if(!in_array($s['status'],['PENDING','ACTIVE'],true)||($s['maturity_date']!==null&&$s['maturity_date']<Util::date()))throw new HttpException(409,'Deposit not open for QR funding');
            $plan=$this->db->fetchOne('SELECT * FROM product_deposit_plans WHERE code=?',[$s['plan_code']]);if(!$plan)throw new HttpException(409,'Deposit plan missing');
            if($amount<(int)$plan['minimum_contribution_paise'])throw new HttpException(400,'Below minimum contribution');if($s['product_kind']==='FD'&&(int)$s['principal_paise']>0)throw new HttpException(409,'FD additional funding blocked');
            $sys=['role'=>'SUPER_ADMIN','branch_id'=>(int)$s['branch_id'],'id'=>null];$s=$this->accrue($s,Util::date(),$sys);$ref=Util::ref('DEPQR');
            $this->ledger->ensureGl('GL1300','Bank Clearing','ASSET');$this->ledger->ensureGl('GL2050','FD RD product deposit liability','LIABILITY');
            $this->ledger->post('Verified QR credit to '.$s['product_kind'].' ledger',[['gl_code'=>'GL1300','side'=>'DR','amount_paise'=>$amount],['gl_code'=>'GL2050','side'=>'CR','amount_paise'=>$amount]],$ref,(int)$s['branch_id'],'QR_PRODUCT_DEPOSIT','QR_DEP:'.$eventKey);
            if($s['status']==='PENDING')$this->db->execute('UPDATE product_subaccounts SET maturity_date=DATE_ADD(UTC_DATE(),INTERVAL ? DAY) WHERE id=?',[(int)$plan['tenure_days'],$subId]);
            $this->db->execute("UPDATE product_subaccounts SET principal_paise=principal_paise+?,status='ACTIVE',activated_at=COALESCE(activated_at,NOW()),accrual_date=COALESCE(accrual_date,UTC_DATE()) WHERE id=?",[$amount,$subId]);
            $this->event($subId,'DEPOSIT_QR:'.$eventKey,'QR_FUND',$amount,0,0,$ref,'Verified external QR/bank credit',null);
            (new SmsAlertService($this->db))->queue((int)$s['customer_id'],'PRODUCT_QR:'.$eventKey,'PRODUCT',['ref'=>$s['subaccount_no'],'receipt'=>$ref,'service'=>$s['product_kind'],'amount_paise'=>$amount]);
            $this->audit->add(null,'QR_FUND','PRODUCT_SUBACCOUNT',$subId,['reference'=>$ref,'amount_paise'=>$amount]);
            return ['reference'=>$ref,'subaccount_no'=>$s['subaccount_no'],'credited'=>Util::rupees($amount),'status'=>'ACTIVE'];
        });
    }

    public function closeDeposit(int $id,array $u): array {
        self::super($u);
        return $this->db->transaction(function()use($id,$u){
            $s=$this->db->fetchOne("SELECT * FROM product_subaccounts WHERE id=? AND product_kind IN ('RD','FD') FOR UPDATE",[$id]);if(!$s||$s['status']!=='ACTIVE')throw new HttpException(409,'Active deposit required');
            if((string)$s['maturity_date']>Util::date())throw new HttpException(409,'Premature closure requires separate approved workflow');
            $s=$this->accrue($s,Util::date(),$u);
            $dep=$this->db->fetchOne('SELECT * FROM product_deposits WHERE id=?',[$s['entity_id']]);
            $account=$this->db->fetchOne('SELECT * FROM accounts WHERE id=? FOR UPDATE',[$dep['source_account_id']]);
            if(!$account||(int)$account['customer_id']!==(int)$s['customer_id']||(int)$account['branch_id']!==(int)$s['branch_id']||$account['status']!=='ACTIVE'||!in_array(strtoupper((string)$account['account_type']),['SAVINGS','SAVING','CURRENT','CD'],true))throw new HttpException(409,'Eligible destination account required');
            // Do not release pledged / disputed funds merely because term matured.
            $holds=$this->db->fetchOne("SELECT COUNT(*) n FROM cms_account_holds WHERE account_id=? AND status='ACTIVE'",[$account['id']]);
            if((int)($holds['n']??0)>0)throw new HttpException(409,'Destination account under hold: manual review required');
            $principal=(int)$s['principal_paise'];$interest=(int)$s['accrued_interest_paise'];$total=$principal+$interest;
            $ref=Util::ref('DEPCLOSE');
            $lines=[];if($principal>0)$lines[]=['gl_code'=>'GL2050','side'=>'DR','amount_paise'=>$principal];
            if($interest>0)$lines[]=['gl_code'=>'GL2150','side'=>'DR','amount_paise'=>$interest];
            $lines[]=['gl_code'=>'GL2000','side'=>'CR','amount_paise'=>$total,'account_id'=>(int)$account['id']];
            $this->ledger->post('Maturity transfer '.$s['subaccount_no'],$lines,$ref,(int)$s['branch_id'],'PRODUCT_DEPOSIT','DEPOSIT_CLOSE:'.$id);
            $this->db->execute('UPDATE accounts SET balance_paise=balance_paise+? WHERE id=?',[$total,$account['id']]);
            $this->db->execute("UPDATE product_subaccounts SET principal_paise=0,accrued_interest_paise=0,status='CLOSED',closed_at=NOW() WHERE id=?",[$id]);
            $this->db->execute("UPDATE product_deposits SET status='CLOSED',closed_at=NOW() WHERE id=?",[$dep['id']]);
            $this->event($id,'DEPOSIT_CLOSE:'.$id,'CLOSE',-$principal,-$interest,$total,$ref,'Matured into customer source account',(int)$u['id']);
            $this->audit->add((int)$u['id'],'CLOSE','PRODUCT_SUBACCOUNT',$id,$ref);
            if($s['product_kind']==='FD'){$cn=$this->db->fetchOne('SELECT name FROM customers WHERE id=?',[$s['customer_id']]);(new SmsAlertService($this->db))->queue((int)$s['customer_id'],'FD_CLOSED:'.$id,'FD_MATURED',['name'=>(string)($cn['name']??''),'ref'=>$s['subaccount_no'],'principal_paise'=>$principal,'amount_paise'=>$total]);}
            // Maturity proceeds credit the customer account via LedgerService (TXN_CREDIT); the FD/RD "deposit" template does not fit maturity.
            return ['subaccount_no'=>$s['subaccount_no'],'principal'=>Util::rupees($principal),'interest'=>Util::rupees($interest),'credited'=>Util::rupees($total),'reference'=>$ref];
        });
    }
    public function accrueAll(string $date,array $u): array {
        self::super($u);self::day($date);if($date!==Util::date())throw new HttpException(400,'Only current accounting day supported');
        $ids=$this->db->fetchAll("SELECT id,product_kind,entity_id FROM product_subaccounts WHERE status='ACTIVE' AND accrual_date<? ORDER BY id LIMIT 2000",[$date]);
        $n=0;$fail=[];
        foreach($ids as $one){try{$this->db->transaction(function()use($one,$date,$u){
            if(in_array($one['product_kind'],['LOAN','GOLD_LOAN'],true)){
                $l=$this->db->fetchOne('SELECT id FROM loans WHERE id=? FOR UPDATE',[$one['entity_id']]);if(!$l)return;
            }
            $s=$this->db->fetchOne('SELECT * FROM product_subaccounts WHERE id=? FOR UPDATE',[$one['id']]);if($s)$this->accrue($s,$date,$u);
        });$n++;}catch(\Throwable $e){$fail[]=['id'=>$one['id'],'error'=>$e->getMessage()];}}
        return ['processed'=>$n,'errors'=>$fail,'remaining_may_exist'=>count($ids)===2000];
    }
    /** Live loan view so loan product rows/statements are never stale: net estimate before disbursement, real balances after. */
    private function liveLoan(array $s): array {
        if(!in_array($s['product_kind'],['LOAN','GOLD_LOAN'],true))return [];
        $l=$this->db->fetchOne('SELECT * FROM loans WHERE id=?',[$s['entity_id']]);if(!$l)return [];
        $out=['status'=>$l['status']];
        if(in_array($l['status'],['APPLIED','APPROVED'],true)){
            $f=$this->db->fetchOne('SELECT processing_paise,upfront_paise FROM cbs_loan_fee_snapshots WHERE loan_id=?',[$l['id']]);
            $out['principal_paise']=max(0,(int)$l['sanctioned_paise']-(int)($f['processing_paise']??0)-(int)($f['upfront_paise']??0));$out['estimated']=true;
        }elseif(in_array($l['status'],['ACTIVE','OVERDUE'],true)){
            $extra=0;$today=Util::date();$from=(string)($s['accrual_date']??'');
            if($from!==''&&$from<$today){$days=(int)((strtotime($today.' UTC')-strtotime($from.' UTC'))/86400);if($days>0&&$days<=3660)$extra=intdiv((int)$s['principal_paise']*(int)$s['annual_rate_bps']*$days+(int)$s['interest_carry'],3650000);}
            $out['principal_paise']=(int)$l['outstanding_paise'];$out['interest_paise']=(int)$s['accrued_interest_paise']+$extra;
        }elseif($l['status']==='CANCELLED'){$out['principal_paise']=0;}
        return $out;
    }
    public function list(array $u,?int $customerId=null): array {
        if($u['role']==='CUSTOMER')$customerId=(int)$u['customer_id'];
        elseif(!in_array($u['role'],['SUPER_ADMIN','ADMIN','STAFF','CHECKER','AUDITOR','COLLECTION'],true))throw new HttpException(403,'Unauthorized');
        $where=['1=1'];$params=[];
        if($u['role']!=='SUPER_ADMIN'&&$u['role']!=='CUSTOMER'){$where[]='branch_id=?';$params[]=(int)$u['branch_id'];}if($u['role']==='COLLECTION')$where[]="product_kind IN ('LOAN','GOLD_LOAN')";
        if($customerId!==null){$where[]='customer_id=?';$params[]=$customerId;}
        $rows=$this->db->fetchAll('SELECT * FROM product_subaccounts WHERE '.implode(' AND ',$where).' ORDER BY id DESC LIMIT 1000',$params);
        foreach($rows as &$s){$s['principal']=Util::rupees($s['principal_paise']);$s['interest_due']=Util::rupees($s['accrued_interest_paise']);$s['total_due_or_value']=Util::rupees((int)$s['principal_paise']+(int)$s['accrued_interest_paise']);$s['bank_va_status']=$s['bank_virtual_account_number']===null?'NOT_ALLOCATED':'BANK_CONFIRMATION_RECORDED';$lv=$this->liveLoan($s);if($lv){$s['status']=$lv['status'];if(isset($lv['principal_paise'])){$s['principal']=Util::rupees($lv['principal_paise']).(!empty($lv['estimated'])?' (est. net)':'');$s['interest_due']=Util::rupees($lv['interest_paise']??0);$s['total_due_or_value']=Util::rupees($lv['principal_paise']+($lv['interest_paise']??0));}}unset($s['bank_virtual_account_number']);}unset($s);
        return $rows;
    }
    public function statement(int $id,array $u): array {
        $s=$this->db->fetchOne('SELECT * FROM product_subaccounts WHERE id=?',[$id]);if(!$s)throw new HttpException(404,'Product account not found');
        if(($u['role']??'')==='CUSTOMER'){if((int)$s['customer_id']!==(int)$u['customer_id'])throw new HttpException(403,'Not your account');}
        elseif(!in_array($u['role']??'',['SUPER_ADMIN','ADMIN','STAFF','CHECKER','AUDITOR','COLLECTION'],true))throw new HttpException(403,'Unauthorized');
        else BranchPolicy::assertAccess($u,(int)$s['branch_id']);
        $events=$this->db->fetchAll('SELECT event_type,principal_delta_paise,interest_delta_paise,paid_paise,journal_reference,memo,posted_at FROM product_subaccount_events WHERE subaccount_id=? ORDER BY id',[$id]);foreach($events as &$ev){$ev['principal_change']=Util::rupees($ev['principal_delta_paise']);$ev['interest_change']=Util::rupees($ev['interest_delta_paise']);$ev['payment']=Util::rupees($ev['paid_paise']);}unset($ev);
        $lv=$this->liveLoan($s);
        return ['subaccount_no'=>$s['subaccount_no'],'kind'=>$s['product_kind'],'plan_code'=>$s['plan_code'],'customer_id'=>(int)$s['customer_id'],'status'=>($lv['status']??$s['status']),'rate_snapshot_bps'=>(int)$s['annual_rate_bps'],'principal'=>Util::rupees($lv['principal_paise']??$s['principal_paise']).(!empty($lv['estimated'])?' (estimated net, not yet disbursed)':''),'accrued_interest'=>Util::rupees($lv['interest_paise']??$s['accrued_interest_paise']),'maturity_date'=>$s['maturity_date'],'interest_accrued_through'=>$s['accrual_date'],'bank_va_status'=>$s['bank_virtual_account_number']===null?'NOT_ALLOCATED':'BANK_CONFIRMATION_RECORDED','events'=>$events];
    }
}
