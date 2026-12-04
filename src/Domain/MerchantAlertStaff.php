<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\{Database,HttpException};

/** Shop-alert staff (Phase 4). Staff get alert text only: never balance/statement data. */
final class MerchantAlertStaff {
    public const MAX_ACTIVE=5;
    public function __construct(private Database $db){}
    /** Pure rule: owner always; ACTIVE staff only when owner is away. Returns de-duplicated mobiles. */
    public static function pick(string $ownerMobile,bool $away,array $staff): array {
        $out=$ownerMobile!==''?[$ownerMobile]:[];
        if($away)foreach($staff as $s)if(($s['status']??'')==='ACTIVE'&&($s['mobile']??'')!=='')$out[]=(string)$s['mobile'];
        return array_values(array_unique($out));
    }
    /** Locked row (5 bad tries) keeps its attempt count for 15 minutes after the last change. */
    public static function otpLocked(int $attempts,int $idleSeconds): bool { return $attempts>=5&&$idleSeconds<900; }
    public static function recipients(Database $db,int $accountId): array {
        $o=$db->fetchOne('SELECT c.mobile FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE a.id=?',[$accountId]);
        if(!$o)return [];
        $p=$db->fetchOne('SELECT owner_away FROM merchant_alert_profiles WHERE account_id=?',[$accountId]);
        $owner=SmsAlertPolicy::mobile((string)$o['mobile'])??'';
        $staff=$db->fetchAll("SELECT mobile,status FROM merchant_alert_staff WHERE account_id=? AND status='ACTIVE'",[$accountId]);
        return self::pick($owner,(bool)($p['owner_away']??0),$staff);
    }
    private function own(int $accountId,array $u): array {
        if(($u['role']??'')!=='CUSTOMER')throw new HttpException(403,'Customer login required');
        $a=$this->db->fetchOne('SELECT id,customer_id FROM accounts WHERE id=? AND customer_id=?',[$accountId,(int)($u['customer_id']??0)]);
        if(!$a)throw new HttpException(404,'Account not found');
        return $a;
    }
    private function staffRow(int $id,int $accountId): array {
        $s=$this->db->fetchOne("SELECT * FROM merchant_alert_staff WHERE id=? AND account_id=? AND status<>'REMOVED'",[$id,$accountId]);
        if(!$s)throw new HttpException(404,'Staff not found');
        return $s;
    }
    /** Owner's own ACTIVE savings accounts for the Shop Alerts dropdown (id + number only). */
    public function accounts(array $u): array {
        if(($u['role']??'')!=='CUSTOMER'||!(int)($u['customer_id']??0))throw new HttpException(403,'Customer only');
        return $this->db->fetchAll("SELECT id,account_no FROM accounts WHERE customer_id=? AND status='ACTIVE' AND UPPER(REPLACE(REPLACE(REPLACE(account_type,' ',''),'_',''),'-','')) IN ('SB','SAVING','SAVINGS','SAVINGACCOUNT','SAVINGSACCOUNT') ORDER BY id",[(int)$u['customer_id']]);
    }
    public function list(int $accountId,array $u): array {
        $this->own($accountId,$u);
        $p=$this->db->fetchOne('SELECT owner_away FROM merchant_alert_profiles WHERE account_id=?',[$accountId]);
        $rows=$this->db->fetchAll("SELECT id,name,CONCAT('XXXXXX',RIGHT(mobile,4)) mobile_masked,status,verified_at FROM merchant_alert_staff WHERE account_id=? AND status<>'REMOVED' ORDER BY id",[$accountId]);
        return ['owner_away'=>(bool)($p['owner_away']??0),'max_active'=>self::MAX_ACTIVE,'staff'=>$rows];
    }
    public function add(int $accountId,array $x,array $u): array {
        $this->own($accountId,$u);
        $name=trim((string)($x['name']??''));$mobile=SmsAlertPolicy::mobile((string)($x['mobile']??''));
        if($name===''||strlen($name)>80)throw new HttpException(400,'Staff name required (max 80)');
        if($mobile===null)throw new HttpException(400,'Valid staff mobile required');
        $n=(int)$this->db->fetchOne("SELECT COUNT(*) n FROM merchant_alert_staff WHERE account_id=? AND status IN ('ACTIVE','PENDING')",[$accountId])['n'];
        if($n>=self::MAX_ACTIVE)throw new HttpException(409,'Maximum '.self::MAX_ACTIVE.' staff per account');
        if($this->db->fetchOne("SELECT id FROM merchant_alert_staff WHERE account_id=? AND mobile=? AND status<>'REMOVED'",[$accountId,$mobile]))throw new HttpException(409,'Staff mobile already added');
        $id=$this->db->insert("INSERT INTO merchant_alert_staff(account_id,name,mobile,status) VALUES(?,?,?,'PENDING')",[$accountId,$name,$mobile]);
        return $this->sendOtp($id,$accountId,$u);
    }
    public function resendOtp(int $accountId,int $id,array $u): array {
        $this->own($accountId,$u);
        if($this->staffRow($id,$accountId)['status']!=='PENDING')throw new HttpException(409,'Staff already verified');
        return $this->sendOtp($id,$accountId,$u);
    }
    private function sendOtp(int $id,int $accountId,array $u): array {
        $s=$this->staffRow($id,$accountId);
        $idle=(int)$this->db->fetchOne('SELECT TIMESTAMPDIFF(SECOND,updated_at,NOW()) n FROM merchant_alert_staff WHERE id=?',[$id])['n'];
        if(self::otpLocked((int)$s['otp_attempts'],$idle))throw new HttpException(423,'OTP locked; try again after 15 minutes');
        // shortcut: RateLimiter uses fixed windows, so a send can straddle a boundary; upgrade if strict spacing is needed.
        $rl=new \Jayalakshmi\Core\RateLimiter($this->db);$rl->hit('staffotp60:'.$id,1,60);$rl->hit('staffotp24:'.$id,5,86400);
        $code=(string)random_int(100000,999999);
        $this->db->execute('UPDATE merchant_alert_staff SET otp_hash=?,otp_expires_at=?,otp_attempts=0 WHERE id=?',[password_hash($code,PASSWORD_BCRYPT),gmdate('Y-m-d H:i:s',time()+300),$id]);
        $msg=SmsAlertPolicy::message('OTP',['purpose'=>'STAFF_ALERT','otp'=>$code,'minutes'=>5]);
        $this->db->insert("INSERT INTO notification_queue(customer_id,channel,target,message,template_code,event_key,status,attempt_count,created_at,updated_at) VALUES(?,'SMS',?,?,'OTP',?,'QUEUED',0,NOW(),NOW())",[$u['customer_id'],$s['mobile'],$msg,'OTP:STAFF'.$id.'-'.time()]);
        $r=['staff_id'=>$id,'status'=>'PENDING','expires_in'=>300];
        if((\Jayalakshmi\Core\Env::get('APP_ENV','production')??'production')!=='production'&&\Jayalakshmi\Core\Env::bool('OTP_TEST_MODE',false))$r['test_otp']=$code;
        return $r;
    }
    public function verify(int $accountId,int $id,string $code,array $u): array {
        $this->own($accountId,$u);$s=$this->staffRow($id,$accountId);
        if($s['status']==='ACTIVE')return ['staff_id'=>$id,'status'=>'ACTIVE'];
        if((int)$s['otp_attempts']>=5)throw new HttpException(423,'OTP locked; request a new OTP');
        if(!$s['otp_hash']||strtotime((string)$s['otp_expires_at'].' UTC')<time())throw new HttpException(400,'OTP expired');
        if(!password_verify(trim($code),(string)$s['otp_hash'])){$this->db->execute('UPDATE merchant_alert_staff SET otp_attempts=otp_attempts+1 WHERE id=?',[$id]);throw new HttpException(422,'Invalid OTP');}
        $n=(int)$this->db->fetchOne("SELECT COUNT(*) n FROM merchant_alert_staff WHERE account_id=? AND status='ACTIVE'",[$accountId])['n'];
        if($n>=self::MAX_ACTIVE)throw new HttpException(409,'Maximum '.self::MAX_ACTIVE.' active staff per account');
        $this->db->execute("UPDATE merchant_alert_staff SET status='ACTIVE',verified_at=NOW(),otp_hash=NULL WHERE id=?",[$id]);
        return ['staff_id'=>$id,'status'=>'ACTIVE'];
    }
    public function remove(int $accountId,int $id,array $u): array {
        $this->own($accountId,$u);$this->staffRow($id,$accountId);
        $this->db->execute("UPDATE merchant_alert_staff SET status='REMOVED',otp_hash=NULL WHERE id=?",[$id]);
        return ['staff_id'=>$id,'status'=>'REMOVED'];
    }
    public function setAway(int $accountId,bool $away,array $u): array {
        $this->own($accountId,$u);
        $this->db->execute('INSERT INTO merchant_alert_profiles(account_id,owner_away) VALUES(?,?) ON DUPLICATE KEY UPDATE owner_away=VALUES(owner_away)',[$accountId,(int)$away]);
        return ['owner_away'=>$away];
    }
}
