<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\AuthService;
use Jayalakshmi\Core\Database;
use Jayalakshmi\Core\HttpException;
use Jayalakshmi\Core\SimplePdf;
final class AdminService {
    private AuditService $audit; private LedgerService $ledger; private ReceiptService $receipts;
    public function __construct(private Database $db){$this->audit=new AuditService($db);$this->ledger=new LedgerService($db);$this->receipts=new ReceiptService($db);}
    public function branches(array $u): array {
        if(($u['role']??'')==='SUPER_ADMIN') return $this->db->fetchAll("SELECT * FROM branches ORDER BY id");
        $branch=(int)($u['branch_id']??0); if($branch<=0) throw new HttpException(403,'Assigned branch required');
        return $this->db->fetchAll("SELECT * FROM branches WHERE id=? ORDER BY id",[$branch]);
    }
    public function createBranch(array $x,array $u): array {
        if(($u['role']??'')!=='SUPER_ADMIN') throw new HttpException(403,'Only Super Admin can create branches');
        Util::requireKeys($x,['code','name']);$id=$this->db->insert("INSERT INTO branches(code,name,address,active,created_at) VALUES(?,?,?,1,NOW())",[strtoupper(trim($x['code'])),trim($x['name']),trim($x['address']??'')]);$this->audit->add($u['id'],'CREATE','BRANCH',$id,$x);return ['id'=>$id,'code'=>strtoupper(trim($x['code']))];
    }
    public function createUser(array $x,array $u): array {Util::requireKeys($x,['username','password','role','branch_id']);try{$role=UserRolePolicy::assertCreatable((string)$x['role'],$u);}catch(\InvalidArgumentException $e){throw new HttpException(400,$e->getMessage());}$branch=(int)$x['branch_id'];if($u['role']!=='SUPER_ADMIN')BranchPolicy::assertAccess($u,$branch);$username=trim((string)$x['username']);if($username==='')throw new HttpException(400,'Username required');if($this->db->fetchOne("SELECT id FROM users WHERE username=?",[$username]))throw new HttpException(409,'Username already exists');$hash=AuthService::hashPassword((string)$x['password']);$id=$this->db->insert("INSERT INTO users(username,password_hash,role,branch_id,customer_id,display_name,active,created_at) VALUES(?,?,?,?,NULL,?,1,NOW())",[$username,$hash,$role,$branch,trim($x['display_name']??'')]);$this->audit->add($u['id'],'CREATE','USER',$id,['username'=>$username,'role'=>$role]);return ['id'=>$id,'username'=>$username,'role'=>$role,'branch_id'=>$branch];}
    public function branchAdmins(array $u): array {
        if(($u['role']??'')!=='SUPER_ADMIN') throw new HttpException(403,'Super Admin required');
        return $this->db->fetchAll("SELECT u.id,u.username,u.display_name,u.branch_id,u.active,u.last_login_at,u.created_at,b.code branch_code,b.name branch_name FROM users u JOIN branches b ON b.id=u.branch_id WHERE u.role='ADMIN' ORDER BY b.code,u.username");
    }
    public function createBranchAdmin(array $x,array $u): array {
        if(($u['role']??'')!=='SUPER_ADMIN') throw new HttpException(403,'Super Admin required');
        Util::requireKeys($x,['username','password']);
        $b=$this->resolveOrCreateBranch($x,$u);
        $branch=(int)$b['id'];
        $username=trim((string)$x['username']); if($username==='') throw new HttpException(400,'Username required');
        if($this->db->fetchOne("SELECT id FROM users WHERE username=?",[$username])) throw new HttpException(409,'Username already exists');
        try{$hash=AuthService::hashPassword((string)$x['password']);}catch(\InvalidArgumentException $e){throw new HttpException(400,$e->getMessage());}
        $display=trim((string)($x['display_name']??''));
        $id=$this->db->insert("INSERT INTO users(username,password_hash,role,branch_id,customer_id,display_name,active,created_at) VALUES(?,?,'ADMIN',?,NULL,?,1,NOW())",[$username,$hash,$branch,$display]);
        $this->audit->add($u['id'],'CREATE','BRANCH_ADMIN',$id,['username'=>$username,'branch_id'=>$branch,'branch_code'=>$b['code']]);
        return ['id'=>$id,'username'=>$username,'role'=>'ADMIN','branch_id'=>$branch,'branch_code'=>$b['code'],'branch_name'=>$b['name'],'status'=>'ACTIVE','branch_created'=>!empty($b['created'])];
    }
    private function resolveOrCreateBranch(array $x,array $u): array {
        $id=(int)($x['branch_id']??0);
        $code=strtoupper(preg_replace('/\s+/','',trim((string)($x['branch_code']??$x['code']??''))));
        $name=trim((string)($x['branch_name']??$x['name']??''));
        if($id>0){
            $b=$this->db->fetchOne("SELECT id,code,name,active FROM branches WHERE id=?",[$id]);
            if(!$b) throw new HttpException(400,'Branch not found');
            if($name!==''){$this->db->execute("UPDATE branches SET name=?,active=1 WHERE id=?",[$name,(int)$b['id']]);$b['name']=$name;$b['active']=1;}
            elseif(!(bool)$b['active']) throw new HttpException(400,'Branch is inactive');
            $b['created']=false;return $b;
        }
        if($code==='') throw new HttpException(400,'Branch code required');
        if(strlen($code)>16) throw new HttpException(400,'Branch code must be 16 characters or fewer');
        if($name==='') $name=$code;
        if(strlen($name)>120) throw new HttpException(400,'Branch name must be 120 characters or fewer');
        $b=$this->db->fetchOne("SELECT id,code,name,active FROM branches WHERE code=?",[$code]);
        if($b){
            $this->db->execute("UPDATE branches SET name=?,active=1 WHERE id=?",[$name,(int)$b['id']]);
            $b['name']=$name;$b['active']=1;$b['created']=false;return $b;
        }
        $newId=$this->db->insert("INSERT INTO branches(code,name,address,active,created_at) VALUES(?,?,?,1,NOW())",[$code,$name,'']);
        $this->audit->add($u['id'],'CREATE','BRANCH',$newId,['code'=>$code,'name'=>$name,'via'=>'BRANCH_ADMIN_CREATION']);
        return ['id'=>$newId,'code'=>$code,'name'=>$name,'active'=>1,'created'=>true];
    }
    public function createCustomerLogin(int $customerId,array $x,array $u): array {Util::requireKeys($x,['password']);$customer=$this->db->fetchOne("SELECT id,cif,branch_id,name,kyc_status FROM customers WHERE id=?",[$customerId]);if(!$customer)throw new HttpException(404,'Customer not found');$existing=(bool)$this->db->fetchOne("SELECT id FROM users WHERE customer_id=? AND role='CUSTOMER' AND active=1 LIMIT 1",[$customerId]);try{CustomerLoginPolicy::assertEligible($customer,$u,$existing);}catch(\InvalidArgumentException $e){throw new HttpException(400,$e->getMessage());}if(!$this->db->fetchOne("SELECT id FROM accounts WHERE customer_id=? AND status='ACTIVE' LIMIT 1",[$customerId]))throw new HttpException(409,'ACTIVE_ACCOUNT_REQUIRED');$cif=strtoupper(trim((string)($customer['cif']??'')));if($cif==='')throw new HttpException(400,'Customer CIF is missing');if($this->db->fetchOne("SELECT id FROM users WHERE username=?",[$cif]))throw new HttpException(409,'A login already exists for this CIF');try{$hash=AuthService::hashPassword((string)$x['password']);}catch(\InvalidArgumentException $e){throw new HttpException(400,$e->getMessage());}$id=$this->db->insert("INSERT INTO users(username,password_hash,role,branch_id,customer_id,display_name,active,created_at) VALUES(?,?,'CUSTOMER',?,?,?,1,NOW())",[$cif,$hash,(int)$customer['branch_id'],$customerId,trim((string)($x['display_name']??$customer['name']))]);$this->rememberIssuedPassword((int)$id,(string)$x['password']);$this->audit->add($u['id'],'CREATE','CUSTOMER_LOGIN',$id,['username'=>$cif,'customer_id'=>$customerId,'cif'=>$cif]);return ['id'=>$id,'username'=>$cif,'cif'=>$cif,'role'=>'CUSTOMER','customer_id'=>$customerId,'branch_id'=>(int)$customer['branch_id'],'status'=>'ACTIVE'];}
    /** Reset an existing customer's login password (branch-scoped). Flags the login so the customer must change it at next sign-in. */
    public function resetCustomerLogin(int $customerId,array $x,array $u): array {
        Util::requireKeys($x,['password']);
        $customer=$this->db->fetchOne("SELECT id,cif,branch_id,name FROM customers WHERE id=?",[$customerId]);
        if(!$customer)throw new HttpException(404,'Customer not found');
        BranchPolicy::assertAccess($u,(int)$customer['branch_id']);
        $login=$this->db->fetchOne("SELECT id,username FROM users WHERE customer_id=? AND role='CUSTOMER' ORDER BY active DESC,id DESC LIMIT 1",[$customerId]);
        if(!$login)throw new HttpException(404,'No customer login exists yet. Create the login first.');
        try{$hash=AuthService::hashPassword((string)$x['password']);}catch(\InvalidArgumentException $e){throw new HttpException(400,$e->getMessage());}
        $this->db->execute("UPDATE users SET password_hash=?,active=1 WHERE id=?",[$hash,(int)$login['id']]);
        $this->rememberIssuedPassword((int)$login['id'],(string)$x['password']);
        try{$this->db->execute("UPDATE users SET must_change_password=1 WHERE id=?",[(int)$login['id']]);}catch(\Throwable){}
        $this->audit->add($u['id'],'RESET','CUSTOMER_LOGIN',(int)$login['id'],['customer_id'=>$customerId,'username'=>$login['username']]);
        return ['id'=>(int)$login['id'],'username'=>$login['username'],'customer_id'=>$customerId,'status'=>'PASSWORD_RESET','must_change_password'=>true];
    }
    public function ensureIssuedPassword(): void {if(!$this->db->fetchOne("SHOW COLUMNS FROM users LIKE 'issued_password'"))$this->db->execute("ALTER TABLE users ADD COLUMN issued_password VARCHAR(160) NULL");}
    public function rememberIssuedPassword(int $id,string $password): void {$this->ensureIssuedPassword();$this->db->execute("UPDATE users SET issued_password=? WHERE id=?",[$password,$id]);}
    public function customers(array $u): array {$sql="SELECT * FROM customers";$p=[];if($u['role']!=='SUPER_ADMIN'){$sql.=' WHERE branch_id=?';$p[]=$u['branch_id'];}return $this->db->fetchAll($sql.' ORDER BY id DESC LIMIT 1000',$p);}
    public function customerDetail(int $id,array $u): array {
        $c=$this->db->fetchOne("SELECT c.*,b.code branch_code,b.name branch_name FROM customers c LEFT JOIN branches b ON b.id=c.branch_id WHERE c.id=?",[$id]);
        if(!$c) throw new HttpException(404,'Customer not found');
        BranchPolicy::assertAccess($u,(int)$c['branch_id']);
        $c['customer_id_display']=preg_replace('/^JLCIF/i','',(string)($c['cif']??''))?:(string)$c['id'];
        $banks=[];
        try{$banks=$this->db->fetchAll("SELECT id,bank_name,bank_cust_id,account_no,ifsc,account_type,virtual_account_number,created_at FROM customer_bank_info WHERE customer_id=? ORDER BY id ASC",[$id]);}catch(\Throwable){
            try{$banks=$this->db->fetchAll("SELECT id,bank_name,bank_cust_id,account_no,ifsc,account_type,created_at FROM customer_bank_info WHERE customer_id=? ORDER BY id ASC",[$id]);}catch(\Throwable){}
        }
        foreach($banks as &$b){
            $stored=(string)($b['account_no']??'');
            $va=$this->withJmaccPrefix((string)($b['virtual_account_number']??''));
            if($va==='') $va=$this->withJmaccPrefix($stored);
            $b['virtual_account_number']=$va;
            if(str_starts_with(strtoupper($stored),'JMACC') && $va!=='') $b['account_no']=preg_replace('/^JMACC/i','',$stored);
        }
        unset($b);
        $accts=$this->db->fetchAll("SELECT id,account_no,account_type,status,balance_paise,branch_id FROM accounts WHERE customer_id=? ORDER BY id DESC LIMIT 50",[$id]);
        foreach($accts as &$a){
            $no=$this->ensureJmaccAccountNo($a);
            $a['account_no']=$no;
            $raw=strtoupper(str_replace([' ','_','-'],'',(string)$a['account_type']));
            if(in_array($raw,['CD','CURRENT','CURRENTDEPOSIT','CURRENTACCOUNT'],true)) $a['account_type']='CURRENT';
            elseif(in_array($raw,['SB','SAVING','SAVINGS','SAVINGACCOUNT','SAVINGSACCOUNT'],true)) $a['account_type']='SAVINGS';
            $a['balance']=Util::rupees($a['balance_paise']??0);
            unset($a['balance_paise'],$a['branch_id']);
        }
        unset($a);
        return ['customer'=>$c,'bank_info'=>$banks,'accounts'=>$accts];
    }
    public function addCustomerBankInfo(int $id,array $x,array $u): array {
        $c=$this->db->fetchOne("SELECT id,branch_id,name FROM customers WHERE id=?",[$id]);
        if(!$c) throw new HttpException(404,'Customer not found');
        BranchPolicy::assertAccess($u,(int)$c['branch_id']);
        Util::requireKeys($x,['bank_name','bank_cust_id','ifsc','account_type','account_no']);
        $bank=trim((string)$x['bank_name']);
        $custId=trim((string)$x['bank_cust_id']);
        $ifsc=strtoupper(preg_replace('/\s+/','',(string)$x['ifsc'])??'');
        $type=strtoupper(trim((string)$x['account_type']));
        if($bank===''||$custId==='') throw new HttpException(400,'Bank name and Bank Cust Id are required');
        if($ifsc==='') throw new HttpException(400,'Bank IFSC Code is required');
        if(!in_array($type,['SAVINGS','CURRENT'],true)) throw new HttpException(400,'Select Account Type');
        $created=$this->customerAccountForType($id,$type);
        if(!$created) throw new HttpException(400,'No '.($type==='CURRENT'?'Current':'Savings').' account has been created for this customer');
        $acc=preg_replace('/\D/','',(string)($x['account_no']??$created['account_no']))??'';
        if($acc==='') $acc=preg_replace('/^JMACC/i','',(string)$created['account_no']);
        if(strlen($acc)<6) throw new HttpException(400,'Bank Account No is required');
        $va=$this->withJmaccPrefix((string)($x['virtual_account_number']??''));
        if($va!=='' && !preg_match('/^JMACC[0-9]{4,20}$/',$va)) throw new HttpException(400,'Virtual Account No must use the JMACC prefix');
        try{
            $rowId=$this->db->insert("INSERT INTO customer_bank_info(customer_id,bank_name,bank_cust_id,account_no,ifsc,account_type,virtual_account_number,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,NOW())",[$id,$bank,$custId,$acc,$ifsc,$type,$va,$u['id']??null]);
        }catch(\Throwable){
            $rowId=$this->db->insert("INSERT INTO customer_bank_info(customer_id,bank_name,bank_cust_id,account_no,ifsc,account_type,created_by,created_at) VALUES(?,?,?,?,?,?,?,NOW())",[$id,$bank,$custId,$acc,$ifsc,$type,$u['id']??null]);
        }
        $this->audit->add($u['id']??null,'CREATE','CUSTOMER_BANK_INFO',$rowId,['customer_id'=>$id,'ifsc'=>$ifsc,'account_no'=>$acc,'virtual_account_number'=>$va,'account_type'=>$type,'cbs_account_id'=>(int)$created['id']]);
        return ['id'=>$rowId,'customer_id'=>$id,'bank_name'=>$bank,'bank_cust_id'=>$custId,'account_no'=>$acc,'virtual_account_number'=>$va,'ifsc'=>$ifsc,'account_type'=>$type];
    }
    /**
     * Membership ID and customer ID are the same record: customers.id is the membership number and
     * customers.member_id is its printed form. A search term is matched against either, plus CIF,
     * name and mobile, so a counter clerk can type whatever the member quotes.
     */
    public function searchMembers(array $q,array $u): array {
        $superAdmin=($u['role']??'')==='SUPER_ADMIN';
        $branch=$superAdmin?(trim((string)($q['branch_id']??''))===''?null:(int)$q['branch_id']):(int)($u['branch_id']??0);
        if(!$superAdmin){
            if($branch<=0) throw new HttpException(403,'Assigned branch required');
            BranchPolicy::assertAccess($u,$branch);
        }
        $where=[];$p=[];
        if($branch!==null&&$branch>0){$where[]='c.branch_id=?';$p[]=$branch;}
        $term=trim((string)($q['q']??''));
        if($term!==''){
            $like='%'.$term.'%';
            $match='c.name LIKE ? OR c.member_id LIKE ? OR c.cif LIKE ? OR c.mobile LIKE ?';
            array_push($p,$like,$like,$like,$like);
            if(ctype_digit($term)){$match.=' OR c.id=?';$p[]=(int)$term;}
            $where[]='('.$match.')';
        }
        foreach(['from_date'=>'>=','to_date'=>'<='] as $key=>$op){
            $d=trim((string)($q[$key]??''));
            if($d==='') continue;
            if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$d)) throw new HttpException(400,'Dates must use the YYYY-MM-DD format');
            // A member whose opening date was never recorded is still a member, so a date range
            // narrows the list without ever hiding one.
            $where[]="(DATE(c.created_at) $op ? OR c.created_at IS NULL)";$p[]=$d;
        }
        $sql="SELECT c.id,c.id customer_id,c.member_id,c.cif,c.name,c.father_name,c.mobile,c.email,c.kyc_status,c.approval_status,c.status,c.branch_id,c.created_at,b.code branch_code,b.name branch_name,"
            ."(SELECT COUNT(*) FROM accounts a WHERE a.customer_id=c.id) account_count FROM customers c LEFT JOIN branches b ON b.id=c.branch_id";
        if($where) $sql.=' WHERE '.implode(' AND ',$where);
        return $this->db->fetchAll($sql.' ORDER BY c.id DESC LIMIT 500',$p);
    }
    public function dashboard(array $u): array {$branch=$u['role']==='SUPER_ADMIN'?null:(int)$u['branch_id'];$suffix=$branch?' WHERE branch_id=?':'';$p=$branch?[$branch]:[];$c=(int)($this->db->fetchOne("SELECT COUNT(*) c FROM customers$suffix",$p)['c']??0);$a=(int)($this->db->fetchOne("SELECT COUNT(*) c FROM accounts$suffix",$p)['c']??0);$d=(int)($this->db->fetchOne("SELECT COALESCE(SUM(balance_paise),0) s FROM accounts".($branch?' WHERE branch_id=? AND status=\'ACTIVE\'':" WHERE status='ACTIVE'"),$p)['s']??0);$l=(int)($this->db->fetchOne("SELECT COALESCE(SUM(outstanding_paise),0) s FROM loans".($branch?' WHERE branch_id=? AND status IN (\'ACTIVE\',\'OVERDUE\')':" WHERE status IN ('ACTIVE','OVERDUE')"),$p)['s']??0);return ['customers'=>$c,'accounts'=>$a,'deposits'=>Util::rupees($d),'loan_outstanding'=>Util::rupees($l),'branch_id'=>$branch];}
    public function tellerOpen(float $opening,array $u): array {$date=Util::date();$e=$this->db->fetchOne("SELECT * FROM teller_tills WHERE user_id=? AND business_date=? AND status='OPEN'",[$u['id'],$date]);if($e)return ['till_id'=>(int)$e['id'],'status'=>'OPEN','idempotent_replay'=>true];$id=$this->db->insert("INSERT INTO teller_tills(branch_id,user_id,business_date,opening_paise,status) VALUES(?,?,?,?,'OPEN')",[$u['branch_id'],$u['id'],$date,Util::paise($opening)]);return ['till_id'=>$id,'status'=>'OPEN'];}
    public function tellerClose(int $id,float $closing,array $u): array {$t=$this->db->fetchOne("SELECT * FROM teller_tills WHERE id=?",[$id]);if(!$t||(int)$t['user_id']!==(int)$u['id']||$t['status']!=='OPEN')throw new HttpException(400,'Open till required');$amt=Util::paise($closing);$this->db->execute("UPDATE teller_tills SET closing_paise=?,status='CLOSED' WHERE id=?",[$amt,$id]);return ['status'=>'CLOSED','closing'=>Util::rupees($amt)];}
    public function receipts(array $u): array {
        $sql="SELECT r.* FROM receipts r";$p=[];
        if($u['role']==='CUSTOMER'){$sql.=' WHERE r.customer_id=?';$p[]=$u['customer_id'];}
        elseif($u['role']!=='SUPER_ADMIN'){$sql.=' JOIN customers c ON c.id=r.customer_id WHERE c.branch_id=?';$p[]=$u['branch_id'];}
        $r=$this->db->fetchAll($sql.' ORDER BY r.id DESC LIMIT 500',$p);foreach($r as &$x)$x['total']=Util::rupees($x['total_paise']);return $r;
    }
    public function receiptPdf(int $id,array $u): string {
        $r=$this->db->fetchOne("SELECT r.*,c.name customer_name,c.branch_id customer_branch_id FROM receipts r LEFT JOIN customers c ON c.id=r.customer_id WHERE r.id=?",[$id]);if(!$r)throw new HttpException(404,'Receipt not found');
        if($u['role']==='CUSTOMER'&&(int)$r['customer_id']!==(int)$u['customer_id'])throw new HttpException(403,'Not your receipt');
        if($u['role']!=='CUSTOMER'&&$u['role']!=='SUPER_ADMIN'&&(int)($r['customer_branch_id']??0)!==(int)$u['branch_id'])throw new HttpException(403,'Cross-branch access denied');
        $lines=[];foreach($r as $k=>$v)$lines[]="$k: $v";return SimplePdf::fromLines($lines,'JAYALAKSHMI CBS RECEIPT');
    }
    public function integrations(): array {return $this->db->fetchAll("SELECT code,display_name,connector_type,mode,status,enabled,notes,updated_at FROM connector_registry ORDER BY id");}
    public function systemSummary(): array {$b=(int)($this->db->fetchOne("SELECT COUNT(*) c FROM branches WHERE active=1")['c']??0);$c=(int)($this->db->fetchOne("SELECT COUNT(*) c FROM customers")['c']??0);$a=(int)($this->db->fetchOne("SELECT COUNT(*) c FROM accounts WHERE status='ACTIVE'")['c']??0);$l=(int)($this->db->fetchOne("SELECT COUNT(*) c FROM loans WHERE status IN ('ACTIVE','OVERDUE')")['c']??0);$dr=(int)($this->db->fetchOne("SELECT COALESCE(SUM(amount_paise),0) s FROM journal_lines WHERE side='DR'")['s']??0);$cr=(int)($this->db->fetchOne("SELECT COALESCE(SUM(amount_paise),0) s FROM journal_lines WHERE side='CR'")['s']??0);return ['branches'=>$b,'customers'=>$c,'active_accounts'=>$a,'active_loans'=>$l,'ledger_dr'=>Util::rupees($dr),'ledger_cr'=>Util::rupees($cr),'ledger_balanced'=>$dr===$cr];}
    public function minBalance(string $period,array $u): array {$rules=$this->db->fetchAll("SELECT * FROM charge_rules WHERE active=1");$posted=[];$skipped=[];foreach($rules as $rule){$sql="SELECT * FROM accounts WHERE account_type=? AND status='ACTIVE'";$p=[$rule['account_type']];if($u['role']!=='SUPER_ADMIN'){$sql.=' AND branch_id=?';$p[]=$u['branch_id'];}$accounts=$this->db->fetchAll($sql,$p);foreach($accounts as $a){if((int)$a['balance_paise']>=(int)$rule['minimum_balance_paise'])continue;$e=$this->db->fetchOne("SELECT id FROM charge_postings WHERE account_id=? AND charge_rule_id=? AND period_key=?",[$a['id'],$rule['id'],$period]);if($e)continue;$tax=(int)round((int)$rule['charge_paise']*(int)$rule['gst_bps']/10000);$total=(int)$rule['charge_paise']+$tax;if((int)$a['balance_paise']<$total){$skipped[]=['account'=>$a['account_no'],'reason'=>'INSUFFICIENT'];continue;}$this->db->transaction(function()use($a,$rule,$period,$tax,$total,&$posted){$this->db->execute("UPDATE accounts SET balance_paise=balance_paise-? WHERE id=?",[$total,$a['id']]);$tx=Util::ref('CHG');$this->ledger->post('Minimum balance charge',[['gl_code'=>'GL2000','side'=>'DR','amount_paise'=>$total,'account_id'=>(int)$a['id']],['gl_code'=>'GL4000','side'=>'CR','amount_paise'=>(int)$rule['charge_paise']],['gl_code'=>'GL2100','side'=>'CR','amount_paise'=>$tax]],$tx,(int)$a['branch_id'],'CHARGES','MINBAL:'.$period.':'.$a['id']);$this->db->execute("INSERT INTO charge_postings(account_id,charge_rule_id,period_key,total_paise,created_at) VALUES(?,?,?,?,NOW())",[$a['id'],$rule['id'],$period,$total]);$this->receipts->create((int)$a['customer_id'],'MINIMUM_BALANCE_CHARGE',0,$tx,'AUTO',(int)$rule['charge_paise'],$tax);$posted[]=$a['account_no'];});}}return ['posted'=>$posted,'skipped'=>$skipped];}
    public function changePassword(string $current,string $new,array $u): array {$row=$this->db->fetchOne("SELECT password_hash FROM users WHERE id=?",[$u['id']]);if(!$row||!password_verify($current,$row['password_hash']))throw new HttpException(400,'Current password invalid');$hash=AuthService::hashPassword($new);$this->db->execute("UPDATE users SET password_hash=? WHERE id=?",[$hash,$u['id']]);$this->db->execute("UPDATE api_tokens SET revoked_at=NOW() WHERE user_id=? AND revoked_at IS NULL",[$u['id']]);return ['status'=>'CHANGED','tokens_revoked'=>true];}
    public function auditLog(array $u): array {$sql="SELECT a.* FROM audit_events a";$p=[];if($u['role']!=='SUPER_ADMIN'&&$u['branch_id']){$sql.=" LEFT JOIN users au ON au.id=a.actor_user_id WHERE au.branch_id=? OR a.actor_user_id IS NULL";$p[]=$u['branch_id'];}return $this->db->fetchAll($sql.' ORDER BY a.id DESC LIMIT 500',$p);}
    private function withJmaccPrefix(string $raw): string {
        $s=strtoupper(preg_replace('/\s+/','',trim($raw))??'');
        if($s===''||str_starts_with($s,'TMP-')) return '';
        if(str_starts_with($s,'JMACC')) $s='JMACC'.preg_replace('/\D/','',substr($s,5));
        else $s='JMACC'.preg_replace('/\D/','',$s);
        return $s;
    }
    private function bankTypeAliases(string $type): array {
        return $type==='CURRENT'?['CURRENT','CD','CURRENT DEPOSIT','CURRENT_ACCOUNT']:['SAVINGS','SAVING','SB'];
    }
    private function customerAccountForType(int $customerId,string $type): ?array {
        $types=$this->bankTypeAliases($type);
        $marks=implode(',',array_fill(0,count($types),'?'));
        $row=$this->db->fetchOne("SELECT id,account_no,account_type,status,branch_id FROM accounts WHERE customer_id=? AND UPPER(account_type) IN ($marks) AND COALESCE(status,'ACTIVE')<>'CLOSED' AND account_no NOT LIKE 'TMP-%' ORDER BY id DESC LIMIT 1",array_merge([$customerId],$types));
        return $row?:null;
    }
    private function ensureJmaccAccountNo(array $a): string {
        $acc=$this->withJmaccPrefix((string)($a['account_no']??''));
        if($acc==='' || !preg_match('/^JMACC[0-9]{4,20}$/',$acc)) return (string)($a['account_no']??'');
        if($acc!==(string)$a['account_no'] && isset($a['id'])){
            try{
                $dup=$this->db->fetchOne("SELECT id FROM accounts WHERE account_no=? AND id<>? LIMIT 1",[$acc,(int)$a['id']]);
                if(!$dup) $this->db->execute("UPDATE accounts SET account_no=? WHERE id=?",[$acc,(int)$a['id']]);
            }catch(\Throwable){}
        }
        return $acc;
    }
}
