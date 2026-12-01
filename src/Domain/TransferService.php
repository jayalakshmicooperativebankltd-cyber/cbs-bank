<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\Database;
use Jayalakshmi\Core\Env;
use Jayalakshmi\Core\HttpException;
final class TransferService {
    private LedgerService $ledger; private AuditService $audit; private ReceiptService $receipts;
    public function __construct(private Database $db){$this->ledger=new LedgerService($db);$this->audit=new AuditService($db);$this->receipts=new ReceiptService($db);}
    public function beneficiaries(int $customerId): array {
        $r=$this->db->fetchAll("SELECT * FROM customer_beneficiaries WHERE customer_id=? AND active=1 ORDER BY id DESC",[$customerId]);
        foreach($r as &$b){
            if($b['bank_account_no'])$b['bank_account_no_masked']='****'.substr((string)$b['bank_account_no'],-4);
            unset($b['bank_account_no']);
            $b['beneficiary_customer_id']=null;
            $b['beneficiary_cif']=null;
            $b['beneficiary_mobile']=null;
            if(($b['beneficiary_type']??'')==='INTERNAL' && trim((string)($b['internal_account_no']??''))!==''){
                $link=$this->db->fetchOne("SELECT a.customer_id,c.cif,c.mobile,c.name FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE UPPER(a.account_no)=? ORDER BY a.id DESC LIMIT 1",[strtoupper(trim((string)$b['internal_account_no']))]);
                if($link){
                    $b['beneficiary_customer_id']=(int)$link['customer_id'];
                    $b['beneficiary_cif']=(string)$link['cif'];
                    $b['beneficiary_mobile']=(string)$link['mobile'];
                    if(trim((string)($b['beneficiary_name']??''))==='')$b['beneficiary_name']=(string)$link['name'];
                }
            }
        }
        unset($b);
        return $r;
    }
    /** Branch-wide beneficiary list for branch admin. */
    public function branchBeneficiaries(array $u): array {
        $branch=(int)($u['branch_id']??0);
        $sql="SELECT b.*,c.name owner_name,c.cif owner_cif,c.id owner_customer_id
            FROM customer_beneficiaries b
            JOIN customers c ON c.id=b.customer_id
            WHERE b.active=1";
        $args=[];
        if(($u['role']??'')!=='SUPER_ADMIN'){
            if($branch<=0) throw new HttpException(403,'Assigned branch required');
            $sql.=" AND c.branch_id=?";
            $args[]=$branch;
        }
        $sql.=" ORDER BY b.id DESC";
        $r=$this->db->fetchAll($sql,$args);
        foreach($r as &$b){
            if($b['bank_account_no'])$b['bank_account_no_masked']='****'.substr((string)$b['bank_account_no'],-4);
            unset($b['bank_account_no']);
            $b['owner_customer_id']=(int)$b['owner_customer_id'];
            $b['beneficiary_customer_id']=null;
            if(($b['beneficiary_type']??'')==='INTERNAL' && trim((string)($b['internal_account_no']??''))!==''){
                $link=$this->db->fetchOne("SELECT a.customer_id,c.cif,c.mobile,c.name FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE UPPER(a.account_no)=? ORDER BY a.id DESC LIMIT 1",[strtoupper(trim((string)$b['internal_account_no']))]);
                if($link){
                    $b['beneficiary_customer_id']=(int)$link['customer_id'];
                    $b['beneficiary_cif']=(string)$link['cif'];
                    $b['beneficiary_mobile']=(string)$link['mobile'];
                    if(trim((string)($b['beneficiary_name']??''))==='')$b['beneficiary_name']=(string)$link['name'];
                }
            }
        }
        unset($b);
        return $r;
    }
    /** Save beneficiary for a customer in the branch; auto-picks owner if customer_id omitted. */
    public function addBranchBeneficiary(array $x,array $u): array {
        $branch=(int)($u['branch_id']??0);
        if(($u['role']??'')!=='SUPER_ADMIN' && $branch<=0) throw new HttpException(403,'Assigned branch required');
        $ownerId=(int)($x['customer_id']??0);
        $type=strtoupper(trim((string)($x['beneficiary_type']??'INTERNAL')));
        $excludePayee=0;
        if($type==='INTERNAL'){
            $resolved=$this->resolveInternalAccount(trim((string)($x['internal_account_no']??'')),0);
            $x['internal_account_no']=$resolved['account_no'];
            if(trim((string)($x['beneficiary_name']??''))==='')$x['beneficiary_name']=$resolved['beneficiary_name'];
            $excludePayee=(int)$resolved['customer_id'];
        }
        if($ownerId>0){
            $c=$this->db->fetchOne("SELECT id,branch_id FROM customers WHERE id=?",[$ownerId]);
            if(!$c) throw new HttpException(404,'Customer not found');
            BranchPolicy::assertAccess($u,(int)$c['branch_id']);
            if($excludePayee>0 && $ownerId===$excludePayee) throw new HttpException(400,'Owner customer cannot be the same as the beneficiary account holder');
        }else{
            $sql="SELECT id FROM customers WHERE id<>?";
            $args=[$excludePayee];
            if(($u['role']??'')!=='SUPER_ADMIN'){$sql.=" AND branch_id=?";$args[]=$branch;}
            $sql.=" ORDER BY id DESC LIMIT 1";
            $c=$this->db->fetchOne($sql,$args);
            if(!$c) throw new HttpException(400,'No other customer in this branch to attach the beneficiary to');
            $ownerId=(int)$c['id'];
        }
        $made=$this->addBeneficiary($x,$ownerId);
        $made['customer_id']=$ownerId;
        return $made;
    }
    public function beneficiaryDetailForStaff(int $id,array $u): array {
        $b=$this->db->fetchOne("SELECT b.*,c.branch_id,c.id owner_customer_id FROM customer_beneficiaries b JOIN customers c ON c.id=b.customer_id WHERE b.id=? AND b.active=1",[$id]);
        if(!$b) throw new HttpException(404,'Beneficiary not found');
        BranchPolicy::assertAccess($u,(int)$b['branch_id']);
        return $this->beneficiaryDetail((int)$b['id'],(int)$b['owner_customer_id']);
    }
    public function disableBeneficiaryForStaff(int $id,array $u): array {
        $b=$this->db->fetchOne("SELECT b.id,b.customer_id,c.branch_id FROM customer_beneficiaries b JOIN customers c ON c.id=b.customer_id WHERE b.id=?",[$id]);
        if(!$b) throw new HttpException(404,'Beneficiary not found');
        BranchPolicy::assertAccess($u,(int)$b['branch_id']);
        return $this->disableBeneficiary((int)$b['id'],(int)$b['customer_id']);
    }
    public function verifyBeneficiaryForStaff(int $id,array $u): array {
        $b=$this->db->fetchOne("SELECT b.id,b.customer_id,c.branch_id FROM customer_beneficiaries b JOIN customers c ON c.id=b.customer_id WHERE b.id=?",[$id]);
        if(!$b) throw new HttpException(404,'Beneficiary not found');
        BranchPolicy::assertAccess($u,(int)$b['branch_id']);
        return $this->verifyBeneficiary((int)$b['id'],(int)$b['customer_id']);
    }
    public function beneficiaryDetail(int $id,int $customerId): array {
        $b=$this->db->fetchOne("SELECT * FROM customer_beneficiaries WHERE id=? AND customer_id=? AND active=1",[$id,$customerId]);
        if(!$b) throw new HttpException(404,'Beneficiary not found');
        $type=strtoupper((string)($b['beneficiary_type']??''));
        $out=[
            'id'=>(int)$b['id'],
            'beneficiary_name'=>(string)$b['beneficiary_name'],
            'beneficiary_type'=>$type,
            'type_label'=>$type==='INTERNAL'?'Same Bank':($type==='BANK'?'Other Bank':$type),
            'nickname'=>(string)($b['nickname']??''),
            'internal_account_no'=>(string)($b['internal_account_no']??''),
            'bank_account_no'=>(string)($b['bank_account_no']??''),
            'ifsc'=>(string)($b['ifsc']??''),
            'bank_name'=>(string)($b['bank_name']??''),
            'verified'=>(bool)$b['verified'],
            'created_at'=>(string)($b['created_at']??''),
            'account_no'=>'',
            'virtual_account_number'=>'',
            'customer'=>null,
            'accounts'=>[],
            'bank_info'=>[],
        ];
        if($type==='INTERNAL' && $out['internal_account_no']!==''){
            $acct=$this->db->fetchOne("SELECT a.*,c.id cid,c.name,c.cif,c.member_id,c.mobile,c.email,c.pan,c.aadhaar_masked,c.address,c.nominee,c.father_name,c.customer_type,c.kyc_status,c.status customer_status,c.dob,c.created_at customer_created_at,b.code branch_code,b.name branch_name
                FROM accounts a JOIN customers c ON c.id=a.customer_id LEFT JOIN branches b ON b.id=c.branch_id
                WHERE UPPER(a.account_no)=? ORDER BY a.id DESC LIMIT 1",[strtoupper($out['internal_account_no'])]);
            if($acct){
                $cid=(int)$acct['cid'];
                $acctNo=(string)$acct['account_no'];
                $out['account_no']=preg_replace('/^JMACC/i','',$acctNo)?:$acctNo;
                $va=$this->db->fetchOne("SELECT virtual_account_number FROM virtual_account_mappings WHERE account_id=? AND UPPER(COALESCE(status,''))='ACTIVE' ORDER BY id DESC LIMIT 1",[(int)$acct['id']]);
                if($va&&trim((string)($va['virtual_account_number']??''))!=='')$out['virtual_account_number']=trim((string)$va['virtual_account_number']);
                if($out['virtual_account_number']===''){
                    try{
                        $bankVa=$this->db->fetchOne("SELECT virtual_account_number FROM customer_bank_info WHERE customer_id=? AND COALESCE(virtual_account_number,'')<>'' ORDER BY id DESC LIMIT 1",[$cid]);
                        if($bankVa)$out['virtual_account_number']=trim((string)$bankVa['virtual_account_number']);
                    }catch(\Throwable){}
                }
                $out['customer']=[
                    'id'=>$cid,
                    'name'=>(string)$acct['name'],
                    'cif'=>(string)$acct['cif'],
                    'member_id'=>(string)($acct['member_id']??''),
                    'mobile'=>(string)$acct['mobile'],
                    'email'=>(string)($acct['email']??''),
                    'pan'=>(string)($acct['pan']??''),
                    'aadhaar_masked'=>(string)($acct['aadhaar_masked']??''),
                    'address'=>(string)($acct['address']??''),
                    'nominee'=>(string)($acct['nominee']??''),
                    'father_name'=>(string)($acct['father_name']??''),
                    'customer_type'=>(string)($acct['customer_type']??''),
                    'kyc_status'=>(string)($acct['kyc_status']??''),
                    'status'=>(string)($acct['customer_status']??''),
                    'dob'=>(string)($acct['dob']??''),
                    'created_at'=>(string)($acct['customer_created_at']??''),
                    'branch_code'=>(string)($acct['branch_code']??''),
                    'branch_name'=>(string)($acct['branch_name']??''),
                ];
                $accts=$this->db->fetchAll("SELECT id,account_no,account_type,status,balance_paise FROM accounts WHERE customer_id=? ORDER BY id DESC LIMIT 20",[$cid]);
                foreach($accts as $a){
                    $out['accounts'][]=[
                        'id'=>(int)$a['id'],
                        'account_no'=>(string)$a['account_no'],
                        'account_type'=>(string)$a['account_type'],
                        'status'=>(string)$a['status'],
                        'balance'=>Util::rupees($a['balance_paise']??0),
                    ];
                }
                try{
                    $banks=$this->db->fetchAll("SELECT bank_name,account_no,ifsc,account_type,virtual_account_number FROM customer_bank_info WHERE customer_id=? ORDER BY id ASC",[$cid]);
                    foreach($banks as $bk)$out['bank_info'][]=$bk;
                }catch(\Throwable){}
            }else{
                $out['account_no']=preg_replace('/^JMACC/i','',$out['internal_account_no'])?:$out['internal_account_no'];
            }
        }
        return $out;
    }
    /** Resolve Same Bank account / VA to holder name + canonical account_no (society-wide). */
    public function resolveInternalAccount(string $accountNo,int $excludeCustomerId=0): array {
        $a=$this->findActiveInternalAccount($accountNo);
        if(!$a||strtoupper((string)$a['status'])!=='ACTIVE') throw new HttpException(404,'Active same-bank account not found');
        if($excludeCustomerId>0&&(int)$a['customer_id']===$excludeCustomerId) throw new HttpException(400,'Cannot add the same customer account as beneficiary');
        return ['account_no'=>(string)$a['account_no'],'beneficiary_name'=>(string)$a['name'],'customer_id'=>(int)$a['customer_id'],'virtual_account'=>(string)($a['virtual_account_number']??'')];
    }
    private function findActiveInternalAccount(string $accountNo): ?array {
        $no=strtoupper(trim($accountNo));
        if($no==='') return null;
        $a=$this->db->fetchOne("SELECT a.account_no,a.customer_id,a.status,COALESCE(NULLIF(a.account_title,''),c.name) AS name,v.virtual_account_number
            FROM virtual_account_mappings v
            JOIN accounts a ON a.id=v.account_id
            JOIN customers c ON c.id=a.customer_id
            WHERE UPPER(TRIM(v.virtual_account_number))=? AND UPPER(COALESCE(v.status,''))='ACTIVE'
            ORDER BY v.id DESC LIMIT 1",[$no]);
        if(!$a){
            $bank=$this->db->fetchOne("SELECT b.virtual_account_number,b.customer_id,b.account_type FROM customer_bank_info b WHERE UPPER(TRIM(b.virtual_account_number))=? AND COALESCE(b.virtual_account_number,'')<>'' ORDER BY b.id DESC LIMIT 1",[$no]);
            if($bank){
                $scheme=strtoupper(str_replace([' ','_','-'],'',(string)($bank['account_type']??'')));
                $types=in_array($scheme,['CD','CURRENT','CURRENTDEPOSIT','CURRENTACCOUNT'],true)?['CD','CURRENT']:
                    (in_array($scheme,['SB','SAVING','SAVINGS','SAVINGACCOUNT','SAVINGSACCOUNT'],true)?['SAVING','SAVINGS','SB']:[]);
                if($types){
                    $marks=implode(',',array_fill(0,count($types),'?'));
                    $a=$this->db->fetchOne("SELECT a.account_no,a.customer_id,a.status,COALESCE(NULLIF(a.account_title,''),c.name) AS name FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE a.customer_id=? AND a.status='ACTIVE' AND UPPER(REPLACE(REPLACE(REPLACE(a.account_type,' ',''),'_',''),'-','')) IN ($marks) ORDER BY a.id DESC LIMIT 1",array_merge([(int)$bank['customer_id']],$types));
                }
                if(!$a) $a=$this->db->fetchOne("SELECT a.account_no,a.customer_id,a.status,COALESCE(NULLIF(a.account_title,''),c.name) AS name FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE a.customer_id=? AND a.status='ACTIVE' ORDER BY a.id DESC LIMIT 1",[(int)$bank['customer_id']]);
                if($a) $a['virtual_account_number']=(string)$bank['virtual_account_number'];
            }
        }
        if(!$a){
            $digits=preg_replace('/\D+/','',str_starts_with($no,'JMACC')?substr($no,5):$no)?:'';
            $candidates=array_values(array_unique(array_filter([$no,$digits!==''?'JMACC'.$digits:'',$digits])));
            foreach($candidates as $cand){
                $a=$this->db->fetchOne("SELECT a.account_no,a.customer_id,a.status,COALESCE(NULLIF(a.account_title,''),c.name) AS name FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE UPPER(a.account_no)=?",[strtoupper($cand)]);
                if($a) break;
            }
        }
        return $a?:null;
    }
    public function addBeneficiary(array $x,int $customerId): array {$type=strtoupper(trim($x['beneficiary_type']??'INTERNAL'));if(!in_array($type,['INTERNAL','BANK'],true))throw new HttpException(400,'Beneficiary type must be INTERNAL or BANK');$internal='';$bank='';$verified=0;$name=trim((string)($x['beneficiary_name']??''));if($type==='INTERNAL'){$resolved=$this->resolveInternalAccount(trim((string)($x['internal_account_no']??'')),$customerId);$internal=$resolved['account_no'];if($name==='')$name=$resolved['beneficiary_name'];$verified=1;}else{Util::requireKeys($x,['beneficiary_name']);$bank=trim($x['bank_account_no']??'');$ifsc=strtoupper(trim($x['ifsc']??''));if(strlen($bank)<6||strlen($ifsc)<5)throw new HttpException(400,'Bank account and IFSC required');if($name==='')throw new HttpException(400,'Beneficiary name required');}
        $id=$this->db->insert("INSERT INTO customer_beneficiaries(customer_id,nickname,beneficiary_name,beneficiary_type,internal_account_no,bank_account_no,ifsc,bank_name,active,verified,created_at) VALUES(?,?,?,?,?,?,?,?,1,?,NOW())",[$customerId,trim($x['nickname']??''),$name,$type,$internal,$bank,strtoupper(trim($x['ifsc']??'')),trim($x['bank_name']??''),$verified]);return ['id'=>$id,'status'=>'ACTIVE','verified'=>(bool)$verified,'beneficiary_name'=>$name,'internal_account_no'=>$internal];}
    public function disableBeneficiary(int $id,int $customerId): array {$b=$this->db->fetchOne("SELECT * FROM customer_beneficiaries WHERE id=? AND customer_id=?",[$id,$customerId]);if(!$b)throw new HttpException(404,'Beneficiary not found');$this->db->execute("UPDATE customer_beneficiaries SET active=0 WHERE id=?",[$id]);return ['status'=>'DISABLED'];}
    public function verifyBeneficiary(int $id,int $customerId): array {
        $b=$this->db->fetchOne("SELECT * FROM customer_beneficiaries WHERE id=? AND customer_id=? AND active=1",[$id,$customerId]);
        if(!$b)throw new HttpException(404,'Beneficiary not found');
        if((bool)$b['verified'])return ['id'=>$id,'verified'=>true,'status'=>'VERIFIED','idempotent_replay'=>true];
        if(($b['beneficiary_type']??'')==='INTERNAL'){
            $a=$this->db->fetchOne("SELECT id FROM accounts WHERE account_no=? AND status='ACTIVE'",[$b['internal_account_no']]);
            if(!$a)throw new HttpException(400,'Active internal beneficiary account not found');
            $this->db->execute("UPDATE customer_beneficiaries SET verified=1 WHERE id=?",[$id]);
            return ['id'=>$id,'verified'=>true,'status'=>'VERIFIED'];
        }
        $adapter=BankAdapterRegistry::active();
        $result=$adapter->validateBeneficiary($b);
        if(($result['status']??'')==='SUCCESS' && !empty($result['verified'])){
            $this->db->execute("UPDATE customer_beneficiaries SET verified=1 WHERE id=?",[$id]);
            return ['id'=>$id,'verified'=>true,'status'=>'VERIFIED','test_mode'=>(bool)($result['test_mode']??false),'provider'=>$adapter->code()];
        }
        throw new HttpException(503,(string)($result['message']??'Bank beneficiary verification is unavailable until official bank credentials and UAT are installed'));
    }
    public function lookupTransferAccount(string $accountNo,int $customerId): array {
        $found=$this->resolveInternalAccount($accountNo,$customerId);
        $name=$found['beneficiary_name'];
        $acct=$found['account_no'];
        $existing=$this->db->fetchOne("SELECT id FROM customer_beneficiaries WHERE customer_id=? AND beneficiary_type='INTERNAL' AND UPPER(internal_account_no)=? AND active=1 ORDER BY id DESC LIMIT 1",[$customerId,strtoupper($acct)]);
        if($existing){$this->db->execute("UPDATE customer_beneficiaries SET beneficiary_name=?,internal_account_no=? WHERE id=?",[$name,$acct,$existing['id']]);$id=(int)$existing['id'];}
        else{$made=$this->addBeneficiary(['beneficiary_type'=>'INTERNAL','beneficiary_name'=>$name,'internal_account_no'=>$acct],$customerId);$id=(int)$made['id'];}
        return ['account_no'=>$acct,'virtual_account'=>(string)($found['virtual_account']!==''?$found['virtual_account']:$accountNo),'beneficiary_name'=>$name,'beneficiary_id'=>$id];
    }
    public function create(array $x,int $customerId,string $idempotencyKey): array {$toNo=strtoupper(trim((string)($x['to_account_no']??'')));if($toNo!==''&&(int)($x['beneficiary_id']??0)<=0){$found=$this->lookupTransferAccount($toNo,$customerId);$x['beneficiary_id']=(int)$found['beneficiary_id'];}Util::requireKeys($x,['from_account_no','beneficiary_id','amount']);$amount=Util::paise($x['amount']);if($amount<=0)throw new HttpException(400,'Positive amount required');try{$key=IdempotencyPolicy::requireKey($idempotencyKey);}catch(\InvalidArgumentException $e){throw new HttpException(400,$e->getMessage());}$e=$this->db->fetchOne("SELECT * FROM customer_transfer_requests WHERE idempotency_key=?",[$key]);if($e)return ['id'=>(int)$e['id'],'transfer_ref'=>$e['transfer_ref'],'status'=>$e['status'],'idempotent_replay'=>true];
        $settings=$this->db->fetchOne("SELECT daily_transfer_limit_paise,per_transaction_limit_paise,tpin_hash FROM customer_security_settings WHERE customer_id=?",[$customerId]);$perLimit=(int)($settings['per_transaction_limit_paise']??10000000);$dailyLimit=(int)($settings['daily_transfer_limit_paise']??20000000);if($amount>$perLimit)throw new HttpException(400,'Transfer exceeds per-transaction limit');$used=$this->db->fetchOne("SELECT COALESCE(SUM(amount_paise),0) total FROM customer_transfer_requests WHERE customer_id=? AND DATE(created_at)=CURDATE() AND status NOT IN ('REJECTED','FAILED')",[$customerId]);if(((int)($used['total']??0)+$amount)>$dailyLimit)throw new HttpException(400,'Transfer exceeds daily limit');if(Env::bool('REQUIRE_TPIN_FOR_TRANSFERS',false)){if(!$settings||empty($settings['tpin_hash']))throw new HttpException(400,'TPIN must be configured before transfers');$tpin=trim((string)($x['tpin']??''));if($tpin===''||!password_verify($tpin,(string)$settings['tpin_hash']))throw new HttpException(401,'Valid TPIN required');}$a=$this->db->fetchOne("SELECT * FROM accounts WHERE customer_id=? AND account_no=? AND status='ACTIVE'",[$customerId,$x['from_account_no']]);$b=$this->db->fetchOne("SELECT * FROM customer_beneficiaries WHERE id=? AND customer_id=? AND active=1",[(int)$x['beneficiary_id'],$customerId]);if(!$a||!$b)throw new HttpException(400,'Valid source account and beneficiary required');if((int)$a['balance_paise']<$amount)throw new HttpException(400,'Insufficient balance');$rail=strtoupper(trim($x['rail']??'INTERNAL'));$toId=null;if($b['beneficiary_type']==='INTERNAL'){$to=$this->db->fetchOne("SELECT * FROM accounts WHERE account_no=? AND status='ACTIVE'",[$b['internal_account_no']]);if(!$to||(int)$to['id']===(int)$a['id'])throw new HttpException(400,'Valid different internal beneficiary account required');$rail='INTERNAL';$toId=(int)$to['id'];}else{if($rail!=='INTERNAL'&&!in_array($rail,['IMPS','NEFT','RTGS'],true))throw new HttpException(400,'Bank beneficiary rail must be IMPS, NEFT or RTGS');}
        $ref=Util::ref('CTR');$id=$this->db->insert("INSERT INTO customer_transfer_requests(transfer_ref,idempotency_key,customer_id,branch_id,from_account_id,beneficiary_id,to_account_id,rail,amount_paise,narration,status,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,'PENDING_CHECKER',NOW())",[$ref,$key,$customerId,$a['branch_id'],$a['id'],$b['id'],$toId,$rail,$amount,trim($x['narration']??'Customer transfer')]);return ['id'=>$id,'transfer_ref'=>$ref,'status'=>'PENDING_CHECKER','rail'=>$rail];}
    private function ledgerNarration(array $t,array $source,?array $dest): string {
        $rail=strtoupper((string)($t['rail']??'INTERNAL'))==='INTERNAL'?'IFT':strtoupper((string)$t['rail']);
        $b=$this->db->fetchOne("SELECT beneficiary_name,beneficiary_type,bank_account_no,internal_account_no FROM customer_beneficiaries WHERE id=?",[(int)($t['beneficiary_id']??0)]);
        $name=trim((string)($b['beneficiary_name']??''));
        $note=trim((string)($t['narration']??''));
        if($note!==''&&strcasecmp($note,'Customer transfer')===0)$note='';
        if($dest){$to=(string)$dest['account_no'];$text=$rail.' to '.$to.($name!==''?' · '.$name:'');}
        elseif($b&&($b['beneficiary_type']??'')==='BANK'){$mask='****'.substr((string)($b['bank_account_no']??''),-4);$text=$rail.' to '.$mask.($name!==''?' · '.$name:'');}
        elseif($b&&trim((string)($b['internal_account_no']??''))!==''){$text=$rail.' to '.trim((string)$b['internal_account_no']).($name!==''?' · '.$name:'');}
        else{$text=$rail.' transfer from '.(string)$source['account_no'];}
        if($note!=='')$text.=' · '.$note;
        return $text;
    }
    public function listForCustomer(int $customerId): array {$r=$this->db->fetchAll("SELECT * FROM customer_transfer_requests WHERE customer_id=? ORDER BY id DESC LIMIT 200",[$customerId]);foreach($r as &$x)$x['amount']=Util::rupees($x['amount_paise']);return $r;}
    public function listForAdmin(array $u,?string $status=null): array {$sql="SELECT * FROM customer_transfer_requests WHERE 1=1";$p=[];if($u['role']!=='SUPER_ADMIN'){$sql.=' AND branch_id=?';$p[]=$u['branch_id'];}if($status){$sql.=' AND status=?';$p[]=$status;}$sql.=' ORDER BY id DESC LIMIT 500';$r=$this->db->fetchAll($sql,$p);foreach($r as &$x)$x['amount']=Util::rupees($x['amount_paise']);return $r;}
    public function reject(int $id,string $note,array $u): array {$t=$this->db->fetchOne("SELECT * FROM customer_transfer_requests WHERE id=?",[$id]);if(!$t||$t['status']!=='PENDING_CHECKER')throw new HttpException(400,'Pending transfer required');BranchPolicy::assertAccess($u,(int)$t['branch_id']);$this->db->execute("UPDATE customer_transfer_requests SET status='REJECTED',checker_user_id=?,checker_note=?,approved_at=NOW() WHERE id=?",[$u['id'],$note,$id]);$this->audit->add($u['id'],'REJECT','CUSTOMER_TRANSFER',$t['transfer_ref'],$note);(new SmsAlertService($this->db))->queue((int)$t['customer_id'],'TRANSFER_FINAL:'.$id.':REJECTED','TRANSFER_FINAL_STATUS',['ref'=>$t['transfer_ref'],'status'=>'Rejected']);return ['status'=>'REJECTED','transfer_ref'=>$t['transfer_ref']];}
    public function approve(int $id,string $note,array $u): array {
        return $this->db->transaction(function()use($id,$note,$u){$t=$this->db->fetchOne("SELECT * FROM customer_transfer_requests WHERE id=? FOR UPDATE",[$id]);if(!$t||$t['status']!=='PENDING_CHECKER')throw new HttpException(400,'Pending transfer required');BranchPolicy::assertAccess($u,(int)$t['branch_id']);$source=$this->db->fetchOne("SELECT * FROM accounts WHERE id=? FOR UPDATE",[$t['from_account_id']]);if($source) CmsAccounting::assertDebit($this->db,$source,(int)$t['amount_paise']);if(!$source||$source['status']!=='ACTIVE'||(int)$source['balance_paise']<(int)$t['amount_paise'])throw new HttpException(400,'Source inactive or insufficient balance');
            $posting='';$provider='';$status='';if($t['rail']==='INTERNAL'){$dest=$this->db->fetchOne("SELECT * FROM accounts WHERE id=? FOR UPDATE",[$t['to_account_id']]);if(!$dest||$dest['status']!=='ACTIVE')throw new HttpException(400,'Destination account unavailable');$amt=(int)$t['amount_paise'];$desc=$this->ledgerNarration($t,$source,$dest);$this->db->execute("UPDATE accounts SET balance_paise=balance_paise-? WHERE id=?",[$amt,$source['id']]);$this->db->execute("UPDATE accounts SET balance_paise=balance_paise+? WHERE id=?",[$amt,$dest['id']]);
                if((int)$source['branch_id']===(int)$dest['branch_id']){$posting=Util::ref('CTRPOST');$this->ledger->post($desc,[['gl_code'=>'GL2000','side'=>'DR','amount_paise'=>$amt,'account_id'=>(int)$source['id']],['gl_code'=>'GL2000','side'=>'CR','amount_paise'=>$amt,'account_id'=>(int)$dest['id']]],$posting,(int)$source['branch_id'],'CUSTOMER_TRANSFER','CTR:'.$t['transfer_ref']);}
                else{$this->ledger->ensureGl('GL1400','Inter-Branch Receivable','ASSET');$this->ledger->ensureGl('GL2300','Inter-Branch Payable','LIABILITY');$posting=Util::ref('CTRIB');$this->ledger->post($desc.' / source',[['gl_code'=>'GL2000','side'=>'DR','amount_paise'=>$amt,'account_id'=>(int)$source['id']],['gl_code'=>'GL2300','side'=>'CR','amount_paise'=>$amt]],$posting.'-S',(int)$source['branch_id'],'CUSTOMER_INTERBRANCH','CTR:'.$t['transfer_ref'].':S');$this->ledger->post($desc.' / destination',[['gl_code'=>'GL1400','side'=>'DR','amount_paise'=>$amt],['gl_code'=>'GL2000','side'=>'CR','amount_paise'=>$amt,'account_id'=>(int)$dest['id']]],$posting.'-D',(int)$dest['branch_id'],'CUSTOMER_INTERBRANCH','CTR:'.$t['transfer_ref'].':D');}
                $this->receipts->create((int)$t['customer_id'],'CUSTOMER_TRANSFER',$amt,$posting,'CUSTOMER_TRANSFER');$status='APPROVED';$provider='NOT_REQUIRED';$this->db->execute("UPDATE customer_transfer_requests SET status='APPROVED',checker_user_id=?,checker_note=?,posting_reference=?,provider_status=?,approved_at=NOW(),completed_at=NOW() WHERE id=?",[$u['id'],$note,$posting,$provider,$id]);
            }else{$status='APPROVED_WAITING_BANK';$provider=Env::bool('ENABLE_REAL_BANK_RAILS',false)?'READY_FOR_ADAPTER_DISPATCH':'PENDING_BANK_CREDENTIALS';$this->db->execute("UPDATE customer_transfer_requests SET status=?,checker_user_id=?,checker_note=?,provider_status=?,approved_at=NOW() WHERE id=?",[$status,$u['id'],$note,$provider,$id]);$order=Util::ref('OUT');$this->db->execute("INSERT INTO payment_orders(order_ref,idempotency_key,customer_id,account_id,branch_id,rail,provider,direction,amount_paise,status,note,is_sandbox,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?, 'BANK_H2H','OUTWARD',?,'PENDING_PROVIDER',?,0,?,NOW(),NOW())",[$order,'OUT:'.$t['transfer_ref'],$t['customer_id'],$source['id'],$source['branch_id'],$t['rail'],$t['amount_paise'],$t['narration'],$u['id']]);$this->db->execute("INSERT INTO reconciliation_items(recon_ref,branch_id,source,source_reference,amount_paise,external_status,ledger_status,status,notes,created_at) VALUES(?,?,'CUSTOMER_TRANSFER',?,?,'PENDING','NOT_POSTED','OPEN','External bank rail pending provider adapter/result',NOW())",[Util::ref('RECON'),$source['branch_id'],$t['transfer_ref'],$t['amount_paise']]);}
            $this->audit->add($u['id'],'APPROVE','CUSTOMER_TRANSFER',$t['transfer_ref'],['status'=>$status,'note'=>$note]);return ['status'=>$status,'transfer_ref'=>$t['transfer_ref'],'posting_reference'=>$posting,'provider_status'=>$provider];});
    }
    public function providerResult(int $id,string $status,string $providerReference,string $utrRrn,string $note,array $u): array {if(!Env::bool('ENABLE_REAL_BANK_RAILS',false))throw new HttpException(403,'Real bank rails are disabled; provider result cannot post ledger');return $this->db->transaction(function()use($id,$status,$providerReference,$utrRrn,$note,$u){$t=$this->db->fetchOne("SELECT * FROM customer_transfer_requests WHERE id=? FOR UPDATE",[$id]);if(!$t)throw new HttpException(404,'Transfer not found');BranchPolicy::assertAccess($u,(int)$t['branch_id']);if($t['rail']==='INTERNAL')throw new HttpException(400,'Provider result only for external rails');$d=ProviderResultPolicy::decide($status,$t['status']);if($d['idempotent_replay'])return ['status'=>$t['status'],'transfer_ref'=>$t['transfer_ref'],'posting_reference'=>$t['posting_reference'],'provider_reference'=>$t['provider_reference'],'idempotent_replay'=>true];$pr=$utrRrn?:$providerReference;
            if(!$d['post_ledger']){$this->db->execute("UPDATE customer_transfer_requests SET status='FAILED',provider_reference=?,provider_status='FAILED',completed_at=NOW() WHERE id=?",[$pr,$id]);$this->db->execute("UPDATE payment_orders SET status='FAILED',external_reference=?,updated_at=NOW() WHERE idempotency_key=?",[$pr,'OUT:'.$t['transfer_ref']]);$this->db->execute("UPDATE reconciliation_items SET external_status='FAILED',ledger_status='NOT_POSTED',status='MATCHED',notes=?,resolved_at=NOW() WHERE source='CUSTOMER_TRANSFER' AND source_reference=?",[$note?:'Verified bank failure; no customer debit',$t['transfer_ref']]);(new SmsAlertService($this->db))->queue((int)$t['customer_id'],'TRANSFER_FINAL:'.$id.':FAILED','TRANSFER_FINAL_STATUS',['ref'=>$t['transfer_ref'],'status'=>'Failed']);return ['status'=>'FAILED','transfer_ref'=>$t['transfer_ref'],'debited'=>false,'provider_reference'=>$pr];}
            $source=$this->db->fetchOne("SELECT * FROM accounts WHERE id=? FOR UPDATE",[$t['from_account_id']]);if(!$source||$source['status']!=='ACTIVE')throw new HttpException(400,'Source account unavailable');CmsAccounting::assertDebit($this->db,$source,(int)$t['amount_paise']);if((int)$source['balance_paise']<(int)$t['amount_paise'])throw new HttpException(409,'Insufficient balance at final bank posting; manual exception review required');$amt=(int)$t['amount_paise'];$this->db->execute("UPDATE accounts SET balance_paise=balance_paise-? WHERE id=?",[$amt,$source['id']]);$tx=Util::ref('BANKOUT');$desc=$this->ledgerNarration($t,$source,null);$this->ledger->post($desc,[['gl_code'=>'GL2000','side'=>'DR','amount_paise'=>$amt,'account_id'=>(int)$source['id']],['gl_code'=>'GL1300','side'=>'CR','amount_paise'=>$amt]],$tx,(int)$source['branch_id'],'BANK_OUTWARD','BANKOUT:'.$t['transfer_ref']);$r=$this->receipts->create((int)$t['customer_id'],'BANK_TRANSFER_'.$t['rail'],$amt,$tx,'BANK');$this->db->execute("UPDATE customer_transfer_requests SET status='SUCCESS',posting_reference=?,provider_reference=?,provider_status='SUCCESS',completed_at=NOW() WHERE id=?",[$tx,$pr,$id]);$this->db->execute("UPDATE payment_orders SET status='SUCCESS',external_reference=?,confirmed_by=?,updated_at=NOW() WHERE idempotency_key=?",[$pr,$u['id'],'OUT:'.$t['transfer_ref']]);$this->db->execute("UPDATE reconciliation_items SET external_status='SUCCESS',ledger_status='POSTED',status='MATCHED',notes=?,resolved_at=NOW() WHERE source='CUSTOMER_TRANSFER' AND source_reference=?",[$note?:'Verified provider success matched to CBS ledger',$t['transfer_ref']]);$this->audit->add($u['id'],'BANK_RESULT_SUCCESS','CUSTOMER_TRANSFER',$t['transfer_ref'],['provider_reference'=>$providerReference,'utr_rrn'=>$utrRrn,'posting_reference'=>$tx]);return ['status'=>'SUCCESS','transfer_ref'=>$t['transfer_ref'],'posting_reference'=>$tx,'provider_reference'=>$pr,'receipt'=>$r];});}
}
