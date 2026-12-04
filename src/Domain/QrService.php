<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\{Database,Env,HttpException,Request,QrSvg};

/**
 * QR payment address layer over existing V7 ledgers.
 * A QR never replaces the underlying CBS account/subledger and never fabricates a bank VA.
 */
final class QrService {
    private LedgerService $ledger; private ReceiptService $receipts; private AuditService $audit;
    public function __construct(private Database $db){$this->ledger=new LedgerService($db);$this->receipts=new ReceiptService($db);$this->audit=new AuditService($db);}

    public function config(array $u): array {self::adminish($u);return $this->cfg();}
    private function cfg(): array {
        $r=$this->db->fetchOne('SELECT * FROM qr_service_config WHERE id=1');
        return $r?:['id'=>1,'service_enabled'=>0,'default_bank_code'=>'BANK_QR','auto_savings'=>1,'auto_loans'=>1,'auto_product_deposits'=>1,'auto_groups'=>1,'customer_print_enabled'=>1,'branch_provision_enabled'=>1,'auto_bank_request'=>0];
    }
    private static function adminish(array $u): void {if(!in_array($u['role']??'',['SUPER_ADMIN','ADMIN','STAFF','CHECKER','AUDITOR'],true))throw new HttpException(403,'Admin access required');}
    private static function super(array $u): void {if(($u['role']??'')!=='SUPER_ADMIN')throw new HttpException(403,'Super Admin only');}
    private static function boolVal(mixed $v): int {return filter_var($v,FILTER_VALIDATE_BOOLEAN)?1:0;}

    public function saveConfig(array $x,array $u): array {
        self::super($u);$bank=strtoupper(trim((string)($x['default_bank_code']??$this->cfg()['default_bank_code']??'BANK_QR')));if(!preg_match('/^[A-Z0-9_-]{2,48}$/D',$bank))throw new HttpException(400,'Invalid bank code');
        $vals=[self::boolVal($x['service_enabled']??false),$bank,self::boolVal($x['auto_savings']??true),self::boolVal($x['auto_loans']??true),self::boolVal($x['auto_product_deposits']??true),self::boolVal($x['auto_groups']??true),self::boolVal($x['customer_print_enabled']??true),self::boolVal($x['branch_provision_enabled']??true),self::boolVal($x['auto_bank_request']??false),(int)$u['id']];
        $this->db->execute('INSERT INTO qr_service_config(id,service_enabled,default_bank_code,auto_savings,auto_loans,auto_product_deposits,auto_groups,customer_print_enabled,branch_provision_enabled,auto_bank_request,updated_by,updated_at) VALUES(1,?,?,?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE service_enabled=VALUES(service_enabled),default_bank_code=VALUES(default_bank_code),auto_savings=VALUES(auto_savings),auto_loans=VALUES(auto_loans),auto_product_deposits=VALUES(auto_product_deposits),auto_groups=VALUES(auto_groups),customer_print_enabled=VALUES(customer_print_enabled),branch_provision_enabled=VALUES(branch_provision_enabled),auto_bank_request=VALUES(auto_bank_request),updated_by=VALUES(updated_by),updated_at=NOW()',$vals);
        $this->audit->add((int)$u['id'],'QR_CONFIG_UPDATE','QR_SERVICE',1,['bank_code'=>$bank]);return $this->cfg();
    }

    public function list(array $u,?int $customerId=null): array {
        if(($u['role']??'')==='CUSTOMER')$customerId=(int)$u['customer_id'];else self::adminish($u);
        $w=['1=1'];$p=[];
        if(($u['role']??'')!=='SUPER_ADMIN'&&($u['role']??'')!=='CUSTOMER'){$w[]='q.branch_id=?';$p[]=(int)$u['branch_id'];}
        if(($u['role']??'')==='CUSTOMER'){$w[]="q.target_type='CURRENT'";} // Customers get QR only for Current accounts, not Savings/Loan.
        if($customerId!==null){$w[]='(q.customer_id=? OR (q.target_type=\'GROUP\' AND EXISTS(SELECT 1 FROM loans l WHERE l.group_id=q.group_id AND l.customer_id=?)))';$p[]=$customerId;$p[]=$customerId;}
        $rows=$this->db->fetchAll('SELECT q.*,a.account_no,l.loan_account_no,g.group_code,p.subaccount_no FROM qr_profiles q LEFT JOIN accounts a ON a.id=q.account_id LEFT JOIN loans l ON l.id=q.loan_id LEFT JOIN loan_groups g ON g.id=q.group_id LEFT JOIN product_subaccounts p ON p.id=q.product_subaccount_id WHERE '.implode(' AND ',$w).' ORDER BY q.id DESC LIMIT 2000',$p);
        foreach($rows as &$r){$r['has_qr_payload']=$r['qr_payload']!==null&&$r['qr_payload']!=='';unset($r['qr_payload']);$r['print_allowed']=(bool)($this->cfg()['customer_print_enabled']??0)&&$r['status']==='ACTIVE';}unset($r);return $rows;
    }

    public function provision(array $x,array $u): array {
        $cfg=$this->cfg();if(!(int)$cfg['service_enabled'])throw new HttpException(409,'QR service is disabled by Super Admin');
        if(($u['role']??'')!=='SUPER_ADMIN'){if(!in_array($u['role']??'',['ADMIN','STAFF'],true))throw new HttpException(403,'Branch Admin or Branch Manager only');if(!(int)$cfg['branch_provision_enabled'])throw new HttpException(403,'Branch QR provisioning disabled');}
        $target=QrPolicy::target((string)($x['target_type']??''));$id=(int)($x['target_id']??0);if($id<=0)throw new HttpException(400,'target_id required');
        return $this->provisionOne($target,$id,$u,(bool)($x['request_bank_now']??false));
    }

    private function resolve(string $target,int $id,array $u): array {
        if($target==='SAVINGS'||$target==='CURRENT'){
            $a=$this->db->fetchOne("SELECT a.*,c.name customer_name FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE a.id=?",[$id]);
            $okTypes=$target==='CURRENT'?['CURRENT','CD']:['SAVING','SAVINGS'];$kind=$target==='CURRENT'?'current':'savings';if(!$a||!in_array(strtoupper((string)$a['account_type']),$okTypes,true))throw new HttpException(404,'Active '.$kind.' account not found');if($a['status']!=='ACTIVE')throw new HttpException(409,ucfirst($kind).' account is not active');BranchPolicy::assertAccess($u,(int)$a['branch_id']);
            $va=$this->db->fetchOne("SELECT virtual_account_number,bank_code FROM virtual_account_mappings WHERE account_id=? AND status='ACTIVE' ORDER BY id DESC LIMIT 1",[$id]);
            return ['branch_id'=>(int)$a['branch_id'],'customer_id'=>(int)$a['customer_id'],'account_id'=>(int)$a['id'],'loan_id'=>null,'group_id'=>null,'product_subaccount_id'=>null,'bank_va'=>$va['virtual_account_number']??null,'bank_code'=>$va['bank_code']??null,'name'=>$a['customer_name'].' · '.($target==='CURRENT'?'Current ':'Savings ').$a['account_no'],'target_ref'=>$a['account_no']];
        }
        if($target==='LOAN'){
            $l=$this->db->fetchOne("SELECT l.*,c.name customer_name,p.product_type,ps.id product_subaccount_id,ps.bank_virtual_account_number FROM loans l JOIN customers c ON c.id=l.customer_id LEFT JOIN loan_products p ON p.id=l.product_id LEFT JOIN product_subaccounts ps ON ps.entity_id=l.id AND ps.product_kind IN ('LOAN','GOLD_LOAN') WHERE l.id=?",[$id]);
            if(!$l||!in_array($l['status'],['ACTIVE','OVERDUE'],true))throw new HttpException(409,'Active/overdue loan required');BranchPolicy::assertAccess($u,(int)$l['branch_id']);
            return ['branch_id'=>(int)$l['branch_id'],'customer_id'=>(int)$l['customer_id'],'account_id'=>null,'loan_id'=>(int)$l['id'],'group_id'=>null,'product_subaccount_id'=>$l['product_subaccount_id']? (int)$l['product_subaccount_id']:null,'bank_va'=>$l['bank_virtual_account_number']??null,'bank_code'=>null,'name'=>$l['customer_name'].' · '.(strtoupper((string)$l['product_type'])==='GOLD'?'Gold Loan ':'Loan ').$l['loan_account_no'],'target_ref'=>$l['loan_account_no']];
        }
        if($target==='PRODUCT_DEPOSIT'){
            $s=$this->db->fetchOne("SELECT ps.*,c.name customer_name FROM product_subaccounts ps JOIN customers c ON c.id=ps.customer_id WHERE ps.id=? AND ps.product_kind IN ('RD','FD')",[$id]);
            if(!$s||!in_array($s['status'],['PENDING','ACTIVE'],true))throw new HttpException(409,'Open RD/FD product ledger required');BranchPolicy::assertAccess($u,(int)$s['branch_id']);
            return ['branch_id'=>(int)$s['branch_id'],'customer_id'=>(int)$s['customer_id'],'account_id'=>null,'loan_id'=>null,'group_id'=>null,'product_subaccount_id'=>(int)$s['id'],'bank_va'=>$s['bank_virtual_account_number']??null,'bank_code'=>null,'name'=>$s['customer_name'].' · '.$s['product_kind'].' '.$s['subaccount_no'],'target_ref'=>$s['subaccount_no']];
        }
        $g=$this->db->fetchOne('SELECT * FROM loan_groups WHERE id=?',[$id]);if(!$g)throw new HttpException(404,'Loan group not found');if(in_array(strtoupper((string)$g['status']),['CLOSED','INACTIVE','CANCELLED'],true))throw new HttpException(409,'Loan group inactive');BranchPolicy::assertAccess($u,(int)$g['branch_id']);
        return ['branch_id'=>(int)$g['branch_id'],'customer_id'=>null,'account_id'=>null,'loan_id'=>null,'group_id'=>(int)$g['id'],'product_subaccount_id'=>null,'bank_va'=>null,'bank_code'=>null,'name'=>'Group '.$g['group_code'],'target_ref'=>$g['group_code']];
    }

    private function provisionOne(string $target,int $id,array $u,bool $requestNow=false): array {
        $target=QrPolicy::target($target);$r=$this->resolve($target,$id,$u);$existing=$this->db->fetchOne('SELECT * FROM qr_profiles WHERE target_type=? AND target_id=?',[$target,$id]);
        if($existing){if(($requestNow||((int)($this->cfg()['auto_bank_request']??0)===1))&&$existing['status']!=='ACTIVE')return $this->requestBank((int)$existing['id'],$u);return $this->publicProfile($existing);}
        $cfg=$this->cfg();$bank=strtoupper((string)($r['bank_code']?:$cfg['default_bank_code']));$ref=QrPolicy::qrRef((int)$r['branch_id'],$target,$id);$merchant=in_array($target,['SAVINGS','CURRENT'],true)?1:0;
        $pid=$this->db->insert('INSERT INTO qr_profiles(qr_ref,target_type,target_id,customer_id,branch_id,account_id,loan_id,group_id,product_subaccount_id,bank_code,bank_virtual_account_number,display_name,status,merchant_print_enabled,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,\'PENDING_BANK\',?,?,NOW(),NOW())',[$ref,$target,$id,$r['customer_id'],$r['branch_id'],$r['account_id'],$r['loan_id'],$r['group_id'],$r['product_subaccount_id'],$bank,$r['bank_va'],substr($r['name'],0,160),$merchant,$u['id']??null]);
        $this->audit->add(isset($u['id'])?(int)$u['id']:null,'QR_PROFILE_CREATED','QR_PROFILE',$pid,['qr_ref'=>$ref,'target_type'=>$target,'target_id'=>$id]);
        if($requestNow||((int)($cfg['auto_bank_request']??0)===1))return $this->requestBank($pid,$u);
        return $this->publicProfile($this->db->fetchOne('SELECT * FROM qr_profiles WHERE id=?',[$pid]));
    }

    public function requestBank(int $profileId,array $u): array {
        if(!in_array($u['role']??'',['SUPER_ADMIN','ADMIN'],true))throw new HttpException(403,'Admin access required');$q=$this->db->fetchOne('SELECT * FROM qr_profiles WHERE id=?',[$profileId]);if(!$q)throw new HttpException(404,'QR profile not found');BranchPolicy::assertAccess($u,(int)$q['branch_id']);if($q['status']==='ACTIVE'&&$q['qr_payload'])return $this->publicProfile($q);
        $adapter=BankAdapterRegistry::active();if(!$adapter->ready())return array_merge($this->publicProfile($q),['bank_request'=>'PENDING_CREDENTIALS']);
        $res=$adapter->createDynamicQr(['mode'=>'STATIC_ACCOUNT_QR','qr_ref'=>$q['qr_ref'],'target_type'=>$q['target_type'],'target_id'=>(int)$q['target_id'],'target_reference'=>$this->targetReference($q),'virtual_account'=>$q['bank_virtual_account_number'],'amount'=>0,'display_name'=>$q['display_name']]);
        $status=strtoupper((string)($res['status']??''));$payload=trim((string)($res['qr_payload']??''));
        if(!in_array($status,['SUCCESS','ACTIVE','CREATED'],true)||$payload==='')return array_merge($this->publicProfile($q),['bank_request'=>$status?:'PENDING','provider_message'=>$res['message']??null]);
        $pref=trim((string)($res['provider_reference']??$res['qr_reference']??$q['qr_ref']));$this->db->execute("UPDATE qr_profiles SET qr_payload=?,provider_reference=?,bank_code=?,status='ACTIVE',updated_at=NOW() WHERE id=?",[$payload,$pref,$adapter->code(),$profileId]);
        $this->audit->add(isset($u['id'])?(int)$u['id']:null,'QR_BANK_ACTIVATED','QR_PROFILE',$profileId,['provider'=>$adapter->code(),'provider_reference'=>$pref]);return $this->publicProfile($this->db->fetchOne('SELECT * FROM qr_profiles WHERE id=?',[$profileId]));
    }
    private function targetReference(array $q): string {
        if(in_array($q['target_type'],['SAVINGS','CURRENT'],true)){return (string)($this->db->fetchOne('SELECT account_no FROM accounts WHERE id=?',[$q['account_id']])['account_no']??$q['qr_ref']);}
        if($q['target_type']==='LOAN'){return (string)($this->db->fetchOne('SELECT loan_account_no FROM loans WHERE id=?',[$q['loan_id']])['loan_account_no']??$q['qr_ref']);}
        if($q['target_type']==='PRODUCT_DEPOSIT'){return (string)($this->db->fetchOne('SELECT subaccount_no FROM product_subaccounts WHERE id=?',[$q['product_subaccount_id']])['subaccount_no']??$q['qr_ref']);}
        return (string)($this->db->fetchOne('SELECT group_code FROM loan_groups WHERE id=?',[$q['group_id']])['group_code']??$q['qr_ref']);
    }

    public function confirmBank(int $id,array $x,array $u): array {
        $role=$u['role']??'';if($role!=='SUPER_ADMIN'){if(!in_array($role,['ADMIN','STAFF'],true))throw new HttpException(403,'Branch Manager or Super Admin only');if(!(int)($this->cfg()['branch_provision_enabled']??0))throw new HttpException(403,'Branch QR approval is disabled by Super Admin');}$q=$this->db->fetchOne('SELECT * FROM qr_profiles WHERE id=?',[$id]);if(!$q)throw new HttpException(404,'QR profile not found');BranchPolicy::assertAccess($u,(int)$q['branch_id']);$payload=trim((string)($x['qr_payload']??''));$pref=trim((string)($x['provider_reference']??''));$evidence=trim((string)($x['bank_evidence_ref']??''));$bank=strtoupper(trim((string)($x['bank_code']??$q['bank_code'])));
        if(strlen($payload)<10||strlen($pref)<4||strlen($evidence)<6)throw new HttpException(400,'Actual bank QR payload, provider reference and evidence reference required');
        $this->db->execute("UPDATE qr_profiles SET qr_payload=?,provider_reference=?,bank_code=?,bank_evidence_ref=?,status='ACTIVE',confirmed_by=?,updated_at=NOW() WHERE id=?",[$payload,$pref,$bank,$evidence,$u['id'],$id]);$this->audit->add((int)$u['id'],'QR_BANK_CONFIRM','QR_PROFILE',$id,['provider_reference'=>$pref,'evidence_ref'=>$evidence,'approved_by_role'=>$role]);return $this->publicProfile($this->db->fetchOne('SELECT * FROM qr_profiles WHERE id=?',[$id]));
    }

    public function setStatus(int $id,string $status,array $u): array {self::super($u);$status=strtoupper(trim($status));if(!in_array($status,['ACTIVE','SUSPENDED','CLOSED'],true))throw new HttpException(400,'Invalid QR status');$q=$this->db->fetchOne('SELECT * FROM qr_profiles WHERE id=?',[$id]);if(!$q)throw new HttpException(404,'QR profile not found');if($status==='ACTIVE'&&empty($q['qr_payload']))throw new HttpException(409,'Cannot activate without bank QR payload');$this->db->execute('UPDATE qr_profiles SET status=?,updated_at=NOW() WHERE id=?',[$status,$id]);$this->audit->add((int)$u['id'],'QR_STATUS_'.$status,'QR_PROFILE',$id);return $this->publicProfile($this->db->fetchOne('SELECT * FROM qr_profiles WHERE id=?',[$id]));}

    public function sync(array $u): array {
        self::super($u);$cfg=$this->cfg();if(!(int)$cfg['service_enabled'])throw new HttpException(409,'Enable QR service first');$todo=[];
        if((int)$cfg['auto_savings'])foreach($this->db->fetchAll("SELECT id,UPPER(account_type) account_type FROM accounts WHERE status='ACTIVE' AND UPPER(account_type) IN ('SAVING','SAVINGS','CURRENT','CD') ORDER BY id LIMIT 10000") as $r)$todo[]=[in_array($r['account_type'],['CURRENT','CD'],true)?'CURRENT':'SAVINGS',(int)$r['id']];
        if((int)$cfg['auto_loans'])foreach($this->db->fetchAll("SELECT id FROM loans WHERE status IN ('ACTIVE','OVERDUE') ORDER BY id LIMIT 10000") as $r)$todo[]=['LOAN',(int)$r['id']];
        if((int)$cfg['auto_product_deposits'])foreach($this->db->fetchAll("SELECT id FROM product_subaccounts WHERE product_kind IN ('RD','FD') AND status IN ('PENDING','ACTIVE') ORDER BY id LIMIT 10000") as $r)$todo[]=['PRODUCT_DEPOSIT',(int)$r['id']];
        if((int)$cfg['auto_groups'])foreach($this->db->fetchAll("SELECT id FROM loan_groups WHERE UPPER(COALESCE(status,'ACTIVE')) NOT IN ('CLOSED','INACTIVE','CANCELLED') ORDER BY id LIMIT 5000") as $r)$todo[]=['GROUP',(int)$r['id']];
        $created=0;$existing=0;$errors=[];foreach($todo as [$t,$id]){try{$had=(bool)$this->db->fetchOne('SELECT id FROM qr_profiles WHERE target_type=? AND target_id=?',[$t,$id]);$this->provisionOne($t,$id,$u,false);$had?$existing++:$created++;}catch(\Throwable $e){$errors[]=['target_type'=>$t,'target_id'=>$id,'error'=>$e->getMessage()];if(count($errors)>=100)break;}}
        return ['eligible'=>count($todo),'created'=>$created,'existing'=>$existing,'errors'=>$errors,'auto_bank_request'=>(bool)$cfg['auto_bank_request']];
    }

    public function customerMerchant(int $id,bool $enabled,array $u): array {
        if(($u['role']??'')!=='CUSTOMER')throw new HttpException(403,'Customer only');$cfg=$this->cfg();if(!(int)$cfg['customer_print_enabled'])throw new HttpException(403,'Customer QR printing disabled');$q=$this->db->fetchOne("SELECT * FROM qr_profiles WHERE id=? AND customer_id=? AND target_type='CURRENT'",[$id,$u['customer_id']]);if(!$q)throw new HttpException(404,'Current account QR not found');$this->db->execute('UPDATE qr_profiles SET merchant_print_enabled=?,updated_at=NOW() WHERE id=?',[$enabled?1:0,$id]);return $this->publicProfile($this->db->fetchOne('SELECT * FROM qr_profiles WHERE id=?',[$id]));
    }

    public function svg(int $id,array $u): string {$q=$this->authorisedProfile($id,$u);if($q['status']!=='ACTIVE'||empty($q['qr_payload']))throw new HttpException(409,'Bank-confirmed QR is not active');return QrSvg::svg((string)$q['qr_payload']);}
    public function printData(int $id,array $u): array {$q=$this->authorisedProfile($id,$u);if($q['status']!=='ACTIVE'||empty($q['qr_payload']))throw new HttpException(409,'Bank-confirmed QR is not active');return ['id'=>(int)$q['id'],'qr_ref'=>$q['qr_ref'],'display_name'=>$q['display_name'],'target_type'=>$q['target_type'],'target_reference'=>$this->targetReference($q),'merchant_print_enabled'=>(bool)$q['merchant_print_enabled'],'bank_code'=>$q['bank_code']];}
    private function authorisedProfile(int $id,array $u): array {$q=$this->db->fetchOne('SELECT * FROM qr_profiles WHERE id=?',[$id]);if(!$q)throw new HttpException(404,'QR not found');if(($u['role']??'')==='CUSTOMER'){if($q['target_type']!=='CURRENT')throw new HttpException(403,'QR is available only for Current accounts');if((int)($q['customer_id']??0)!==(int)$u['customer_id']){if($q['target_type']!=='GROUP'||!$this->db->fetchOne('SELECT id FROM loans WHERE group_id=? AND customer_id=? LIMIT 1',[$q['group_id'],$u['customer_id']]))throw new HttpException(403,'Not your QR');}}else{self::adminish($u);BranchPolicy::assertAccess($u,(int)$q['branch_id']);}return $q;}
    private function publicProfile(?array $q): array {if(!$q)throw new HttpException(404,'QR profile not found');return ['id'=>(int)$q['id'],'qr_ref'=>$q['qr_ref'],'target_type'=>$q['target_type'],'target_id'=>(int)$q['target_id'],'customer_id'=>$q['customer_id']!==null?(int)$q['customer_id']:null,'branch_id'=>(int)$q['branch_id'],'display_name'=>$q['display_name'],'bank_code'=>$q['bank_code'],'provider_reference'=>$q['provider_reference'],'status'=>$q['status'],'has_qr_payload'=>!empty($q['qr_payload']),'merchant_print_enabled'=>(bool)$q['merchant_print_enabled']];}

    /** Canonical signed callback fields: event_id/bank_transaction_id, qr_ref/provider_reference/virtual_account, amount, status, utr/rrn. */
    public function ingest(string $bankCode,Request $r): array {
        $raw=$r->raw();$sig=(string)($r->header('x-bank-signature')??$r->header('x-signature')??'');$internal=(string)($r->header('x-internal-provider-key')??'');$adapter=BankAdapterRegistry::active();$ok=$adapter->verifyWebhook($raw,$sig,$r->headers);$key=(string)(Env::get('INTERNAL_PROVIDER_KEY','')??'');if(!$ok&&!($key!==''&&$internal!==''&&hash_equals($key,$internal)))throw new HttpException(401,'QR_WEBHOOK_UNAUTHENTICATED');
        $provider=strtoupper(trim($adapter->code()));$pathProvider=strtoupper(trim($bankCode));if($pathProvider!==''&&$pathProvider!==$provider)throw new HttpException(400,'QR_PROVIDER_MISMATCH');
        return $this->postCredit($provider,$r->json(),$raw);
    }
    /** Post a QR credit whose transport authenticity was already verified by a dedicated provider receiver (e.g. public/webhook/razorpay.php verifies the Razorpay HMAC itself). Not routed; in-process only. $x uses the same canonical fields as the signed webhook. */
    public function ingestVerified(string $provider,array $x,string $raw): array {
        $provider=strtoupper(trim($provider));if(!preg_match('/^[A-Z0-9_-]{2,32}$/D',$provider))throw new HttpException(400,'Invalid QR provider');
        return $this->postCredit($provider,$x,$raw);
    }
    private function postCredit(string $provider,array $x,string $raw): array {
        $event=trim((string)($x['bank_transaction_id']??$x['event_id']??$x['utr']??$x['rrn']??''));if($event==='')throw new HttpException(400,'Bank transaction identity required');$old=$this->db->fetchOne('SELECT * FROM qr_credit_events WHERE provider=? AND event_id=?',[$provider,$event]);if($old)return ['status'=>$old['posting_status'],'event_id'=>$event,'posting_reference'=>$old['posting_reference'],'idempotent_replay'=>true];
        $amount=Util::paise($x['amount']??0);$status=strtoupper(trim((string)($x['credit_status']??$x['status']??'')));$utr=trim((string)($x['utr']??$x['rrn']??$event));$id=$this->db->insert("INSERT INTO qr_credit_events(provider,event_id,utr_rrn,amount_paise,external_status,posting_status,payload_hash,created_at) VALUES(?,?,?,?,?,'RECEIVED',?,NOW())",[$provider,$event,$utr,$amount,$status,hash('sha256',$raw)]);
        // Smart Collect 2.0: method + payer VPA on the credit record (needs database/smart_collect_vpa_v1.sql; ignored until migrated).
        if(!empty($x['method'])){try{$this->db->execute('UPDATE qr_credit_events SET method=?,payer_vpa=? WHERE id=?',[substr((string)$x['method'],0,20),$x['payer_vpa']??null,$id]);}catch(\Throwable){}}
        if($amount<=0){$this->markEvent($id,'EXCEPTION',null,'INVALID_AMOUNT');return ['status'=>'EXCEPTION','reason'=>'INVALID_AMOUNT','event_id'=>$event];}
        if(!QrPolicy::successfulCreditStatus($status)){$this->markEvent($id,'PENDING_VERIFICATION',null,'BANK_STATUS_NOT_FINAL');return ['status'=>'PENDING_VERIFICATION','event_id'=>$event];}
        $qrRef=trim((string)($x['qr_ref']??$x['merchant_reference']??''));$pref=trim((string)($x['provider_reference']??$x['qr_provider_reference']??''));$va=trim((string)($x['virtual_account']??$x['va_number']??$x['virtual_account_number']??''));$q=null;if($qrRef!=='')$q=$this->db->fetchOne('SELECT * FROM qr_profiles WHERE qr_ref=?',[$qrRef]);if(!$q&&$pref!=='')$q=$this->db->fetchOne('SELECT * FROM qr_profiles WHERE provider_reference=?',[$pref]);if(!$q&&$va!=='')$q=$this->db->fetchOne('SELECT * FROM qr_profiles WHERE bank_virtual_account_number=? ORDER BY id DESC LIMIT 1',[$va]);
        // Smart Collect virtual account: matched only through razorpay_virtual_accounts (issued by CBS for one account).
        // IMPORTANT: a Razorpay VA ID is authoritative. Never allow qr_ref, notes, or a
        // different QR profile to redirect that verified bank-account credit to another member.
        $rzpVa=trim((string)($x['razorpay_virtual_account_id']??''));
        if($rzpVa!=='')$q=$this->razorpayVaProfile($rzpVa,$va);
        // Smart Collect 2.0: VA id is tried first (above). Only an UNMAPPED VA id falls back to the signed receiver's bank account number / VPA.
        $this->ambiguousReceiver=false;
        if(!$q&&!$this->rzpVaIdKnown($rzpVa))$q=$this->razorpayReceiverProfile((array)($x['receiver_account_numbers']??[]),trim((string)($x['receiver_vpa']??'')));
        if(!$q){$why=$this->ambiguousReceiver?'AMBIGUOUS_RECEIVER':'UNKNOWN_QR';$this->markEvent($id,'EXCEPTION',null,$why);return ['status'=>'EXCEPTION','reason'=>$why,'event_id'=>$event];}
        $this->db->execute('UPDATE qr_credit_events SET qr_profile_id=? WHERE id=?',[$q['id'],$id]);
        if($q['status']!=='ACTIVE')return $this->toSuspense($id,$q,$amount,$utr,'QR_NOT_ACTIVE');
        try{
            if(in_array($q['target_type'],['SAVINGS','CURRENT'],true))$result=$this->postSavings($q,$provider,$event,$amount,$utr);
            elseif($q['target_type']==='LOAN')$result=(new LoanService($this->db))->repayExternalQr((int)$q['loan_id'],$amount,'QR:'.$provider.':'.$event,(int)$q['branch_id']);
            elseif($q['target_type']==='PRODUCT_DEPOSIT')$result=(new ProductSubaccounts($this->db))->fundExternalBank((int)$q['product_subaccount_id'],$amount,'QR:'.$provider.':'.$event);
            elseif($q['target_type']==='GROUP')$result=$this->postGroup($q,$provider,$event,$amount);
            else throw new HttpException(409,'Unsupported QR target');
            $ref=(string)($result['reference']??$result['posting_reference']??'');$this->markEvent($id,'POSTED',$ref,null);$this->audit->add(null,'QR_CREDIT_POSTED','QR_PROFILE',(int)$q['id'],['event_id'=>$event,'utr'=>$utr,'amount_paise'=>$amount,'target_type'=>$q['target_type'],'reference'=>$ref]);
            // Collection API: notify the owning developer/merchant client's webhook (best-effort).
            if(($q['target_type']??'')==='CURRENT'&&!empty($q['api_client_id'])){try{(new CollectionApiService($this->db))->notifyForQrCredit($q,$amount,$ref);}catch(\Throwable $e){error_log('COLLECTION_API_QR_NOTIFY: '.$e->getMessage());}}
            return ['status'=>'POSTED','event_id'=>$event,'qr_ref'=>$q['qr_ref'],'target_type'=>$q['target_type'],'posting_reference'=>$ref,'result'=>$result];
        }catch(\Throwable $e){return $this->toSuspense($id,$q,$amount,$utr,substr($e->getMessage(),0,180));}
    }
    private bool $ambiguousReceiver=false;
    private function rzpVaIdKnown(string $id): bool {
        if($id==='')return false;
        foreach(['razorpay_virtual_accounts','razorpay_product_virtual_accounts'] as $t){try{if($this->db->fetchOne("SELECT 1 FROM $t WHERE rzp_va_id=? LIMIT 1",[$id]))return true;}catch(\Throwable){}}
        return false;
    }
    /** Maps by receiver account number / VPA of the verified VA entity (never payer notes). Ambiguous or unmapped => null. */
    private function razorpayReceiverProfile(array $numbers,string $vpa): ?array {
        $this->ambiguousReceiver=false;
        $numbers=array_values(array_filter(array_map('strval',$numbers),static fn($n)=>preg_match('/^[0-9]{6,40}$/D',$n)));
        if(!$numbers&&$vpa==='')return null;$hits=[];
        foreach(['razorpay_virtual_accounts','razorpay_product_virtual_accounts'] as $t){
            $w=[];$p=[];if($numbers){$w[]='va_account_number IN ('.implode(',',array_fill(0,count($numbers),'?')).')';$p=$numbers;}
            if($vpa!==''){$w[]='vpa_address=?';$p[]=strtolower($vpa);}
            try{foreach($this->db->fetchAll("SELECT rzp_va_id,va_account_number FROM $t WHERE status='ACTIVE' AND rzp_va_id IS NOT NULL AND (".implode(' OR ',$w).')',$p) as $r)$hits[(string)$r['rzp_va_id']]=(string)$r['va_account_number'];}catch(\Throwable){}
        }
        // Two mappings share the receiver: never guess; operator review via EXCEPTION/AMBIGUOUS_RECEIVER.
        if(count($hits)>1)$this->ambiguousReceiver=true;
        if(count($hits)!==1)return null;
        return $this->razorpayVaProfile((string)array_key_first($hits),(string)reset($hits));
    }
    /** Synthetic target for a verified Smart Collect VA credit. Same shape postSavings()/toSuspense() expect; no qr_profiles row. */
    private function razorpayVaProfile(string $rzpVaId,string $va): ?array {
        $m=(new RazorpayVirtualAccountService($this->db))->resolveVerified($rzpVaId,$va);if(!$m)return $this->razorpayProductVaProfile($rzpVaId,$va);
        $a=$this->db->fetchOne('SELECT id,account_no,account_type,status,customer_id,branch_id FROM accounts WHERE id=?',[(int)$m['account_id']]);if(!$a)return null;
        // The stored mapping must still be identical to the CBS owner/account identity.
        // Fail closed on reused/deleted/moved accounts or a corrupted mapping.
        if((int)$a['customer_id']!==(int)$m['customer_id'] ||
           (int)$a['branch_id']!==(int)$m['branch_id'] ||
           (string)$a['account_no']!==(string)$m['account_no'] ||
           strtoupper((string)$a['account_type'])!==strtoupper((string)$m['account_type']))return null;
        $kind=strtoupper((string)$a['account_type']);
        if(!in_array($kind,['SAVING','SAVINGS','CURRENT','CD'],true))return null;
        $type=in_array($kind,['CURRENT','CD'],true)?'CURRENT':'SAVINGS';
        return ['id'=>null,'qr_ref'=>'RZPVA:'.$a['account_no'],'target_type'=>$type,'target_id'=>(int)$a['id'],'customer_id'=>(int)$a['customer_id'],'branch_id'=>(int)$a['branch_id'],'account_id'=>(int)$a['id'],'loan_id'=>null,'group_id'=>null,'product_subaccount_id'=>null,'status'=>strtoupper((string)$a['status'])==='ACTIVE'?'ACTIVE':'INACTIVE','api_client_id'=>null,'provider_reference'=>$rzpVaId];
    }
    /**
     * Smart Collect V2: synthetic target for a verified VA issued to a LOAN (incl. Daily Finance), GROUP pool or RD/FD ledger.
     * Same shape postCredit()/toSuspense() already consume; posting itself reuses LoanService / postGroup / ProductSubaccounts.
     * Fails closed (null => EXCEPTION/UNKNOWN_QR) if the stored mapping no longer matches the live CBS record.
     */
    private function razorpayProductVaProfile(string $rzpVaId,string $va): ?array {
        try{$m=$this->db->fetchOne("SELECT * FROM razorpay_product_virtual_accounts WHERE rzp_va_id=? AND status='ACTIVE' LIMIT 1",[$rzpVaId]);}catch(\Throwable){return null;}
        if(!$m)return null;
        if($va!==''&&(string)$m['va_account_number']!==$va)return null;
        $base=['id'=>null,'account_id'=>null,'loan_id'=>null,'group_id'=>null,'product_subaccount_id'=>null,'api_client_id'=>null,'provider_reference'=>$rzpVaId,'branch_id'=>(int)$m['branch_id'],'customer_id'=>$m['customer_id']!==null?(int)$m['customer_id']:null,'target_id'=>(int)$m['target_id']];
        $id=(int)$m['target_id'];
        switch((string)$m['target_type']){
            case 'LOAN':
                $l=$this->db->fetchOne('SELECT id,loan_account_no,customer_id,branch_id,status,group_id FROM loans WHERE id=?',[$id]);
                if(!$l||(int)$l['customer_id']!==(int)$m['customer_id']||(int)$l['branch_id']!==(int)$m['branch_id']||(string)$l['loan_account_no']!==(string)$m['target_ref']||!empty($l['group_id']))return null;
                return array_merge($base,['qr_ref'=>'RZPVA:LOAN:'.$l['loan_account_no'],'target_type'=>'LOAN','loan_id'=>$id,'status'=>in_array((string)$l['status'],['ACTIVE','OVERDUE'],true)?'ACTIVE':'INACTIVE']);
            case 'GROUP':
                $g=$this->db->fetchOne('SELECT id,group_code,branch_id,status FROM loan_groups WHERE id=?',[$id]);
                if(!$g||(int)$g['branch_id']!==(int)$m['branch_id']||(string)$g['group_code']!==(string)$m['target_ref'])return null;
                return array_merge($base,['qr_ref'=>'RZPVA:GROUP:'.$g['group_code'],'target_type'=>'GROUP','group_id'=>$id,'status'=>in_array(strtoupper((string)$g['status']),['CLOSED','INACTIVE','CANCELLED'],true)?'INACTIVE':'ACTIVE']);
            case 'PRODUCT_DEPOSIT':
                $s=$this->db->fetchOne("SELECT id,subaccount_no,product_kind,customer_id,branch_id,status FROM product_subaccounts WHERE id=? AND product_kind IN ('RD','FD')",[$id]);
                if(!$s||(int)$s['customer_id']!==(int)$m['customer_id']||(int)$s['branch_id']!==(int)$m['branch_id']||(string)$s['subaccount_no']!==(string)$m['target_ref'])return null;
                return array_merge($base,['qr_ref'=>'RZPVA:DEP:'.$s['subaccount_no'],'target_type'=>'PRODUCT_DEPOSIT','product_subaccount_id'=>$id,'status'=>in_array((string)$s['status'],['PENDING','ACTIVE'],true)?'ACTIVE':'INACTIVE']);
        }
        return null;
    }
    private function markEvent(int $id,string $status,?string $ref,?string $reason): void {$this->db->execute('UPDATE qr_credit_events SET posting_status=?,posting_reference=?,exception_reason=?,posted_at=IF(? IN (\'POSTED\',\'SUSPENSE\'),NOW(),posted_at) WHERE id=?',[$status,$ref,$reason,$status,$id]);}
    private function postSavings(array $q,string $provider,string $event,int $amount,string $utr): array {
        $result=$this->db->transaction(function()use($q,$provider,$event,$amount,$utr){$a=$this->db->fetchOne('SELECT * FROM accounts WHERE id=? FOR UPDATE',[$q['account_id']]);if(!$a||$a['status']!=='ACTIVE')throw new HttpException(409,'CBS deposit account unavailable');CmsAccounting::assertIncoming($this->db,$a);$idem='QRSAV:'.$provider.':'.$event;$old=$this->db->fetchOne('SELECT reference FROM journal_entries WHERE idempotency_key=?',[$idem]);if($old)return ['reference'=>$old['reference'],'account_no'=>$a['account_no'],'idempotent_replay'=>true];$this->db->execute('UPDATE accounts SET balance_paise=balance_paise+? WHERE id=?',[$amount,$a['id']]);$ref=Util::ref('QRSAV');$this->ledger->ensureGl('GL1300','Bank Clearing','ASSET');$isCurrent=($q['target_type']??'')==='CURRENT';$this->ledger->post($isCurrent?'Verified QR credit to current':'Verified QR credit to savings',[['gl_code'=>'GL1300','side'=>'DR','amount_paise'=>$amount],['gl_code'=>'GL2000','side'=>'CR','amount_paise'=>$amount,'account_id'=>(int)$a['id']]],$ref,(int)$a['branch_id'],($isCurrent?'QR_CURRENT':'QR_SAVINGS'),$idem);$receipt=$this->receipts->create((int)$a['customer_id'],($isCurrent?'QR_CURRENT_CREDIT':'QR_SAVINGS_CREDIT'),$amount,$ref,'QR');return ['reference'=>$ref,'receipt'=>$receipt,'account_no'=>$a['account_no'],'credited'=>Util::rupees($amount),'utr'=>$utr];});
        try{(new CmsAccounting($this->db))->recover((int)$q['account_id']);}catch(\Throwable $e){$this->audit->add(null,'QR_FEE_RECOVERY_REVIEW','ACCOUNT',(int)$q['account_id'],['error'=>$e->getMessage()]);}return $result;
    }
    private function postGroup(array $q,string $provider,string $event,int $amount): array {
        return $this->db->transaction(function()use($q,$provider,$event,$amount){$g=$this->db->fetchOne('SELECT * FROM loan_groups WHERE id=? FOR UPDATE',[$q['group_id']]);if(!$g)throw new HttpException(409,'Group missing');$idem='QRGRP:'.$provider.':'.$event;$old=$this->db->fetchOne('SELECT reference FROM journal_entries WHERE idempotency_key=?',[$idem]);if($old)return ['reference'=>$old['reference'],'idempotent_replay'=>true];$this->db->execute('INSERT INTO group_qr_ledger(group_id,branch_id,balance_paise,updated_at) VALUES(?,?,?,NOW()) ON DUPLICATE KEY UPDATE balance_paise=balance_paise+VALUES(balance_paise),updated_at=NOW()',[$q['group_id'],$q['branch_id'],$amount]);$this->ledger->ensureGl('GL1300','Bank Clearing','ASSET');$this->ledger->ensureGl('GL2060','Group QR collections pending loan allocation','LIABILITY');$ref=Util::ref('QRGRP');$this->ledger->post('Verified group QR collection',[['gl_code'=>'GL1300','side'=>'DR','amount_paise'=>$amount],['gl_code'=>'GL2060','side'=>'CR','amount_paise'=>$amount]],$ref,(int)$q['branch_id'],'QR_GROUP',$idem);return ['reference'=>$ref,'group_id'=>(int)$q['group_id'],'group_balance'=>$this->groupBalancePaise((int)$q['group_id'])/100];});
    }
    private function groupBalancePaise(int $groupId): int {return (int)($this->db->fetchOne('SELECT balance_paise FROM group_qr_ledger WHERE group_id=?',[$groupId])['balance_paise']??0);}
    public function createGroup(array $x,array $u): array {self::adminish($u);$code=strtoupper(trim((string)($x['group_code']??'')));if(!preg_match('/^[A-Z0-9_-]{2,48}$/',$code))throw new HttpException(400,'Group code must be 2-48 letters, digits, - or _');$bid=($u['role']??'')==='SUPER_ADMIN'?(int)($x['branch_id']??0):(int)$u['branch_id'];if($bid<=0)throw new HttpException(400,'branch_id required');BranchPolicy::assertAccess($u,$bid);if($this->db->fetchOne('SELECT id FROM loan_groups WHERE group_code=?',[$code]))throw new HttpException(409,'Group code already exists');$id=$this->db->insert("INSERT INTO loan_groups(group_code,branch_id,status,created_at) VALUES(?,?,'ACTIVE',NOW())",[$code,$bid]);$this->autoProvision('GROUP',$id);return ['group_id'=>$id,'group_code'=>$code,'status'=>'ACTIVE'];}
    public function targets(string $type,array $u): array {self::adminish($u);$t=QrPolicy::target($type);$b=($u['role']??'')==='SUPER_ADMIN'?null:(int)$u['branch_id'];$w=$b===null?'':' AND %s.branch_id='.$b;
        if($t==='SAVINGS'||$t==='CURRENT'){$types=$t==='CURRENT'?"'CURRENT','CD'":"'SAVING','SAVINGS'";return $this->db->fetchAll("SELECT a.id,CONCAT(a.account_no,' · ',c.name) label FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE a.status='ACTIVE' AND UPPER(a.account_type) IN ($types)".sprintf($w,'a')." ORDER BY a.id DESC LIMIT 2000");}
        if($t==='LOAN')return $this->db->fetchAll("SELECT l.id,CONCAT(l.loan_account_no,' · ',c.name) label FROM loans l JOIN customers c ON c.id=l.customer_id WHERE l.status IN ('ACTIVE','OVERDUE')".sprintf($w,'l')." ORDER BY l.id DESC LIMIT 2000");
        if($t==='GROUP')return $this->db->fetchAll("SELECT g.id,g.group_code label FROM loan_groups g WHERE 1=1".sprintf($w,'g')." ORDER BY g.id DESC LIMIT 2000");
        return $this->db->fetchAll("SELECT ps.id,CONCAT(ps.subaccount_no,' · ',c.name) label FROM product_subaccounts ps JOIN customers c ON c.id=ps.customer_id WHERE ps.product_kind IN ('RD','FD')".sprintf($w,'ps')." ORDER BY ps.id DESC LIMIT 2000");}
    /** Best-effort: create the QR for a newly created account/loan/group when Super Admin enabled the matching auto flag. Never blocks the caller. */
    public function autoProvision(string $target,int $id,bool $activateNow=false): void {
        // Smart Collect V2: provider VA for the same new record (own flags, never blocks or throws).
        try{$vt=['SAVINGS'=>'ACCOUNT','CURRENT'=>'ACCOUNT','LOAN'=>'LOAN','GROUP'=>'GROUP','PRODUCT_DEPOSIT'=>'PRODUCT_DEPOSIT'][QrPolicy::target($target)]??null;if($vt)(new RazorpayVaProvisioner($this->db))->autoProvision($vt,$id);}catch(\Throwable $e){error_log('RZP_VA_HOOK: '.$e->getMessage());}
        try{
            $cfg=$this->cfg();if(!(int)($cfg['service_enabled']??0))return;
            $t=QrPolicy::target($target);$flag=['SAVINGS'=>'auto_savings','CURRENT'=>'auto_savings','LOAN'=>'auto_loans','GROUP'=>'auto_groups','PRODUCT_DEPOSIT'=>'auto_product_deposits'][$t]??null;
            if(!$flag||!(int)($cfg[$flag]??0))return;
            $sys=['role'=>'SUPER_ADMIN','id'=>null,'branch_id'=>0];$p=$this->provisionOne($t,$id,$sys,false);
            if($activateNow&&strtoupper((string)($p['status']??''))!=='ACTIVE'&&!empty($p['id']))$this->requestBank((int)$p['id'],$sys);
        }catch(\Throwable $e){try{$this->audit->add(null,'QR_AUTO_PROVISION_FAILED','QR_TARGET',$id,['target'=>$target,'error'=>$e->getMessage()]);}catch(\Throwable){}}
    }
    public function listGroups(array $u): array {self::adminish($u);$w=['1=1'];$p=[];if(($u['role']??'')!=='SUPER_ADMIN'){$w[]='g.branch_id=?';$p[]=(int)$u['branch_id'];}$rows=$this->db->fetchAll("SELECT g.id,g.group_code,g.status,(SELECT COUNT(*) FROM loans l WHERE l.group_id=g.id AND l.status<>'CANCELLED') AS total_loans,(SELECT COUNT(*) FROM loans l WHERE l.group_id=g.id AND l.status IN ('ACTIVE','OVERDUE')) AS active_loans,(SELECT COUNT(DISTINCT l.customer_id) FROM loans l WHERE l.group_id=g.id AND l.status<>'CANCELLED') AS members,(SELECT COALESCE(SUM(l.outstanding_paise),0) FROM loans l WHERE l.group_id=g.id AND l.status IN ('ACTIVE','OVERDUE')) AS outstanding_paise,(SELECT q.status FROM qr_profiles q WHERE q.target_type='GROUP' AND q.target_id=g.id LIMIT 1) AS qr_status FROM loan_groups g WHERE ".implode(' AND ',$w).' ORDER BY g.id DESC LIMIT 2000',$p);foreach($rows as &$r){$r['outstanding']=Util::rupees((int)$r['outstanding_paise']);}unset($r);return $rows;}
    public function groupDetail(int $groupId,array $u): array {self::adminish($u);$g=$this->db->fetchOne('SELECT * FROM loan_groups WHERE id=?',[$groupId]);if(!$g)throw new HttpException(404,'Group not found');BranchPolicy::assertAccess($u,(int)$g['branch_id']);$qr=$this->db->fetchOne("SELECT id,qr_ref,status FROM qr_profiles WHERE target_type='GROUP' AND target_id=?",[$groupId]);$loans=$this->db->fetchAll("SELECT l.id,l.loan_account_no,l.customer_id,c.name customer_name,c.cif,l.status,l.sanctioned_paise,l.outstanding_paise FROM loans l LEFT JOIN customers c ON c.id=l.customer_id WHERE l.group_id=? AND l.status<>'CANCELLED' ORDER BY l.id",[$groupId]);foreach($loans as &$l){$l['sanctioned']=Util::rupees((int)$l['sanctioned_paise']);$l['outstanding']=Util::rupees((int)$l['outstanding_paise']);}unset($l);return ['group_id'=>$groupId,'group_code'=>$g['group_code'],'status'=>$g['status'],'qr'=>$qr?:null,'balance'=>Util::rupees($this->groupBalancePaise($groupId)),'loans'=>$loans];}
    public function groupBalance(int $groupId,array $u): array {self::adminish($u);$g=$this->db->fetchOne('SELECT * FROM loan_groups WHERE id=?',[$groupId]);if(!$g)throw new HttpException(404,'Group not found');BranchPolicy::assertAccess($u,(int)$g['branch_id']);$bal=$this->groupBalancePaise($groupId);return ['group_id'=>$groupId,'group_code'=>$g['group_code'],'balance'=>Util::rupees($bal),'loans'=>$this->db->fetchAll("SELECT id,loan_account_no,customer_id,outstanding_paise,status FROM loans WHERE group_id=? AND status IN ('ACTIVE','OVERDUE') ORDER BY id",[$groupId])];}
    public function allocateGroup(int $groupId,array $x,array $u): array {if(!in_array($u['role']??'',['SUPER_ADMIN','ADMIN','CHECKER','STAFF'],true))throw new HttpException(403,'Admin, checker or branch manager required');$amount=Util::paise($x['amount']??0);$loanId=(int)($x['loan_id']??0);$key=trim((string)($x['request_key']??''));if($amount<=0||$loanId<=0||!preg_match('/^[A-Za-z0-9:_-]{8,100}$/D',$key))throw new HttpException(400,'loan_id, positive amount and unique request_key required');return (new LoanService($this->db))->repayFromGroupQr($groupId,$loanId,$amount,$key,$u);}
    private function toSuspense(int $eventId,array $q,int $amount,string $utr,string $reason): array {
        $res=$this->db->transaction(function()use($eventId,$q,$amount,$utr,$reason){$e=$this->db->fetchOne('SELECT * FROM qr_credit_events WHERE id=? FOR UPDATE',[$eventId]);if(!$e)throw new HttpException(404,'QR event missing');if($e['posting_status']==='SUSPENSE')return ['reference'=>$e['posting_reference'],'idempotent_replay'=>true];$idem='QRSUSP:'.$e['provider'].':'.$e['event_id'];$old=$this->db->fetchOne('SELECT reference FROM journal_entries WHERE idempotency_key=?',[$idem]);if($old)return ['reference'=>$old['reference'],'idempotent_replay'=>true];$this->ledger->ensureGl('GL1300','Bank Clearing','ASSET');$this->ledger->ensureGl('GL2200','Suspense / unidentified credits','LIABILITY');$ref=Util::ref('QRSUSP');$this->ledger->post('QR credit held in suspense: '.$reason,[['gl_code'=>'GL1300','side'=>'DR','amount_paise'=>$amount],['gl_code'=>'GL2200','side'=>'CR','amount_paise'=>$amount]],$ref,(int)$q['branch_id'],'QR_SUSPENSE',$idem);$sref=Util::ref('SUSP');$this->db->insert("INSERT INTO suspense_items(suspense_ref,branch_id,external_reference,amount_paise,description,status,created_by,created_at) VALUES(?,?,?,?,?,'OPEN',NULL,NOW())",[$sref,$q['branch_id'],$utr,$amount,substr('QR '.$q['qr_ref'].' | '.$reason,0,255)]);return ['reference'=>$ref,'suspense_ref'=>$sref];});$this->markEvent($eventId,'SUSPENSE',(string)$res['reference'],$reason);return ['status'=>'SUSPENSE','reason'=>$reason,'posting_reference'=>$res['reference'],'suspense_ref'=>$res['suspense_ref']??null];
    }
}
