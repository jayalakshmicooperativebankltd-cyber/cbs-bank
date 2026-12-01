<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;

use Jayalakshmi\Core\Database;
use Jayalakshmi\Core\Env;
use Jayalakshmi\Core\HttpException;

/** Super Admin view/edit of the new charge rules. Run MODES come from .env (read-only here); rules live in tables. */
final class ChargeRulesAdmin {
    private AuditService $audit;
    public function __construct(private Database $db) {$this->audit=new AuditService($db);}

    private static function superAdmin(array $u): void {
        if(($u['role']??'')!=='SUPER_ADMIN')throw new HttpException(403,'Super Admin required');
    }
    private function safe(callable $fn): mixed {
        try{return $fn();}catch(\Throwable){return null;} // table not migrated yet
    }

    public function overview(array $u): array {
        self::superAdmin($u);
        $minRules=$this->safe(fn()=>array_map(function($r){
            $r['required']=Util::rupees((int)$r['required_paise']);$r['cap']=$r['cap_paise']===null?null:Util::rupees((int)$r['cap_paise']);return $r;
        },$this->db->fetchAll('SELECT * FROM cbs_min_balance_rules ORDER BY account_type')));
        $platform=$this->safe(fn()=>$this->db->fetchAll('SELECT * FROM cbs_online_platform_rules ORDER BY service_code'));
        $penShadow=$this->safe(fn()=>$this->db->fetchAll("SELECT mode,COUNT(*) accruals,COUNT(DISTINCT loan_id) loans,COALESCE(SUM(penalty_paise),0) total_paise,COALESCE(SUM(CASE WHEN paid_at IS NULL THEN penalty_paise ELSE 0 END),0) unpaid_paise FROM cbs_loan_penalty_accruals GROUP BY mode"));
        $minRuns=$this->safe(fn()=>$this->db->fetchAll("SELECT period_key,mode,outcome,COUNT(*) accounts,COALESCE(SUM(fee_paise),0) fee_paise FROM cbs_min_balance_runs WHERE period_key=(SELECT MAX(period_key) FROM cbs_min_balance_runs) GROUP BY period_key,mode,outcome ORDER BY mode,outcome"));
        $fees=$this->safe(fn()=>$this->db->fetchAll("SELECT service_code,status,COUNT(*) payments,COALESCE(SUM(charge_paise),0) charge_paise FROM cbs_online_platform_fees GROUP BY service_code,status"));
        $smsPolicies=$this->safe(fn()=>$this->db->fetchAll("SELECT code,account_type,amount_paise,gst_bps,effective_date,enabled FROM cms_fee_policies WHERE code IN ('SMS','MIN_BALANCE') ORDER BY code,account_type"));
        return [
            'modes'=>[
                ['feature'=>'Loan penalty accrual','env'=>'LOAN_PENALTY_MODE','mode'=>LoanPenaltyAccrual::mode(),'grace_days'=>(int)(Env::get('LOAN_PENALTY_GRACE_DAYS')??7),'effective_date'=>Env::get('LOAN_PENALTY_EFFECTIVE_DATE')],
                ['feature'=>'Minimum balance (monthly average)','env'=>'CMS_MINBAL_MODE','mode'=>MinBalanceAverage::mode()],
                ['feature'=>'Online platform charge','env'=>'ONLINE_PLATFORM_FEE_MODE','mode'=>OnlinePlatformFee::mode()],
            ],
            'min_balance_rules'=>$minRules,
            'online_platform_rules'=>$platform,
            'fee_policies'=>$smsPolicies,
            'shadow'=>['loan_penalty'=>$penShadow,'min_balance_latest_month'=>$minRuns,'online_platform'=>$fees],
        ];
    }

    private static function approval(array $x,bool $enabled): ?string {
        $ref=trim((string)($x['approval_ref']??''));
        if($enabled&&(strlen($ref)<6||strlen($ref)>160))throw new HttpException(400,'Board/management approval reference (6-160 characters) is required to enable a rule');
        return $ref===''?null:$ref;
    }

    public function saveMinBalance(array $x,array $u): array {
        self::superAdmin($u);
        $type=strtoupper(trim((string)($x['account_type']??'')));
        if(!in_array($type,['SAVINGS','CURRENT'],true))throw new HttpException(400,'Account type must be SAVINGS or CURRENT');
        $required=CmsAccounting::money((string)($x['required']??''));
        $capRaw=trim((string)($x['cap']??''));$cap=$capRaw===''?null:CmsAccounting::money($capRaw);
        $rate=filter_var($x['rate_bps']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>2000]]);
        $grace=filter_var($x['grace_days']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>90]]);
        $date=(string)($x['effective_date']??'');
        if($rate===false||$grace===false||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw new HttpException(400,'Enter a valid rate (1-2000 bps), grace days (0-90) and effective date');
        $enabled=($x['enabled']??'')==='1'?1:0;
        if($enabled&&$date<Util::date())throw new HttpException(400,'Effective date cannot be in the past when enabling a rule');
        $ref=self::approval($x,(bool)$enabled);
        $before=$this->db->fetchOne('SELECT * FROM cbs_min_balance_rules WHERE account_type=?',[$type]);
        $this->db->execute('INSERT INTO cbs_min_balance_rules(account_type,required_paise,rate_bps,cap_paise,grace_days,effective_date,enabled,approval_ref) VALUES(?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE required_paise=VALUES(required_paise),rate_bps=VALUES(rate_bps),cap_paise=VALUES(cap_paise),grace_days=VALUES(grace_days),effective_date=VALUES(effective_date),enabled=VALUES(enabled),approval_ref=VALUES(approval_ref)',[$type,$required,$rate,$cap,$grace,$date,$enabled,$ref]);
        $this->audit->add((int)$u['id'],'SAVE','CHARGE_RULE_MIN_BALANCE',$type,['before'=>$before,'after'=>['required_paise'=>$required,'rate_bps'=>$rate,'cap_paise'=>$cap,'grace_days'=>$grace,'effective_date'=>$date,'enabled'=>$enabled,'approval_ref'=>$ref]]);
        return ['saved'=>true,'account_type'=>$type,'note'=>'Takes effect only when CMS_MINBAL_MODE is shadow or live in .env'];
    }

    public function saveOnlinePlatform(array $x,array $u): array {
        self::superAdmin($u);
        $code=strtoupper(trim((string)($x['service_code']??'')));
        if(!$this->db->fetchOne('SELECT 1 ok FROM cbs_online_platform_rules WHERE service_code=?',[$code]))throw new HttpException(400,'Unknown online service');
        $markup=filter_var($x['markup_bps']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>5000]]);
        if($markup===false)throw new HttpException(400,'Markup must be 0-5000 bps (1000 = 10%)');
        $enabled=($x['enabled']??'')==='1'?1:0;
        $ref=self::approval($x,(bool)$enabled);
        $before=$this->db->fetchOne('SELECT * FROM cbs_online_platform_rules WHERE service_code=?',[$code]);
        $this->db->execute('UPDATE cbs_online_platform_rules SET enabled=?,markup_bps=?,approval_ref=? WHERE service_code=?',[$enabled,$markup,$ref,$code]);
        $this->audit->add((int)$u['id'],'SAVE','CHARGE_RULE_ONLINE_PLATFORM',$code,['before'=>$before,'after'=>['enabled'=>$enabled,'markup_bps'=>$markup,'approval_ref'=>$ref]]);
        return ['saved'=>true,'service_code'=>$code,'note'=>'Takes effect only when ONLINE_PLATFORM_FEE_MODE is shadow or live in .env'];
    }
}
