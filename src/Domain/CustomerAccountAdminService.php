<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\AuthService;
use Jayalakshmi\Core\Database;
use Jayalakshmi\Core\Env;
use Jayalakshmi\Core\HttpException;
use Jayalakshmi\Core\MfaService;
use Jayalakshmi\Core\SimplePdf;
final class CustomerAccountAdminService {
    private AuditService $audit;
    public function __construct(private Database $db){$this->audit=new AuditService($db);}

    public function ensureSchema(): void {
        $pdo=$this->db->pdo();
        foreach([
            'status'=>"ALTER TABLE customers ADD COLUMN status VARCHAR(24) NOT NULL DEFAULT 'ACTIVE'",
            'kyc_verified_by'=>"ALTER TABLE customers ADD COLUMN kyc_verified_by INTEGER NULL",
            'kyc_verified_at'=>"ALTER TABLE customers ADD COLUMN kyc_verified_at DATETIME NULL",
            'kyc_branch_remarks'=>"ALTER TABLE customers ADD COLUMN kyc_branch_remarks VARCHAR(255) NULL",
            'kyc_approved_by'=>"ALTER TABLE customers ADD COLUMN kyc_approved_by INTEGER NULL",
            'identity_doc_ref'=>"ALTER TABLE customers ADD COLUMN identity_doc_ref VARCHAR(64) NULL",
            'address_doc_ref'=>"ALTER TABLE customers ADD COLUMN address_doc_ref VARCHAR(64) NULL",
            'approval_status'=>"ALTER TABLE customers ADD COLUMN approval_status VARCHAR(20) NOT NULL DEFAULT 'APPROVED'",
            'approval_note'=>"ALTER TABLE customers ADD COLUMN approval_note VARCHAR(255) NULL",
            'approved_at'=>"ALTER TABLE customers ADD COLUMN approved_at DATETIME NULL",
            'email'=>"ALTER TABLE customers ADD COLUMN email VARCHAR(120) NULL",
            'dob'=>"ALTER TABLE customers ADD COLUMN dob DATE NULL",
            'customer_type'=>"ALTER TABLE customers ADD COLUMN customer_type VARCHAR(24) NULL",
            'father_name'=>"ALTER TABLE customers ADD COLUMN father_name VARCHAR(120) NULL",
        ] as $col=>$ddl){
            if(!$this->db->fetchOne("SHOW COLUMNS FROM customers LIKE ".$pdo->quote($col))) $pdo->exec($ddl);
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS deposit_schemes (
            code VARCHAR(32) NOT NULL,
            name VARCHAR(120) NOT NULL,
            sort_order INTEGER NOT NULL DEFAULT 0,
            active TINYINT NOT NULL DEFAULT 1,
            PRIMARY KEY (code)
        )");
        $pdo->exec("INSERT IGNORE INTO deposit_schemes(code,name,sort_order,active) VALUES
            ('RD','Recurring Deposit',1,1),
            ('TD','Term Deposit',2,1),
            ('DDS','Daily Deposite Scheme',3,1),
            ('MIS','Monthly Income Scheme',4,1),
            ('PP','Pension Plan',5,1),
            ('BOND','Bond',6,1),
            ('SAVING','Saving',7,1),
            ('FD','Fix Deposit',8,1),
            ('CD','Current Deposit',9,1)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS deposit_plans (
            id INTEGER NOT NULL AUTO_INCREMENT,
            scheme_code VARCHAR(24) NOT NULL,
            plan_code VARCHAR(32) NOT NULL,
            name VARCHAR(120) NOT NULL,
            active TINYINT NOT NULL DEFAULT 1,
            PRIMARY KEY (id),
            UNIQUE KEY uk_deposit_plan (scheme_code, plan_code)
        )");
        if(!$this->db->fetchOne("SHOW COLUMNS FROM deposit_plans LIKE ".$pdo->quote('sort_order'))) $pdo->exec("ALTER TABLE deposit_plans ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0");
        try{$pdo->exec("UPDATE deposit_plans SET active=0 WHERE scheme_code IN ('SAVINGS','CURRENT') OR plan_code LIKE '%-REG' OR (scheme_code='CD' AND plan_code='Current Deposit')");}catch(\Throwable){}
        $pdo->exec("INSERT IGNORE INTO deposit_plans(scheme_code,plan_code,name,active,sort_order) VALUES
            ('RD','RD_06_Months','RD_06_Months',1,1),
            ('RD','RD_12_Months','RD_12_Months',1,2),
            ('RD','RD_24_Months','RD_24_Months',1,3),
            ('RD','RD_36_Months','RD_36_Months',1,4),
            ('RD','RD_120_Months','RD_120_Months',1,5),
            ('TD','TD_06_Months','TD_06_Months',1,1),
            ('TD','TD_12_Months','TD_12_Months',1,2),
            ('TD','TD_24_Months','TD_24_Months',1,3),
            ('TD','TD_36_Months','TD_36_Months',1,4),
            ('TD','TD_120_Months','TD_120_Months',1,5),
            ('DDS','DD_06_Months','DD_06_Months',1,1),
            ('DDS','DD_12_Months','DD_12_Months',1,2),
            ('DDS','DD_24_Months','DD_24_Months',1,3),
            ('DDS','DD_36_Months','DD_36_Months',1,4),
            ('DDS','DD_60_Months','DD_60_Months',1,5),
            ('MIS','MIS_06_Months','MIS_06_Months',1,1),
            ('MIS','MIS_12_Months','MIS_12_Months',1,2),
            ('MIS','MIS_24_Months','MIS_24_Months',1,3),
            ('MIS','MIS_36_Months','MIS_36_Months',1,4),
            ('MIS','MIS_60_Months','MIS_60_Months',1,5),
            ('PP','Pension Plan','Pension Plan',1,1),
            ('BOND','Bond','Bond',1,1),
            ('SAVING','Saving','Saving',1,1),
            ('FD','FD_06_Months','FD_06_Months',1,1),
            ('FD','FD_12_Months','FD_12_Months',1,2),
            ('FD','FD_36_Months','FD_36_Months',1,3),
            ('FD','FD_120_Months','FD_120_Months',1,4),
            ('FD','FD 1 year Bond','FD 1 year Bond',1,5),
            ('FD','FD_24_Months','FD_24_Months',1,6),
            ('CD','Current Account','Current Account',1,1)");
        $pdo->exec("UPDATE deposit_plans SET sort_order=CASE plan_code
            WHEN 'FD_06_Months' THEN 1 WHEN 'FD_12_Months' THEN 2 WHEN 'FD_36_Months' THEN 3 WHEN 'FD_120_Months' THEN 4 WHEN 'FD 1 year Bond' THEN 5 WHEN 'FD_24_Months' THEN 6
            ELSE sort_order END WHERE scheme_code='FD'");
        $pdo->exec("UPDATE deposit_plans SET active=1,sort_order=1 WHERE scheme_code='CD' AND plan_code='Current Account'");
        $sorts=[
            'RD'=>['RD_06_Months'=>1,'RD_12_Months'=>2,'RD_24_Months'=>3,'RD_36_Months'=>4,'RD_120_Months'=>5],
            'TD'=>['TD_06_Months'=>1,'TD_12_Months'=>2,'TD_24_Months'=>3,'TD_36_Months'=>4,'TD_120_Months'=>5],
            'DDS'=>['DD_06_Months'=>1,'DD_12_Months'=>2,'DD_24_Months'=>3,'DD_36_Months'=>4,'DD_60_Months'=>5],
            'MIS'=>['MIS_06_Months'=>1,'MIS_12_Months'=>2,'MIS_24_Months'=>3,'MIS_36_Months'=>4,'MIS_60_Months'=>5],
            'PP'=>['Pension Plan'=>1],
            'BOND'=>['Bond'=>1],
            'SAVING'=>['Saving'=>1],
            'FD'=>['FD_06_Months'=>1,'FD_12_Months'=>2,'FD_36_Months'=>3,'FD_120_Months'=>4,'FD 1 year Bond'=>5,'FD_24_Months'=>6],
            'CD'=>['Current Account'=>1],
        ];
        $upd=$pdo->prepare("UPDATE deposit_plans SET active=1,name=?,sort_order=? WHERE scheme_code=? AND plan_code=?");
        foreach($sorts as $scheme=>$plans){
            foreach($plans as $code=>$ord) $upd->execute([$code,$ord,$scheme,$code]);
        }
        try{
            $col=$this->db->fetchOne("SHOW COLUMNS FROM account_opening_requests LIKE 'mandate_operation'");
            if($col && stripos((string)($col['Type']??''),'varchar(24)')!==false) $pdo->exec("ALTER TABLE account_opening_requests MODIFY COLUMN mandate_operation VARCHAR(32) NULL");
        }catch(\Throwable){}
        $pdo->exec("CREATE TABLE IF NOT EXISTS account_opening_requests (
            id INTEGER NOT NULL AUTO_INCREMENT,
            request_ref VARCHAR(64) NOT NULL,
            customer_id INTEGER NOT NULL,
            branch_id INTEGER NOT NULL,
            account_type VARCHAR(24) NOT NULL,
            product_code VARCHAR(32) NOT NULL DEFAULT '',
            minimum_balance_paise BIGINT NOT NULL DEFAULT 0,
            status VARCHAR(24) NOT NULL DEFAULT 'PENDING_APPROVAL',
            created_by INTEGER NOT NULL,
            decided_by INTEGER NULL,
            decision_note VARCHAR(255) NULL,
            account_id INTEGER NULL,
            created_at DATETIME,
            decided_at DATETIME,
            PRIMARY KEY (id),
            UNIQUE KEY uk_account_opening_ref (request_ref)
        )");
        foreach([
            'opening_date'=>"ALTER TABLE account_opening_requests ADD COLUMN opening_date DATE NULL",
            'plan_code'=>"ALTER TABLE account_opening_requests ADD COLUMN plan_code VARCHAR(32) NULL",
            'account_holder'=>"ALTER TABLE account_opening_requests ADD COLUMN account_holder VARCHAR(16) NULL",
            'mandate_operation'=>"ALTER TABLE account_opening_requests ADD COLUMN mandate_operation VARCHAR(32) NULL",
            'payment_type'=>"ALTER TABLE account_opening_requests ADD COLUMN payment_type VARCHAR(24) NULL",
            'advisor_code'=>"ALTER TABLE account_opening_requests ADD COLUMN advisor_code VARCHAR(64) NULL",
            'company_name'=>"ALTER TABLE account_opening_requests ADD COLUMN company_name VARCHAR(120) NULL",
        ] as $col=>$ddl){
            if(!$this->db->fetchOne("SHOW COLUMNS FROM account_opening_requests LIKE ".$pdo->quote($col))) $pdo->exec($ddl);
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS virtual_account_mappings (
            id INTEGER NOT NULL AUTO_INCREMENT,
            customer_id INTEGER NOT NULL,
            account_id INTEGER NOT NULL,
            branch_id INTEGER NOT NULL,
            bank_id INTEGER NOT NULL DEFAULT 0,
            bank_code VARCHAR(48) NOT NULL DEFAULT '',
            master_account_id INTEGER NULL,
            request_reference VARCHAR(100) NOT NULL,
            bank_reference VARCHAR(150) NULL,
            virtual_account_number VARCHAR(100) NULL,
            ifsc VARCHAR(20) NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'ALLOCATION_PENDING',
            requested_by INTEGER NOT NULL,
            approved_by INTEGER NULL,
            created_at DATETIME,
            updated_at DATETIME,
            PRIMARY KEY (id),
            UNIQUE KEY uq_va_request (request_reference)
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS customer_bank_info (
            id INTEGER NOT NULL AUTO_INCREMENT,
            customer_id INTEGER NOT NULL,
            bank_name VARCHAR(120) NOT NULL,
            account_no VARCHAR(64) NOT NULL,
            ifsc VARCHAR(32) NOT NULL,
            bank_cust_id VARCHAR(64) NULL,
            account_type VARCHAR(24) NULL,
            virtual_account_number VARCHAR(64) NULL,
            account_holder_name VARCHAR(120) NULL,
            bank_branch VARCHAR(120) NULL,
            created_by INTEGER NULL,
            created_at DATETIME,
            PRIMARY KEY (id),
            KEY ix_customer_bank_info_customer (customer_id)
        )");
        foreach([
            'bank_cust_id'=>"ALTER TABLE customer_bank_info ADD COLUMN bank_cust_id VARCHAR(64) NULL",
            'account_type'=>"ALTER TABLE customer_bank_info ADD COLUMN account_type VARCHAR(24) NULL",
            'virtual_account_number'=>"ALTER TABLE customer_bank_info ADD COLUMN virtual_account_number VARCHAR(64) NULL",
        ] as $col=>$ddl){
            if(!$this->db->fetchOne("SHOW COLUMNS FROM customer_bank_info LIKE ".$pdo->quote($col))) $pdo->exec($ddl);
        }
        try{
            $ifscCol=$this->db->fetchOne("SHOW COLUMNS FROM customer_bank_info LIKE ".$pdo->quote('ifsc'));
            $ifscType=strtolower((string)($ifscCol['Type']??''));
            if(preg_match('/varchar\((\d+)\)/',$ifscType,$m) && (int)$m[1]<32) $pdo->exec("ALTER TABLE customer_bank_info MODIFY COLUMN ifsc VARCHAR(32) NOT NULL");
        }catch(\Throwable){}
    }

    public static function kycFinal(?array $c): bool {
        return in_array(strtoupper((string)($c['kyc_status']??'')),['APPROVED','VERIFIED'],true);
    }

    public function customerQueue(array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN','KYC_CHECKER','CHECKER']);
        $rows=$this->db->fetchAll("SELECT c.id,c.cif,c.name,c.branch_id,c.kyc_status,c.status,c.approval_status,c.mobile,c.created_at,
            b.name AS branch_name,b.code AS branch_code,
            (SELECT a.account_no FROM accounts a WHERE a.customer_id=c.id ORDER BY a.id DESC LIMIT 1) account_no
            FROM customers c JOIN branches b ON b.id=c.branch_id
            WHERE COALESCE(c.status,'ACTIVE') IN ('PENDING_KYC','PENDING_APPROVAL')
               OR COALESCE(c.approval_status,'APPROVED')='PENDING'
               OR COALESCE(c.kyc_status,'PENDING') IN ('PENDING','BRANCH_VERIFIED','RETURNED','CORRECTION_REQUIRED')
            ORDER BY c.id DESC LIMIT 500");
        return ['data'=>$rows];
    }

    public function decideCustomer(int $id,string $decision,string $note,array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN','KYC_CHECKER','CHECKER']);
        $c=$this->customer($id);
        $decision=strtoupper(trim($decision));
        if(in_array($decision,['APPROVE','APPROVED'],true)) $decision='APPROVED';
        if(in_array($decision,['REJECT','REJECTED'],true)) $decision='REJECTED';
        if(!in_array($decision,['APPROVED','REJECTED'],true)) throw new HttpException(400,'Decision must be APPROVE or REJECT');
        if($decision==='REJECTED' && trim($note)==='') throw new HttpException(400,'Remarks are mandatory for reject');
        $this->db->execute("UPDATE customers SET approval_status=?,status=?,approval_note=?,approved_at=NOW() WHERE id=?",[$decision,$decision==='APPROVED'?'PENDING_APPROVAL':'REJECTED',trim($note),$id]);
        $this->audit($u,'CUSTOMER_'.$decision,'CUSTOMER',$id,$c,['previous_status'=>$c['status']??null,'new_status'=>$decision,'reason'=>$note]);
        return ['id'=>$id,'status'=>$decision];
    }

    public function kycQueue(array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN','KYC_CHECKER','CHECKER']);
        return ['data'=>$this->db->fetchAll("SELECT c.id,c.cif,c.name,c.mobile,c.pan,c.aadhaar_masked,c.address,c.kyc_status,c.status,c.kyc_verified_by,c.kyc_verified_at,c.kyc_branch_remarks,c.identity_doc_ref,c.address_doc_ref,c.created_at,
            b.name AS branch_name,b.code AS branch_code,vu.display_name branch_verified_by_name
            FROM customers c JOIN branches b ON b.id=c.branch_id
            LEFT JOIN users vu ON vu.id=c.kyc_verified_by
            WHERE COALESCE(c.kyc_status,'PENDING') IN ('PENDING','BRANCH_VERIFIED','RETURNED','CORRECTION_REQUIRED','REJECTED')
            ORDER BY c.id DESC LIMIT 500")];
    }

    public function kycDetail(int $id,array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN','KYC_CHECKER','CHECKER']);
        $rows=$this->kycQueue($u)['data'];
        foreach($rows as $r) if((int)$r['id']===$id){
            $r['documents']=$this->db->fetchAll("SELECT document_ref,document_type,file_name,status,created_at FROM document_records WHERE owner_type='CUSTOMER' AND owner_id=? ORDER BY id DESC LIMIT 20",[(string)$id]);
            $r['pan_masked']=$this->maskPan((string)($r['pan']??''));
            return $r;
        }
        $c=$this->customer($id);
        $c['branch_name']=$this->db->fetchOne("SELECT name FROM branches WHERE id=?",[(int)$c['branch_id']])['name']??'';
        $c['documents']=$this->db->fetchAll("SELECT document_ref,document_type,file_name,status,created_at FROM document_records WHERE owner_type='CUSTOMER' AND owner_id=? ORDER BY id DESC LIMIT 20",[(string)$id]);
        $c['pan_masked']=$this->maskPan((string)($c['pan']??''));
        return $c;
    }

    public function decideKyc(int $id,string $decision,string $note,array $u,array $x=[]): array {
        $this->assertRoles($u,['SUPER_ADMIN','KYC_CHECKER','CHECKER']);
        $this->requireStepUpMfa($u,$x);
        $c=$this->customer($id);
        $decision=strtoupper(trim($decision));
        if(in_array($decision,['APPROVE','APPROVED'],true)) $decision='APPROVE';
        if(in_array($decision,['REJECT','REJECTED'],true)) $decision='REJECT';
        if(in_array($decision,['RETURN','RETURNED','RETURN_FOR_CORRECTION'],true)) $decision='RETURN';
        if(!in_array($decision,['APPROVE','REJECT','RETURN'],true)) throw new HttpException(400,'Decision must be APPROVE, REJECT or RETURN');
        if($decision!=='APPROVE' && trim($note)==='') throw new HttpException(400,'Remarks are mandatory for reject or return');
        if($decision==='APPROVE'){
            if(strtoupper((string)$c['kyc_status'])!=='BRANCH_VERIFIED') throw new HttpException(409,'Customer is not ready for final KYC approval');
            if((int)($c['kyc_verified_by']??0)===(int)$u['id']) throw new HttpException(409,'Maker cannot approve the same KYC request');
            $this->db->execute("UPDATE customers SET kyc_status='APPROVED',status='ACTIVE',approval_status='APPROVED',kyc_approved_by=?,approved_at=NOW() WHERE id=?",[$u['id'],$id]);
            $this->audit($u,'KYC_APPROVED','CUSTOMER',$id,$c,['previous_status'=>$c['kyc_status'],'new_status'=>'APPROVED','reason'=>$note]);
            (new SmsAlertService($this->db))->queue($id,'KYC_APPROVED:'.$id,'KYC',['ref'=>(string)($c['cif']??$id),'status'=>'Active']);
            return ['customer_id'=>$id,'kyc_status'=>'APPROVED'];
        }
        $next=$decision==='REJECT'?'REJECTED':'CORRECTION_REQUIRED';
        $this->db->execute("UPDATE customers SET kyc_status=?,status='PENDING_KYC',approval_note=? WHERE id=?",[$next,trim($note),$id]);
        $this->audit($u,$decision==='REJECT'?'KYC_REJECTED':'KYC_RETURNED','CUSTOMER',$id,$c,['previous_status'=>$c['kyc_status'],'new_status'=>$next,'reason'=>$note]);
        (new SmsAlertService($this->db))->queue($id,'KYC_ACTION:'.$id.':'.$next,'KYC_ACTION_REQUIRED',['ref'=>(string)($c['cif']??$id)]);
        return ['customer_id'=>$id,'kyc_status'=>$next];
    }

    public function accountQueue(array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN','CHECKER']);
        $pending=$this->db->fetchAll("SELECT r.id,r.request_ref,r.account_type,r.product_code,r.minimum_balance_paise,r.status,r.created_at,r.created_by,
            c.id customer_id,c.cif,c.name customer_name,c.kyc_status,b.name branch_name,b.code branch_code,u.username requested_by_name
            FROM account_opening_requests r
            JOIN customers c ON c.id=r.customer_id
            JOIN branches b ON b.id=r.branch_id
            LEFT JOIN users u ON u.id=r.created_by
            WHERE r.status='PENDING_APPROVAL' AND UPPER(COALESCE(c.kyc_status,'')) IN ('APPROVED','VERIFIED')
            AND NOT EXISTS (
                SELECT 1 FROM account_parties p
                LEFT JOIN customers jc ON jc.id=p.linked_customer_id
                WHERE p.request_id=r.id
                  AND p.party_role IN ('JOINT_HOLDER','DIRECTOR','AUTHORIZED_SIGNATORY','PARTNER','PROPRIETOR')
                  AND (
                    UPPER(COALESCE(p.kyc_status,'')) NOT IN ('APPROVED','VERIFIED')
                    OR (p.linked_customer_id IS NOT NULL AND UPPER(COALESCE(jc.kyc_status,'')) NOT IN ('APPROVED','VERIFIED'))
                  )
            )
            ORDER BY r.id DESC LIMIT 500");
        foreach($pending as &$r)$r['minimum_balance']=Util::rupees($r['minimum_balance_paise']);
        return ['data'=>$pending];
    }

    public function decideAccountRequest(int $id,string $decision,string $note,array $u,array $x=[]): array {
        $this->assertRoles($u,['SUPER_ADMIN','CHECKER']);
        $this->requireStepUpMfa($u,$x);
        $decision=strtoupper(trim($decision));
        if(in_array($decision,['APPROVE','APPROVED'],true)) $decision='APPROVE';
        if(in_array($decision,['REJECT','REJECTED'],true)) $decision='REJECT';
        if(in_array($decision,['RETURN','RETURNED'],true)) $decision='RETURN';
        if(!in_array($decision,['APPROVE','REJECT','RETURN'],true)) throw new HttpException(400,'Decision must be APPROVE, REJECT or RETURN');
        if($decision!=='APPROVE' && trim($note)==='') throw new HttpException(400,'Remarks are mandatory for reject or return');
        $out=$this->db->transaction(function()use($id,$decision,$note,$u,$x){
            $req=$this->db->fetchOne("SELECT * FROM account_opening_requests WHERE id=? FOR UPDATE",[$id]);
            if(!$req) throw new HttpException(404,'Account request not found');
            if($req['status']!=='PENDING_APPROVAL') throw new HttpException(409,'INVALID_REQUEST_STATUS');
            if((int)$req['created_by']===(int)$u['id']) throw new HttpException(409,'MAKER_CHECKER_VIOLATION');
            $c=$this->customer((int)$req['customer_id']);
            if(!self::kycFinal($c)) throw new HttpException(409,'KYC_NOT_APPROVED');
            if($decision!=='APPROVE'){
                $st=$decision==='REJECT'?'REJECTED':'RETURNED';
                $this->db->execute("UPDATE account_opening_requests SET status=?,decided_by=?,decision_note=?,decided_at=NOW() WHERE id=?",[$st,$u['id'],trim($note),$id]);
                $this->audit($u,'ACCOUNT_REQUEST_'.$st,'ACCOUNT_REQUEST',$id,$c,['request_ref'=>$req['request_ref'],'reason'=>$note]);
                return ['id'=>$id,'status'=>$st];
            }
            $this->assertAllAccountPartiesApproved($id);
            $accountTitle=$this->buildAccountTitle($id,$req);
            $openingPaise=(int)$req['minimum_balance_paise'];
            $tmp='TMP-'.strtoupper(substr(bin2hex(random_bytes(10)),0,20));
            $mandate=$req['mandate_operation']??null;
            $entityType=$req['entity_type']??null;
            try{
                $accountId=$this->db->insert(
                    "INSERT INTO accounts(account_no,customer_id,branch_id,account_type,account_title,mandate_operation,entity_type,balance_paise,minimum_balance_paise,status,created_at) VALUES(?,?,?,?,?,?,?,?,?,'ACTIVE',NOW())",
                    [$tmp,(int)$c['id'],(int)$req['branch_id'],$req['account_type'],$accountTitle,$mandate,$entityType,0,$openingPaise]
                );
            }catch(\Throwable){
                $accountId=$this->db->insert("INSERT INTO accounts(account_no,customer_id,branch_id,account_type,balance_paise,minimum_balance_paise,status,created_at) VALUES(?,?,?,?,?,?,'ACTIVE',NOW())",[$tmp,(int)$c['id'],(int)$req['branch_id'],$req['account_type'],0,$openingPaise]);
                try{$this->db->execute("UPDATE accounts SET account_title=?,mandate_operation=?,entity_type=? WHERE id=?",[$accountTitle,$mandate,$entityType,$accountId]);}catch(\Throwable){}
            }
            $no=self::normalizeJmacc((string)($x['account_no']??''),(int)$req['branch_id'],$accountId);
            $dup=$this->db->fetchOne("SELECT id FROM accounts WHERE account_no=? AND id<>? LIMIT 1",[$no,$accountId]);
            if($dup) throw new HttpException(409,'ACCOUNT_NUMBER_EXISTS');
            $this->db->execute("UPDATE accounts SET account_no=? WHERE id=?",[$no,$accountId]);
            try{$this->db->execute("UPDATE accounts SET approval_status='APPROVED',approved_at=NOW() WHERE id=?",[$accountId]);}catch(\Throwable){}
            // ZJMACS: when the account number is in the ZJMACS + 10-digit format, register it as the
            // account's virtual account (RESERVED). A real bank CMS confirmation moves it to ACTIVE/payable.
            $vaNumber='NOT ALLOCATED'; $vaState=null;
            if(preg_match('/^ZJMACS([0-9]{10})$/',$no,$vm)){
                try{
                    $this->db->execute(
                        "INSERT INTO zjmacs_virtual_accounts (va_number,va_suffix,customer_id,cbs_account_id,branch_id,state,requested_by) VALUES (?,?,?,?,?,'RESERVED',?)",
                        [$no,$vm[1],str_pad((string)(int)$c['id'],9,'0',STR_PAD_LEFT),$no,(string)(int)$req['branch_id'],(string)$u['id']]
                    );
                    $vaNumber=$no; $vaState='RESERVED';
                    $this->audit($u,'VA_RESERVED','ACCOUNT',$accountId,$c,['va_number'=>$no]);
                }catch(\Throwable $e){ error_log('ZJMACS VA auto-reserve skipped: '.$e->getMessage()); }
            }
            try{$this->db->execute("UPDATE account_opening_requests SET account_title=? WHERE id=?",[$accountTitle,$id]);}catch(\Throwable){}
            try{$this->db->execute("UPDATE account_parties SET account_id=? WHERE request_id=?",[$accountId,$id]);}catch(\Throwable){}
            if($openingPaise>0){
                $ref=Util::ref('OPENDEP');
                (new LedgerService($this->db))->post('Account opening deposit',[['gl_code'=>'GL1000','side'=>'DR','amount_paise'=>$openingPaise],['gl_code'=>'GL2000','side'=>'CR','amount_paise'=>$openingPaise,'account_id'=>$accountId]],$ref,(int)$req['branch_id'],'CASH','OPENDEP:'.$ref);
                $this->db->execute("UPDATE accounts SET balance_paise=? WHERE id=?",[$openingPaise,$accountId]);
                (new ReceiptService($this->db))->create((int)$c['id'],'CASH_DEPOSIT',$openingPaise,$ref,'BRANCH');
                $this->audit($u,'POST','OPENING_DEPOSIT',$accountId,$c,['reference'=>$ref,'amount_paise'=>$openingPaise]);
            }
            $this->db->execute("UPDATE account_opening_requests SET status='APPROVED',decided_by=?,decision_note=?,decided_at=NOW(),account_id=? WHERE id=?",[$u['id'],trim($note),$accountId,$id]);
            $this->audit($u,'ACCOUNT_APPROVED','ACCOUNT',$accountId,$c,['request_id'=>$id,'account_no'=>$no,'account_title'=>$accountTitle,'previous_status'=>'PENDING_APPROVAL','new_status'=>'APPROVED']);
            (new SmsAlertService($this->db))->forAccount($accountId,'ACCOUNT_APPROVED:'.$accountId,'ACCOUNT',['ref'=>$req['request_ref']]);
            return ['id'=>$id,'status'=>'APPROVED','account_no'=>$no,'account_id'=>$accountId,'account_title'=>$accountTitle,'virtual_account'=>$vaNumber,'virtual_account_state'=>$vaState];
        });
        if(($out['status']??'')==='APPROVED'&&!empty($out['account_id'])){try{$a=$this->db->fetchOne('SELECT account_type FROM accounts WHERE id=?',[(int)$out['account_id']]);$t=strtoupper((string)($a['account_type']??''));$kind=in_array($t,['SAVING','SAVINGS'],true)?'SAVINGS':(in_array($t,['CURRENT','CD'],true)?'CURRENT':null);if($kind)(new QrService($this->db))->autoProvision($kind,(int)$out['account_id']);}catch(\Throwable){}}
        return $out;
    }

    /** Account approval never changes KYC. Every joint holder, director, signatory, partner and proprietor must already be approved. */
    private function assertAllAccountPartiesApproved(int $requestId): void {
        try{
            $n=$this->db->fetchOne("SELECT COUNT(*) n FROM account_parties WHERE request_id=?",[$requestId]);
            if((int)($n['n']??0)===0) return;
            $pending=$this->db->fetchOne(
                "SELECT COUNT(*) n FROM account_parties p
                 LEFT JOIN customers c ON c.id=p.linked_customer_id
                 WHERE p.request_id=?
                   AND p.party_role IN ('JOINT_HOLDER','DIRECTOR','AUTHORIZED_SIGNATORY','PARTNER','PROPRIETOR')
                   AND (
                     UPPER(COALESCE(p.kyc_status,'')) NOT IN ('APPROVED','VERIFIED')
                     OR (p.linked_customer_id IS NOT NULL AND UPPER(COALESCE(c.kyc_status,'')) NOT IN ('APPROVED','VERIFIED'))
                   )",
                [$requestId]
            );
            if((int)($pending['n']??0)>0) throw new HttpException(409,'ALL_JOINT_HOLDER_DIRECTOR_KYC_NOT_APPROVED');
        }catch(HttpException $e){throw $e;}
        catch(\Throwable){}
    }

    private function buildAccountTitle(int $requestId,array $req): string {
        $scheme=strtoupper((string)($req['account_type']??''));
        $company=trim((string)($req['company_name']??$req['account_title']??''));
        if(in_array($scheme,['CD','CURRENT'],true) && $company!==''){
            return strtoupper($company);
        }
        try{
            $holders=$this->db->fetchAll(
                "SELECT full_name FROM account_parties WHERE request_id=? AND party_role IN ('PRIMARY_HOLDER','JOINT_HOLDER') ORDER BY holder_order ASC",
                [$requestId]
            );
            $names=[];
            foreach($holders as $h){
                $nm=strtoupper(trim((string)$h['full_name']));
                if($nm!=='') $names[]=$nm;
            }
            if($names) return implode(' & ',$names);
        }catch(\Throwable){}
        $c=$this->db->fetchOne("SELECT name FROM customers WHERE id=?",[(int)$req['customer_id']]);
        return strtoupper(trim((string)($c['name']??'ACCOUNT')));
    }

    public function accountPartyQueue(array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN']);
        try{
            $rows=$this->db->fetchAll(
                "SELECT p.id,p.request_id,p.account_id,p.branch_id,p.party_role,p.holder_order,p.full_name,p.pan,p.mobile,p.designation,p.kyc_status,p.approval_note,
                        p.branch_verified_at,p.approved_at,r.request_ref,r.account_type,r.company_name,r.account_title,r.mandate_operation,r.entity_type,
                        b.name branch_name,b.code branch_code,
                        (SELECT COUNT(*) FROM document_records d WHERE d.owner_type='ACCOUNT_PARTY' AND d.owner_id=CAST(p.id AS CHAR) AND d.status='ACTIVE') document_count
                 FROM account_parties p
                 JOIN account_opening_requests r ON r.id=p.request_id
                 JOIN branches b ON b.id=p.branch_id
                 WHERE p.party_role <> 'PRIMARY_HOLDER'
                   AND p.kyc_status IN ('PENDING','BRANCH_VERIFIED','CORRECTION_REQUIRED','REJECTED')
                 ORDER BY FIELD(p.kyc_status,'BRANCH_VERIFIED','PENDING','CORRECTION_REQUIRED','REJECTED'), p.id DESC
                 LIMIT 500"
            );
        }catch(\Throwable){
            return [];
        }
        foreach($rows as &$row){
            $title=trim((string)($row['account_title']??''));
            if($title===''){
                $company=trim((string)($row['company_name']??''));
                $title=$company!==''?strtoupper($company):(string)($row['full_name']??'');
            }
            $row['account_title']=$title;
            $row['account_display_name']=$title;
        }
        unset($row);
        return $rows;
    }

    public function jointAccounts(array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN']);
        try{
            $rows=$this->db->fetchAll(
                "SELECT r.id request_id,r.request_ref,r.account_id,r.customer_id,r.branch_id,r.account_type,r.plan_code,r.product_code,
                        r.account_holder,r.mandate_operation,r.company_name,r.account_title,r.entity_type,r.entity_pan,
                        r.entity_registration_no,r.gstin,r.registered_address,r.entity_kyc_status,r.status request_status,
                        r.opening_date,r.created_at,r.minimum_balance_paise,
                        a.account_no,a.status account_status,a.balance_paise,a.mandate_operation account_mandate,a.entity_type account_entity_type,
                        COALESCE(NULLIF(a.account_title,''),NULLIF(r.account_title,''),NULLIF(r.company_name,''),c.name) account_display_name,
                        c.cif,c.name customer_name,c.member_id,c.mobile customer_mobile,c.kyc_status customer_kyc,
                        b.name branch_name,b.code branch_code,
                        (SELECT COUNT(*) FROM account_parties p WHERE p.request_id=r.id) party_count,
                        (SELECT COUNT(*) FROM account_parties p WHERE p.request_id=r.id AND p.kyc_status='APPROVED') parties_approved,
                        (SELECT COUNT(*) FROM account_parties p WHERE p.request_id=r.id AND p.kyc_status<>'APPROVED') parties_pending
                 FROM account_opening_requests r
                 JOIN customers c ON c.id=r.customer_id
                 JOIN branches b ON b.id=r.branch_id
                 LEFT JOIN accounts a ON a.id=r.account_id
                 WHERE (
                    UPPER(COALESCE(r.account_holder,'')) IN ('TWO','THREE')
                    OR UPPER(COALESCE(r.account_type,'')) IN ('CD','CURRENT')
                    OR EXISTS (
                        SELECT 1 FROM account_parties p
                        WHERE p.request_id=r.id AND p.party_role IN ('JOINT_HOLDER','DIRECTOR','AUTHORIZED_SIGNATORY','PARTNER','PROPRIETOR')
                    )
                 )
                 ORDER BY r.id DESC
                 LIMIT 500"
            );
        }catch(\Throwable){
            return [];
        }
        foreach($rows as &$row){
            $row['account_no_display']=!empty($row['account_no'])?(string)$row['account_no']:'NOT GENERATED';
            $row['mandate_operation']=$row['account_mandate']??$row['mandate_operation']??null;
            $row['entity_type']=$row['account_entity_type']??$row['entity_type']??null;
            $holder=strtoupper(trim((string)($row['account_holder']??'ONE')));
            $row['account_holder_label']=match($holder){'TWO'=>'Two','THREE'=>'Three',default=>'One'};
            $mandate=strtoupper(trim((string)($row['mandate_operation']??'SINGLE')));
            $row['mandate_label']=match($mandate){
                'ANY_ONE'=>'Any One',
                'ANY_TWO_JOINTLY'=>'Any two jointly',
                'JOINTLY_BY_ALL'=>'Jointly by all',
                default=>'Single',
            };
            $row['balance']=isset($row['balance_paise'])?Util::rupees((int)$row['balance_paise']):null;
            $row['status']=!empty($row['account_no'])?($row['account_status']??'ACTIVE'):($row['request_status']??'PENDING_APPROVAL');
            unset($row['account_mandate'],$row['account_entity_type'],$row['balance_paise'],$row['minimum_balance_paise']);
        }
        unset($row);
        return $rows;
    }

    public function jointAccountDetail(int $requestId,array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN']);
        $row=$this->db->fetchOne(
            "SELECT r.*,a.account_no,a.status account_status,a.balance_paise,a.account_title final_account_title,
                    a.mandate_operation final_mandate,a.entity_type final_entity_type,
                    c.cif,c.name customer_name,c.member_id,c.mobile customer_mobile,c.kyc_status customer_kyc,c.pan customer_pan,
                    c.father_name customer_father_name,c.address customer_address,c.aadhaar_masked customer_aadhaar,
                    b.name branch_name,b.code branch_code
             FROM account_opening_requests r
             JOIN customers c ON c.id=r.customer_id
             JOIN branches b ON b.id=r.branch_id
             LEFT JOIN accounts a ON a.id=r.account_id
             WHERE r.id=?",
            [$requestId]
        );
        if(!$row) throw new HttpException(404,'Joint account request not found');
        $parties=$this->db->fetchAll("SELECT * FROM account_parties WHERE request_id=? ORDER BY holder_order ASC,id ASC",[$requestId]);
        if(!$parties && !empty($row['account_id'])){
            $parties=$this->db->fetchAll("SELECT * FROM account_parties WHERE account_id=? ORDER BY holder_order ASC,id ASC",[(int)$row['account_id']]);
        }
        $hasPrimary=false;
        foreach($parties as $p){
            if(strtoupper((string)($p['party_role']??''))==='PRIMARY_HOLDER'){$hasPrimary=true;break;}
        }
        if(!$hasPrimary){
            array_unshift($parties,[
                'id'=>0,
                'party_role'=>'PRIMARY_HOLDER',
                'holder_order'=>1,
                'full_name'=>$row['customer_name']??'',
                'father_name'=>$row['customer_father_name']??null,
                'mobile'=>$row['customer_mobile']??null,
                'pan'=>$row['customer_pan']??null,
                'aadhaar_masked'=>$row['customer_aadhaar']??null,
                'address'=>$row['customer_address']??null,
                'designation'=>'PRIMARY',
                'kyc_status'=>$row['customer_kyc']??null,
                'documents'=>[],
                'document_count'=>0,
            ]);
        }
        foreach($parties as &$p){
            $pid=(int)($p['id']??0);
            if($pid<=0){
                $p['documents']=$p['documents']??[];
                $p['document_count']=(int)($p['document_count']??0);
                continue;
            }
            $p['documents']=$this->db->fetchAll(
                "SELECT id,document_ref,document_type,file_name,storage_path,status,created_at
                 FROM document_records WHERE owner_type='ACCOUNT_PARTY' AND owner_id=? AND status='ACTIVE' ORDER BY id DESC",
                [(string)$pid]
            );
            $p['document_count']=count($p['documents']);
        }
        unset($p);
        $holder=strtoupper(trim((string)($row['account_holder']??'ONE')));
        $mandate=strtoupper(trim((string)($row['final_mandate']??$row['mandate_operation']??'SINGLE')));
        $title=trim((string)($row['final_account_title']??$row['account_title']??$row['company_name']??$row['customer_name']??''));
        return [
            'request_id'=>$requestId,
            'request_ref'=>$row['request_ref'],
            'account_id'=>$row['account_id']? (int)$row['account_id']:null,
            'account_no'=>$row['account_no']?:null,
            'account_no_display'=>$row['account_no']?:'NOT GENERATED',
            'account_type'=>$row['account_type'],
            'plan_code'=>$row['plan_code']??$row['product_code']??null,
            'account_title'=>strtoupper($title),
            'account_holder'=>$holder,
            'account_holder_label'=>match($holder){'TWO'=>'Two','THREE'=>'Three',default=>'One'},
            'mandate_operation'=>$mandate,
            'mandate_label'=>match($mandate){
                'ANY_ONE'=>'Any One',
                'ANY_TWO_JOINTLY'=>'Any two jointly',
                'JOINTLY_BY_ALL'=>'Jointly by all',
                default=>'Single',
            },
            'entity_type'=>$row['final_entity_type']??$row['entity_type']??null,
            'company_name'=>$row['company_name']??null,
            'entity_pan'=>$row['entity_pan']??null,
            'entity_registration_no'=>$row['entity_registration_no']??null,
            'gstin'=>$row['gstin']??null,
            'registered_address'=>$row['registered_address']??null,
            'entity_kyc_status'=>$row['entity_kyc_status']??null,
            'branch_name'=>$row['branch_name'],
            'branch_code'=>$row['branch_code'],
            'cif'=>$row['cif'],
            'customer_name'=>$row['customer_name'],
            'member_id'=>$row['member_id'],
            'customer_mobile'=>$row['customer_mobile'],
            'customer_kyc'=>$row['customer_kyc'],
            'customer_pan'=>$row['customer_pan']??null,
            'customer_father_name'=>$row['customer_father_name']??null,
            'customer_address'=>$row['customer_address']??null,
            'request_status'=>$row['status'],
            'account_status'=>$row['account_status']??null,
            'opening_date'=>$row['opening_date']??null,
            'created_at'=>$row['created_at']??null,
            'payment_type'=>$row['payment_type']??null,
            'balance'=>isset($row['balance_paise'])?Util::rupees((int)$row['balance_paise']):null,
            'parties'=>$parties,
            'editable'=>true,
            'schemes'=>$this->jointDepositSchemes(),
        ];
    }

    private function jointDepositSchemes(): array {
        try{
            $schemes=$this->db->fetchAll("SELECT code,name FROM deposit_schemes WHERE active=1 ORDER BY sort_order,name");
            $rows=$this->db->fetchAll("SELECT scheme_code,plan_code,name FROM deposit_plans WHERE active=1 ORDER BY sort_order,id");
        }catch(\Throwable){
            return [];
        }
        $by=[];
        foreach($rows as $r)$by[strtoupper((string)$r['scheme_code'])][]=['code'=>$r['plan_code'],'name'=>$r['name']];
        $out=[];
        foreach($schemes as $s){
            $code=strtoupper((string)$s['code']);
            $out[]=['code'=>$code,'name'=>$s['name'],'plans'=>$by[$code]??[]];
        }
        return $out;
    }

    public function updateJointAccount(int $requestId,array $x,array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN']);
        $req=$this->db->fetchOne("SELECT * FROM account_opening_requests WHERE id=?",[$requestId]);
        if(!$req) throw new HttpException(404,'Joint account request not found');

        $scheme=strtoupper(trim((string)($x['deposit_scheme']??$x['account_type']??$req['account_type']??'')));
        $schemeRow=$scheme!==''?$this->db->fetchOne("SELECT code FROM deposit_schemes WHERE active=1 AND code=?",[$scheme]):null;
        if(!$schemeRow) throw new HttpException(400,'Deposit scheme type is required');
        $plan=trim((string)($x['plan_code']??$x['product_code']??$req['plan_code']??''));
        $planRow=$plan!==''?$this->db->fetchOne("SELECT plan_code FROM deposit_plans WHERE active=1 AND scheme_code=? AND plan_code=?",[$scheme,$plan]):null;
        if(!$planRow && $plan!=='') $planRow=$this->db->fetchOne("SELECT plan_code FROM deposit_plans WHERE active=1 AND scheme_code=? AND UPPER(plan_code)=UPPER(?)",[$scheme,$plan]);
        if(!$planRow) throw new HttpException(400,'Plan ID is required');
        $plan=(string)$planRow['plan_code'];

        $date=trim((string)($x['opening_date']??$req['opening_date']??''));
        if($date!=='' && !preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)) throw new HttpException(400,'Date must use YYYY-MM-DD');
        if($date==='') $date=Util::date();

        $holder=strtoupper(trim((string)($x['account_holder']??$req['account_holder']??'ONE')));
        if(!in_array($holder,['ONE','TWO','THREE'],true)) throw new HttpException(400,'Invalid account holder');
        $mandate=strtoupper(trim((string)($x['mandate_operation']??$req['mandate_operation']??'SINGLE')));
        $mandateByHolder=['ONE'=>['SINGLE'],'TWO'=>['SINGLE','ANY_ONE','ANY_TWO_JOINTLY'],'THREE'=>['SINGLE','ANY_ONE','ANY_TWO_JOINTLY','JOINTLY_BY_ALL']];
        if(!in_array($mandate,$mandateByHolder[$holder],true)) throw new HttpException(400,'Invalid mandate for the selected account holder');

        $pay=strtoupper(trim((string)($x['payment_type']??$req['payment_type']??'')));
        if($pay!=='' && !in_array($pay,['CASH','CHEQUE','DRAFT','ONLINE','SAVING_AC'],true)) throw new HttpException(400,'Invalid payment type');
        if($pay==='') $pay=(string)($req['payment_type']??'CASH');

        $company=trim((string)($x['company_name']??$req['company_name']??''));
        $entityType=strtoupper(trim((string)($x['entity_type']??$req['entity_type']??'')))?:null;
        $entityPan=strtoupper(trim((string)($x['entity_pan']??$req['entity_pan']??'')))?:null;
        $entityReg=trim((string)($x['entity_registration_no']??$req['entity_registration_no']??''))?:null;
        $gstin=strtoupper(trim((string)($x['gstin']??$req['gstin']??'')))?:null;
        $regAddr=trim((string)($x['registered_address']??$req['registered_address']??''))?:null;
        $titleIn=trim((string)($x['account_title']??''));

        $isCd=in_array($scheme,['CD','CURRENT'],true);
        if($isCd && $company==='') throw new HttpException(400,'Company / entity legal name is required');

        $partiesIn=is_array($x['parties']??null)?$x['parties']:[];

        return $this->db->transaction(function()use($requestId,$req,$u,$scheme,$plan,$date,$holder,$mandate,$pay,$company,$entityType,$entityPan,$entityReg,$gstin,$regAddr,$titleIn,$isCd,$partiesIn){
            $title=$titleIn!==''?strtoupper($titleIn):($isCd?strtoupper($company):'');
            if($title==='' && !$isCd){
                $names=[];
                $c=$this->db->fetchOne("SELECT name FROM customers WHERE id=?",[(int)$req['customer_id']]);
                if($c) $names[]=strtoupper(trim((string)$c['name']));
                foreach($partiesIn as $p){
                    $role=strtoupper(trim((string)($p['party_role']??'')));
                    if($role==='JOINT_HOLDER'){
                        $nm=strtoupper(trim((string)($p['full_name']??'')));
                        if($nm!=='') $names[]=$nm;
                    }
                }
                $title=implode(' & ',array_values(array_unique(array_filter($names))));
            }
            if($title==='') $title=strtoupper(trim((string)($req['account_title']??$req['company_name']??'ACCOUNT')));

            $this->db->execute(
                "UPDATE account_opening_requests SET
                    account_type=?,product_code=?,plan_code=?,opening_date=?,account_holder=?,mandate_operation=?,payment_type=?,
                    company_name=?,account_title=?,entity_type=?,entity_pan=?,entity_registration_no=?,gstin=?,registered_address=?,
                    entity_kyc_status=?
                 WHERE id=?",
                [
                    $scheme,$plan,$plan,$date,$holder,$mandate,$pay,
                    $company!==''?$company:null,$title,$entityType,$entityPan,$entityReg,$gstin,$regAddr,
                    $isCd?'PENDING':($req['entity_kyc_status']??'NOT_REQUIRED'),
                    $requestId,
                ]
            );

            // Keep primary holder; replace other editable parties from payload when provided
            if($partiesIn){
                $existing=$this->db->fetchAll("SELECT * FROM account_parties WHERE request_id=? ORDER BY holder_order,id",[$requestId]);
                $primary=null;
                foreach($existing as $e){
                    if(strtoupper((string)$e['party_role'])==='PRIMARY_HOLDER'){$primary=$e;break;}
                }
                $keepIds=$primary?[(int)$primary['id']]:[];
                foreach($partiesIn as $p){
                    $role=strtoupper(trim((string)($p['party_role']??'')));
                    if($role==='' || $role==='PRIMARY_HOLDER') continue;
                    $name=trim((string)($p['full_name']??''));
                    if($name==='') continue;
                    $pid=(int)($p['id']??0);
                    $last4=preg_replace('/\D/','',(string)($p['aadhaar_last4']??$p['aadhaar_masked']??''))??'';
                    $masked=$last4!==''?'XXXX-XXXX-'.substr($last4,-4):(trim((string)($p['aadhaar_masked']??''))?:null);
                    $order=(int)($p['holder_order']??0);
                    if($order<=0) $order=$role==='JOINT_HOLDER'?2:1;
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
                    if($pid>0){
                        $old=$this->db->fetchOne("SELECT id,kyc_status FROM account_parties WHERE id=? AND request_id=?",[$pid,$requestId]);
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
                            !empty($req['account_id'])?(int)$req['account_id']:null,
                            (int)$req['branch_id'],
                            !empty($p['linked_customer_id'])?(int)$p['linked_customer_id']:null,
                        ],$fields,[(int)$u['id']])
                    );
                    $keepIds[]=(int)$newId;
                }
                // remove obsolete non-primary parties not kept (and not APPROVED — keep approved history)
                foreach($existing as $e){
                    $eid=(int)$e['id'];
                    if(in_array($eid,$keepIds,true)) continue;
                    if(strtoupper((string)$e['party_role'])==='PRIMARY_HOLDER') continue;
                    if(strtoupper((string)$e['kyc_status'])==='APPROVED') continue;
                    $this->db->execute("DELETE FROM account_parties WHERE id=?",[$eid]);
                }
            }

            if(!empty($req['account_id'])){
                $aid=(int)$req['account_id'];
                try{
                    $this->db->execute(
                        "UPDATE accounts SET account_type=?,account_title=?,mandate_operation=?,entity_type=? WHERE id=?",
                        [$scheme,$title,$mandate,$entityType,$aid]
                    );
                }catch(\Throwable){
                    try{$this->db->execute("UPDATE accounts SET account_type=? WHERE id=?",[$scheme,$aid]);}catch(\Throwable){}
                }
                if(!empty($x['account_no'])){
                    $no=self::normalizeJmacc((string)$x['account_no'],(int)$req['branch_id'],$aid);
                    $dup=$this->db->fetchOne("SELECT id FROM accounts WHERE account_no=? AND id<>? LIMIT 1",[$no,$aid]);
                    if($dup) throw new HttpException(409,'ACCOUNT_NUMBER_EXISTS');
                    $this->db->execute("UPDATE accounts SET account_no=? WHERE id=?",[$no,$aid]);
                }
            }

            $this->audit($u,'UPDATE','JOINT_ACCOUNT',$requestId,[],['account_type'=>$scheme,'plan_code'=>$plan,'account_holder'=>$holder,'mandate'=>$mandate]);
            return $this->jointAccountDetail($requestId,$u);
        });
    }

    public function accountPartyDetail(int $partyId,array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN']);
        $party=$this->db->fetchOne(
            "SELECT p.*,r.request_ref,r.account_type,r.company_name,r.account_title,r.mandate_operation,b.name branch_name,b.code branch_code
             FROM account_parties p
             JOIN account_opening_requests r ON r.id=p.request_id
             JOIN branches b ON b.id=p.branch_id
             WHERE p.id=?",
            [$partyId]
        );
        if(!$party) throw new HttpException(404,'Party not found');
        $docs=$this->db->fetchAll(
            "SELECT id,document_ref,document_type,file_name,storage_path,sha256,status,created_at
             FROM document_records WHERE owner_type='ACCOUNT_PARTY' AND owner_id=? AND status='ACTIVE' ORDER BY id DESC",
            [(string)$partyId]
        );
        $party['documents']=$docs;
        return $party;
    }

    public function decideAccountPartyKyc(int $partyId,string $decision,string $note,array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN']);
        $party=$this->db->fetchOne("SELECT * FROM account_parties WHERE id=?",[$partyId]);
        if(!$party) throw new HttpException(404,'Party not found');
        $decision=strtoupper(trim($decision));
        if($decision==='APPROVE'){
            if(strtoupper((string)$party['kyc_status'])!=='BRANCH_VERIFIED'){
                throw new HttpException(409,'Branch verification required');
            }
            if((int)($party['branch_verified_by']??0)===(int)$u['id']){
                throw new HttpException(409,'MAKER_CHECKER_VIOLATION');
            }
            $this->db->execute(
                "UPDATE account_parties SET kyc_status='APPROVED',approved_by=?,approved_at=NOW(),approval_note=?,updated_at=NOW() WHERE id=?",
                [$u['id'],trim($note),$partyId]
            );
            $this->audit($u,'ACCOUNT_PARTY_APPROVED','ACCOUNT_PARTY',$partyId,[],['note'=>$note]);
            return ['party_id'=>$partyId,'kyc_status'=>'APPROVED'];
        }
        if($decision==='RETURN') $status='CORRECTION_REQUIRED';
        elseif($decision==='REJECT') $status='REJECTED';
        else throw new HttpException(400,'Invalid decision');
        if(trim($note)==='') throw new HttpException(400,'Remarks required');
        $this->db->execute(
            "UPDATE account_parties SET kyc_status=?,approval_note=?,updated_at=NOW() WHERE id=?",
            [$status,trim($note),$partyId]
        );
        $this->audit($u,'ACCOUNT_PARTY_'.$status,'ACCOUNT_PARTY',$partyId,[],['note'=>$note]);
        return ['party_id'=>$partyId,'kyc_status'=>$status];
    }

    public function vaEligible(array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN','VA_CHECKER','CHECKER']);
        $rows=$this->db->fetchAll("SELECT a.id account_id,a.account_no,a.account_type,a.status account_status,c.id customer_id,c.cif,c.name customer_name,c.kyc_status,b.name branch_name,b.code branch_code,
            (SELECT v.virtual_account_number FROM virtual_account_mappings v WHERE v.account_id=a.id ORDER BY v.id DESC LIMIT 1) virtual_account_number,
            (SELECT v.status FROM virtual_account_mappings v WHERE v.account_id=a.id ORDER BY v.id DESC LIMIT 1) va_status
            FROM accounts a JOIN customers c ON c.id=a.customer_id JOIN branches b ON b.id=a.branch_id
            WHERE a.status='ACTIVE' ORDER BY a.id DESC LIMIT 500");
        return array_map(fn(array $row)=>$this->presentAccountAndVa($row),$rows);
    }

    public function virtualAccounts(array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN','VA_CHECKER','CHECKER']);
        $rows=$this->db->fetchAll("SELECT v.*,c.cif,c.name customer_name,a.account_no,a.account_type,b.name branch_name,b.code branch_code
            FROM virtual_account_mappings v
            JOIN customers c ON c.id=v.customer_id
            JOIN accounts a ON a.id=v.account_id
            LEFT JOIN branches b ON b.id=v.branch_id
            ORDER BY v.id DESC LIMIT 500");
        $data=array_map(function(array $row){
            $acctNo=(string)($row['account_no']??'');
            $out=$this->presentAccountAndVa($row);
            // Unified on ZJMACS: the VA number + state come from the ZJMACS virtual account when one exists.
            try{$zj=$this->db->fetchOne("SELECT va_number,state FROM zjmacs_virtual_accounts WHERE cbs_account_id=? LIMIT 1",[$acctNo]);}catch(\Throwable){$zj=null;}
            if($zj){$out['virtual_account_number']=(string)$zj['va_number'];$out['status']=(string)$zj['state'];}
            elseif(preg_match('/^ZJMACS[0-9]{10}$/',$acctNo)){$out['virtual_account_number']=$acctNo;}
            return $out;
        },$rows);
        return ['data'=>$data,'eligible'=>$this->vaEligible($u),'banks'=>$this->banks()];
    }

    public function requestVirtual(array $x,array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN','VA_CHECKER']);
        $accountId=(int)($x['account_id']??0);
        $a=$this->db->fetchOne("SELECT * FROM accounts WHERE id=?",[$accountId]);
        if(!$a || $a['status']!=='ACTIVE') throw new HttpException(404,'Active CBS account required');
        $c=$this->customer((int)$a['customer_id']);
        if(!self::kycFinal($c)) throw new HttpException(409,'KYC_NOT_APPROVED');
        $open=$this->db->fetchOne("SELECT id FROM virtual_account_mappings WHERE account_id=? AND status IN ('ALLOCATION_PENDING','BANK_PENDING','ALLOCATED','ACTIVE') LIMIT 1",[$accountId]);
        if($open) throw new HttpException(409,'A virtual account request already exists for this account');
        $ref=Util::ref('VAREQ');
        $bankCode=trim((string)($x['bank_code']??'BANK_H2H'))?:'BANK_H2H';
        if($bankCode==='INDUSIND_IEC' && !$this->db->fetchOne('SELECT bank_code FROM iec_bank_profiles WHERE bank_code=?',['INDUSIND_IEC'])) throw new HttpException(409,'IEC bank profile is not configured');
        $id=$this->db->insert("INSERT INTO virtual_account_mappings(customer_id,account_id,branch_id,bank_id,bank_code,master_account_id,request_reference,status,requested_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,'ALLOCATION_PENDING',?,NOW(),NOW())",[(int)$c['id'],$accountId,(int)$a['branch_id'],(int)($x['bank_id']??0),$bankCode,isset($x['master_account_id'])?(int)$x['master_account_id']:null,$ref,$u['id']]);
        // Unified on ZJMACS: reserve the ZJMACS virtual account for this CBS account so it shows immediately.
        $vaNo=$this->reserveZjmacsVaFor($a,$c,$u);
        $this->audit($u,'VA_REQUESTED','VIRTUAL_ACCOUNT',$id,$c,['request_reference'=>$ref,'account_no'=>$a['account_no'],'zjmacs_va'=>$vaNo,'new_status'=>'ALLOCATION_PENDING']);
        return ['id'=>$id,'request_reference'=>$ref,'status'=>'RESERVED','virtual_account_number'=>$vaNo];
    }

    public function approveVirtual(int $id,array $u,array $x=[]): array {
        $this->assertRoles($u,['SUPER_ADMIN','VA_CHECKER']);
        $this->requireStepUpMfa($u,$x);
        return $this->db->transaction(function()use($id,$u){
            $req=$this->db->fetchOne("SELECT * FROM virtual_account_mappings WHERE id=? FOR UPDATE",[$id]);
            if(!$req) throw new HttpException(404,'Virtual account request not found');
            if(($u['role']??'')!=='SUPER_ADMIN' && (int)$req['requested_by']===(int)$u['id']) throw new HttpException(409,'MAKER_CHECKER_VIOLATION');
            if($req['bank_code']==='INDUSIND_IEC' && $req['status']==='BANK_PENDING') throw new HttpException(409,'IEC request is already checker-approved; awaiting independent bank allocation verification');
            if(!in_array($req['status'],['ALLOCATION_PENDING','BANK_PENDING'],true)) throw new HttpException(409,'Request is not waiting for checker approval');
            $c=$this->customer((int)$req['customer_id']);
            $a=$this->db->fetchOne("SELECT * FROM accounts WHERE id=?",[(int)$req['account_id']]);
            // IEC PDF describes BANK-created virtual codes; CBS cannot invent or activate them.
            // IEC requests proceed to BANK_PENDING even if a generic adapter has a sandbox response.
            if($req['bank_code']==='INDUSIND_IEC'){
                $this->db->execute("UPDATE virtual_account_mappings SET status='BANK_PENDING',approved_by=?,updated_at=NOW() WHERE id=?",[$u['id'],$id]);
                $this->audit($u,'IEC_VA_BANK_PENDING','VIRTUAL_ACCOUNT',$id,$c,['bank_code'=>'INDUSIND_IEC','new_status'=>'BANK_PENDING']);
                return ['id'=>$id,'status'=>'BANK_PENDING','message'=>'Checker approved. Await bank CMS allocation and independent operator verification; no VA generated by CBS.'];
            }
            if(strtoupper((string)$req['bank_code'])==='UPI_SANDBOX'){
                $va=trim((string)($req['virtual_account_number']??''));
                if($va==='') $va=trim((string)($a['account_no']??''));
                if($va==='') throw new HttpException(409,'CBS account number is required before sandbox VA approval');
                $pref='SANDBOX-'.(string)$req['request_reference'];
                $this->db->execute("UPDATE virtual_account_mappings SET status='ACTIVE',approved_by=?,virtual_account_number=?,bank_reference=?,updated_at=NOW() WHERE id=?",[$u['id'],$va,$pref,$id]);
                $this->activateZjmacsVa((string)$a['account_no']);
                $this->audit($u,'VA_ACTIVE','VIRTUAL_ACCOUNT',$id,$c,['virtual_account_number'=>$va,'bank_reference'=>$pref,'adapter'=>'UPI_SANDBOX','previous_status'=>$req['status'],'new_status'=>'ACTIVE']);
                return ['id'=>$id,'status'=>'ACTIVE','virtual_account_number'=>$va,'bank_reference'=>$pref,'message'=>'Internal UPI sandbox VA is active.'];
            }
            $adapter=BankAdapterRegistry::active();
            $result=$adapter->createVirtualAccount(['customer'=>$c,'account'=>$a,'request'=>$req]);
            $status=strtoupper((string)($result['status']??''));
            $va=trim((string)($result['virtual_account']??$result['virtual_account_no']??''));
            $ifsc=trim((string)($result['ifsc']??''));
            $pref=trim((string)($result['provider_reference']??$result['reference']??''));
            $confirmed=in_array($status,['SUCCESS','ALLOCATED','CONFIRMED','ACTIVE'],true) && $va!=='';
            if(!$confirmed){
                $this->db->execute("UPDATE virtual_account_mappings SET status='BANK_PENDING',approved_by=?,bank_reference=?,updated_at=NOW() WHERE id=?",[$u['id'],$pref?:$status,$id]);
                $this->audit($u,'VA_BANK_PENDING','VIRTUAL_ACCOUNT',$id,$c,['adapter'=>$adapter->code(),'result'=>$result,'new_status'=>'BANK_PENDING']);
                return ['id'=>$id,'status'=>'BANK_PENDING','message'=>'Bank confirmation is pending. VA is not active.'];
            }
            $this->db->execute("UPDATE virtual_account_mappings SET status='ACTIVE',approved_by=?,virtual_account_number=?,ifsc=?,bank_reference=?,updated_at=NOW() WHERE id=?",[$u['id'],$va,$ifsc,$pref,$id]);
            $this->activateZjmacsVa((string)$a['account_no']);
            $this->audit($u,'VA_ACTIVE','VIRTUAL_ACCOUNT',$id,$c,['virtual_account_number'=>$va,'bank_reference'=>$pref,'adapter'=>$adapter->code(),'previous_status'=>$req['status'],'new_status'=>'ACTIVE']);
            return ['id'=>$id,'status'=>'ACTIVE','virtual_account_number'=>$va,'ifsc'=>$ifsc,'bank_reference'=>$pref];
        });
    }

    public function logins(array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN']);
        (new AdminService($this->db))->ensureIssuedPassword();
        $rows=$this->db->fetchAll("SELECT c.id customer_id,c.cif,c.name,c.mobile,c.kyc_status,b.name branch_name,
            u.id user_id,u.username,u.active login_active,u.last_login_at,u.locked_until,u.issued_password,
            (SELECT a.account_no FROM accounts a WHERE a.customer_id=c.id AND a.status='ACTIVE' ORDER BY a.id DESC LIMIT 1) account_no,
            (SELECT v.status FROM virtual_account_mappings v WHERE v.customer_id=c.id ORDER BY v.id DESC LIMIT 1) va_status,
            (SELECT v.virtual_account_number FROM virtual_account_mappings v WHERE v.customer_id=c.id AND UPPER(COALESCE(v.status,''))='ACTIVE' AND COALESCE(v.virtual_account_number,'')<>'' ORDER BY v.id DESC LIMIT 1) virtual_account_number,
            (SELECT v.virtual_account_number FROM virtual_account_mappings v WHERE v.customer_id=c.id AND COALESCE(v.virtual_account_number,'')<>'' ORDER BY v.id DESC LIMIT 1) va_any_number,
            (SELECT bi.virtual_account_number FROM customer_bank_info bi WHERE bi.customer_id=c.id AND COALESCE(bi.virtual_account_number,'')<>'' ORDER BY bi.id DESC LIMIT 1) bank_virtual_account_number
            FROM customers c
            LEFT JOIN users u ON u.customer_id=c.id AND u.role='CUSTOMER'
            LEFT JOIN branches b ON b.id=c.branch_id
            ORDER BY c.id DESC LIMIT 1000");
        foreach($rows as &$r){
            $raw=(string)($r['account_no']??'');
            $r['account_no_display']=preg_replace('/^JMACC/i','',$raw)?:($raw!==''?$raw:'');
            $va=trim((string)($r['virtual_account_number']??''));
            if($va==='')$va=trim((string)($r['va_any_number']??''));
            if($va==='')$va=trim((string)($r['bank_virtual_account_number']??''));
            $r['virtual_account_number']=$va;
            if($va!==''&&($r['va_status']??'')==='')$r['va_status']='ACTIVE';
            if(($r['va_status']??'')==='')$r['va_status']='NOT ALLOCATED';
            unset($r['va_any_number'],$r['bank_virtual_account_number']);
        }
        unset($r);
        return ['data'=>$rows];
    }

    public function loginListPdf(array $u): string {
        $rows=$this->logins($u)['data']??[];
        $out=[];
        foreach($rows as $r){
            $login=empty($r['user_id'])?'NOT CREATED':((int)$r['login_active']?'ACTIVE':'LOCKED');
            $password=empty($r['user_id'])?'-':(trim((string)($r['issued_password']??''))!==''?(string)$r['issued_password']:'Not on record');
            $acct=(string)($r['account_no_display']??'')?:((string)($r['account_no']??'')?:'-');
            $va=trim((string)($r['virtual_account_number']??''));
            if($va==='')$va=(string)($r['va_status']??'')?:'NOT ALLOCATED';
            $out[]=[(string)($r['name']??''),(string)($r['cif']??''),(string)($r['branch_name']??'')?:'-',(string)($r['kyc_status']??''),$acct,$va,$login,(string)($r['mobile']??''),$password];
        }
        return SimplePdf::loginList($out);
    }

    public function createLogin(int $customerId,array $x,array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN','ADMIN']);
        $c=$this->customer($customerId);
        if(!self::kycFinal($c)) throw new HttpException(409,'KYC_REQUIRED');
        if(!$this->db->fetchOne("SELECT id FROM accounts WHERE customer_id=? AND status='ACTIVE' LIMIT 1",[$customerId])) throw new HttpException(409,'ACTIVE_ACCOUNT_REQUIRED');
        return (new AdminService($this->db))->createCustomerLogin($customerId,$x,$u);
    }

    public function lockLogin(int $userId,array $u,string $note=''): array {
        $this->assertRoles($u,['SUPER_ADMIN']);
        $row=$this->db->fetchOne("SELECT * FROM users WHERE id=? AND role='CUSTOMER'",[$userId]);
        if(!$row) throw new HttpException(404,'Customer login not found');
        $this->db->execute("UPDATE users SET active=0,locked_until=DATE_ADD(NOW(),INTERVAL 365 DAY) WHERE id=?",[$userId]);
        $this->db->execute("UPDATE api_tokens SET revoked_at=NOW() WHERE user_id=? AND revoked_at IS NULL",[$userId]);
        $this->audit($u,'LOCK_LOGIN','CUSTOMER_LOGIN',$userId,['cif'=>$row['username']],['reason'=>$note,'previous_status'=>'ACTIVE','new_status'=>'LOCKED']);
        return ['id'=>$userId,'status'=>'LOCKED'];
    }

   
public function resetAccess(int $userId, array $x, array $u): array {
    $this->assertRoles($u, ['SUPER_ADMIN']);
    $this->requireStepUpMfa($u, $x);

    $row = $this->db->fetchOne(
        "SELECT * FROM users WHERE id=? AND role='CUSTOMER'",
        [$userId]
    );

    if (!$row) {
        throw new HttpException(404, 'Customer login not found');
    }

    // Validate password before hashing
    $password = trim((string)($x['password'] ?? ''));

    if ($password === '') {
        throw new HttpException(400, 'Password is required');
    }

    if (strlen($password) < 12) {
        throw new HttpException(
            400,
            'Password must be at least 12 characters'
        );
    }

    try {
        $hash = AuthService::hashPassword($password);
    } catch (\InvalidArgumentException $e) {
        throw new HttpException(400, $e->getMessage());
    }

    // Save the issued password
    (new AdminService($this->db))->rememberIssuedPassword(
        $userId,
        $password
    );

    // Update customer login credentials
    $this->db->execute(
        "UPDATE users
         SET password_hash=?,
             active=1,
             failed_login_count=0,
             locked_until=NULL,
             password_changed_at=NOW()
         WHERE id=?",
        [$hash, $userId]
    );

    // Revoke existing customer sessions
    $this->db->execute(
        "UPDATE api_tokens
         SET revoked_at=NOW()
         WHERE user_id=? AND revoked_at IS NULL",
        [$userId]
    );

    // Record audit event
    $this->audit(
        $u,
        'RESET_ACCESS',
        'CUSTOMER_LOGIN',
        $userId,
        ['cif' => $row['username']],
        ['new_status' => 'ACTIVE']
    );

    return [
        'id' => $userId,
        'status' => 'ACTIVE',
        'message' => 'Customer access reset successfully'
    ];
}


    public function securityLog(int $customerId,array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN']);
        return $this->db->fetchAll("SELECT id,actor_user_id,action,entity_type,entity_id,details,created_at FROM audit_events WHERE entity_type IN ('CUSTOMER_LOGIN','CUSTOMER') AND (entity_id=? OR details LIKE ?) ORDER BY id DESC LIMIT 100",[(string)$customerId,'%"customer_id":'.$customerId.'%']);
    }

    public function reconciliation(array $u,array $q=[]): array {
        $this->assertRoles($u,['SUPER_ADMIN','CHECKER']);
        $sql="SELECT r.id,r.recon_ref,r.source,r.source_reference,r.amount_paise,r.external_status,r.ledger_status,r.status,r.notes,r.created_at,r.resolved_at,b.code branch_code,b.name branch_name
            FROM reconciliation_items r LEFT JOIN branches b ON b.id=r.branch_id WHERE 1=1";
        $p=[];
        if(!empty($q['status'])){$sql.=' AND r.status=?';$p[]=$q['status'];}
        if(!empty($q['branch_id'])){$sql.=' AND r.branch_id=?';$p[]=(int)$q['branch_id'];}
        if(!empty($q['source'])){$sql.=' AND r.source LIKE ?';$p[]='%'.$q['source'].'%';}
        if(!empty($q['source_reference'])){$sql.=' AND (r.source_reference LIKE ? OR COALESCE(r.notes,"") LIKE ?)';$p[]='%'.$q['source_reference'].'%';$p[]='%'.$q['source_reference'].'%';}
        if(!empty($q['date_from'])){$sql.=' AND DATE(r.created_at)>=?';$p[]=$q['date_from'];}
        if(!empty($q['date_to'])){$sql.=' AND DATE(r.created_at)<=?';$p[]=$q['date_to'];}
        $rows=$this->db->fetchAll($sql.' ORDER BY r.id DESC LIMIT 500',$p);
        foreach($rows as &$r)$r['amount']=Util::rupees($r['amount_paise']);
        return ['data'=>$rows];
    }

    public function resolveRecon(int $id,string $status,string $note,array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN','CHECKER']);
        $row=$this->db->fetchOne("SELECT * FROM reconciliation_items WHERE id=?",[$id]);
        if(!$row) throw new HttpException(404,'Reconciliation item not found');
        $status=strtoupper(trim($status));
        if(!in_array($status,['MATCHED','EXCEPTION','OPEN','REVIEW'],true)) throw new HttpException(400,'Invalid reconciliation status');
        if($status==='REVIEW') $status='EXCEPTION';
        $this->db->execute("UPDATE reconciliation_items SET status=?,notes=?,resolved_at=IF(?='OPEN',NULL,NOW()) WHERE id=?",[$status,trim($note),$status,$id]);
        $this->audit($u,'RECONCILE','RECON',$id,[],['recon_ref'=>$row['recon_ref'],'previous_status'=>$row['status'],'new_status'=>$status,'reason'=>$note]);
        return ['id'=>$id,'status'=>$status];
    }

    public function retryRecon(int $id,array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN','CHECKER']);
        $row=$this->db->fetchOne("SELECT * FROM reconciliation_items WHERE id=?",[$id]);
        if(!$row) throw new HttpException(404,'Reconciliation item not found');
        $this->db->execute("UPDATE reconciliation_items SET status='OPEN',notes=CONCAT(COALESCE(notes,''),' | retry ',NOW()) WHERE id=?",[$id]);
        $this->audit($u,'RECON_RETRY','RECON',$id,[],['recon_ref'=>$row['recon_ref'],'previous_status'=>$row['status'],'new_status'=>'OPEN']);
        return ['id'=>$id,'status'=>'OPEN'];
    }

    public function auditTrail(array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN','AUDITOR','CHECKER']);
        return ['data'=>$this->db->fetchAll("SELECT a.id,a.actor_user_id,a.action,a.entity_type,a.entity_id,a.details,a.created_at,u.username actor_username,u.role actor_role
            FROM audit_events a LEFT JOIN users u ON u.id=a.actor_user_id
            WHERE a.entity_type IN ('CUSTOMER','ACCOUNT','ACCOUNT_REQUEST','CUSTOMER_LOGIN','VIRTUAL_ACCOUNT','RECON','OPENING_DEPOSIT','KYC')
               OR a.action IN ('BANK_CREDIT_VERIFIED','LEDGER_POSTED','VA_REQUESTED','VA_ACTIVE')
            ORDER BY a.id DESC LIMIT 400")];
    }

    public static function normalizeJmacc(string $raw,?int $branchId=null,?int $accountId=null): string {
        $s=strtoupper(preg_replace('/\s+/','',trim($raw))??'');
        // Default new account numbers to the ZJMACS virtual-account format: ZJMACS + exactly 10 digits (16 chars).
        if($s==='' && $branchId && $accountId) return sprintf('ZJMACS%03d%07d',$branchId,$accountId);
        if($s==='') throw new HttpException(400,'Account number required');
        // ZJMACS format: ZJMACS + exactly 10 digits.
        if(str_starts_with($s,'ZJMACS')){
            if(!preg_match('/^ZJMACS[0-9]{10}$/',$s)) throw new HttpException(400,'Account number must be ZJMACS + exactly 10 digits (16 characters)');
            return $s;
        }
        // Legacy JMACC numbers remain accepted for backward compatibility.
        if(!str_starts_with($s,'JMACC')) $s='JMACC'.preg_replace('/\D/','',$s);
        if(!preg_match('/^JMACC[0-9]{4,20}$/',$s)) throw new HttpException(400,'Account number must start with JMACC and then digits');
        if(strlen($s)>32) throw new HttpException(400,'Account number too long');
        return $s;
    }

    public function updateAccountNumber(int $id,string $accountNo,array $u,array $x=[]): array {
        $this->assertRoles($u,['SUPER_ADMIN']);
        $this->requireStepUpMfa($u,$x);
        $a=$this->db->fetchOne("SELECT * FROM accounts WHERE id=?",[$id]);
        if(!$a) throw new HttpException(404,'Account not found');
        $no=self::normalizeJmacc($accountNo,(int)$a['branch_id'],$id);
        $dup=$this->db->fetchOne("SELECT id FROM accounts WHERE account_no=? AND id<>? LIMIT 1",[$no,$id]);
        if($dup) throw new HttpException(409,'ACCOUNT_NUMBER_EXISTS');
        $this->db->execute("UPDATE accounts SET account_no=? WHERE id=?",[$no,$id]);
        // Keep any ZJMACS virtual-account mapping pointed at the current account number.
        try{$this->db->execute("UPDATE zjmacs_virtual_accounts SET cbs_account_id=? WHERE cbs_account_id=?",[$no,(string)$a['account_no']]);}catch(\Throwable $e){error_log('ZJMACS VA re-point skipped: '.$e->getMessage());}
        $c=$this->customer((int)$a['customer_id']);
        $this->audit($u,'ACCOUNT_NUMBER_UPDATED','ACCOUNT',$id,$c,['previous_status'=>$a['account_no'],'new_status'=>$no]);
        return ['id'=>$id,'account_no'=>$no];
    }

    public function lookupCustomers(array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN']);
        return $this->allCustomers($u)['data'];
    }

    public function allCustomers(array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN','AUDITOR']);
        return ['data'=>$this->db->fetchAll("SELECT c.id,c.cif,c.name,c.mobile,c.kyc_status,c.status,c.created_at,b.name branch_name,b.code branch_code,
            (SELECT a.account_no FROM accounts a WHERE a.customer_id=c.id AND a.status='ACTIVE' ORDER BY a.id DESC LIMIT 1) account_no
            FROM customers c LEFT JOIN branches b ON b.id=c.branch_id ORDER BY c.id DESC LIMIT 1000")];
    }

    public function allAccounts(array $u): array {
        $this->assertRoles($u,['SUPER_ADMIN','AUDITOR']);
        $rows=$this->db->fetchAll("SELECT a.id,a.account_no,a.account_type,a.status,a.balance_paise,a.created_at,c.cif,COALESCE(NULLIF(a.account_title,''),c.name) customer_name,c.kyc_status,b.name branch_name,b.code branch_code,
            a.account_title,a.mandate_operation,
            (SELECT v.virtual_account_number FROM virtual_account_mappings v WHERE v.account_id=a.id AND v.status='ACTIVE' ORDER BY v.id DESC LIMIT 1) virtual_account,
            (SELECT v.status FROM virtual_account_mappings v WHERE v.account_id=a.id ORDER BY v.id DESC LIMIT 1) va_status
            FROM accounts a JOIN customers c ON c.id=a.customer_id LEFT JOIN branches b ON b.id=a.branch_id ORDER BY a.id DESC LIMIT 1000");
        foreach($rows as &$r){$r['balance']=Util::rupees($r['balance_paise']);$r['va_display']=($r['virtual_account']??'')?:(($r['va_status']??'')?'Allocation Pending':'NOT ALLOCATED');}
        return ['data'=>$rows];
    }

    private function banks(): array {
        try{$rows=$this->db->fetchAll("SELECT code,display_name,status FROM connector_registry ORDER BY id");}catch(\Throwable){$rows=[['code'=>'BANK_H2H','display_name'=>'Host-to-host bank adapter','status'=>'PENDING_CREDENTIALS']];}
        if(!in_array('INDUSIND_IEC',array_column($rows,'code'),true))$rows[]=['code'=>'INDUSIND_IEC','display_name'=>'IndusInd IEC (bank-allocated virtual codes)','status'=>'BANK_ONBOARDING'];
        return $rows;
    }

    private function customer(int $id): array {
        $c=$this->db->fetchOne("SELECT * FROM customers WHERE id=?",[$id]);
        if(!$c) throw new HttpException(404,'Customer not found');
        return $c;
    }

    /** Unified-on-ZJMACS: reserve (or return existing) the ZJMACS virtual account for a CBS account. */
    private function reserveZjmacsVaFor(array $a,array $c,array $u): string {
        $digits=preg_replace('/\D/','',(string)($a['account_no']??'')); if($digits==='')$digits='0';
        $suffix=substr(str_pad($digits,10,'0',STR_PAD_LEFT),-10); $vaNo='ZJMACS'.$suffix;
        try{
            $existing=$this->db->fetchOne("SELECT va_number FROM zjmacs_virtual_accounts WHERE cbs_account_id=? LIMIT 1",[(string)$a['account_no']]);
            if($existing)return (string)$existing['va_number'];
            $this->db->execute("INSERT INTO zjmacs_virtual_accounts (va_number,va_suffix,customer_id,cbs_account_id,branch_id,state,requested_by) VALUES (?,?,?,?,?,'RESERVED',?)",[$vaNo,$suffix,str_pad((string)(int)$c['id'],9,'0',STR_PAD_LEFT),(string)$a['account_no'],(string)(int)$a['branch_id'],(string)$u['id']]);
        }catch(\Throwable $e){error_log('ZJMACS reserve skipped: '.$e->getMessage());}
        return $vaNo;
    }
    /** Move the ZJMACS virtual account for a CBS account to ACTIVE after bank confirmation. */
    private function activateZjmacsVa(string $accountNo): void {
        try{$this->db->execute("UPDATE zjmacs_virtual_accounts SET state='ACTIVE',confirmed_at=UTC_TIMESTAMP() WHERE cbs_account_id=? AND state<>'ACTIVE'",[$accountNo]);}catch(\Throwable $e){error_log('ZJMACS activate skipped: '.$e->getMessage());}
    }
    private function presentAccountAndVa(array $row): array {
        $cbs=trim((string)($row['account_no']??''));
        $type=strtoupper(str_replace([' ','_','-'],'',(string)($row['account_type']??'')));
        $customerId=(int)($row['customer_id']??0);
        $bank=null;
        if($customerId>0){
            $types=in_array($type,['CD','CURRENT','CURRENTDEPOSIT','CURRENTACCOUNT'],true)?['CURRENT','CD']:(in_array($type,['SB','SAVING','SAVINGS','SAVINGACCOUNT','SAVINGSACCOUNT'],true)?['SAVINGS','SAVING','SB']:[]);
            if($types){
                $marks=implode(',',array_fill(0,count($types),'?'));
                $bank=$this->db->fetchOne("SELECT account_no FROM customer_bank_info WHERE customer_id=? AND account_no<>'' AND UPPER(REPLACE(REPLACE(REPLACE(COALESCE(account_type,''),' ',''),'_',''),'-','')) IN ($marks) ORDER BY id DESC LIMIT 1",array_merge([$customerId],$types));
            }
            if(!$bank) $bank=$this->db->fetchOne("SELECT account_no FROM customer_bank_info WHERE customer_id=? AND account_no<>'' ORDER BY id DESC LIMIT 1",[$customerId]);
        }
        $particular=trim((string)($bank['account_no']??''));
        if($particular==='' && stripos($cbs,'JMACC')===0) $particular=substr($cbs,5);
        $va=trim((string)($row['virtual_account_number']??''));
        if($va!=='' && strcasecmp($va,$cbs)===0) $va='';
        if($particular!=='') $row['account_no']=$particular;
        if($va!=='') $row['virtual_account_number']=$va;
        return $row;
    }

    private function assertRoles(array $u,array $allowed): void {
        if(($u['role']??'')==='SUPER_ADMIN') return;
        $code=strtoupper((string)($u['employee_role_code']??$u['role']??''));
        foreach($allowed as $a) if($code===strtoupper($a)) return;
        throw new HttpException(403,'Access Denied');
    }

    private function requireStepUpMfa(array $u,array $x): void {
        if(empty($u['mfa_enabled'])) return;
        $code=trim((string)($x['mfa_code']??$x['code']??''));
        if($code==='') throw new HttpException(403,'Step-up MFA required');
        $row=$this->db->fetchOne("SELECT mfa_secret_enc FROM users WHERE id=?",[(int)$u['id']]);
        if(!$row||empty($row['mfa_secret_enc'])) throw new HttpException(403,'MFA is not configured');
        $secret=MfaService::decryptSecret((string)$row['mfa_secret_enc'],Env::get('APP_SECRET','')??'');
        if(!MfaService::verifyAt($secret,$code,time(),1)) throw new HttpException(403,'Invalid MFA code');
    }

    private function audit(array $u,string $action,string $type,int|string $entityId,array $customer=[],array $extra=[]): void {
        $this->audit->add($u['id']??null,$action,$type,$entityId,array_merge([
            'user_id'=>$u['id']??null,
            'role'=>$u['role']??null,
            'branch_id'=>$u['branch_id']??($customer['branch_id']??null),
            'customer_id'=>$customer['id']??($extra['customer_id']??null),
            'cif'=>$customer['cif']??null,
            'ip'=>$_SERVER['REMOTE_ADDR']??null,
        ],$extra));
    }

    private function maskPan(string $pan): string {
        $pan=strtoupper(preg_replace('/\s+/','',$pan)??'');
        if(strlen($pan)<4) return $pan===''?'—':$pan;
        return str_repeat('X',max(0,strlen($pan)-5)).substr($pan,-5);
    }
}
