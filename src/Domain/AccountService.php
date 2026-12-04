<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\Database;
use Jayalakshmi\Core\HttpException;
final class AccountService {
    private LedgerService $ledger; private AuditService $audit; private ReceiptService $receipts;
    public function __construct(private Database $db){$this->ledger=new LedgerService($db);$this->audit=new AuditService($db);$this->receipts=new ReceiptService($db);}
    public function createCustomer(array $x,array $u): array {
        Util::requireKeys($x,['name','mobile']);
        $branch=($u['role']??'')==='SUPER_ADMIN'?(int)($x['branch_id']??0):(int)($u['branch_id']??0);
        if($branch<=0) throw new HttpException(403,'CROSS_BRANCH_ACCESS_DENIED');
        BranchPolicy::assertAccess($u,$branch);
        $mobile=preg_replace('/\D+/','',(string)$x['mobile'])??'';
        if(strlen($mobile)<10) throw new HttpException(400,'Invalid mobile');
        $pan=strtoupper(preg_replace('/\s+/','',(string)($x['pan']??''))??'');
        if($pan!=='' && !preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/',$pan)) throw new HttpException(400,'Invalid PAN');
        $dup=$this->db->fetchOne("SELECT id,cif FROM customers WHERE (mobile=? OR mobile=?) AND COALESCE(status,'')<>'REJECTED' LIMIT 1",[$mobile,trim((string)$x['mobile'])]);
        if($dup) throw new HttpException(409,'DUPLICATE_CUSTOMER');
        if($pan!==''){
            $p=$this->db->fetchOne("SELECT id,cif FROM customers WHERE pan=? AND COALESCE(status,'')<>'REJECTED' LIMIT 1",[$pan]);
            if($p) throw new HttpException(409,'DUPLICATE_CUSTOMER');
        }
        return $this->db->transaction(function()use($x,$u,$branch,$mobile,$pan){
            $tmp='TMP-'.strtoupper(substr(bin2hex(random_bytes(8)),0,16));
            $id=$this->db->insert("INSERT INTO customers(cif,member_id,branch_id,name,mobile,pan,aadhaar_masked,address,nominee,kyc_status,created_at) VALUES(?,?,?,?,?,?,?,?,?,'PENDING',NOW())",[$tmp,$tmp,$branch,trim((string)$x['name']),$mobile,$pan,isset($x['aadhaar_last4'])?'XXXX-XXXX-'.preg_replace('/\D/','',(string)$x['aadhaar_last4']):'',trim((string)($x['address']??'')),trim((string)($x['nominee']??''))]);
            $cif=sprintf('JLCIF%03d%09d',$branch,$id);$member=sprintf('JLM%03d%09d',$branch,$id);
            $this->db->execute("UPDATE customers SET cif=?,member_id=? WHERE id=?",[$cif,$member,$id]);
            try{$this->db->execute("UPDATE customers SET approval_status='PENDING',status='PENDING_KYC' WHERE id=?",[$id]);}catch(\Throwable){}
            foreach(['email','dob','father_name'] as $col){
                if(!isset($x[$col]) || trim((string)$x[$col])==='') continue;
                try{$this->db->execute("UPDATE customers SET `$col`=? WHERE id=?",[trim((string)$x[$col]),$id]);}catch(\Throwable){}
            }
            $type=strtoupper(trim((string)($x['customer_type']??'SAVINGS')));
            if($type==='') $type='SAVINGS';
            if(!in_array($type,['SAVINGS','CURRENT'],true)) throw new HttpException(400,'Customer type must be Savings or Current');
            try{$this->db->execute("UPDATE customers SET customer_type=? WHERE id=?",[$type,$id]);}catch(\Throwable){}
            $this->audit->add($u['id'],'CREATE','CUSTOMER',$id,['cif'=>$cif,'status'=>'PENDING_KYC']);
            return ['id'=>$id,'cif'=>$cif,'member_id'=>$member,'kyc_status'=>'PENDING','approval_status'=>'PENDING','status'=>'PENDING_KYC'];
        });
    }
    public function updateCustomer(int $id,array $x,array $u): array {
        $c=$this->db->fetchOne("SELECT * FROM customers WHERE id=?",[$id]);
        if(!$c) throw new HttpException(404,'Customer not found');
        BranchPolicy::assertAccess($u,(int)$c['branch_id']);
        Util::requireKeys($x,['name','mobile']);
        $name=trim((string)$x['name']);
        if($name==='') throw new HttpException(400,'Full Name is required');
        $mobile=preg_replace('/\D+/','',(string)$x['mobile'])??'';
        if(strlen($mobile)<10) throw new HttpException(400,'Invalid mobile');
        $dup=$this->db->fetchOne("SELECT id FROM customers WHERE id<>? AND (mobile=? OR mobile=?) AND COALESCE(status,'')<>'REJECTED' LIMIT 1",[$id,$mobile,trim((string)$x['mobile'])]);
        if($dup) throw new HttpException(409,'DUPLICATE_CUSTOMER');
        $pan=strtoupper(preg_replace('/\s+/','',(string)($x['pan']??''))??'');
        if($pan!=='' && !preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/',$pan)) throw new HttpException(400,'Invalid PAN');
        if($pan!==''){
            $p=$this->db->fetchOne("SELECT id FROM customers WHERE pan=? AND id<>? AND COALESCE(status,'')<>'REJECTED' LIMIT 1",[$pan,$id]);
            if($p) throw new HttpException(409,'DUPLICATE_CUSTOMER');
        }
        $type=strtoupper(trim((string)($x['customer_type']??$c['customer_type']??'SAVINGS')));
        if($type===''||$type==='SAVING') $type='SAVINGS';
        if(!in_array($type,['SAVINGS','CURRENT'],true)) throw new HttpException(400,'Customer type must be Savings or Current');
        $last4=preg_replace('/\D/','',(string)($x['aadhaar_last4']??''));
        $aadhaar=$last4!==''?('XXXX-XXXX-'.substr($last4,-4)):(string)($c['aadhaar_masked']??'');
        $this->db->execute("UPDATE customers SET name=?,mobile=?,pan=?,address=? WHERE id=?",[$name,$mobile,$pan,trim((string)($x['address']??'')),$id]);
        if(preg_replace('/\D/','',(string)($c['mobile']??''))!==preg_replace('/\D/','',(string)$mobile))(new SmsAlertService($this->db))->queue((int)$id,'SECURITY:MOBILE:'.$id.':'.gmdate('YmdHis'),'SECURITY_PROFILE_CHANGED',[]);
        foreach(['email','dob','father_name','customer_type'] as $col){
            $val=$col==='customer_type'?$type:trim((string)($x[$col]??''));
            if($col==='dob' && $val!=='' && !preg_match('/^\d{4}-\d{2}-\d{2}$/',$val)) $val='';
            try{$this->db->execute("UPDATE customers SET `$col`=? WHERE id=?",[$val===""?null:$val,$id]);}catch(\Throwable){}
        }
        try{$this->db->execute("UPDATE customers SET aadhaar_masked=? WHERE id=?",[$aadhaar,$id]);}catch(\Throwable){}
        $this->audit->add($u['id']??null,'UPDATE','CUSTOMER',$id,['name'=>$name,'mobile'=>$mobile,'customer_type'=>$type]);
        $row=$this->db->fetchOne("SELECT * FROM customers WHERE id=?",[$id]);
        return $row?:['id'=>$id,'name'=>$name,'mobile'=>$mobile,'customer_type'=>$type];
    }
    public function approveKyc(int $customerId,string $reason,array $u): array {
        $c=$this->db->fetchOne("SELECT * FROM customers WHERE id=?",[$customerId]); if(!$c) throw new HttpException(404,'Customer not found'); BranchPolicy::assertAccess($u,(int)$c['branch_id']);
        if(($u['role']??'')==='SUPER_ADMIN') throw new HttpException(403,'Final KYC approval is on Super Admin KYC Approvals');
        $this->db->execute("UPDATE customers SET kyc_status='BRANCH_VERIFIED',status='PENDING_APPROVAL',kyc_verified_by=?,kyc_verified_at=NOW(),kyc_branch_remarks=? WHERE id=?",[$u['id'],$reason,$customerId]);
        $this->audit->add($u['id'],'BRANCH_KYC_VERIFIED','CUSTOMER',$customerId,['reason'=>$reason,'previous_status'=>$c['kyc_status'],'new_status'=>'BRANCH_VERIFIED']);
        return ['customer_id'=>$customerId,'kyc_status'=>'BRANCH_VERIFIED','status'=>'PENDING_APPROVAL'];
    }
    public function openAccount(array $x,array $u): array {
        return $this->requestAccountOpening($x,$u);
    }
    public function depositPlans(array $u): array {
        BranchPolicy::assertAccess($u,(int)($u['branch_id']??0));
        $schemes=$this->db->fetchAll("SELECT code,name FROM deposit_schemes WHERE active=1 ORDER BY sort_order,name");
        $rows=$this->db->fetchAll("SELECT scheme_code,plan_code,name FROM deposit_plans WHERE active=1 ORDER BY sort_order,id");
        $by=[];
        foreach($rows as $r){
            $s=strtoupper((string)$r['scheme_code']);
            $by[$s][]=['code'=>$r['plan_code'],'name'=>$r['name']];
        }
        $out=[];
        foreach($schemes as $s){
            $code=strtoupper((string)$s['code']);
            $plans=$by[$code]??[['code'=>$code,'name'=>$s['name']]];
            $out[]=['code'=>$code,'name'=>$s['name'],'plans'=>$plans];
        }
        return $out;
    }
    public function lookupAdvisor(string $q,array $u): array {
        $q=trim($q);
        if($q==='') throw new HttpException(400,'Advisor ID required');
        $branch=(int)($u['branch_id']??0);
        BranchPolicy::assertAccess($u,$branch);
        $row=null;
        try{
            $row=$this->db->fetchOne("SELECT advisor_code,user_id,branch_id,status FROM advisor_records WHERE advisor_code=? AND branch_id=? LIMIT 1",[$q,$branch]);
            if(!$row) $row=$this->db->fetchOne("SELECT advisor_code,user_id,branch_id,status FROM advisor_records WHERE advisor_code LIKE ? AND branch_id=? LIMIT 1",['%'.$q.'%',$branch]);
        }catch(\Throwable){$row=null;}
        if(!$row){
            $staff=$this->db->fetchOne("SELECT id,username,display_name FROM users WHERE branch_id=? AND active=1 AND (username=? OR CAST(id AS CHAR)=?) LIMIT 1",[$branch,$q,$q]);
            if($staff) return ['advisor_code'=>$staff['username'],'name'=>$staff['display_name']?:$staff['username'],'user_id'=>(int)$staff['id']];
            throw new HttpException(404,'Advisor not found in this branch');
        }
        if(strtoupper((string)($row['status']??'ACTIVE'))==='DISABLED') throw new HttpException(400,'Advisor is disabled');
        $name=null;
        if(!empty($row['user_id'])){
            $staff=$this->db->fetchOne("SELECT display_name,username FROM users WHERE id=?",[(int)$row['user_id']]);
            $name=$staff['display_name']??$staff['username']??null;
        }
        return ['advisor_code'=>$row['advisor_code'],'name'=>$name,'user_id'=>$row['user_id']===null?null:(int)$row['user_id']];
    }
    public function lookupOpeningMember(string $q,array $u): array {
        $q=trim($q);
        if($q==='') throw new HttpException(400,'Member ID required');
        $branch=(int)($u['branch_id']??0);
        if($branch<=0) throw new HttpException(403,'Assigned branch required');
        BranchPolicy::assertAccess($u,$branch);
        $like='%'.$q.'%';
        $params=[$branch,$like,$like,$like,$like];
        $sql="SELECT c.id,c.member_id,c.cif,c.name,c.father_name,c.mobile,c.kyc_status,c.status,c.branch_id FROM customers c WHERE c.branch_id=? AND (c.member_id LIKE ? OR c.cif LIKE ? OR c.name LIKE ? OR c.mobile LIKE ?";
        if(ctype_digit($q)){$sql.=' OR c.id=?';$params[]=(int)$q;}
        $sql.=') ORDER BY CASE WHEN CAST(c.id AS CHAR)=? THEN 0 WHEN c.member_id=? THEN 1 WHEN c.cif=? THEN 2 ELSE 3 END, c.id DESC LIMIT 20';
        $params[]=$q;$params[]=$q;$params[]=$q;
        return $this->db->fetchAll($sql,$params);
    }
    public function requestAccountOpening(array $x,array $u): array {
        $branch=($u['role']??'')==='SUPER_ADMIN'?(int)($x['branch_id']??0):(int)($u['branch_id']??0);
        if($branch<=0) throw new HttpException(403,'CROSS_BRANCH_ACCESS_DENIED');
        BranchPolicy::assertAccess($u,$branch);
        $c=$this->resolveOpeningMember($x,$branch);
        if(!CustomerAccountAdminService::kycFinal($c)) throw new HttpException(409,'KYC_NOT_APPROVED');
        $scheme=strtoupper(trim((string)($x['deposit_scheme']??$x['account_type']??'')));
        $schemeRow=$scheme!==''?$this->db->fetchOne("SELECT code,name FROM deposit_schemes WHERE active=1 AND code=?",[$scheme]):null;
        if(!$schemeRow) throw new HttpException(400,'Deposit scheme type is required');
        $plan=trim((string)($x['plan_code']??$x['plan_id']??$x['product_code']??''));
        $planRow=$plan!==''?$this->db->fetchOne("SELECT plan_code,name FROM deposit_plans WHERE active=1 AND scheme_code=? AND plan_code=?",[$scheme,$plan]):null;
        if(!$planRow && $plan!=='') $planRow=$this->db->fetchOne("SELECT plan_code,name FROM deposit_plans WHERE active=1 AND scheme_code=? AND UPPER(plan_code)=UPPER(?)",[$scheme,$plan]);
        if(!$planRow && strtoupper($plan)===$scheme) $planRow=['plan_code'=>$scheme,'name'=>$schemeRow['name']];
        if(!$planRow) throw new HttpException(400,'Plan ID is required for the selected scheme');
        $date=trim((string)($x['opening_date']??$x['date']??''));
        if($date!=='' && !preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)) throw new HttpException(400,'Date must use the YYYY-MM-DD format');
        if($date==='') $date=Util::date();
        $holder=strtoupper(trim((string)($x['account_holder']??'ONE')));
        if(!in_array($holder,['ONE','TWO','THREE'],true)) throw new HttpException(400,'Invalid account holder');
        $mandate=strtoupper(trim((string)($x['mandate_operation']??'SINGLE')));
        $mandateByHolder=[
            'ONE'=>['SINGLE'],
            'TWO'=>['SINGLE','ANY_ONE','ANY_TWO_JOINTLY'],
            'THREE'=>['SINGLE','ANY_ONE','ANY_TWO_JOINTLY','JOINTLY_BY_ALL'],
        ];
        if(!in_array($mandate,$mandateByHolder[$holder],true)) throw new HttpException(400,'Invalid mandate for the selected account holder');
        $pay=strtoupper(trim((string)($x['payment_type']??'')));
        if(!in_array($pay,['CASH','CHEQUE','DRAFT','ONLINE','SAVING_AC'],true)) throw new HttpException(400,'Payment type is required');
        $advisor=trim((string)($x['advisor_code']??$x['advisor_id']??''));
        $company=trim((string)($x['company_name']??''));
        if(in_array($scheme,['CD','CURRENT'],true) && $company===''){
            throw new HttpException(400,'Company / entity legal name is required');
        }
        $minPaise=Util::paise($x['minimum_balance']??0); if($minPaise<0) throw new HttpException(400,'Minimum balance cannot be negative');
        $dup=$this->db->fetchOne("SELECT id,request_ref,status FROM account_opening_requests WHERE customer_id=? AND status='PENDING_APPROVAL' LIMIT 1",[(int)$c['id']]);
        if($dup) return ['request_id'=>(int)$dup['id'],'request_ref'=>$dup['request_ref'],'status'=>$dup['status'],'account_no'=>null,'idempotent_replay'=>true];
        $this->ensureJointAccountSchema();
        $ref=Util::ref('AOR');
        $id=$this->db->insert("INSERT INTO account_opening_requests(request_ref,customer_id,branch_id,account_type,product_code,minimum_balance_paise,status,created_by,created_at,opening_date,plan_code,account_holder,mandate_operation,payment_type,advisor_code,company_name) VALUES(?,?,?,?,?,?,'PENDING_APPROVAL',?,NOW(),?,?,?,?,?,?,?)",[$ref,(int)$c['id'],$branch,$scheme,$plan,$minPaise,$u['id'],$date,$plan,$holder,$mandate,$pay,$advisor!==''?$advisor:null,$company!==''?$company:null]);
        $titleIn=strtoupper(trim((string)($x['account_title']??'')));
        $title=$titleIn!==''?$titleIn:(in_array($scheme,['CD','CURRENT'],true)?strtoupper($company):strtoupper(trim((string)($c['name']??''))));
        $this->db->execute(
            "UPDATE account_opening_requests SET account_title=?,entity_type=?,entity_pan=?,entity_registration_no=?,gstin=?,registered_address=?,entity_kyc_status=? WHERE id=?",
            [
                $title!==''?$title:null,
                in_array($scheme,['CD','CURRENT'],true)?(strtoupper(trim((string)($x['entity_type']??'COMPANY')))?:'COMPANY'):null,
                in_array($scheme,['CD','CURRENT'],true)?(strtoupper(trim((string)($x['entity_pan']??'')))?:null):null,
                in_array($scheme,['CD','CURRENT'],true)?(trim((string)($x['entity_registration_no']??''))?:null):null,
                in_array($scheme,['CD','CURRENT'],true)?(strtoupper(trim((string)($x['gstin']??'')))?:null):null,
                in_array($scheme,['CD','CURRENT'],true)?(trim((string)($x['registered_address']??''))?:null):null,
                in_array($scheme,['CD','CURRENT'],true)?'PENDING':'NOT_REQUIRED',
                $id,
            ]
        );
        $this->saveAccountParties($id,$c,$x,$u,$branch,$holder,$scheme);
        $this->audit->add($u['id'],'CREATE','ACCOUNT_REQUEST',$id,['request_ref'=>$ref,'cif'=>$c['cif'],'member_id'=>$c['member_id']??$c['id'],'account_type'=>$scheme,'plan_code'=>$plan]);
        return ['request_id'=>$id,'request_ref'=>$ref,'status'=>'PENDING_APPROVAL','account_no'=>null,'account_type'=>$scheme,'plan_code'=>$plan,'opening_date'=>$date];
    }
    public function updateOpenedAccount(int $id,array $x,array $u): array {
        $a=$this->db->fetchOne("SELECT * FROM accounts WHERE id=?",[$id]);
        if(!$a) throw new HttpException(404,'Account not found');
        BranchPolicy::assertAccess($u,(int)$a['branch_id']);
        $this->ensureJointAccountSchema();
        $f=$this->openingFields($x);
        $status=strtoupper(trim((string)($x['status']??$a['status'])));
        if(!in_array($status,['ACTIVE','INACTIVE'],true)) throw new HttpException(400,'Status must be ACTIVE or INACTIVE');
        $this->db->transaction(function()use($a,$f,$status,$u,$id,$x){
            try{
                $this->db->execute("UPDATE accounts SET account_type=?,status=?,account_title=?,mandate_operation=?,entity_type=? WHERE id=?",[$f['scheme'],$status,$f['title'],$f['mandate'],$f['entity_type'],$id]);
            }catch(\Throwable){
                $this->db->execute("UPDATE accounts SET account_type=?,status=? WHERE id=?",[$f['scheme'],$status,$id]);
            }
            $req=$this->db->fetchOne("SELECT * FROM account_opening_requests WHERE account_id=? ORDER BY id DESC LIMIT 1",[$id]);
            if($req){
                $this->db->execute(
                    "UPDATE account_opening_requests SET account_type=?,product_code=?,plan_code=?,opening_date=?,account_holder=?,mandate_operation=?,payment_type=?,company_name=?,account_title=?,entity_type=?,entity_pan=?,entity_registration_no=?,gstin=?,registered_address=?,entity_kyc_status=? WHERE id=?",
                    [$f['scheme'],$f['plan'],$f['plan'],$f['date'],$f['holder'],$f['mandate'],$f['pay'],$f['company'],$f['title'],$f['entity_type'],$f['entity_pan'],$f['entity_reg'],$f['gstin'],$f['reg_addr'],$f['is_cd']?'PENDING':($req['entity_kyc_status']??'NOT_REQUIRED'),(int)$req['id']]
                );
                $this->syncAccountPartiesFromPayload((int)$req['id'],$x,$u,(int)$a['branch_id'],$f['holder'],$f['scheme'],!empty($a['id'])?(int)$a['id']:null);
            }
            $this->audit->add($u['id']??null,'UPDATE','ACCOUNT',$id,['account_no'=>$a['account_no'],'account_type'=>$f['scheme'],'plan_code'=>$f['plan'],'status'=>$status]);
        });
        return ['id'=>$id,'account_no'=>$a['account_no'],'account_type'=>$f['scheme'],'plan_code'=>$f['plan'],'status'=>$status,'opening_date'=>$f['date'],'account_title'=>$f['title']];
    }
    public function deleteOpenedAccount(int $id,array $u): array {
        return $this->db->transaction(function()use($id,$u){
            $a=$this->db->fetchOne("SELECT * FROM accounts WHERE id=? FOR UPDATE",[$id]);
            if(!$a) throw new HttpException(404,'Account not found');
            BranchPolicy::assertAccess($u,(int)$a['branch_id']);
            if((int)$a['balance_paise']!==0) throw new HttpException(409,'Account balance must be zero before delete');
            $this->assertAccountUnused($id);
            try{$this->db->execute("DELETE FROM virtual_account_mappings WHERE account_id=?",[$id]);}catch(\Throwable){}
            try{$this->db->execute("DELETE FROM account_opening_requests WHERE account_id=?",[$id]);}catch(\Throwable){}
            try{$this->db->execute("DELETE FROM cashier_withdrawal_documents WHERE account_no=?",[$a['account_no']]);}catch(\Throwable){}
            $this->db->execute("DELETE FROM accounts WHERE id=?",[$id]);
            $this->audit->add($u['id']??null,'DELETE','ACCOUNT',$id,['account_no'=>$a['account_no']]);
            return ['id'=>$id,'account_no'=>$a['account_no'],'deleted'=>true];
        });
    }
    public function deleteOpeningRequest(int $requestId,array $u): array {
        $r=$this->db->fetchOne("SELECT * FROM account_opening_requests WHERE id=?",[$requestId]);
        if(!$r) throw new HttpException(404,'Account request not found');
        BranchPolicy::assertAccess($u,(int)$r['branch_id']);
        if(strtoupper((string)$r['status'])!=='PENDING_APPROVAL' || !empty($r['account_id'])) throw new HttpException(400,'Only a pending account request can be deleted here');
        $this->db->execute("DELETE FROM account_opening_requests WHERE id=?",[$requestId]);
        $this->audit->add($u['id']??null,'DELETE','ACCOUNT_REQUEST',$requestId,['request_ref'=>$r['request_ref']??null]);
        return ['request_id'=>$requestId,'deleted'=>true];
    }
    private function assertAccountUnused(int $id): void {
        $checks=[
            ['journal_lines','account_id'],['charge_postings','account_id'],['cms_account_fee_eligibility','account_id'],
            ['cms_account_holds','account_id'],['cms_fee_events','account_id'],['cms_fee_requests','account_id'],
            ['customer_transfer_requests','from_account_id'],['customer_transfer_requests','to_account_id'],
            ['deposit_liens','account_id'],['fraud_alerts','account_id'],['fund_transfers','from_account_id'],
            ['fund_transfers','to_account_id'],['interest_accruals','account_id'],['mandates','debit_account_id'],
            ['payment_orders','account_id'],['suspense_items','mapped_account_id'],['tax_postings','account_id'],
            ['term_deposits','deposit_account_id'],['term_deposits','funding_account_id'],['term_deposits','payout_account_id'],
            ['card_records','account_id'],['product_deposits','source_account_id'],
        ];
        foreach($checks as [$table,$column]){
            try{$n=$this->db->fetchOne("SELECT COUNT(*) n FROM `$table` WHERE `$column`=?",[$id]);}catch(\Throwable){continue;}
            if((int)($n['n']??0)>0) throw new HttpException(409,'Account has transactions and cannot be deleted');
        }
    }
    public function updateOpeningRequest(int $requestId,array $x,array $u): array {
        $r=$this->db->fetchOne("SELECT * FROM account_opening_requests WHERE id=?",[$requestId]);
        if(!$r) throw new HttpException(404,'Account request not found');
        BranchPolicy::assertAccess($u,(int)$r['branch_id']);
        if(strtoupper((string)$r['status'])!=='PENDING_APPROVAL' || !empty($r['account_id'])) throw new HttpException(400,'Only a pending account request can be edited here');
        $this->ensureJointAccountSchema();
        $f=$this->openingFields($x);
        $this->db->execute(
            "UPDATE account_opening_requests SET account_type=?,product_code=?,plan_code=?,opening_date=?,account_holder=?,mandate_operation=?,payment_type=?,company_name=?,account_title=?,entity_type=?,entity_pan=?,entity_registration_no=?,gstin=?,registered_address=?,entity_kyc_status=? WHERE id=?",
            [$f['scheme'],$f['plan'],$f['plan'],$f['date'],$f['holder'],$f['mandate'],$f['pay'],$f['company'],$f['title'],$f['entity_type'],$f['entity_pan'],$f['entity_reg'],$f['gstin'],$f['reg_addr'],$f['is_cd']?'PENDING':($r['entity_kyc_status']??'NOT_REQUIRED'),$requestId]
        );
        $this->syncAccountPartiesFromPayload($requestId,$x,$u,(int)$r['branch_id'],$f['holder'],$f['scheme'],null);
        $this->audit->add($u['id']??null,'UPDATE','ACCOUNT_REQUEST',$requestId,['account_type'=>$f['scheme'],'plan_code'=>$f['plan']]);
        return ['request_id'=>$requestId,'status'=>'PENDING_APPROVAL','account_type'=>$f['scheme'],'plan_code'=>$f['plan'],'opening_date'=>$f['date'],'account_title'=>$f['title']];
    }
    private function openingFields(array $x): array {
        $scheme=strtoupper(trim((string)($x['deposit_scheme']??$x['account_type']??'')));
        $schemeRow=$scheme!==''?$this->db->fetchOne("SELECT code,name FROM deposit_schemes WHERE active=1 AND code=?",[$scheme]):null;
        if(!$schemeRow) throw new HttpException(400,'Deposit scheme type is required');
        $plan=trim((string)($x['plan_code']??$x['plan_id']??$x['product_code']??''));
        $planRow=$plan!==''?$this->db->fetchOne("SELECT plan_code,name FROM deposit_plans WHERE active=1 AND scheme_code=? AND plan_code=?",[$scheme,$plan]):null;
        if(!$planRow && $plan!=='') $planRow=$this->db->fetchOne("SELECT plan_code,name FROM deposit_plans WHERE active=1 AND scheme_code=? AND UPPER(plan_code)=UPPER(?)",[$scheme,$plan]);
        if(!$planRow && strtoupper($plan)===$scheme) $planRow=['plan_code'=>$scheme,'name'=>$schemeRow['name']];
        if(!$planRow) throw new HttpException(400,'Plan ID is required for the selected scheme');
        $date=trim((string)($x['opening_date']??$x['date']??''));
        if($date!=='' && !preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)) throw new HttpException(400,'Date must use the YYYY-MM-DD format');
        if($date==='') $date=Util::date();
        $holder=strtoupper(trim((string)($x['account_holder']??'ONE')));
        if(!in_array($holder,['ONE','TWO','THREE'],true)) throw new HttpException(400,'Invalid account holder');
        $mandate=strtoupper(trim((string)($x['mandate_operation']??'SINGLE')));
        $mandateByHolder=['ONE'=>['SINGLE'],'TWO'=>['SINGLE','ANY_ONE','ANY_TWO_JOINTLY'],'THREE'=>['SINGLE','ANY_ONE','ANY_TWO_JOINTLY','JOINTLY_BY_ALL']];
        if(!in_array($mandate,$mandateByHolder[$holder],true)) throw new HttpException(400,'Invalid mandate for the selected account holder');
        $pay=strtoupper(trim((string)($x['payment_type']??'')));
        if(!in_array($pay,['CASH','CHEQUE','DRAFT','ONLINE','SAVING_AC'],true)) throw new HttpException(400,'Payment type is required');
        $company=trim((string)($x['company_name']??''));
        $isCd=in_array($scheme,['CD','CURRENT'],true);
        if($isCd && $company==='') throw new HttpException(400,'Company / entity legal name is required');
        $title=strtoupper(trim((string)($x['account_title']??'')));
        if($title==='' && $isCd) $title=strtoupper($company);
        $entityType=$isCd?(strtoupper(trim((string)($x['entity_type']??'')))?:null):null;
        $entityPan=$isCd?(strtoupper(trim((string)($x['entity_pan']??'')))?:null):null;
        $entityReg=$isCd?(trim((string)($x['entity_registration_no']??''))?:null):null;
        $gstin=$isCd?(strtoupper(trim((string)($x['gstin']??'')))?:null):null;
        $regAddr=$isCd?(trim((string)($x['registered_address']??''))?:null):null;
        return [
            'scheme'=>$scheme,
            'plan'=>(string)($planRow['plan_code']??$plan),
            'date'=>$date,
            'holder'=>$holder,
            'mandate'=>$mandate,
            'pay'=>$pay,
            'company'=>$company!==''?$company:null,
            'title'=>$title!==''?$title:null,
            'entity_type'=>$entityType,
            'entity_pan'=>$entityPan,
            'entity_reg'=>$entityReg,
            'gstin'=>$gstin,
            'reg_addr'=>$regAddr,
            'is_cd'=>$isCd,
        ];
    }
    private function attachOpeningDetails(array $rows): array {
        $ids=[];
        foreach($rows as $r){$id=(int)($r['id']??0); if($id>0) $ids[]=$id;}
        if(!$ids) return $rows;
        $place=implode(',',array_fill(0,count($ids),'?'));
        try{
            $reqs=$this->db->fetchAll("SELECT account_id,request_ref,plan_code,account_holder,mandate_operation,payment_type,company_name,account_title,entity_type,entity_pan,entity_registration_no,gstin,registered_address,account_type FROM account_opening_requests WHERE account_id IN ($place) ORDER BY id DESC",$ids);
        }catch(\Throwable){
            try{
                $reqs=$this->db->fetchAll("SELECT account_id,plan_code,account_holder,mandate_operation,payment_type,company_name,account_type FROM account_opening_requests WHERE account_id IN ($place) ORDER BY id DESC",$ids);
            }catch(\Throwable){return $rows;}
        }
        $by=[];
        foreach($reqs as $q){$aid=(int)$q['account_id']; if(!isset($by[$aid])) $by[$aid]=$q;}
        foreach($rows as &$r){
            $q=$by[(int)($r['id']??0)]??null;
            if(!$q) continue;
            $r['request_ref']=$q['request_ref']??($r['request_ref']??null);
            $r['plan_code']=$q['plan_code'];
            $r['account_holder']=$q['account_holder'];
            $r['mandate_operation']=$q['mandate_operation']??($r['mandate_operation']??null);
            $r['payment_type']=$q['payment_type'];
            $r['company_name']=$q['company_name'];
            if(trim((string)($q['account_title']??''))!=='') $r['account_title']=$q['account_title'];
            if(array_key_exists('entity_type',$q)) $r['entity_type']=$q['entity_type'];
            if(array_key_exists('entity_pan',$q)) $r['entity_pan']=$q['entity_pan'];
            if(array_key_exists('entity_registration_no',$q)) $r['entity_registration_no']=$q['entity_registration_no'];
            if(array_key_exists('gstin',$q)) $r['gstin']=$q['gstin'];
            if(array_key_exists('registered_address',$q)) $r['registered_address']=$q['registered_address'];
            if(trim((string)($q['account_type']??''))!=='') $r['scheme_code']=strtoupper(trim((string)$q['account_type']));
            if(trim((string)($r['account_title']??''))!=='') $r['account_display_name']=trim((string)$r['account_title']);
        }
        unset($r);
        return $rows;
    }
    private function resolveOpeningMember(array $x,int $branch): array {
        $id=(int)($x['customer_id']??0);
        $term=trim((string)($x['member_id']??''));
        $c=null;
        if($id>0) $c=$this->db->fetchOne("SELECT * FROM customers WHERE id=?",[$id]);
        elseif($term!==''){
            if(ctype_digit($term)) $c=$this->db->fetchOne("SELECT * FROM customers WHERE id=? OR member_id=? OR cif=?",[(int)$term,$term,$term]);
            else $c=$this->db->fetchOne("SELECT * FROM customers WHERE member_id=? OR cif=? OR UPPER(member_id)=UPPER(?) OR UPPER(cif)=UPPER(?)",[$term,$term,$term,$term]);
        }
        else throw new HttpException(400,'Member ID is required');
        if(!$c) throw new HttpException(404,'Member not found');
        if((int)$c['branch_id']!==$branch) throw new HttpException(400,'Member does not belong to this branch');
        return $c;
    }
    /** ZJMACS cyber-hold debit guard. Runs INSIDE the existing locked cash-withdrawal transaction.
     * Only applies to accounts that have a ZJMACS VA mapping; non-mapped accounts are unaffected.
     * A hold that blocks the debit throws HttpException(409) so the transaction rolls back cleanly. */
    private function assertZjmacsDebitAllowed(string $accountNo,int $amountPaise,int $availablePaise): void {
        try { $mapped=$this->db->fetchOne('SELECT 1 ok FROM zjmacs_virtual_accounts WHERE cbs_account_id=? LIMIT 1',[$accountNo]); }
        catch(\Throwable $e){ return; } // Add-on not installed on this DB: nothing to enforce.
        if(!$mapped) return;
        $money=static fn(int $p):string=>intdiv(abs($p),100).'.'.str_pad((string)(abs($p)%100),2,'0',STR_PAD_LEFT);
        try {
            (new \Jayalakshmi\Zjmacs\CyberHoldService($this->db->pdo()))
                ->assertDebitAllowedInsideTransaction($accountNo,$money($amountPaise),$money($availablePaise));
        } catch(\DomainException $e){ throw new HttpException(409,$e->getMessage()); }
    }
    public function cash(string $accountNo,int $amountPaise,bool $deposit,array $u): array {
        if($amountPaise<=0) throw new HttpException(400,'Positive amount required');
        $result=$this->db->transaction(function()use($accountNo,$amountPaise,$deposit,$u){
            $a=$this->db->fetchOne("SELECT * FROM accounts WHERE account_no=? FOR UPDATE",[$accountNo]); if(!$a) throw new HttpException(404,'Account not found'); BranchPolicy::assertAccess($u,(int)$a['branch_id']); if($a['status']!=='ACTIVE') throw new HttpException(400,'Account inactive');
            $bal=(int)$a['balance_paise']; if($deposit) CmsAccounting::assertIncoming($this->db,$a); else CmsAccounting::assertDebit($this->db,$a,$amountPaise); if(!$deposit && $bal<$amountPaise) throw new HttpException(400,'Insufficient balance');
            if(!$deposit) $this->assertZjmacsDebitAllowed($accountNo,$amountPaise,$bal);
            $new=$deposit?$bal+$amountPaise:$bal-$amountPaise; $this->db->execute("UPDATE accounts SET balance_paise=? WHERE id=?",[$new,$a['id']]);
            $ref=Util::ref($deposit?'CASHDEP':'CASHWDL');
            $lines=$deposit?[["gl_code"=>'GL1000','side'=>'DR','amount_paise'=>$amountPaise],["gl_code"=>'GL2000','side'=>'CR','amount_paise'=>$amountPaise,'account_id'=>(int)$a['id']]]:[["gl_code"=>'GL2000','side'=>'DR','amount_paise'=>$amountPaise,'account_id'=>(int)$a['id']],["gl_code"=>'GL1000','side'=>'CR','amount_paise'=>$amountPaise]];
            $this->ledger->post($deposit?'Cash deposit':'Cash withdrawal',$lines,$ref,(int)$a['branch_id'],'CASH',$deposit?'CASHDEP:'.$ref:'CASHWDL:'.$ref);
            $r=$this->receipts->create((int)$a['customer_id'],$deposit?'CASH_DEPOSIT':'CASH_WITHDRAWAL',$amountPaise,$ref,'BRANCH'); $this->audit->add($u['id'],'POST',$deposit?'CASH_DEPOSIT':'CASH_WITHDRAWAL',$a['id'],$ref);
            return ['reference'=>$ref,'balance'=>Util::rupees($new),'receipt'=>$r,'_cms_account_id'=>(int)$a['id']];
        });
        if($deposit){try{(new CmsAccounting($this->db))->recover((int)$result['_cms_account_id']);$current=$this->db->fetchOne('SELECT balance_paise FROM accounts WHERE id=?',[(int)$result['_cms_account_id']]);if($current)$result['balance']=Util::rupees($current['balance_paise']);}catch(\Throwable $e){try{(new AuditService($this->db))->add(null,'RECOVERY_REVIEW','ACCOUNT',(int)$result['_cms_account_id'],['error'=>$e->getMessage()]);}catch(\Throwable $ignore){error_log('Cash recovery review audit unavailable');}}}
        unset($result['_cms_account_id']);
        return $result;
    }
    public function listAccounts(array $u,?int $customerId=null): array {
        $this->ensureJointAccountSchema();
        $params=[];$where=[]; if($u['role']!=='SUPER_ADMIN'){$where[]='a.branch_id=?';$params[]=$u['branch_id'];} if($customerId){$where[]='a.customer_id=?';$params[]=$customerId;}
        $filter=$where?' WHERE '.implode(' AND ',$where):'';
        $base="SELECT a.id,a.account_no,a.customer_id,a.branch_id,a.account_type,a.balance_paise,a.minimum_balance_paise,a.status,a.created_at,c.name member_name,c.member_id,b.code branch_code,b.name branch_name,COALESCE(NULLIF(a.account_title,''),c.name) AS account_display_name,a.account_title,a.mandate_operation,a.entity_type";
        $from=" FROM accounts a LEFT JOIN customers c ON c.id=a.customer_id LEFT JOIN branches b ON b.id=a.branch_id";
        try{
            $rows=$this->db->fetchAll($base.",COALESCE((SELECT SUM(GREATEST(s.due_paise-s.paid_paise,0)) FROM loans l JOIN loan_schedules s ON s.loan_id=l.id WHERE l.customer_id=a.customer_id AND l.status IN ('ACTIVE','OVERDUE') AND s.due_date<CURRENT_DATE),0) AS loan_overdue_paise, (SELECT r.opening_date FROM account_opening_requests r WHERE r.account_id=a.id AND r.opening_date IS NOT NULL ORDER BY r.id DESC LIMIT 1) opening_date".$from.$filter." ORDER BY a.id DESC LIMIT 1000",$params);
        }catch(\Throwable){
            try{
                $rows=$this->db->fetchAll("SELECT a.id,a.account_no,a.customer_id,a.branch_id,a.account_type,a.balance_paise,a.minimum_balance_paise,a.status,a.created_at,c.name member_name,c.member_id,b.code branch_code,b.name branch_name,c.name AS account_display_name".$from.$filter." ORDER BY a.id DESC LIMIT 1000",$params);
            }catch(\Throwable){
                $rows=[];
            }
            foreach($rows as &$x){$x['opening_date']=null;$x['account_title']=$x['account_title']??null;$x['mandate_operation']=$x['mandate_operation']??null;$x['entity_type']=$x['entity_type']??null;}
            unset($x);
        }
        foreach($rows as &$r){
            $r['balance']=Util::rupees($r['balance_paise']);
            $r['minimum_balance']=Util::rupees($r['minimum_balance_paise']);
            $this->decorateOverdueDisplay($r);
            $r['open_date']=(string)($r['opening_date']??'')!==''?$r['opening_date']:($r['created_at']??null);
            $r['branch_label']=$r['branch_code']??$r['branch_id'];
            $r['scheme_code']=strtoupper(trim((string)($r['account_type']??'')));
            $r['account_display_name']=trim((string)($r['account_display_name']??$r['account_title']??$r['member_name']??''));
            $r['account_type']=$this->displaySchemeType($r['scheme_code']);
            $va=$this->db->fetchOne("SELECT virtual_account_number,status FROM virtual_account_mappings WHERE account_id=? ORDER BY id DESC LIMIT 1",[(int)$r['id']]);
            $activeVa=($va && ($va['status']??'')==='ACTIVE')?$this->normalizeVirtualAccountNumber((string)($va['virtual_account_number']??'')):'';
            $acctNoNorm=$this->normalizeVirtualAccountNumber((string)($r['account_no']??''));
            if($activeVa==='' || ($acctNoNorm!=='' && strcasecmp($activeVa,$acctNoNorm)===0)){
                $cid=(int)($r['customer_id']??0);
                $activeVa='';
                if($cid>0){
                    $scheme=strtoupper(str_replace([' ','_','-'],'',(string)($r['scheme_code']??$r['account_type']??'')));
                    $types=in_array($scheme,['CD','CURRENT','CURRENTDEPOSIT','CURRENTACCOUNT'],true)?['CURRENT','CD']:
                        (in_array($scheme,['SB','SAVING','SAVINGS','SAVINGACCOUNT','SAVINGSACCOUNT'],true)?['SAVINGS','SAVING','SB']:[]);
                    $bank=null;
                    if($types){
                        $marks=implode(',',array_fill(0,count($types),'?'));
                        $bank=$this->db->fetchOne("SELECT virtual_account_number FROM customer_bank_info WHERE customer_id=? AND COALESCE(virtual_account_number,'')<>'' AND UPPER(REPLACE(REPLACE(REPLACE(COALESCE(account_type,''),' ',''),'_',''),'-','')) IN ($marks) ORDER BY id DESC LIMIT 1",array_merge([$cid],$types));
                    }
                    if(!$bank) $bank=$this->db->fetchOne("SELECT virtual_account_number FROM customer_bank_info WHERE customer_id=? AND COALESCE(virtual_account_number,'')<>'' ORDER BY id DESC LIMIT 1",[$cid]);
                    $bankVa=$this->normalizeVirtualAccountNumber((string)($bank['virtual_account_number']??''));
                    if($bankVa!=='' && ($acctNoNorm==='' || strcasecmp($bankVa,$acctNoNorm)!==0)) $activeVa=$bankVa;
                }
            }
            $r['virtual_account']=$activeVa!==''?$activeVa:null;
            $r['va_display']=$activeVa!==''?$activeVa:($va?'Allocation Pending':'NOT ALLOCATED');
            $this->enrichVirtualAccountFields($r);
            unset($r['balance_paise'],$r['minimum_balance_paise']);
        }
        unset($r);
        $rows=$this->attachOpeningDetails($rows);
        $pending=[];
        try{
            $pp=[];$pw=["r.status='PENDING_APPROVAL'","r.account_id IS NULL"];
            if($u['role']!=='SUPER_ADMIN'){$pw[]='r.branch_id=?';$pp[]=$u['branch_id'];}
            if($customerId){$pw[]='r.customer_id=?';$pp[]=$customerId;}
            $pending=$this->db->fetchAll("SELECT r.id request_id,r.request_ref,r.customer_id,r.branch_id,r.account_type,r.plan_code,r.account_holder,r.mandate_operation,r.payment_type,r.company_name,r.account_title,r.entity_type,r.entity_pan,r.entity_registration_no,r.gstin,r.registered_address,r.status,r.opening_date,r.created_at,c.name member_name,c.member_id,b.code branch_code,b.name branch_name FROM account_opening_requests r LEFT JOIN customers c ON c.id=r.customer_id LEFT JOIN branches b ON b.id=r.branch_id WHERE ".implode(' AND ',$pw)." ORDER BY r.id DESC",$pp);
        }catch(\Throwable){$pending=[];}
        $out=[];
        foreach($pending as $r){
            $out[]=[
                'id'=>null,
                'request_id'=>(int)$r['request_id'],
                'request_ref'=>$r['request_ref'],
                'account_no'=>'',
                'customer_id'=>(int)$r['customer_id'],
                'branch_id'=>$r['branch_id'],
                'branch_code'=>$r['branch_code'],
                'branch_name'=>$r['branch_name'],
                'branch_label'=>$r['branch_code']??$r['branch_id'],
                'member_name'=>$r['member_name'],
                'member_id'=>$r['member_id']??null,
                'scheme_code'=>strtoupper(trim((string)$r['account_type'])),
                'plan_code'=>$r['plan_code']??null,
                'account_holder'=>$r['account_holder']??null,
                'mandate_operation'=>$r['mandate_operation']??null,
                'payment_type'=>$r['payment_type']??null,
                'company_name'=>$r['company_name']??null,
                'account_title'=>$r['account_title']??null,
                'account_display_name'=>trim((string)($r['account_title']??$r['member_name']??'')),
                'entity_type'=>$r['entity_type']??null,
                'entity_pan'=>$r['entity_pan']??null,
                'entity_registration_no'=>$r['entity_registration_no']??null,
                'gstin'=>$r['gstin']??null,
                'registered_address'=>$r['registered_address']??null,
                'account_type'=>$this->displaySchemeType((string)$r['account_type']),
                'balance'=>null,
                'status'=>'PENDING_APPROVAL',
                'open_date'=>(string)($r['opening_date']??'')!==''?$r['opening_date']:($r['created_at']??null),
                'created_at'=>$r['created_at'],
            ];
        }
        foreach($rows as $r)$out[]=$r;
        return $out;
    }
    private function displaySchemeType(string $t): string {
        $t=strtoupper(trim($t));
        return match($t){'CD','CURRENT'=>'CURRENT','SAVING','SAVINGS'=>'SAVINGS',default=>$t};
    }
    /** Keep only printable JMACC virtual account numbers (fixes recovered DB mojibake). */
    private function normalizeVirtualAccountNumber(string $raw): string {
        $s=strtoupper(preg_replace('/[^\x20-\x7E]/','',trim($raw))??'');
        $s=preg_replace('/\s+/','',$s)??'';
        if($s===''||str_starts_with($s,'TMP-')) return '';
        if(in_array($s,['NOTALLOCATED','ALLOCATIONPENDING','NOT_ALLOCATED'],true)) return '';
        if(str_starts_with($s,'JMACC')) $s='JMACC'.(preg_replace('/\D/','',substr($s,5))??'');
        else $s='JMACC'.(preg_replace('/\D/','',$s)??'');
        if($s==='JMACC'||!preg_match('/^JMACC[0-9]{3,24}$/',$s)) return '';
        return $s;
    }
    private function decorateOverdueDisplay(array &$account): void {
        if (!in_array(strtoupper($account['account_type']), ['SAVINGS','SAVING'], true) ||
            !isset($account['loan_overdue_paise'])) {
            return;
        }
        $overdue = (int)$account['loan_overdue_paise'];
        $account['loan_overdue'] = Util::rupees($overdue);
        $account['illustrative_net_after_overdue'] = Util::rupees((int)$account['balance_paise'] - $overdue);
    }

    public function customerAccounts(int $customerId): array {
        $rows=$this->db->fetchAll("SELECT a.id,a.account_no,a.account_type,a.balance_paise,a.status,COALESCE((SELECT SUM(GREATEST(s.due_paise-s.paid_paise,0)) FROM loans l JOIN loan_schedules s ON s.loan_id=l.id WHERE l.customer_id=a.customer_id AND l.status IN ('ACTIVE','OVERDUE') AND s.due_date<CURRENT_DATE),0) AS loan_overdue_paise FROM accounts a WHERE a.customer_id=? ORDER BY a.id",[$customerId]);
        // Batch lookups: one query per table for all accounts (was several per account).
        $ids=array_map(fn($x)=>(int)$x['id'],$rows);$nos=array_map(fn($x)=>(string)$x['account_no'],$rows);
        $in=fn(array $v)=>implode(',',array_fill(0,count($v),'?'));
        $feeBy=$vaBy=$zjBy=$rzBy=[];$bankRows=[];
        if($rows){
            foreach($this->db->fetchAll("SELECT account_id,COALESCE(SUM(total_paise-recovered_paise),0) d FROM cms_fee_events WHERE account_id IN ({$in($ids)}) AND status='DUE' GROUP BY account_id",$ids) as $x)$feeBy[(int)$x['account_id']]=(int)$x['d'];
            foreach($this->db->fetchAll("SELECT account_id,virtual_account_number,ifsc,status FROM virtual_account_mappings WHERE account_id IN ({$in($ids)}) ORDER BY id",$ids) as $x)$vaBy[(int)$x['account_id']]=$x;
            $bankRows=$this->db->fetchAll("SELECT virtual_account_number,ifsc,account_type FROM customer_bank_info WHERE customer_id=? AND COALESCE(virtual_account_number,'')<>'' ORDER BY id DESC",[$customerId]);
            try{foreach($this->db->fetchAll("SELECT cbs_account_id,va_number,state FROM zjmacs_virtual_accounts WHERE cbs_account_id IN ({$in($nos)})",$nos) as $x)$zjBy[strtolower((string)$x['cbs_account_id'])]??=$x;}catch(\Throwable){}
            try{foreach($this->db->fetchAll("SELECT account_no,va_account_number,ifsc FROM razorpay_virtual_accounts WHERE account_no IN ({$in($nos)}) AND status='ACTIVE' AND COALESCE(va_account_number,'')<>''",$nos) as $x)$rzBy[strtolower((string)$x['account_no'])]??=$x;}catch(\Throwable){}
        }
        foreach($rows as &$r){
            $r['type']=$r['account_type'];
            $r['balance']=Util::rupees($r['balance_paise']);
            $feeDue=$feeBy[(int)$r['id']]??0;
            $r['unpaid_fees']=Util::rupees($feeDue);
            $r['net_after_unpaid_fees']=Util::rupees((int)$r['balance_paise']-$feeDue);
            $this->decorateOverdueDisplay($r);
            $va=$vaBy[(int)$r['id']]??null;
            $activeVa=($va && ($va['status']??'')==='ACTIVE')?$this->normalizeVirtualAccountNumber((string)($va['virtual_account_number']??'')):'';
            $acctNoNorm=$this->normalizeVirtualAccountNumber((string)($r['account_no']??''));
            if($activeVa==='' || ($acctNoNorm!=='' && strcasecmp($activeVa,$acctNoNorm)===0)){
                $activeVa='';
                $scheme=strtoupper(str_replace([' ','_','-'],'',(string)($r['account_type']??'')));
                $types=in_array($scheme,['CD','CURRENT','CURRENTDEPOSIT','CURRENTACCOUNT'],true)?['CURRENT','CD']:
                    (in_array($scheme,['SB','SAVING','SAVINGS','SAVINGACCOUNT','SAVINGSACCOUNT'],true)?['SAVINGS','SAVING','SB']:[]);
                $norm=fn($x)=>strtoupper(str_replace([' ','_','-'],'',(string)($x['account_type']??'')));
                $bank=null;
                if($types)foreach($bankRows as $x)if(in_array($norm($x),$types,true)){$bank=$x;break;}
                if(!$bank)$bank=$bankRows[0]??null;
                $bankVa=$this->normalizeVirtualAccountNumber((string)($bank['virtual_account_number']??''));
                if($bankVa!=='' && ($acctNoNorm==='' || strcasecmp($bankVa,$acctNoNorm)!==0)){
                    $activeVa=$bankVa;
                    $va=['virtual_account_number'=>$bankVa,'ifsc'=>$bank['ifsc']??null,'status'=>'ACTIVE'];
                }
            }
            $r['va_status']=$activeVa!==''?'ACTIVE':($va['status']??'NOT_ALLOCATED');
            $r['va_ifsc']=$activeVa!==''?($va['ifsc']??null):null;
            $r['virtual_account']=$activeVa!==''?$activeVa:null;
            $r['va_display']=$activeVa!==''?$activeVa:($va?'Allocation Pending':'NOT ALLOCATED');
            // ZJMACS virtual account takes precedence: a mapped ZJMACS VA, or an account number already in ZJMACS format.
            $zj=$zjBy[strtolower((string)$r['account_no'])]??null;
            $zjva=$zj?(string)$zj['va_number']:(preg_match('/^ZJMACS[0-9]{10}$/',(string)$r['account_no'])?(string)$r['account_no']:'');
            if($zjva!==''){
                $st=$zj?(string)$zj['state']:'RESERVED';
                $r['virtual_account']=$zjva;
                $r['va_status']=$st;
                $digits=Util::virtualAccountDisplay($zjva);
                $r['va_display']=$digits!==''?$digits:($st!=='ACTIVE'?'Allocation Pending ('.$st.')':'Allocation Pending');
            }
            $this->enrichVirtualAccountFields($r,['rz'=>$rzBy[strtolower((string)$r['account_no'])]??null,'zj'=>$zj]);
            unset($r['balance_paise'],$r['account_type'],$r['id']);
        }
        return $rows;
    }

    private function enrichVirtualAccountFields(array &$r,?array $pre=null): void {
        // Razorpay Smart Collect VA issued for this CBS account (credits arrive via the signed Razorpay webhook).
        $r['razorpay_va_number']=null;$r['razorpay_va_ifsc']=null;
        try{
            $rz=$pre?$pre['rz']:$this->db->fetchOne("SELECT va_account_number,ifsc FROM razorpay_virtual_accounts WHERE account_no=? AND status='ACTIVE' AND COALESCE(va_account_number,'')<>'' LIMIT 1",[(string)($r['account_no']??'')]);
            if($rz){$r['razorpay_va_number']=(string)$rz['va_account_number'];$r['razorpay_va_ifsc']=$rz['ifsc']!==null?(string)$rz['ifsc']:null;}
        }catch(\Throwable){}
        try{
            $zj=$pre?$pre['zj']:$this->db->fetchOne('SELECT va_number,state FROM zjmacs_virtual_accounts WHERE cbs_account_id=? LIMIT 1',[(string)($r['account_no']??'')]);
        }catch(\Throwable){$zj=null;}
        $zjva=$zj?trim((string)($zj['va_number']??'')):'';
        if($zjva===''&&preg_match('/^ZJMACS[0-9]{10}$/i',(string)($r['account_no']??'')))$zjva=(string)$r['account_no'];
        if($zjva!=='')$r['virtual_account']=$zjva;
        $raw=trim((string)($r['virtual_account']??''));
        if($raw==='')$raw=trim((string)($r['va_display']??''));
        if(in_array($raw,['','NOT ALLOCATED','Allocation Pending'],true)){
            $r['virtual_account_display']='';
            return;
        }
        $digits=Util::virtualAccountDisplay($raw);
        if($digits!==''){
            $r['virtual_account_display']=$digits;
            if(!str_contains((string)($r['va_display']??''),'('))$r['va_display']=$digits;
        }else{
            $r['virtual_account_display']='';
        }
        $r['cbs_account_display']=Util::cbsAccountDisplay((string)($r['account_no']??''));
    }
    public function passbook(string $accountNo,array $u,?string $fromDate=null,?string $toDate=null): array {
        $a=$this->db->fetchOne("SELECT * FROM accounts WHERE account_no=?",[$accountNo]); if(!$a) throw new HttpException(404,'Account not found'); if($u['role']==='CUSTOMER' && (int)$a['customer_id']!==(int)$u['customer_id']) throw new HttpException(403,'Account not owned by customer'); else if($u['role']!=='CUSTOMER') BranchPolicy::assertAccess($u,(int)$a['branch_id']);
        $from=$this->normalizeStatementDate($fromDate);
        $to=$this->normalizeStatementDate($toDate);
        if($from!==null && $to!==null && $from>$to) throw new HttpException(400,'From date cannot be after To date');
        $sql="SELECT e.reference,e.description,e.business_date,e.source_module,e.created_at,l.side,l.amount_paise FROM journal_lines l JOIN journal_entries e ON e.id=l.entry_id WHERE l.account_id=?";
        $params=[(int)$a['id']];
        if($from!==null){$sql.=' AND e.business_date>=?';$params[]=$from;}
        if($to!==null){$sql.=' AND e.business_date<=?';$params[]=$to;}
        $sql.=' ORDER BY e.id DESC,l.id DESC LIMIT 500';
        $rows=$this->db->fetchAll($sql,$params);
        foreach($rows as &$r){
            $r['amount']=Util::rupees($r['amount_paise']);
            $mod=strtoupper((string)($r['source_module']??''));
            if(in_array($mod,['CUSTOMER_TRANSFER','CUSTOMER_INTERBRANCH','BANK_OUTWARD'],true)){
                $text=$this->transferPassbookText((int)$a['id'],(string)$a['account_no'],(string)($r['reference']??''),strtoupper((string)($r['side']??'')),(string)($r['description']??''));
                if($text!=='') $r['description']=$text;
            }
        }
        unset($r);
        $fees=$this->db->fetchAll('SELECT id,event_key,amount_paise,gst_paise,total_paise,recovered_paise,status,created_at FROM cms_fee_events WHERE account_id=? ORDER BY id DESC LIMIT 100',[(int)$a['id']]);
        $due=(int)($this->db->fetchOne("SELECT COALESCE(SUM(total_paise-recovered_paise),0) due FROM cms_fee_events WHERE account_id=? AND status='DUE'",[(int)$a['id']])['due']??0);
        return ['account'=>['account_no'=>$a['account_no'],'type'=>$a['account_type'],'balance'=>Util::rupees($a['balance_paise']),'unpaid_fees'=>Util::rupees($due),'net_after_unpaid_fees'=>Util::rupees((int)$a['balance_paise']-$due)],'transactions'=>$rows,'fee_events'=>$fees,'from_date'=>$from,'to_date'=>$to];
    }
    private function normalizeStatementDate(?string $raw): ?string {
        $d=trim((string)$raw);
        if($d==='') return null;
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$d)) throw new HttpException(400,'Dates must use YYYY-MM-DD');
        return $d;
    }
    private function transferPassbookText(int $accountId,string $accountNo,string $postingRef,string $side,string $fallback): string {
        if($postingRef==='') return $fallback;
        $t=$this->db->fetchOne("SELECT t.rail,t.narration,t.from_account_id,t.to_account_id,sa.account_no from_no,sc.name from_name,da.account_no to_no,dc.name to_name,b.beneficiary_name,b.beneficiary_type,b.bank_account_no,b.internal_account_no
            FROM customer_transfer_requests t
            LEFT JOIN accounts sa ON sa.id=t.from_account_id
            LEFT JOIN customers sc ON sc.id=sa.customer_id
            LEFT JOIN accounts da ON da.id=t.to_account_id
            LEFT JOIN customers dc ON dc.id=da.customer_id
            LEFT JOIN customer_beneficiaries b ON b.id=t.beneficiary_id
            WHERE t.posting_reference=? OR ? LIKE CONCAT(COALESCE(t.posting_reference,''),'%')
            ORDER BY t.id DESC LIMIT 1",[$postingRef,$postingRef]);
        if(!$t) return $fallback!==''&&strcasecmp($fallback,'Customer transfer')!==0?$fallback:'Transfer';
        $rail=strtoupper((string)($t['rail']??'INTERNAL'))==='INTERNAL'?'IFT':strtoupper((string)$t['rail']);
        $note=trim((string)($t['narration']??''));
        if($note!==''&&strcasecmp($note,'Customer transfer')===0) $note='';
        $name=trim((string)($t['beneficiary_name']??''));
        if($side==='CR'){
            $from=trim((string)($t['from_no']??''));
            $fromName=trim((string)($t['from_name']??''));
            $text=$rail.' from '.($from!==''?$from:$accountNo).($fromName!==''?' · '.$fromName:'');
        }else{
            $to=trim((string)($t['to_no']??$t['internal_account_no']??''));
            if($to===''){
                $bank=trim((string)($t['bank_account_no']??''));
                $to=$bank!==''?'****'.substr($bank,-4):'beneficiary';
            }
            $text=$rail.' to '.$to.($name!==''?' · '.$name:'');
        }
        if($note!=='') $text.=' · '.$note;
        return $text;
    }
    public function lookupByAccountNo(string $accountNo,array $u): array {
        $no=trim($accountNo); if($no==='') throw new HttpException(400,'Account number required');
        $a=$this->db->fetchOne("SELECT * FROM accounts WHERE account_no=?",[$no]); if(!$a) throw new HttpException(404,'Account not found');
        BranchPolicy::assertAccess($u,(int)$a['branch_id']);
        $c=$this->db->fetchOne("SELECT * FROM customers WHERE id=?",[(int)$a['customer_id']]); if(!$c) throw new HttpException(404,'Customer not found');
        $parties=[];
        try{
            $this->ensureJointAccountSchema();
            $parties=$this->presentParties($this->db->fetchAll("SELECT * FROM account_parties WHERE account_id=? ORDER BY holder_order ASC,id ASC",[(int)$a['id']]));
        }catch(\Throwable){$parties=[];}
        $title=trim((string)($a['account_title']??''));
        $req=null;
        try{
            $req=$this->db->fetchOne(
                "SELECT plan_code,account_holder,mandate_operation,payment_type,company_name,account_title,entity_type,entity_pan,entity_registration_no,gstin,registered_address,opening_date
                 FROM account_opening_requests WHERE account_id=? ORDER BY id DESC LIMIT 1",
                [(int)$a['id']]
            );
        }catch(\Throwable){$req=null;}
        $va=$this->db->fetchOne("SELECT virtual_account_number,status FROM virtual_account_mappings WHERE account_id=? ORDER BY id DESC LIMIT 1",[(int)$a['id']]);
        $activeVa=($va && ($va['status']??'')==='ACTIVE')?$this->normalizeVirtualAccountNumber((string)($va['virtual_account_number']??'')):'';
        return [
            'account'=>[
                'id'=>(int)$a['id'],
                'account_no'=>$a['account_no'],
                'account_type'=>$a['account_type'],
                'account_title'=>$title!==''?$title:($req['account_title']??null),
                'account_display_name'=>$title!==''?$title:(trim((string)($req['account_title']??$req['company_name']??$c['name']??''))?:(string)$c['name']),
                'mandate_operation'=>$a['mandate_operation']??$req['mandate_operation']??null,
                'entity_type'=>$a['entity_type']??$req['entity_type']??null,
                'plan_code'=>$req['plan_code']??null,
                'account_holder'=>$req['account_holder']??null,
                'payment_type'=>$req['payment_type']??null,
                'company_name'=>$req['company_name']??null,
                'entity_pan'=>$req['entity_pan']??null,
                'entity_registration_no'=>$req['entity_registration_no']??null,
                'gstin'=>$req['gstin']??null,
                'registered_address'=>$req['registered_address']??null,
                'opening_date'=>$req['opening_date']??null,
                'virtual_account'=>$activeVa!==''?$activeVa:null,
                'va_display'=>$activeVa!==''?$activeVa:(($va??null)?'Allocation Pending':'NOT ALLOCATED'),
                'balance'=>Util::rupees($a['balance_paise']),
                'minimum_balance'=>Util::rupees($a['minimum_balance_paise']),
                'status'=>$a['status'],
                'created_at'=>$a['created_at']??null,
            ],
            'customer'=>['id'=>(int)$c['id'],'name'=>$c['name'],'cif'=>$c['cif'],'member_id'=>$c['member_id'],'mobile'=>$c['mobile'],'pan'=>$c['pan'],'kyc_status'=>$c['kyc_status'],'address'=>$c['address'],'nominee'=>$c['nominee'],'aadhaar_masked'=>$c['aadhaar_masked']],
            'parties'=>$parties,
        ];
    }

    public function uploadWithdrawalDocument(?array $file,string $accountNo,string $documentType,array $u,string $dir): array {
        $this->ensureWithdrawalDocsTable();
        $accountNo=trim($accountNo);
        if($accountNo==='') throw new HttpException(400,'Account number required');
        $type=strtoupper(trim($documentType));
        if(!in_array($type,['SIGNATURE','PAN'],true)) throw new HttpException(400,'document_type must be SIGNATURE or PAN');
        if(!$file || (int)($file['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE) throw new HttpException(400,'File required');
        if((int)($file['error']??UPLOAD_ERR_OK)!==UPLOAD_ERR_OK) throw new HttpException(400,'File upload failed');
        $size=(int)($file['size']??0);
        if($size<=0 || $size>5*1024*1024) throw new HttpException(400,'File must be between 1 byte and 5 MB');
        $tmp=(string)($file['tmp_name']??'');
        if($tmp==='' || !is_uploaded_file($tmp)) throw new HttpException(400,'Invalid upload');
        $orig=basename((string)($file['name']??'document'));
        $ext=strtolower(pathinfo($orig,PATHINFO_EXTENSION));
        $allowed=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp','pdf'=>'application/pdf'];
        if(!isset($allowed[$ext])) throw new HttpException(400,'Only JPG, PNG, WEBP or PDF allowed');
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        $okMime=$allowed[$ext]===$mime || ($ext==='jpg' && $mime==='image/jpeg');
        if(!$okMime) throw new HttpException(400,'File type does not match contents');
        $a=$this->db->fetchOne("SELECT * FROM accounts WHERE account_no=?",[$accountNo]);
        if(!$a) throw new HttpException(404,'Account not found');
        BranchPolicy::assertAccess($u,(int)$a['branch_id']);
        $c=$this->db->fetchOne("SELECT * FROM customers WHERE id=?",[(int)$a['customer_id']]);
        if(!$c) throw new HttpException(404,'Customer not found');
        if(!is_dir($dir) && !mkdir($dir,0770,true) && !is_dir($dir)) throw new HttpException(500,'Could not create document storage');
        $ref=Util::ref('CWD');
        $stored=$ref.'_'.$type.'.'.$ext;
        $path=rtrim($dir,'/\\').DIRECTORY_SEPARATOR.$stored;
        if(!move_uploaded_file($tmp,$path)) throw new HttpException(500,'Could not store file');
        $sha=hash_file('sha256',$path);
        $rel='storage/cashier-docs/'.$stored;
        $id=$this->db->insert("INSERT INTO cashier_withdrawal_documents(document_ref,customer_id,account_no,document_type,file_name,storage_path,mime_type,size_bytes,sha256,uploaded_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,NOW())",[$ref,(int)$c['id'],$accountNo,$type,$orig,$rel,$mime,$size,$sha,$u['id']]);
        $docRef=Util::ref('DOC');
        $version=(int)($this->db->fetchOne("SELECT COALESCE(MAX(version_no),0)+1 v FROM document_records WHERE owner_type=? AND owner_id=? AND document_type=?",['CUSTOMER',(string)$c['id'],$type])['v']??1);
        $this->db->insert("INSERT INTO document_records(document_ref,owner_type,owner_id,document_type,version_no,file_name,storage_path,sha256,expiry_date,status,uploaded_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,'ACTIVE',?,NOW())",[$docRef,'CUSTOMER',(string)$c['id'],$type,$version,$orig,$rel,$sha,null,$u['id']]);
        $this->audit->add($u['id'],'UPLOAD','WITHDRAWAL_DOCUMENT',$id,['document_ref'=>$ref,'document_type'=>$type,'account_no'=>$accountNo,'customer_id'=>(int)$c['id']]);
        return ['id'=>$id,'document_ref'=>$ref,'document_type'=>$type,'file_name'=>$orig,'sha256'=>$sha,'customer_id'=>(int)$c['id'],'account_no'=>$accountNo];
    }

    private function ensureWithdrawalDocsTable(): void {
        $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS cashier_withdrawal_documents (
            id INTEGER NOT NULL AUTO_INCREMENT,
            document_ref VARCHAR(64) NOT NULL,
            customer_id INTEGER NOT NULL,
            account_no VARCHAR(32) NOT NULL,
            document_type VARCHAR(24) NOT NULL,
            file_name VARCHAR(255) NOT NULL,
            storage_path VARCHAR(500) NOT NULL,
            mime_type VARCHAR(80),
            size_bytes INTEGER,
            sha256 VARCHAR(64) NOT NULL,
            uploaded_by INTEGER,
            created_at DATETIME,
            PRIMARY KEY (id),
            UNIQUE KEY ix_cashier_wd_ref (document_ref),
            KEY ix_cashier_wd_account (account_no),
            KEY ix_cashier_wd_customer (customer_id)
        )");
    }

    public function ensureJointAccountSchema(): void {
        $pdo=$this->db->pdo();
        $ensure=function(string $table,string $col,string $ddl)use($pdo):void{
            try{
                if(!$this->db->fetchOne("SHOW COLUMNS FROM `$table` LIKE ".$pdo->quote($col))) $pdo->exec($ddl);
            }catch(\Throwable){}
        };
        $ensure('account_opening_requests','account_title',"ALTER TABLE account_opening_requests ADD COLUMN account_title VARCHAR(250) NULL");
        $ensure('account_opening_requests','entity_type',"ALTER TABLE account_opening_requests ADD COLUMN entity_type VARCHAR(40) NULL");
        $ensure('account_opening_requests','entity_pan',"ALTER TABLE account_opening_requests ADD COLUMN entity_pan VARCHAR(20) NULL");
        $ensure('account_opening_requests','entity_registration_no',"ALTER TABLE account_opening_requests ADD COLUMN entity_registration_no VARCHAR(80) NULL");
        $ensure('account_opening_requests','gstin',"ALTER TABLE account_opening_requests ADD COLUMN gstin VARCHAR(20) NULL");
        $ensure('account_opening_requests','registered_address',"ALTER TABLE account_opening_requests ADD COLUMN registered_address VARCHAR(255) NULL");
        $ensure('account_opening_requests','entity_kyc_status',"ALTER TABLE account_opening_requests ADD COLUMN entity_kyc_status VARCHAR(24) NOT NULL DEFAULT 'NOT_REQUIRED'");
        $ensure('accounts','account_title',"ALTER TABLE accounts ADD COLUMN account_title VARCHAR(250) NULL");
        $ensure('accounts','mandate_operation',"ALTER TABLE accounts ADD COLUMN mandate_operation VARCHAR(32) NULL");
        $ensure('accounts','entity_type',"ALTER TABLE accounts ADD COLUMN entity_type VARCHAR(40) NULL");
        try{
            $pdo->exec("CREATE TABLE IF NOT EXISTS account_parties (
                id BIGINT NOT NULL AUTO_INCREMENT,
                request_id BIGINT NOT NULL,
                account_id BIGINT NULL,
                branch_id BIGINT NOT NULL,
                linked_customer_id BIGINT NULL,
                party_role VARCHAR(32) NOT NULL,
                holder_order INT NOT NULL DEFAULT 1,
                full_name VARCHAR(150) NOT NULL,
                father_name VARCHAR(150) NULL,
                dob DATE NULL,
                mobile VARCHAR(20) NULL,
                email VARCHAR(120) NULL,
                pan VARCHAR(20) NULL,
                aadhaar_masked VARCHAR(20) NULL,
                address VARCHAR(255) NULL,
                designation VARCHAR(80) NULL,
                is_signatory TINYINT(1) NOT NULL DEFAULT 1,
                kyc_status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
                branch_verified_by BIGINT NULL,
                branch_verified_at DATETIME NULL,
                approved_by BIGINT NULL,
                approved_at DATETIME NULL,
                approval_note VARCHAR(255) NULL,
                created_by BIGINT NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL,
                PRIMARY KEY (id),
                KEY ix_account_parties_request (request_id),
                KEY ix_account_parties_account (account_id),
                KEY ix_account_parties_branch (branch_id),
                KEY ix_account_parties_kyc (kyc_status)
            )");
        }catch(\Throwable){}
    }

    private function syncAccountPartiesFromPayload(int $requestId,array $x,array $u,int $branch,string $holder,string $scheme,?int $accountId): void {
        $partiesIn=is_array($x['parties']??null)?$x['parties']:[];
        if(!$partiesIn) return;
        $existing=$this->db->fetchAll("SELECT * FROM account_parties WHERE request_id=? ORDER BY holder_order,id",[$requestId]);
        $primary=null;
        foreach($existing as $e){
            if(strtoupper((string)$e['party_role'])==='PRIMARY_HOLDER'){$primary=$e;break;}
        }
        $keepIds=$primary?[(int)$primary['id']]:[];
        foreach($partiesIn as $p){
            if(!is_array($p)) continue;
            $role=strtoupper(trim((string)($p['party_role']??'')));
            if($role==='') continue;
            $name=trim((string)($p['full_name']??''));
            if($name==='') continue;
            $last4=preg_replace('/\D/','',(string)($p['aadhaar_last4']??$p['aadhaar_masked']??''))??'';
            $masked=$last4!==''?'XXXX-XXXX-'.substr($last4,-4):(trim((string)($p['aadhaar_masked']??''))?:null);
            $order=(int)($p['holder_order']??0);
            if($order<=0) $order=$role==='PRIMARY_HOLDER'?1:($role==='JOINT_HOLDER'?2:1);
            $fields=[
                $role,$order,$name,
                trim((string)($p['father_name']??''))?:null,
                ($p['dob']??null)?:null,
                trim((string)($p['mobile']??''))?:null,
                trim((string)($p['email']??''))?:null,
                strtoupper(trim((string)($p['pan']??'')))?:null,
                $masked,
                trim((string)($p['address']??''))?:null,
                trim((string)($p['designation']??''))?:null,
                isset($p['is_signatory'])?(int)$p['is_signatory']:1,
            ];
            if($role==='PRIMARY_HOLDER'){
                if($primary){
                    $this->db->execute(
                        "UPDATE account_parties SET full_name=?,father_name=?,dob=?,mobile=?,email=?,pan=?,aadhaar_masked=?,address=?,designation=?,updated_at=NOW() WHERE id=?",
                        [$name,$fields[3],$fields[4],$fields[5],$fields[6],$fields[7],$fields[8],$fields[9],$fields[10],(int)$primary['id']]
                    );
                }else{
                    $newId=$this->db->insert(
                        "INSERT INTO account_parties
                        (request_id,account_id,branch_id,linked_customer_id,party_role,holder_order,full_name,father_name,dob,mobile,email,pan,aadhaar_masked,address,designation,is_signatory,kyc_status,created_by,created_at)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'PENDING',?,NOW())",
                        array_merge([
                            $requestId,
                            $accountId,
                            $branch,
                            !empty($p['linked_customer_id'])?(int)$p['linked_customer_id']:null,
                        ],$fields,[(int)$u['id']])
                    );
                    $keepIds[]=(int)$newId;
                    $primary=['id'=>$newId];
                }
                continue;
            }
            $pid=(int)($p['id']??0);
            if($pid>0){
                $old=$this->db->fetchOne("SELECT id FROM account_parties WHERE id=? AND request_id=?",[$pid,$requestId]);
                if($old){
                    $this->db->execute(
                        "UPDATE account_parties SET party_role=?,holder_order=?,full_name=?,father_name=?,dob=?,mobile=?,email=?,pan=?,aadhaar_masked=?,address=?,designation=?,is_signatory=?,updated_at=NOW() WHERE id=?",
                        array_merge($fields,[$pid])
                    );
                    $keepIds[]=$pid;
                    continue;
                }
            }
            $newId=$this->db->insert(
                "INSERT INTO account_parties
                (request_id,account_id,branch_id,linked_customer_id,party_role,holder_order,full_name,father_name,dob,mobile,email,pan,aadhaar_masked,address,designation,is_signatory,kyc_status,created_by,created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'PENDING',?,NOW())",
                array_merge([
                    $requestId,
                    $accountId,
                    $branch,
                    !empty($p['linked_customer_id'])?(int)$p['linked_customer_id']:null,
                ],$fields,[(int)$u['id']])
            );
            $keepIds[]=(int)$newId;
        }
        foreach($existing as $e){
            $eid=(int)$e['id'];
            if(in_array($eid,$keepIds,true)) continue;
            if(strtoupper((string)$e['party_role'])==='PRIMARY_HOLDER') continue;
            if(strtoupper((string)$e['kyc_status'])==='APPROVED') continue;
            $this->db->execute("DELETE FROM account_parties WHERE id=?",[$eid]);
        }
        $needJoints=match($holder){'TWO'=>1,'THREE'=>2,default=>0};
        $needDirectors=match($holder){'TWO'=>2,'THREE'=>3,default=>0};
        $isCurrent=in_array($scheme,['CD','CURRENT'],true);
        $jointCount=0;$directorCount=0;
        $all=$this->db->fetchAll("SELECT party_role FROM account_parties WHERE request_id=?",[$requestId]);
        foreach($all as $row){
            $role=strtoupper((string)$row['party_role']);
            if($role==='JOINT_HOLDER') $jointCount++;
            if(in_array($role,['DIRECTOR','AUTHORIZED_SIGNATORY','PARTNER','PROPRIETOR'],true)) $directorCount++;
        }
        if(!$isCurrent && $jointCount<$needJoints) throw new HttpException(400,'Joint holder details required for selected account holder count');
        if($isCurrent && $needDirectors>0 && $directorCount<$needDirectors) throw new HttpException(400,'Director / signatory details required for selected account holder count');
    }

    private function saveAccountParties(int $requestId,array $customer,array $x,array $u,int $branch,string $holder,string $scheme): void {
        $allowedRoles=['PRIMARY_HOLDER','JOINT_HOLDER','DIRECTOR','AUTHORIZED_SIGNATORY','PARTNER','PROPRIETOR'];
        $primaryKyc=strtoupper((string)($customer['kyc_status']??''))==='APPROVED'?'APPROVED':'PENDING';
        $parties=$x['parties']??[];
        if(!is_array($parties)) $parties=[];
        $primaryIn=null;
        foreach($parties as $party){
            if(!is_array($party)) continue;
            if(strtoupper(trim((string)($party['party_role']??'')))==='PRIMARY_HOLDER'){$primaryIn=$party;break;}
        }
        $primaryName=trim((string)($primaryIn['full_name']??''));
        if($primaryName==='') $primaryName=(string)($customer['name']??'');
        if($primaryName==='') throw new HttpException(400,'Primary holder name is required');
        $last4Prim=preg_replace('/\D/','',(string)($primaryIn['aadhaar_last4']??$primaryIn['aadhaar_masked']??$customer['aadhaar_masked']??''))??'';
        $maskedPrim=$last4Prim!==''?'XXXX-XXXX-'.substr($last4Prim,-4):($customer['aadhaar_masked']??null);
        $this->db->insert(
            "INSERT INTO account_parties
            (request_id,branch_id,linked_customer_id,party_role,holder_order,full_name,father_name,mobile,pan,aadhaar_masked,address,designation,kyc_status,created_by,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())",
            [
                $requestId,$branch,(int)$customer['id'],'PRIMARY_HOLDER',1,
                $primaryName,
                trim((string)($primaryIn['father_name']??$customer['father_name']??''))?:null,
                trim((string)($primaryIn['mobile']??$customer['mobile']??''))?:null,
                strtoupper(trim((string)($primaryIn['pan']??$customer['pan']??'')))?:null,
                $maskedPrim,
                trim((string)($primaryIn['address']??$customer['address']??''))?:null,
                trim((string)($primaryIn['designation']??'PRIMARY'))?:'PRIMARY',
                $primaryKyc,
                (int)$u['id'],
            ]
        );

        $needJoints=match($holder){'TWO'=>1,'THREE'=>2,default=>0};
        $needDirectors=match($holder){'TWO'=>2,'THREE'=>3,default=>0};
        $isCurrent=in_array($scheme,['CD','CURRENT'],true);
        $jointCount=0;
        $directorCount=0;

        foreach($parties as $party){
            if(!is_array($party)) continue;
            $role=strtoupper(trim((string)($party['party_role']??'')));
            if($role==='PRIMARY_HOLDER' || $role==='') continue;
            if(!in_array($role,$allowedRoles,true)) throw new HttpException(400,'Invalid party_role');
            $name=trim((string)($party['full_name']??''));
            if($name==='') throw new HttpException(400,'Joint holder / director name required');
            $last4=preg_replace('/\D/','',(string)($party['aadhaar_last4']??$party['aadhaar_masked']??''))??'';
            $masked=$last4!==''?'XXXX-XXXX-'.substr($last4,-4):null;
            $order=(int)($party['holder_order']??0);
            if($order<=0) $order=$role==='JOINT_HOLDER'?($jointCount+2):($directorCount+1);
            $this->db->insert(
                "INSERT INTO account_parties
                (request_id,branch_id,linked_customer_id,party_role,holder_order,full_name,father_name,dob,mobile,email,pan,aadhaar_masked,address,designation,is_signatory,kyc_status,created_by,created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'PENDING',?,NOW())",
                [
                    $requestId,$branch,
                    !empty($party['linked_customer_id'])?(int)$party['linked_customer_id']:null,
                    $role,$order,$name,
                    trim((string)($party['father_name']??''))?:null,
                    ($party['dob']??null)?:null,
                    trim((string)($party['mobile']??''))?:null,
                    trim((string)($party['email']??''))?:null,
                    strtoupper(trim((string)($party['pan']??'')))?:null,
                    $masked,
                    trim((string)($party['address']??''))?:null,
                    trim((string)($party['designation']??''))?:null,
                    isset($party['is_signatory'])?(int)$party['is_signatory']:1,
                    (int)$u['id'],
                ]
            );
            if($role==='JOINT_HOLDER') $jointCount++;
            if(in_array($role,['DIRECTOR','AUTHORIZED_SIGNATORY','PARTNER','PROPRIETOR'],true)) $directorCount++;
        }

        if(!$isCurrent && $jointCount<$needJoints){
            throw new HttpException(400,'Joint holder details required for selected account holder count');
        }
        if($isCurrent && $needDirectors>0 && $directorCount<$needDirectors){
            throw new HttpException(400,'Director / signatory details required for selected account holder count');
        }
    }

    public function listAccountPartiesForRequest(int $requestId,array $u): array {
        $this->ensureJointAccountSchema();
        $req=$this->db->fetchOne("SELECT * FROM account_opening_requests WHERE id=?",[$requestId]);
        if(!$req) throw new HttpException(404,'Account request not found');
        BranchPolicy::assertAccess($u,(int)$req['branch_id']);
        return $this->presentParties($this->db->fetchAll("SELECT * FROM account_parties WHERE request_id=? ORDER BY holder_order ASC,id ASC",[$requestId]));
    }

    public function listAccountPartiesForAccount(int $accountId,array $u): array {
        $this->ensureJointAccountSchema();
        $a=$this->db->fetchOne("SELECT * FROM accounts WHERE id=?",[$accountId]);
        if(!$a) throw new HttpException(404,'Account not found');
        BranchPolicy::assertAccess($u,(int)$a['branch_id']);
        return $this->presentParties($this->db->fetchAll("SELECT * FROM account_parties WHERE account_id=? ORDER BY holder_order ASC,id ASC",[$accountId]));
    }

    public function listBranchAccountParties(array $u,?int $customerId=null): array {
        $this->ensureJointAccountSchema();
        $branch=(int)($u['branch_id']??0);
        if(($u['role']??'')!=='SUPER_ADMIN' && $branch<=0) throw new HttpException(403,'Assigned branch required');
        if(($u['role']??'')!=='SUPER_ADMIN') BranchPolicy::assertAccess($u,$branch);
        $params=[];
        $where=["p.party_role <> 'PRIMARY_HOLDER'"];
        if(($u['role']??'')!=='SUPER_ADMIN'){$where[]='p.branch_id=?';$params[]=$branch;}
        if($customerId && $customerId>0){
            $where[]='(p.linked_customer_id=? OR r.customer_id=? OR a.customer_id=?)';
            $params[]=$customerId;$params[]=$customerId;$params[]=$customerId;
        }
        $sql="SELECT p.*,r.request_ref,r.account_type,r.company_name,r.account_title req_title,r.mandate_operation,r.account_holder,
                     a.account_no,a.account_title,COALESCE(NULLIF(a.account_title,''),NULLIF(r.account_title,''),NULLIF(r.company_name,''),c.name) account_display_name,
                     c.name member_name,c.member_id,c.cif,
                     (SELECT COUNT(*) FROM document_records d WHERE d.owner_type='ACCOUNT_PARTY' AND d.owner_id=CAST(p.id AS CHAR) AND d.status='ACTIVE') document_count
              FROM account_parties p
              JOIN account_opening_requests r ON r.id=p.request_id
              LEFT JOIN accounts a ON a.id=COALESCE(p.account_id,r.account_id)
              LEFT JOIN customers c ON c.id=r.customer_id
              WHERE ".implode(' AND ',$where)."
              ORDER BY COALESCE(a.id,r.id) DESC, p.holder_order ASC, p.id ASC
              LIMIT 500";
        try{$rows=$this->db->fetchAll($sql,$params);}catch(\Throwable){return [];}
        return $rows;
    }

    private function presentParties(array $rows): array {
        foreach($rows as &$p){
            $pid=(int)$p['id'];
            $docs=$this->db->fetchAll("SELECT id,document_ref,document_type,file_name,storage_path,status,created_at FROM document_records WHERE owner_type='ACCOUNT_PARTY' AND owner_id=? AND status='ACTIVE' ORDER BY id DESC",[(string)$pid]);
            $p['documents']=$docs;
            $p['document_count']=count($docs);
        }
        unset($p);
        return $rows;
    }

    public function uploadPartyKycDocument(int $partyId,?array $file,string $documentType,array $u,string $dir): array {
        $this->ensureJointAccountSchema();
        $party=$this->db->fetchOne("SELECT * FROM account_parties WHERE id=?",[$partyId]);
        if(!$party) throw new HttpException(404,'Account party not found');
        BranchPolicy::assertAccess($u,(int)$party['branch_id']);
        $allowedTypes=['PAN','AADHAAR','PHOTO','SIGNATURE','ADDRESS_PROOF','DIRECTOR_ID_PROOF'];
        $documentType=strtoupper(trim($documentType));
        if(!in_array($documentType,$allowedTypes,true)) throw new HttpException(400,'Invalid document_type');
        if(!$file || (int)($file['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE) throw new HttpException(400,'File required');
        if((int)($file['error']??UPLOAD_ERR_OK)!==UPLOAD_ERR_OK) throw new HttpException(400,'File upload failed');
        $size=(int)($file['size']??0);
        if($size<=0 || $size>5*1024*1024) throw new HttpException(400,'File must be between 1 byte and 5 MB');
        $tmp=(string)($file['tmp_name']??'');
        if($tmp==='' || !is_uploaded_file($tmp)) throw new HttpException(400,'Invalid upload');
        $orig=basename((string)($file['name']??'document'));
        $ext=strtolower(pathinfo($orig,PATHINFO_EXTENSION));
        $allowed=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp','pdf'=>'application/pdf'];
        if(!isset($allowed[$ext])) throw new HttpException(400,'Only JPG, PNG, WEBP or PDF allowed');
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        $okMime=$allowed[$ext]===$mime || ($ext==='jpg' && $mime==='image/jpeg');
        if(!$okMime) throw new HttpException(400,'File type does not match contents');
        if(!is_dir($dir) && !mkdir($dir,0770,true) && !is_dir($dir)) throw new HttpException(500,'Could not create document storage');
        $ref=Util::ref('APD');
        $stored=$ref.'_'.$documentType.'.'.$ext;
        $path=rtrim($dir,'/\\').DIRECTORY_SEPARATOR.$stored;
        if(!move_uploaded_file($tmp,$path)) throw new HttpException(500,'Could not store file');
        $sha=hash_file('sha256',$path);
        $relativePath='storage/account-party-kyc/'.$stored;
        $version=(int)($this->db->fetchOne("SELECT COALESCE(MAX(version_no),0)+1 v FROM document_records WHERE owner_type=? AND owner_id=? AND document_type=?",['ACCOUNT_PARTY',(string)$partyId,$documentType])['v']??1);
        $docId=$this->db->insert(
            "INSERT INTO document_records (document_ref,owner_type,owner_id,document_type,version_no,file_name,storage_path,sha256,status,uploaded_by,created_at)
             VALUES (?,'ACCOUNT_PARTY',?,?,?,?,?,?,'ACTIVE',?,NOW())",
            [$ref,(string)$partyId,$documentType,$version,$orig,$relativePath,$sha,$u['id']]
        );
        if(strtoupper((string)$party['kyc_status'])==='APPROVED'){
            // keep approved; uploads after approval still allowed for corrections before next cycle
        } elseif(in_array(strtoupper((string)$party['kyc_status']),['BRANCH_VERIFIED','CORRECTION_REQUIRED','REJECTED'],true)){
            $this->db->execute("UPDATE account_parties SET kyc_status='PENDING',updated_at=NOW() WHERE id=?",[$partyId]);
        }
        $this->audit->add($u['id'],'UPLOAD','ACCOUNT_PARTY_KYC',$docId,['party_id'=>$partyId,'document_type'=>$documentType,'document_ref'=>$ref]);
        return ['id'=>$docId,'document_ref'=>$ref,'party_id'=>$partyId,'document_type'=>$documentType,'file_name'=>$orig,'sha256'=>$sha];
    }

    public function verifyAccountParty(int $partyId,array $u): array {
        $this->ensureJointAccountSchema();
        $p=$this->db->fetchOne("SELECT * FROM account_parties WHERE id=?",[$partyId]);
        if(!$p) throw new HttpException(404,'Account party not found');
        BranchPolicy::assertAccess($u,(int)$p['branch_id']);
        if(strtoupper((string)$p['party_role'])==='PRIMARY_HOLDER' && strtoupper((string)$p['kyc_status'])==='APPROVED'){
            return ['party_id'=>$partyId,'kyc_status'=>'APPROVED'];
        }
        $docs=$this->db->fetchOne(
            "SELECT COUNT(*) n FROM document_records WHERE owner_type='ACCOUNT_PARTY' AND owner_id=? AND status='ACTIVE'",
            [(string)$partyId]
        );
        if((int)($docs['n']??0)<2) throw new HttpException(409,'Required KYC documents are missing');
        $this->db->execute(
            "UPDATE account_parties SET kyc_status='BRANCH_VERIFIED',branch_verified_by=?,branch_verified_at=NOW(),updated_at=NOW() WHERE id=?",
            [$u['id'],$partyId]
        );
        $this->audit->add($u['id'],'VERIFY','ACCOUNT_PARTY',$partyId,['kyc_status'=>'BRANCH_VERIFIED']);
        return ['party_id'=>$partyId,'kyc_status'=>'BRANCH_VERIFIED'];
    }
}
