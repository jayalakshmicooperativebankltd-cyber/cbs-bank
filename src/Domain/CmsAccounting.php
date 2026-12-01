<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\{Database,HttpException};

/** Customer balances are liabilities. Unfunded fees become customer receivables, NEVER fictitious cash. */
final class CmsAccounting {
    private LedgerService $ledger;
    private AuditService $audit;
    public function __construct(private Database $db) {$this->ledger=new LedgerService($db);$this->audit=new AuditService($db);}
    public static function money(mixed $raw): int {
        if (!is_string($raw) && !is_int($raw)) throw new HttpException(400,'Amount must be a decimal string');
        $s=trim((string)$raw);
        if (!preg_match('/^(0|[1-9][0-9]{0,10})(?:\.([0-9]{1,2}))?$/D',$s)) throw new HttpException(400,'Amount requires positive INR with at most 2 decimals');
        [$r,$c]=array_pad(explode('.',$s,2),2,'0');
        return (int)$r*100+(int)str_pad($c,2,'0');
    }
    private static function requireAdmin(array $u): void {
        if (($u['role']??'')!=='SUPER_ADMIN' || (int)($u['id']??0)<=0) throw new HttpException(403,'SUPER_ADMIN_REQUIRED');
    }
    private function config(): array {return $this->db->fetchOne('SELECT * FROM cms_accounting_config WHERE id=1') ?? throw new HttpException(503,'Accounting migration is not installed');}
    private function account(int $id,bool $lock=false): array {
        $a=$this->db->fetchOne('SELECT * FROM accounts WHERE id=?'.($lock?' FOR UPDATE':''),[$id]);
        if (!$a) throw new HttpException(404,'Account not found');
        return $a;
    }
    private static function type(string $t): string {return match(strtoupper(trim($t))){'CD','CURRENT'=>'CURRENT','SAVING','SAVINGS'=>'SAVINGS',default=>strtoupper(trim($t))};}
    /** UTC day boundary, independent of the web server's local timezone. */
    public static function isMonthEnd(string $date): bool {
        $day=\DateTimeImmutable::createFromFormat('!Y-m-d',$date,new \DateTimeZone('UTC'));
        return $day!==false && $day->format('Y-m-d')===$date && $day->modify('+1 day')->format('Y-m')!==substr($date,0,7);
    }
    public function overview(array $u): array {
        self::requireAdmin($u);
        $rules=$this->db->fetchAll('SELECT * FROM cms_fee_policies ORDER BY code,account_type');
        foreach($rules as &$p){$p['amount']=Util::rupees($p['amount_paise']);$p['threshold']=Util::rupees($p['threshold_paise']);unset($p['amount_paise'],$p['threshold_paise']);}unset($p);
        $c=$this->config();
        $c['min_out']=Util::rupees($c['min_out_paise']);$c['max_out']=Util::rupees($c['max_out_paise']);$c['daily_out']=Util::rupees($c['daily_out_paise']);
        unset($c['min_out_paise'],$c['max_out_paise'],$c['daily_out_paise']);
        return ['config'=>$c,'policies'=>$rules,'pending_requests'=>$this->db->fetchAll("SELECT r.id,r.request_key,r.account_id,a.account_no,r.code,r.evidence_ref,r.maker_id,r.status,r.created_at FROM cms_fee_requests r JOIN accounts a ON a.id=r.account_id WHERE r.status='PENDING' ORDER BY r.id DESC LIMIT 100"),'recent_fees'=>$this->db->fetchAll('SELECT e.id,a.account_no,e.amount_paise,e.gst_paise,e.total_paise,e.recovered_paise,e.status,e.created_at FROM cms_fee_events e JOIN accounts a ON a.id=e.account_id ORDER BY e.id DESC LIMIT 100')];
    }
    public function saveConfig(array $x,array $u): array {
        self::requireAdmin($u);
        $enabled=(int)(!empty($x['enabled']));$recover=(int)(!empty($x['auto_recovery']));
        $min=self::money((string)($x['min_out']??'0'));$max=self::money((string)($x['max_out']??'0'));$daily=self::money((string)($x['daily_out']??'0'));
        if($max && $min>$max)throw new HttpException(400,'Minimum exceeds maximum');
        
        $prior=$this->config();
        $this->db->execute('UPDATE cms_accounting_config SET enabled=?,auto_recovery=?,min_out_paise=?,max_out_paise=?,daily_out_paise=?,updated_by=?,updated_at=NOW() WHERE id=1',[$enabled,$recover,$min,$max,$daily,$u['id']]);
        $this->audit->add((int)$u['id'],'UPDATE','CMS_ACCOUNTING_CONFIG',1,['previous'=>$prior,'new'=>['enabled'=>$enabled,'auto_recovery'=>$recover,'min_out_paise'=>$min,'max_out_paise'=>$max,'daily_out_paise'=>$daily]]);
        return ['saved'=>true,'enabled'=>(bool)$enabled,'auto_recovery'=>(bool)$recover];
    }
    public function savePolicy(array $x,array $u): array {
        self::requireAdmin($u);
        $code=strtoupper(trim((string)($x['code']??'')));$type=self::type((string)($x['account_type']??''));
        if(!in_array($code,['MIN_BALANCE','SMS','CHEQUE_RETURN','LEGAL_NOTICE','SERVICE','LEDGER_FOLIO','BANK_STATEMENT','PASSBOOK','CHEQUE_BOOK'],true) || !in_array($type,['SAVINGS','CURRENT'],true))throw new HttpException(400,'Unknown charge type/account type');
        $amount=self::money((string)($x['amount']??'0'));$threshold=self::money((string)($x['threshold']??'0'));
        $gst=(string)($x['gst_bps']??'0');if(!ctype_digit($gst)||(int)$gst>10000)throw new HttpException(400,'GST must be 0-10000 basis points');
        $frequency=strtoupper((string)($x['frequency']??''));
        if($frequency!==($code==='MIN_BALANCE'||$code==='SMS'?'MONTHLY':'MANUAL'))throw new HttpException(400,'Invalid frequency for charge type');
        if($code!=='MIN_BALANCE' && $threshold!==0)throw new HttpException(400,'Threshold is only for minimum balance');
        $date=(string)($x['effective_date']??'');$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if(!$d || $d->format('Y-m-d')!==$date)throw new HttpException(400,'Invalid effective date');
        $enabled=(int)(!empty($x['enabled']));if($enabled && $amount<=0)throw new HttpException(400,'Enabled charge needs positive amount');
        $previous=$this->db->fetchOne('SELECT * FROM cms_fee_policies WHERE code=? AND account_type=?',[$code,$type]);
        $this->db->execute('INSERT INTO cms_fee_policies(code,account_type,amount_paise,gst_bps,threshold_paise,frequency,effective_date,enabled,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE amount_paise=VALUES(amount_paise),gst_bps=VALUES(gst_bps),threshold_paise=VALUES(threshold_paise),frequency=VALUES(frequency),effective_date=VALUES(effective_date),enabled=VALUES(enabled),updated_by=VALUES(updated_by),updated_at=NOW()',[$code,$type,$amount,(int)$gst,$threshold,$frequency,$date,$enabled,$u['id']]);
        $this->audit->add((int)$u['id'],'UPDATE','CMS_FEE_POLICY',$code.':'.$type,['previous'=>$previous,'new'=>['amount_paise'=>$amount,'gst_bps'=>(int)$gst,'threshold_paise'=>$threshold,'effective_date'=>$date,'enabled'=>$enabled]]);
        return ['saved'=>true,'code'=>$code,'account_type'=>$type];
    }
    public function createHold(array $x,array $u): array {
        self::requireAdmin($u);$id=(int)($x['account_id']??0);$kind=strtoupper(trim((string)($x['kind']??'')));
        if(!in_array($kind,['DEBIT','AMOUNT','FULL'],true))throw new HttpException(400,'Invalid hold mode');
        $amount=self::money((string)($x['amount']??'0'));
        if(($kind==='AMOUNT' && $amount<=0)||($kind!=='AMOUNT' && $amount!==0))throw new HttpException(400,'Hold amount mismatch');
        $complaint=trim((string)($x['complaint_ref']??''));$reason=trim((string)($x['reason']??''));
        if(strlen($complaint)<4||strlen($complaint)>160||strlen($reason)<10||strlen($reason)>500)throw new HttpException(400,'Complaint reference and documented reason required');
        return $this->db->transaction(function()use($u,$id,$kind,$amount,$complaint,$reason){
            $a=$this->account($id,true);if($a['status']!=='ACTIVE')throw new HttpException(400,'Account inactive');
            $holdId=$this->db->insert("INSERT INTO cms_account_holds(account_id,kind,amount_paise,complaint_ref,reason,status,placed_by,placed_at) VALUES(?,?,?,?,?,'ACTIVE',?,NOW())",[$id,$kind,$amount,$complaint,$reason,$u['id']]);
            $this->audit->add((int)$u['id'],'HOLD','CMS_ACCOUNT_HOLD',$holdId,['account_id'=>$id,'kind'=>$kind,'amount_paise'=>$amount,'complaint_ref'=>$complaint,'reason'=>$reason]);
            (new SmsAlertService($this->db))->forAccount($id,'ACCOUNT_HOLD:'.$holdId,'HOLD',['ref'=>'HOLD-'.$holdId]);
            return ['id'=>$holdId,'status'=>'ACTIVE','note'=>'CBS hold only. Submit bank-level lien separately where required.'];
        });
    }
    public function releaseHold(int $id,array $x,array $u): array {
        self::requireAdmin($u);$reason=trim((string)($x['release_reason']??''));
        if(strlen($reason)<10||strlen($reason)>500)throw new HttpException(400,'Documented release reason required');
        return $this->db->transaction(function()use($id,$u,$reason){
            $h=$this->db->fetchOne('SELECT * FROM cms_account_holds WHERE id=? FOR UPDATE',[$id]);
            if(!$h||$h['status']!=='ACTIVE')throw new HttpException(409,'Active hold not found');
            if((int)$h['placed_by']===(int)$u['id'])throw new HttpException(403,'Different authorized checker must release the hold');
            $this->db->execute("UPDATE cms_account_holds SET status='RELEASED',released_by=?,released_at=NOW(),release_reason=? WHERE id=?",[$u['id'],$reason,$id]);
            $this->audit->add((int)$u['id'],'RELEASE','CMS_ACCOUNT_HOLD',$id,['account_id'=>(int)$h['account_id'],'release_reason'=>$reason]);
            (new SmsAlertService($this->db))->forAccount((int)$h['account_id'],'ACCOUNT_HOLD_RELEASE:'.$id,'HOLD_RELEASE',['ref'=>'REL-'.$id]);
            return ['id'=>$id,'status'=>'RELEASED'];
        });
    }
    public function holds(int $accountId,array $u): array {self::requireAdmin($u);return $this->db->fetchAll('SELECT * FROM cms_account_holds WHERE account_id=? ORDER BY id DESC LIMIT 100',[$accountId]);}
    /** Call with account row SELECT ... FOR UPDATE, BEFORE any customer debit or bank rail dispatch. */
    public static function assertDebit(Database $db,array $a,int $amount,bool $external=false): void {
        $c=$db->fetchOne('SELECT * FROM cms_accounting_config WHERE id=1');if(!$c)throw new HttpException(503,'Accounting controls migration required');
        if($amount<=0)throw new HttpException(400,'Positive debit required');
        if(($a['status']??'')!=='ACTIVE')throw new HttpException(403,'Account inactive');
        $holds=$db->fetchAll("SELECT kind,amount_paise FROM cms_account_holds WHERE account_id=? AND status='ACTIVE' FOR UPDATE",[(int)$a['id']]);
        $blocked=0;foreach($holds as $h){if($h['kind']==='DEBIT'||$h['kind']==='FULL')throw new HttpException(403,'ACCOUNT_ON_HOLD');$blocked+=(int)$h['amount_paise'];}
        if((int)$a['balance_paise']-$blocked<$amount)throw new HttpException(400,'Insufficient available balance after holds');
        if((int)$c['enabled']!==1)return; // charge/limit engine is staged; holds remain enforceable
        $min=(int)$c['min_out_paise'];$max=(int)$c['max_out_paise'];$daily=(int)$c['daily_out_paise'];
        if($min && $amount<$min)throw new HttpException(400,'Below minimum transaction amount');
        if($max && $amount>$max)throw new HttpException(400,'Above maximum transaction amount');
        if($daily){$already=$db->fetchOne("SELECT COALESCE(SUM(l.amount_paise),0) n FROM journal_lines l JOIN journal_entries e ON e.id=l.entry_id WHERE l.account_id=? AND l.side='DR' AND l.gl_code='GL2000' AND e.business_date=? AND e.source_module NOT IN ('CHARGES','CMS_ACCOUNTING')",[(int)$a['id'],Util::date()]);if((int)$already['n']+$amount>$daily)throw new HttpException(400,'Daily debit limit reached');}
    }
    public static function assertIncoming(Database $db,array $a): void {
        $c=$db->fetchOne('SELECT enabled FROM cms_accounting_config WHERE id=1');
        if(!$c)throw new HttpException(503,'Accounting controls migration required');
        $h=$db->fetchOne("SELECT id FROM cms_account_holds WHERE account_id=? AND status='ACTIVE' AND kind='FULL' LIMIT 1",[(int)$a['id']]);
        if($h)throw new HttpException(403,'ACCOUNT_FULL_HOLD_INCOMING_REVIEW');
    }
    public function setSmsEligibility(array $x,array $u): array {
        self::requireAdmin($u);$aid=(int)($x['account_id']??0);$on=(int)(!empty($x['enabled']));
        $ref=trim((string)($x['authorization_ref']??''));
        if(strlen($ref)<6||strlen($ref)>160)throw new HttpException(400,'Documented member authorization/refusal reference required');
        $a=$this->account($aid);if(!in_array(self::type((string)$a['account_type']),['SAVINGS','CURRENT'],true))throw new HttpException(400,'Unsupported account type');
        $this->db->execute("INSERT INTO cms_account_fee_eligibility(account_id,code,enabled,authorization_ref,approved_by,updated_at) VALUES(?,'SMS',?,?,?,NOW()) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),authorization_ref=VALUES(authorization_ref),approved_by=VALUES(approved_by),updated_at=NOW()",[$aid,$on,$ref,$u['id']]);
        $this->audit->add((int)$u['id'],'UPDATE','CMS_SMS_ELIGIBILITY',$aid,['enabled'=>$on,'authorization_ref'=>$ref]);
        return ['account_id'=>$aid,'sms_enabled'=>(bool)$on];
    }
    public function submitFee(array $x,array $u): array {
        self::requireAdmin($u);$accountId=(int)($x['account_id']??0);$code=strtoupper(trim((string)($x['code']??'')));
        if(!in_array($code,['CHEQUE_RETURN','LEGAL_NOTICE','SERVICE','LEDGER_FOLIO','BANK_STATEMENT','PASSBOOK','CHEQUE_BOOK'],true))throw new HttpException(400,'Manual fee type required');
        $evidence=trim((string)($x['evidence_ref']??''));$key=trim((string)($x['request_key']??''));
        if(strlen($evidence)<6||strlen($evidence)>160||!preg_match('/^[A-Za-z0-9:_-]{8,90}$/',$key))throw new HttpException(400,'Evidence and unique request key required');
        $a=$this->account($accountId);
        $p=$this->policy($code,$a);
        if(!$p||!(int)$p['enabled']||$p['effective_date']>Util::date())throw new HttpException(400,'Fee is disabled or not effective');
        $previous=$this->db->fetchOne('SELECT * FROM cms_fee_requests WHERE request_key=?',[$key]);if($previous)return ['id'=>(int)$previous['id'],'status'=>$previous['status'],'duplicate'=>true];
        $id=$this->db->insert("INSERT INTO cms_fee_requests(request_key,account_id,code,evidence_ref,maker_id,status,created_at) VALUES(?,?,?,?,?,'PENDING',NOW())",[$key,$accountId,$code,$evidence,$u['id']]);
        $this->audit->add((int)$u['id'],'REQUEST','CMS_FEE_REQUEST',$id,['account_id'=>$accountId,'code'=>$code,'evidence_ref'=>$evidence]);
        return ['id'=>$id,'status'=>'PENDING'];
    }
    public function decideFee(int $id,string $decision,array $u): array {
        self::requireAdmin($u);$decision=strtoupper($decision);
        if(!in_array($decision,['APPROVE','REJECT'],true))throw new HttpException(400,'Invalid decision');
        return $this->db->transaction(function()use($id,$decision,$u){
            $r=$this->db->fetchOne('SELECT * FROM cms_fee_requests WHERE id=? FOR UPDATE',[$id]);
            if(!$r||$r['status']!=='PENDING')throw new HttpException(409,'Pending request not found');
            if((int)$r['maker_id']===(int)$u['id'])throw new HttpException(403,'Maker cannot approve own fee');
            $event=null;
            if($decision==='APPROVE'){
                if(!(int)$this->config()['enabled'])throw new HttpException(409,'Accounting engine disabled');
                $a=$this->account((int)$r['account_id'],true);
                $p=$this->policy((string)$r['code'],$a);
                if(!$p||!(int)$p['enabled']||$p['effective_date']>Util::date())throw new HttpException(400,'Fee policy disabled/not effective');
                $eventKey = 'REQ:'.$r['request_key'];
                if (in_array($r['code'], ['LEDGER_FOLIO','BANK_STATEMENT','PASSBOOK','CHEQUE_BOOK'], true)) {
                    $eventKey = 'ISSUE:'.hash('sha256', $a['id'].'|'.$r['code'].'|'.strtoupper($r['evidence_ref']));
                }
                $event=$this->billLocked($a,$p,$eventKey,'MANUAL',(string)$r['evidence_ref'],(int)$u['id']);
            }
            $this->db->execute('UPDATE cms_fee_requests SET status=?,checker_id=?,event_id=?,decided_at=NOW() WHERE id=?',[$decision==='APPROVE'?'APPROVED':'REJECTED',$u['id'],$event['id']??null,$id]);
            $this->audit->add((int)$u['id'],$decision,'CMS_FEE_REQUEST',$id,['event_id'=>$event['id']??null]);
            return ['status'=>$decision==='APPROVE'?'APPROVED':'REJECTED','event'=>$event];
        });
    }
    private function policy(string $code,array $a): ?array {return $this->db->fetchOne('SELECT * FROM cms_fee_policies WHERE code=? AND account_type=?',[$code,self::type((string)$a['account_type'])]);}
    /** Caller holds an open transaction and the account row lock. One invoice per account/month (event key). */
    public function billMinBalanceAverageInTransaction(int $accountId,int $baseFeePaise,string $period,string $evidence): array {
        if(!$this->db->pdo()->inTransaction())throw new HttpException(409,'Open transaction required');
        $a=$this->account($accountId,true);
        $p=$this->policy('MIN_BALANCE',$a);
        if(!$p||!(int)$p['enabled'])throw new HttpException(409,'Enabled MIN_BALANCE policy (GST/effective date) required');
        $p['amount_paise']=$baseFeePaise;
        return $this->billLocked($a,$p,'MINBAL_AVG:'.self::type((string)$a['account_type']).':'.$period.':'.$accountId,$period,$evidence,null,$baseFeePaise);
    }
    /** Dedicated approved alert for an ACTUAL fee debit: minimum balance, SMS service, or a service fee. */
    private function feeDebitSms(array $a,string $code,int $total,string $period,string $ref,string $eventKey): void {
        $kind=$code==='MIN_BALANCE'?'MIN_BALANCE_FEE_DEBIT':($code==='SMS'?'SMS_FEE_DEBIT':'SERVICE_FEE_DEBIT');
        (new SmsAlertService($this->db))->forAccount((int)$a['id'],'FEE_DEBIT:'.$eventKey,$kind,['amount_paise'=>$total,'billing_month'=>$period,'service'=>str_replace('_',' ',$code),'ref'=>$ref]);
    }
    private function billLocked(array $a,array $p,string $key,string $period,?string $evidence,?int $actor,?int $baseOverride=null): array {
        $existing=$this->db->fetchOne('SELECT * FROM cms_fee_events WHERE event_key=?',[$key]);if($existing)return ['id'=>(int)$existing['id'],'status'=>$existing['status'],'duplicate'=>true];
        $base=$baseOverride??(int)$p['amount_paise'];$gst=intdiv($base*(int)$p['gst_bps']+5000,10000);$total=$base+$gst;
        if($base<=0||$total<=0)throw new HttpException(400,'Fee amount not configured');
        $ref=Util::ref('CMSFEE');
        $cfg=$this->config();$holds=$this->db->fetchAll("SELECT kind,amount_paise FROM cms_account_holds WHERE account_id=? AND status='ACTIVE' FOR UPDATE",[(int)$a['id']]);
        $blocked=0;$frozen=false;foreach($holds as $h){if(in_array($h['kind'],['DEBIT','FULL'],true))$frozen=true;else $blocked+=(int)$h['amount_paise'];}
        $canPay=(int)$cfg['enabled']===1 && !$frozen && (int)$a['balance_paise']-$blocked>=$total;
        $this->ledger->ensureGl('GL1150','Uncollected Member Fees Receivable','ASSET');
        $feeIncome = match ($p['code']) {
            'SMS' => ['GL4151', 'Member SMS Fee Income'],
            'LEDGER_FOLIO' => ['GL4152', 'Member Ledger Folio Fee Income'],
            'BANK_STATEMENT' => ['GL4153', 'Member Bank Statement Fee Income'],
            'PASSBOOK' => ['GL4154', 'Member Passbook Fee Income'],
            'CHEQUE_BOOK' => ['GL4155', 'Member Cheque Book Fee Income'],
            default => ['GL4000', 'Processing Fee Income'],
        };
        if ($feeIncome[0] !== 'GL4000') {
            $this->ledger->ensureGl($feeIncome[0], $feeIncome[1], 'INCOME');
        }
        $dr=$canPay?'GL2000':'GL1150';
        $lines=[['gl_code'=>$dr,'side'=>'DR','amount_paise'=>$total,'account_id'=>$canPay?(int)$a['id']:null],['gl_code'=>$feeIncome[0],'side'=>'CR','amount_paise'=>$base]];
        if($gst>0)$lines[]=['gl_code'=>'GL2100','side'=>'CR','amount_paise'=>$gst];
        $this->ledger->post((string)$p['code'].' fee / GST '.$p['gst_bps'].'bps',$lines,$ref,(int)$a['branch_id'],'CMS_ACCOUNTING',$key);
        if($canPay)$this->db->execute('UPDATE accounts SET balance_paise=balance_paise-? WHERE id=?',[$total,$a['id']]);
        if($canPay)$this->feeDebitSms($a,(string)$p['code'],$total,$period,$ref,$key);
        $id=$this->db->insert('INSERT INTO cms_fee_events(event_key,account_id,policy_id,period_key,amount_paise,gst_paise,total_paise,recovered_paise,status,evidence_ref,billed_reference,created_by,created_at,recovered_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,NOW(),?)',[$key,$a['id'],$p['id'],$period,$base,$gst,$total,$canPay?$total:0,$canPay?'PAID':'DUE',$evidence,$ref,$actor,$canPay?Util::now():null]);
        $this->audit->add($actor,'BILL','CMS_FEE_EVENT',$id,['account_id'=>(int)$a['id'],'total_paise'=>$total,'recovered_paise'=>$canPay?$total:0,'reference'=>$ref,'evidence_ref'=>$evidence]);
        return ['id'=>$id,'reference'=>$ref,'status'=>$canPay?'PAID':'DUE','total'=>Util::rupees($total)];
    }
    public function monthly(string $period,array $u): array {
        self::requireAdmin($u);
        return $this->monthlyCore($period,(int)$u['id']);
    }
    /** Called by authenticated Branch EOD on last business/calendar day, before the EOD snapshot. */
    public function monthlyBranchOnEod(int $branchId,string $businessDate): array {
        $cfg=$this->config();
        if(!(int)$cfg['enabled'] || $businessDate!==Util::date() ||
           !self::isMonthEnd($businessDate))
            return ['posted'=>0,'skipped'=>'NOT_CURRENT_MONTH_END_OR_ENGINE_OFF'];
        if($branchId<=0)throw new HttpException(400,'Valid branch required');
        return $this->monthlyCore(substr($businessDate,0,7),null,$branchId);
    }
    private function monthlyCore(string $period,?int $actor,?int $branchId=null): array {
        if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/',$period))throw new HttpException(400,'YYYY-MM period required');
        $now=Util::date();if($period!==substr($now,0,7))throw new HttpException(400,'Only current business month supported: older months require verified historical balance snapshots');
        if(!self::isMonthEnd($now))throw new HttpException(409,'Monthly charges permitted only on UTC calendar month end, before branch EOD');
        $cfg=$this->config();if(!(int)$cfg['enabled'])throw new HttpException(409,'Accounting is disabled');
        $policies=$this->db->fetchAll("SELECT * FROM cms_fee_policies WHERE enabled=1 AND frequency='MONTHLY' AND effective_date<=? ORDER BY id",[$period.'-01']);
        $posted=0;$duplicate=0;$due=0;$errors=[];
        $minBal=MinBalanceAverage::mode()!=='off'?(new MinBalanceAverage($this->db,$this))->runMonth($period,$branchId):null;
        foreach($policies as $p){
            if($p['code']==='MIN_BALANCE'&&MinBalanceAverage::mode()==='live')continue; // replaced by the monthly-average charge
            $sql="SELECT id FROM accounts WHERE UPPER(account_type) IN (?,?) AND status='ACTIVE'";
            $args=[$p['account_type'],$p['account_type']==='SAVINGS'?'SAVING':'CD'];
            if($branchId!==null){$sql.=' AND branch_id=?';$args[]=$branchId;}
            $accounts=$this->db->fetchAll($sql.' ORDER BY id',$args);
            foreach($accounts as $row){
                try{$r=$this->db->transaction(function()use($row,$p,$period){
                    $a=$this->account((int)$row['id'],true);
                    if($a['status']!=='ACTIVE')return null;
                    if($p['code']==='MIN_BALANCE' && (int)$a['balance_paise']>=(int)$p['threshold_paise'])return null;
                    if($p['code']==='SMS' && !$this->db->fetchOne("SELECT 1 ok FROM cms_account_fee_eligibility WHERE account_id=? AND code='SMS' AND enabled=1",[(int)$a['id']]))return null;
                    return $this->billLocked($a,$p,'MONTH:'.$p['code'].':'.$p['account_type'].':'.$period.':'.$a['id'],$period,null,null);
                });if($r){if(!empty($r['duplicate']))$duplicate++;else {$posted++;if($r['status']==='DUE')$due++;}}}
                catch(\Throwable $e){$errors[]=['account_id'=>(int)$row['id'],'code'=>$p['code'],'error'=>$e->getMessage()];}
            }
        }
        $this->audit->add($actor,'RUN','CMS_MONTHLY_CHARGES',$period,['posted'=>$posted,'duplicate'=>$duplicate,'due'=>$due,'errors'=>count($errors)]);
        return ['posted'=>$posted,'duplicates'=>$duplicate,'due'=>$due,'errors'=>$errors]+($minBal!==null?['min_balance_average'=>$minBal]:[]);
    }
    /** Recover each entire due invoice, under account lock; no partial silent fee debits. */
    public function recover(int $accountId): array {
        return $this->db->transaction(function()use($accountId){
            $a=$this->account($accountId,true);$cfg=$this->config();
            if(!(int)$cfg['enabled']||!(int)$cfg['auto_recovery']||$a['status']!=='ACTIVE')return ['recovered'=>0,'count'=>0];
            $holds=$this->db->fetchAll("SELECT kind,amount_paise FROM cms_account_holds WHERE account_id=? AND status='ACTIVE' FOR UPDATE",[$accountId]);
            $blocked=0;foreach($holds as $h){if(in_array($h['kind'],['DEBIT','FULL'],true))return ['recovered'=>0,'count'=>0,'blocked'=>true];$blocked+=(int)$h['amount_paise'];}
            $available=max(0,(int)$a['balance_paise']-$blocked);$total=0;$count=0;
            $due=$this->db->fetchAll("SELECT * FROM cms_fee_events WHERE account_id=? AND status='DUE' ORDER BY id FOR UPDATE",[$accountId]);
            foreach($due as $e){$pay=(int)$e['total_paise']-(int)$e['recovered_paise'];if($pay<=0||$pay>$available)break;
                $ref=Util::ref('CMSREC');$this->ledger->post('Recovery of unpaid customer fee',[['gl_code'=>'GL2000','side'=>'DR','amount_paise'=>$pay,'account_id'=>$accountId],['gl_code'=>'GL1150','side'=>'CR','amount_paise'=>$pay]],$ref,(int)$a['branch_id'],'CMS_ACCOUNTING','RECOVER:'.$e['id']);
                $this->db->execute('UPDATE accounts SET balance_paise=balance_paise-? WHERE id=?',[$pay,$accountId]);
                $this->db->execute("UPDATE cms_fee_events SET recovered_paise=total_paise,status='PAID',recovery_reference=?,recovered_at=NOW() WHERE id=?",[$ref,$e['id']]);
                $this->audit->add(null,'RECOVER','CMS_FEE_EVENT',(int)$e['id'],['amount_paise'=>$pay,'reference'=>$ref]);
                $pc=$this->db->fetchOne('SELECT code FROM cms_fee_policies WHERE id=?',[$e['policy_id']]);$this->feeDebitSms($a,(string)($pc['code']??'SERVICE'),$pay,(string)$e['period_key'],$ref,'RECOVER:'.$e['id']);$available-=$pay;$total+=$pay;$count++;
            }
            return ['recovered'=>Util::rupees($total),'count'=>$count];
        });
    }
    public function recoverAll(array $u): array {
        self::requireAdmin($u);
        $result=$this->recoverBatch();
        $this->audit->add((int)$u['id'],'RUN','CMS_FEE_RECOVERY','BATCH',$result);
        return $result;
    }
    public function recoverBatch(): array {
        $list=$this->db->fetchAll("SELECT DISTINCT account_id FROM cms_fee_events WHERE status='DUE' ORDER BY account_id LIMIT 1000");$sum=0;$count=0;$errs=[];
        foreach($list as $row){try{$r=$this->recover((int)$row['account_id']);$sum+=(int)$r['count'];$count++;}catch(\Throwable $e){$errs[]=['account_id'=>(int)$row['account_id'],'error'=>$e->getMessage()];}}
        return ['processed_accounts'=>$count,'recovered_invoices'=>$sum,'errors'=>$errs,'more_possible'=>count($list)===1000];
    }
    public function statement(int $accountId,array $u): array {
        if(($u['role']??'')==='CUSTOMER'){$a=$this->account($accountId);if((int)$a['customer_id']!==(int)$u['customer_id'])throw new HttpException(403,'Not your account');}
        else {self::requireAdmin($u);$a=$this->account($accountId);}
        $e=$this->db->fetchAll('SELECT e.id,p.code AS charge_code,e.event_key,e.period_key,e.amount_paise,e.gst_paise,e.total_paise,e.recovered_paise,e.status,e.evidence_ref,e.billed_reference,e.recovery_reference,e.created_at,e.recovered_at FROM cms_fee_events e JOIN cms_fee_policies p ON p.id=e.policy_id WHERE e.account_id=? ORDER BY e.id DESC LIMIT 200',[$accountId]);
        $due=(int)($this->db->fetchOne("SELECT COALESCE(SUM(total_paise-recovered_paise),0) v FROM cms_fee_events WHERE account_id=? AND status='DUE'",[$accountId])['v']??0);
        return ['account_no'=>$a['account_no'],'posted_balance'=>Util::rupees($a['balance_paise']),'platform_fees'=>$this->db->fetchAll("SELECT service_code,provider_payment_id,provider_fee_paise,charge_paise,status,ledger_reference,reversal_reference,created_at FROM cbs_online_platform_fees WHERE account_id=? AND status IN ('POSTED','REVERSED') ORDER BY id DESC LIMIT 200",[$accountId]),'unpaid_fees'=>Util::rupees($due),'net_after_unpaid_fees'=>Util::rupees((int)$a['balance_paise']-$due),'events'=>$e];
    }
}
