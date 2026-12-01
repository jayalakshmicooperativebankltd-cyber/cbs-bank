<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;

use Jayalakshmi\Core\{Database,HttpException,RawResponse};

/** IEC is the bank's virtual-code collection service. CBS is the ERP/ledger; this
 * module manages the bank-supplied profile and an OFFLINE confirmed VA register.
 * It deliberately does not pretend to create VAs at IndusInd or to verify credits.
 */
final class IndusIndIecService {
    public const BANK='INDUSIND_IEC';
    public function __construct(private Database $db) {}

    public static function validateProfile(array $x): array {
        $prefix=strtoupper(trim((string)($x['bank_prefix']??'')));
        $ifsc=strtoupper(trim((string)($x['ifsc']??'')));
        $last4=trim((string)($x['master_account_last4']??''));
        $customerCode=trim((string)($x['iec_customer_code']??''));
        $bankRef=trim((string)($x['bank_onboarding_reference']??''));
        if(!preg_match('/^[A-Z0-9]{1,24}$/D',$prefix))throw new HttpException(400,'Enter bank-confirmed IEC prefix (letters/digits, max 24)');
        if(!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/D',$ifsc))throw new HttpException(400,'Enter the bank-confirmed 11-character IFSC');
        if(!preg_match('/^[0-9]{4}$/D',$last4))throw new HttpException(400,'Enter ONLY the master account last four digits');
        if($customerCode===''||strlen($customerCode)>96||$bankRef===''||strlen($bankRef)>150)throw new HttpException(400,'Bank customer code and onboarding reference are required');
        return [$prefix,$ifsc,$last4,$customerCode,$bankRef];
    }
    public static function validateBankVa(string $va, string $prefix): string {
        $va=strtoupper(trim($va));
        if(strlen($va)<=strlen($prefix)||strlen($va)>96||!preg_match('/^[A-Z0-9]+$/D',$va)||!str_starts_with($va,$prefix))
            throw new HttpException(400,'VA must match the bank-confirmed IEC prefix and contain a suffix');
        return $va;
    }
    public function profile(array $user): array {
        $p=$this->db->fetchOne("SELECT bank_code,bank_prefix,ifsc,master_account_last4,iec_customer_code,bank_onboarding_reference,updated_at FROM iec_bank_profiles WHERE bank_code=?",[self::BANK]);
        return ['bank'=>self::BANK,'erp'=>'JAYALAKSHMI_CBS_V7','allocation_mode'=>'BANK_CMS_OFFLINE_CONFIRMATION','live_credit'=>'DISABLED_UNTIL_BANK_SPEC_AND_UAT','profile'=>$p];
    }
    public function saveProfile(array $x,array $user): array {
        [$prefix,$ifsc,$last4,$customerCode,$bankRef]=self::validateProfile($x);
        // Changing the bank prefix/IFSC after allocation can route incoming payments incorrectly.
        $active=$this->db->fetchOne("SELECT COUNT(*) n FROM virtual_account_mappings WHERE bank_code=? AND status IN ('ALLOCATION_PENDING','BANK_PENDING','ACTIVE')",[self::BANK]);
        $old=$this->db->fetchOne('SELECT bank_prefix,ifsc FROM iec_bank_profiles WHERE bank_code=?',[self::BANK]);
        if($old && (int)($active['n']??0)>0 && ($old['bank_prefix']!==$prefix || $old['ifsc']!==$ifsc))
            throw new HttpException(409,'Open IEC VA requests exist: prefix/IFSC changes require a supervised bank migration');
        $this->db->execute("INSERT INTO iec_bank_profiles(bank_code,bank_prefix,ifsc,master_account_last4,iec_customer_code,bank_onboarding_reference,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE bank_prefix=VALUES(bank_prefix),ifsc=VALUES(ifsc),master_account_last4=VALUES(master_account_last4),iec_customer_code=VALUES(iec_customer_code),bank_onboarding_reference=VALUES(bank_onboarding_reference),updated_by=VALUES(updated_by),updated_at=NOW()",[self::BANK,$prefix,$ifsc,$last4,$customerCode,$bankRef,(int)$user['id']]);
        (new AuditService($this->db))->add((int)$user['id'],'IEC_BANK_PROFILE_UPDATED','BANK_IEC',self::BANK,['bank_prefix'=>$prefix,'ifsc'=>$ifsc,'master_account_last4'=>$last4,'onboarding_reference'=>$bankRef]);
        return $this->profile($user);
    }
    public function confirmAllocation(int $id,array $x,array $user): array {
        $ref=trim((string)($x['bank_allocation_reference']??''));
        $proof=trim((string)($x['bank_evidence_ref']??''));
        if($ref===''||strlen($ref)>150||$proof===''||strlen($proof)>150||preg_match('/[\x00-\x1F\x7F]/',$ref.$proof))throw new HttpException(400,'Bank allocation reference and verified bank CMS/MIS evidence reference required');
        $p=$this->db->fetchOne('SELECT * FROM iec_bank_profiles WHERE bank_code=?',[self::BANK]);
        if(!$p)throw new HttpException(409,'Save bank-confirmed IEC profile before activation');
        $va=self::validateBankVa((string)($x['virtual_account_number']??''),(string)$p['bank_prefix']);
        return $this->db->transaction(function()use($id,$x,$user,$ref,$proof,$p,$va){
            $v=$this->db->fetchOne('SELECT * FROM virtual_account_mappings WHERE id=? FOR UPDATE',[$id]);
            if(!$v || $v['bank_code']!==self::BANK)throw new HttpException(404,'IEC allocation request not found');
            if($v['status']!=='BANK_PENDING'||empty($v['approved_by']))throw new HttpException(409,'Checker approval and BANK_PENDING state required');
            if($v['virtual_account_number']!==null && trim((string)$v['virtual_account_number'])!=='')throw new HttpException(409,'VA already allocated');
            if((int)$v['requested_by']===(int)$user['id'])throw new HttpException(409,'MAKER_CHECKER_VIOLATION');
            if((int)$v['approved_by']===(int)$user['id'])throw new HttpException(409,'Independent bank-confirmation operator required');
            $account=$this->db->fetchOne('SELECT * FROM accounts WHERE id=? FOR UPDATE',[(int)$v['account_id']]);
            $customer=$this->db->fetchOne('SELECT * FROM customers WHERE id=?',[(int)$v['customer_id']]);
            if(!$account || $account['status']!=='ACTIVE' || (int)$account['customer_id']!==(int)$v['customer_id'] || (int)$account['branch_id']!==(int)$v['branch_id'] || !$customer || !CustomerAccountAdminService::kycFinal($customer))throw new HttpException(409,'CBS account/branch/KYC no longer eligible');
            $dup=$this->db->fetchOne('SELECT id FROM virtual_account_mappings WHERE bank_code=? AND virtual_account_number=? LIMIT 1', [self::BANK,$va]);
            if($dup)throw new HttpException(409,'This bank VA is already mapped');
            try {
                $this->db->execute("UPDATE virtual_account_mappings SET status='ACTIVE',virtual_account_number=?,ifsc=?,bank_reference=?,bank_evidence_ref=?,bank_confirmed_by=?,bank_confirmed_at=NOW(),updated_at=NOW() WHERE id=? AND status='BANK_PENDING'",[$va,$p['ifsc'],$ref,$proof,(int)$user['id'],$id]);
            } catch(\PDOException $e) {
                if((int)($e->errorInfo[1]??0)===1062)throw new HttpException(409,'This bank VA is already mapped');
                throw $e;
            }
            (new AuditService($this->db))->add((int)$user['id'],'IEC_VA_OPERATOR_CONFIRMED','VIRTUAL_ACCOUNT',$id,['bank_code'=>self::BANK,'bank_evidence_ref'=>$proof,'bank_allocation_reference'=>$ref,'cbs_account_id'=>(int)$v['account_id'],'bank_confirmed_by'=>(int)$user['id']]);
            return ['id'=>$id,'status'=>'ACTIVE','virtual_account_number'=>$va,'ifsc'=>$p['ifsc'],'bank_reference'=>$ref,'bank_confirmation'=>'OPERATOR_RECORDED_FROM_BANK_EVIDENCE','bank_live_validation'=>false];
        });
    }
    /** Read-only ERP interchange: maps CBS member/branch/ledger account to bank VA. */
    public function exportCsv(array $user): RawResponse {
        $rows=$this->db->fetchAll("SELECT v.request_reference,c.cif,c.name customer_name,b.code branch_code,a.account_no cbs_account_no,v.bank_code,v.virtual_account_number,v.ifsc,v.status,v.bank_reference,v.bank_evidence_ref,v.bank_confirmed_at FROM virtual_account_mappings v JOIN customers c ON c.id=v.customer_id JOIN accounts a ON a.id=v.account_id LEFT JOIN branches b ON b.id=v.branch_id WHERE v.bank_code=? ORDER BY v.id DESC LIMIT 10000",[self::BANK]);
        $fields=['request_reference','cif','customer_name','branch_code','cbs_account_no','bank_code','virtual_account_number','ifsc','status','bank_reference','bank_evidence_ref','bank_confirmed_at'];
        $f=fopen('php://temp','w+'); fputcsv($f,$fields);
        foreach($rows as $r){$out=[];foreach($fields as $field){$cell=(string)($r[$field]??'');if(preg_match('/^[=+\-@\t\r]/',$cell))$cell="'".$cell; $out[]=$cell;}fputcsv($f,$out);}
        rewind($f);$csv=stream_get_contents($f);fclose($f);
        return new RawResponse($csv===false?'':$csv,'text/csv; charset=utf-8',200,['Content-Disposition'=>'attachment; filename="indusind_iec_erp_va_register.csv"','Cache-Control'=>'no-store']);
    }
}
